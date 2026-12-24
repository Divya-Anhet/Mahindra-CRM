@extends('layouts.publicLayout')

@section('title', 'Mahindra UDO Enquiry')

@section('content')
    <section class="card public-card" aria-labelledby="qr-form-heading">
        <h1 id="qr-form-heading">Mahindra UDO details</h1>
        <p>
            CAI Mahindra
            @if($stand)
                · {{ $stand->name }} ({{ $stand->locality }})
            @endif
        </p>

        <form method="POST" action="{{ route('public.qr.store', ['token' => $token]) }}" data-busy-label="Submitting…">
            @csrf
            @include('public.language')
            <input type="hidden" name="submission_key" value="{{ old('submission_key', $submissionKey) }}">

            <x-ui.input name="name" label="Your full name" maxlength="150" autocomplete="name" required />

            <x-ui.input
                name="wa_number"
                type="tel"
                label="WhatsApp mobile number"
                maxlength="25"
                autocomplete="tel"
                inputmode="tel"
                help="Enter your 10-digit Indian mobile number or include +91."
                required
            />

            @if($stand)
                <x-ui.select name="stand_id" label="Auto Stand" help="This stand is set by the QR code." disabled>
                    <option value="{{ $stand->id }}" selected>{{ $stand->name }} ({{ $stand->locality }})</option>
                </x-ui.select>
            @else
                <x-ui.select name="stand_id" label="Auto Stand" help="Choose your stand if you know it.">
                    <option value="">Select an Auto Stand (optional)</option>
                    @foreach($stands as $option)
                        <option value="{{ $option->id }}" @selected((string) old('stand_id') === (string) $option->id)>
                            {{ $option->name }} ({{ $option->locality }})
                        </option>
                    @endforeach
                </x-ui.select>
            @endif

            <h2>Driver and existing vehicle</h2>
            @php($configuredBrands = \App\Support\LeadIntakeFields::configuredBrands())
            @foreach(\App\Support\LeadIntakeFields::LABELS as $field => $label)
                @continue($field === 'driver_age')
                @php($name = 'driver_vehicle_details['.$field.']')
                @php($errorName = 'driver_vehicle_details.'.$field)
                @if(isset(\App\Support\LeadIntakeFields::OPTIONS[$field]))
                    <x-ui.select :name="$name" :label="$label">
                        <option value="">{{ $field === 'driver_age_range' ? 'Select an age range (optional)' : 'Select an option' }}</option>
                        @foreach(\App\Support\LeadIntakeFields::OPTIONS[$field] as $value => $option)
                            <option value="{{ $value }}" @selected(old($errorName) === $value)>{{ $option }}</option>
                        @endforeach
                    </x-ui.select>
                @elseif($field === 'brand' && $configuredBrands !== [])
                    @php($oldBrand = old($errorName))
                    @php($useOtherBrand = $oldBrand === '__other__' || (filled($oldBrand) && ! in_array($oldBrand, $configuredBrands, true)))
                    <div data-brand-select>
                        <x-ui.select :name="$name" :label="$label">
                            <option value="">Select an option</option>
                            @foreach($configuredBrands as $brandOption)
                                <option value="{{ $brandOption }}" @selected($oldBrand === $brandOption)>{{ $brandOption }}</option>
                            @endforeach
                            <option value="__other__" @selected($useOtherBrand)>Other (specify)</option>
                        </x-ui.select>
                        <div data-brand-other @if(! $useOtherBrand) hidden @endif>
                            <x-ui.input name="driver_vehicle_details[brand_other]" label="Specify vehicle brand"
                                :value="$oldBrand === '__other__' ? old('driver_vehicle_details.brand_other') : ($useOtherBrand ? $oldBrand : '')"
                                maxlength="100" />
                        </div>
                    </div>
                @else
                    <x-ui.input :name="$name" :label="$label" :value="old($errorName)"
                        :type="$field === 'vehicle_age' ? 'number' : 'text'" />
                @endif
                <x-ui.field-error :name="$errorName" />
                @if($field === 'registration_number')
                    <div class="field" data-plate-check="{{ route('public.qr.plate-check', $token) }}">
                        <p role="status" class="field-help" hidden></p>
                    </div>
                    @if(config('udo.vahan.enabled') && $lookupProvider)
                        <div class="field" data-vehicle-lookup="{{ route('public.qr.vehicle-lookup', $token) }}">
                            <label class="checkbox-row">
                                <input type="checkbox" data-vehicle-lookup-consent>
                                <span data-lookup-provider="{{ $lookupProvider }}">I am the registered owner or have their permission. I allow CAI Mahindra to send this registration number to {{ $lookupProvider }} to retrieve vehicle details for this enquiry.</span>
                            </label>
                            @if($lookupProvider === 'StampMitra' || config('udo.vahan.cashfree.environment') === 'sandbox')
                                <p class="field-help">Sandbox testing only. Use an approved test registration. Returned details are test data.</p>
                            @endif
                            <button type="button" class="btn btn-outline">Look up vehicle details</button>
                            <p role="status" class="field-help">Optional. You can enter and edit vehicle details directly.</p>
                        </div>
                    @endif
                    @if(config('udo.plate_ocr_executable'))
                        <div class="field" data-plate-scan="{{ route('public.qr.plate', $token) }}">
                            <label for="plate-photo">Scan vehicle registration plate</label>
                            <input id="plate-photo" type="file" accept="image/jpeg,image/png,image/webp" capture="environment">
                            <button type="button" class="btn btn-outline">Read plate</button>
                            <p role="status"></p>
                        </div>
                    @endif
                @endif
            @endforeach

            <x-ui.input name="location_description" label="Auto stand or locality (optional)" maxlength="255" />
            <div class="field" data-lead-location>
                <input type="hidden" name="latitude" value="{{ old('latitude') }}">
                <input type="hidden" name="longitude" value="{{ old('longitude') }}">
                <button class="btn btn-outline" type="button">Use my location</button>
                <p role="status"></p>
                <x-ui.field-error name="latitude" />
                <x-ui.field-error name="longitude" />
            </div>

            <div class="consent-box" data-consent-notice="{{ json_encode($consentNotices, JSON_THROW_ON_ERROR) }}">
                <input type="hidden" name="consent_text_id" value="{{ $consentText['id'] }}">
                <div class="consent-meta">
                    <strong>Data controller:</strong> <span data-consent-controller>{{ $consentText['controller_name'] }}</span><br>
                    <strong>Purpose:</strong> <span data-consent-purpose lang="{{ $consentText['language'] }}">{{ $consentText['purpose'] }}</span>
                </div>
                <p id="qr-consent" data-consent-body lang="{{ $consentText['language'] }}">{{ $consentText['body'] }}</p>
                <div class="field" style="margin-block-end: 0;">
                    <label class="checkbox-row" for="consent">
                        <input
                            id="consent"
                            name="consent"
                            type="checkbox"
                            value="1"
                            @checked(old('consent') && (int) old('consent_text_id') === $consentText['id'])
                            aria-describedby="qr-consent @error('consent') consent-error @enderror"
                            @error('consent') aria-invalid="true" @enderror
                            required
                        >
                        <span>I agree to receive Mahindra UDO details on WhatsApp.</span>
                    </label>
                    <x-ui.field-error name="consent" />
                </div>
                <small><span data-driver-copy>Consent version:</span> <span data-consent-version>{{ $consentText['version'] }}</span></small>
            </div>

            <div class="actions">
                <button class="btn" type="submit">Submit details <x-ui.icon name="right" /></button>
            </div>
        </form>
    </section>
    <script src="{{ asset('js/lead-intake.js') }}?v={{ filemtime(public_path('js/lead-intake.js')) }}" defer></script>
@endsection
