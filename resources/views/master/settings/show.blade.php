@extends('layouts.contentNavbarLayout')

@section('title', 'WhatsApp settings')

@section('content')
    <div class="page-heading">
        <div>
            <h1>WhatsApp settings</h1>
            <p>Configure Meta WABA identifiers and template mappings without code deployment.</p>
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

            <div class="actions">
                <button class="btn" type="submit">Save WhatsApp settings</button>
            </div>
        </form>
    </section>
@endsection
