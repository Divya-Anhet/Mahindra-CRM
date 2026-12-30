@extends('layouts.publicLayout')

@section('title', 'Mahindra assistance')

@section('content')
    <section class="card public-card" aria-labelledby="assistance-heading">
        <div class="page-heading" style="margin-block-end: var(--s3);">
            <div>
                <h1 id="assistance-heading">Mahindra UDO Assistant</h1>
                <p style="margin: var(--s1) 0 0;">Sales and Service support</p>
            </div>
            <button type="button" class="btn btn-outline" id="chatbot-reset" hidden>Start over</button>
        </div>

        @if(session('sales_enquiry_received'))
            <x-ui.feedback type="success">{{ session('sales_enquiry_received') }}</x-ui.feedback>
        @elseif(session('sales_enquiry_unavailable'))
            <x-ui.feedback type="error">{{ session('sales_enquiry_unavailable') }}</x-ui.feedback>
        @endif
        @if(session('service_callback_received'))
            <x-ui.feedback type="success">{{ $state['service']['notice'] ?? 'Thank you. Your service callback request has been received.' }}</x-ui.feedback>
        @endif

        <div
            class="chatbot-widget"
            data-chatbot-endpoint="{{ route('public.assistance.chat') }}"
            data-csrf-token="{{ csrf_token() }}"
            data-initial-state='@json($state)'
        >
            <div class="chatbot-log" id="chatbot-log" role="log" aria-live="polite" aria-label="Conversation">
                <div class="chatbot-msg chatbot-msg--bot">{{ $state['welcome'] }}</div>
            </div>
            <div class="chatbot-error" id="chatbot-error" hidden>
                <x-ui.feedback type="error"><span id="chatbot-error-text">Unable to reach Mahindra Assistant. Try again.</span></x-ui.feedback>
            </div>
            <div class="chatbot-actions" id="chatbot-options" role="group" aria-label="Assistant options">
                @foreach($state['options'] as $option)
                    <button type="button" class="btn btn-outline" data-chat-option="{{ $option['id'] === 'sales' ? 'select_sales' : 'select_service' }}">{{ $option['label'] }}</button>
                @endforeach
            </div>
            <div id="chatbot-form-host"></div>
        </div>

        <details @if($errors->any()) open @endif class="chatbot-fallback">
            <summary>Direct enquiry and contact options</summary>
            @if(config('udo.sales_contact') || $canRequestSales)
                <div class="chatbot-fallback__section">
                    <h2>Sales</h2>
                    <p>{{ $state['sales']['info'] }}</p>
                    @if(config('udo.sales_contact'))
                        <p><a class="btn btn-outline" href="tel:{{ config('udo.sales_contact') }}">Call Mahindra Sales</a></p>
                    @endif
                    @if($canRequestSales)
                        <form method="POST" action="{{ route('public.assistance.sales') }}" data-busy-label="Sending…">
                            @csrf
                            <input type="hidden" name="submission_key" value="{{ old('submission_key', $submissionKey) }}">
                            <x-ui.input name="name" label="Your name" autocomplete="name" maxlength="150" required />
                            <x-ui.input name="wa_number" label="Mobile number" type="tel" autocomplete="tel" maxlength="25" required />
                            <label class="checkbox-row">
                                <input type="checkbox" name="phone_contact_requested" value="1" required @checked(old('phone_contact_requested'))>
                                I would like Mahindra Sales to call me.
                            </label>
                            <x-ui.field-error name="phone_contact_requested" />
                            <div class="actions"><button class="btn" type="submit">Request a sales call</button></div>
                        </form>
                    @endif
                </div>
            @endif
            @if(config('udo.service_contact') || $canRequestService)
                <div class="chatbot-fallback__section">
                    <h2>Service</h2>
                    @if(config('udo.service_contact'))
                        <p><a class="btn btn-outline" href="tel:{{ config('udo.service_contact') }}">Call Mahindra Service</a></p>
                    @endif
                    @if($canRequestService)
                        <form method="POST" action="{{ route('public.assistance.service') }}" data-busy-label="Sending…">
                            @csrf
                            <input type="hidden" name="submission_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <x-ui.input name="name" label="Your name" autocomplete="name" maxlength="150" required />
                            <x-ui.input name="wa_number" label="Mobile number" type="tel" autocomplete="tel" maxlength="25" required />
                            <p>{{ config('udo.chatbot.service_notice') }}</p>
                            <label class="checkbox-row">
                                <input type="checkbox" name="phone_contact_requested" value="1" required>
                                I would like Mahindra Service to call me.
                            </label>
                            <div class="actions"><button class="btn" type="submit">Request a service callback</button></div>
                        </form>
                    @endif
                </div>
            @endif
        </details>
    </section>
    <script src="{{ asset('js/chatbot.js') }}" defer></script>
@endsection
