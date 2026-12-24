@extends('layouts.contentNavbarLayout')

@section('title', 'Field coverage')

@section('content')
    <div class="page-heading">
        <div><h1>Field Coverage Status</h1><p>{{ $date->format('d M Y') }}. Month figures run from the 1st to this date.</p></div>
        <a class="btn btn-outline" href="{{ route('admin.settings.targets.show') }}">Targets &amp; rules</a>
    </div>
    <form class="filters" method="GET" action="{{ route('admin.field-coverage') }}" data-busy-label="Filtering…">
        <x-ui.input name="date" label="Date" type="date" :value="$date->toDateString()" :max="$today->toDateString()" />
        <x-ui.select name="salesperson_id" label="Salesperson">
            <option value="">Everyone</option>
            @foreach($salespeople as $person)
                <option value="{{ $person->id }}" @selected((int) ($filters['salesperson_id'] ?? 0) === $person->id)>{{ $person->name }}</option>
            @endforeach
        </x-ui.select>
        <button class="btn btn-outline" type="submit"><x-ui.icon name="search" /> Show</button>
    </form>
    <section class="card table-responsive">
        <table class="resource-table" aria-label="Field coverage by salesperson">
            <thead><tr><th scope="col">Salesperson</th>@foreach($headings as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead>
            <tbody>
                @forelse($people as $person)
                    @php
                        $byKey = collect($figures[$person->id])->keyBy('key');
                    @endphp
                    <tr>
                        <td data-label="Salesperson">{{ $person->name }}</td>
                        @foreach($headings as $key => $label)
                            <td data-label="{{ $label }}">
                                @if($figure = $byKey->get($key))
                                    <span><strong>{{ number_format($figure['value']) }}</strong>@if($figure['target'] !== null) of {{ number_format($figure['target']) }}@endif</span>
                                @else
                                    —
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($headings) + 1 }}" class="empty-cell"><x-ui.empty-state>No active salespeople found.</x-ui.empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
@endsection
