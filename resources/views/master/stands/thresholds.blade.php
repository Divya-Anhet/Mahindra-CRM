@extends('layouts.contentNavbarLayout')

@section('title', 'Stand thresholds')

@section('content')
    <div class="page-heading">
        <div><h1>Stand thresholds</h1><p>Classification uses the {{ \App\Models\AutoStand::countsCustomers() ? 'customer count' : 'auto count' }}. You can change the count in <a href="{{ route('admin.settings.targets.show') }}#stand-classification">Targets &amp; rules</a>.</p></div>
    </div>
    <section class="card narrow">
        @if($thresholds->updated_at)
            <p class="record-meta">Last updated {{ \App\Support\DisplayTime::format($thresholds->updated_at) }}@if($thresholds->updatedBy) by {{ $thresholds->updatedBy->name }}@endif</p>
        @endif
        @unless(config('udo.warm_category_enabled'))
            <x-ui.feedback type="notice">Warm stand classification is disabled pending client approval.</x-ui.feedback>
            @if($thresholds->weak_max !== null && $thresholds->hot_min !== null && $thresholds->hot_min > $thresholds->weak_max + 1)
                <x-ui.feedback type="notice">Counts from {{ $thresholds->weak_max + 1 }} to {{ $thresholds->hot_min - 1 }} currently have no category while Warm classification is disabled.</x-ui.feedback>
            @endif
        @else
            @if($thresholds->weak_max !== null && $thresholds->hot_min !== null && $thresholds->hot_min > $thresholds->weak_max + 1 && $thresholds->warm_max !== $thresholds->hot_min - 1)
                @php
                    $gapStart = ($thresholds->warm_max ?? $thresholds->weak_max) + 1;
                    $gapEnd = $thresholds->hot_min - 1;
                @endphp
                <x-ui.feedback type="error">Counts from {{ $gapStart }} to {{ $gapEnd }} are currently unclassified. Set Warm maximum to {{ $gapEnd }} (or adjust Weak/Hot limits) to remove this gap.</x-ui.feedback>
            @endif
        @endunless
        <form method="POST" action="{{ route('admin.stand-thresholds.update') }}" data-busy-label="Saving…">
            @csrf
            @method('PATCH')
            <x-ui.input name="weak_max" label="Weak maximum" type="number" min="0" :value="$thresholds->weak_max" required />
            @if(config('udo.warm_category_enabled'))
                <x-ui.input name="warm_max" label="Warm maximum" type="number" min="0" :value="$thresholds->warm_max" help="Required whenever there are counts between Weak maximum and Hot minimum (must equal Hot minimum minus 1)." />
            @endif
            <x-ui.input name="hot_min" label="Hot minimum" type="number" min="0" :value="$thresholds->hot_min" help="Stands at or above this count are classified as Hot." required />
            <button class="btn" type="submit">Save thresholds</button>
        </form>
    </section>
@endsection
