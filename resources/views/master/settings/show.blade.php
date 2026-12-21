@extends('layouts.contentNavbarLayout')

@section('title', 'Workspace settings')

@section('content')
    <div class="page-heading">
        <div>
            <h1>Workspace settings</h1>
        </div>
    </div>

    <section class="card narrow">
        @if($settings->updated_at)
            <p class="record-meta">
                Last updated {{ \App\Support\DisplayTime::format($settings->updated_at) }}
                @if($settings->updatedBy) by {{ $settings->updatedBy->name }}@endif
            </p>
        @endif

        <form method="POST" action="{{ route('admin.settings.update') }}" data-busy-label="Saving…">
            @csrf
            @method('PATCH')

            <x-ui.input
                name="whatsapp_waba_ids"
                label="WhatsApp Business Account (WABA) IDs"
                :value="implode(', ', $settings->whatsapp_waba_ids ?? [])"
                help="Comma-separated WABA IDs or JSON array."
            />

            <h2 style="margin-block: var(--s4) var(--s3);">Template name mapping</h2>
            @foreach($logicalTemplates as $logicalName)
                @php($mapped = ($settings->template_map ?? [])[$logicalName] ?? [])
                <div class="form-grid">
                    <x-ui.input
                        :name="'templates['.$logicalName.'][name]'"
                        :label="$logicalName.' (Meta template name)'"
                        :value="$mapped['name'] ?? ''"
                        maxlength="120"
                    />
                    <x-ui.input
                        :name="'templates['.$logicalName.'][language]'"
                        :label="$logicalName.' language'"
                        :value="$mapped['language'] ?? 'en'"
                        maxlength="16"
                    />
                </div>
            @endforeach

            @foreach(\App\Support\UdoLanguage::NAMES as $code => $label)
                @continue($code === "en")
                <details>
                    <summary>{{ $label }} WhatsApp templates</summary>
                    <p>Enter the Meta template name for each approved {{ $code }} translation. Leave unavailable translations blank.</p>
                    @foreach($logicalTemplates as $logicalName)
                        @php($key = $logicalName.":".$code)
                        <input type="hidden" name="templates[{{ $key }}][language]" value="{{ $code }}">
                        <x-ui.input :name="'templates['.$key.'][name]'" :label="$logicalName" :value="$settings->template_map[$key]['name'] ?? ''" maxlength="120" />
                    @endforeach
                </details>
            @endforeach

            <h2>Referral bonus amounts</h2>
            <div class="form-grid">
                <x-ui.input name="bonus_test_drive_amount" label="Attendance bonus (INR)" :value="$settings->bonus_test_drive_amount"
                    type="number" min="0" step="0.01" help="Leave blank until the client confirms the amount." />
                <x-ui.input name="bonus_purchase_amount" label="Purchase bonus (INR)" :value="$settings->bonus_purchase_amount"
                    type="number" min="0" step="0.01" />
            </div>
            <x-ui.input name="retention_days" label="Inactive lead retention (days)" :value="$settings->retention_days"
                type="number" min="1" max="36500" help="Enter the approved period. Records are reviewed before a retention run." />
            <x-ui.input
                name="vehicle_brands"
                label="Existing vehicle brands (dropdown options)"
                :value="implode(', ', $settings->vehicle_brands ?? [])"
                help="Comma-separated list of existing three-wheeler brands. Leave blank to use free-text input; unlisted values remain supported."
            />
            <div class="actions">
                <button class="btn" type="submit">Save settings</button>
            </div>
        </form>
    </section>
@endsection
