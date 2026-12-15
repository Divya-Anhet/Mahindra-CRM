@extends('layouts.publicLayout')

@section('title', 'Mahindra assistance')

@section('content')
    <section class="card public-card" aria-labelledby="assistance-heading">
        <h1 id="assistance-heading">Welcome to Mahindra</h1>
        <p>How can we assist you today?</p>
        @if(session('sales_enquiry_received'))
            <x-ui.feedback type="success">Thank you. Your sales enquiry has been received.</x-ui.feedback>
        @endif
        @if(config('udo.sales_contact') || $canRequestSales)
            <details @if($errors->any()) open @endif>
                <summary>Sales</summary>
                <p>Ask about Mahindra UDO or request a test drive.</p>
                @if(config('udo.sales_contact'))
                    <p><a class="btn btn-outline" href="tel:{{ config('udo.sales_contact') }}">Call Mahindra Sales</a></p>
                @endif
                @if($canRequestSales)
                    <form method="POST" action="{{ route('public.assistance.sales') }}" data-busy-label="Sending…">
                        @csrf
                        <input type="hidden" name="submission_key" value="{{ old('submission_key', $submissionKey) }}">
                        <x-ui.input name="name" label="Your name" autocomplete="name" maxlength="150" required />
                        <x-ui.input name="wa_number" label="Mobile number" type="tel" autocomplete="tel" maxlength="25" required />
                        <p>{{ config('udo.website_sales_notice') }}</p>
                        <label class="checkbox-row">
                            <input type="checkbox" name="phone_contact_requested" value="1" required @checked(old('phone_contact_requested'))>
                            I would like Mahindra Sales to call me.
                        </label>
                        <x-ui.field-error name="phone_contact_requested" />
                        <div class="actions"><button class="btn" type="submit">Request a sales call</button></div>
                    </form>
                @endif
            </details>
        @endif
        @if(config('udo.service_contact'))
            <details>
                <summary>Service</summary>
                <p><a class="btn btn-outline" href="tel:{{ config('udo.service_contact') }}">Call Mahindra Service</a></p>
            </details>
        @endif
    </section>
@endsection
