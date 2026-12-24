@extends('layouts.contentNavbarLayout')

@section('title', 'Stand thresholds')

@section('content')
    <div class="page-heading">
        <div><h1>Stand thresholds</h1><p>Classification uses the {{ \App\Models\AutoStand::countsCustomers() ? 'customer count' : 'auto count' }}. You can change the count in <a href="{{ route('admin.settings.targets.show') }}#reporting">Targets &amp; rules</a>.</p></div>
    </div>
    <section class="card narrow">
        @if($thresholds->updated_at)
            <p class="record-meta">Last updated {{ \App\Support\DisplayTime::format($thresholds->updated_at) }}@if($thresholds->updatedBy) by {{ $thresholds->updatedBy->name }}@endif</p>
        @endif
        @unless(config('udo.warm_category_enabled'))
            <x-ui.feedback type="notice">Warm stand classification is disabled pending client approval.</x-ui.feedback>
        @endunless
        <form method="POST" action="{{ route('admin.stand-thresholds.update') }}" data-busy-label="Saving…">
            @csrf
            @method('PATCH')
            <x-ui.input name="weak_max" label="Weak maximum" type="number" min="0" :value="$thresholds->weak_max" required />
            @if(config('udo.warm_category_enabled'))
                <x-ui.input name="warm_max" label="Warm maximum (optional)" type="number" min="0" :value="$thresholds->warm_max" />
            @endif
            <x-ui.input name="hot_min" label="Hot minimum" type="number" min="0" :value="$thresholds->hot_min" help="Counts in any gap between configured ranges are unclassified." required />
            <button class="btn" type="submit">Save thresholds</button>
        </form>
    </section>
@endsection
