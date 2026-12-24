@extends('layouts.contentNavbarLayout')

@section('title', 'Review customer file')

@section('content')
    <div class="page-heading">
        <div><h1>Review customer file</h1><p>{{ $import->file_name }}</p></div>
        <a class="btn btn-outline" href="{{ route('admin.customer-imports.index') }}"><x-ui.icon name="left" /> All files</a>
    </div>

    @if($import->status !== 'review')
        <section class="card narrow"><p>This file was {{ $import->status }} on {{ \App\Support\DisplayTime::format($import->finished_at) }}.</p></section>
    @else
        <section class="card narrow" aria-labelledby="summary-title">
            <h2 id="summary-title">What will happen</h2>
            <dl class="profile">
                @foreach(\App\Models\CustomerImportRow::STATES as $key => $label)
                    <div><dt>{{ $label }}</dt><dd><a href="{{ route('admin.customer-imports.show', ['import' => $import, 'state' => $key]) }}">{{ number_format($counts[$key] ?? 0) }}</a></dd></div>
                @endforeach
            </dl>
            <p class="muted module-section">Repeated and invalid rows are skipped. Customers already in the CRM keep their details, and the file fills only blank fields.</p>
        </section>

        <form method="POST" action="{{ route('admin.customer-imports.update', $import) }}" class="card narrow module-section" data-busy-label="Saving customers…">
            @csrf
            @method('PATCH')
            @if($unmatched)
                <h2>Stands not found</h2>
                <p class="muted">Choose the matching auto stand, or leave it blank to save these customers without a stand.</p>
                @foreach($unmatched as $hash => $name)
                    <x-ui.select name="stand_matches[{{ $hash }}]" :id="'stand-'.$hash" :label="$name">
                        <option value="">No stand</option>
                        @foreach($stands as $stand)
                            <option value="{{ $stand->id }}" @selected((string) old('stand_matches.'.$hash) === (string) $stand->id)>{{ $stand->name }}, {{ $stand->locality }}</option>
                        @endforeach
                    </x-ui.select>
                @endforeach
            @endif
            <div class="actions"><button class="btn" type="submit">Save customers</button></div>
        </form>
        <form method="POST" action="{{ route('admin.customer-imports.destroy', $import) }}" class="actions" data-busy-label="Discarding…">
            @csrf
            @method('DELETE')
            <button class="btn btn-outline" type="submit">Discard this file</button>
        </form>

        <section class="card module-section" aria-labelledby="rows-title">
            <h2 id="rows-title">Rows</h2>
            <form class="filters" method="GET" action="{{ route('admin.customer-imports.show', $import) }}">
                <x-ui.select name="state" label="Show">
                    <option value="">All rows</option>
                    @foreach([...\App\Models\CustomerImportRow::STATES, 'unmatched' => 'Stand not found'] as $key => $label)
                        <option value="{{ $key }}" @selected($state === $key)>{{ $label }}</option>
                    @endforeach
                </x-ui.select>
                <button class="btn btn-outline" type="submit">Show</button>
            </form>
            <div class="table-responsive">
                <table class="resource-table">
                    <thead><tr><th scope="col">Row</th><th scope="col">Customer</th><th scope="col">Stand</th><th scope="col">Result</th></tr></thead>
                    <tbody>
                        @forelse($rows as $row)
                            <tr>
                                <td data-label="Row">{{ $row->row_number }}</td>
                                <td data-label="Customer">{{ $row->name ?? '—' }}<br>{{ $row->mobile ?? '—' }}</td>
                                <td data-label="Stand">{{ $row->stand?->name ?? ($row->stand_name === null ? '—' : $row->stand_name.' (not found)') }}</td>
                                <td data-label="Result"><div>{{ \App\Models\CustomerImportRow::STATES[$row->state] }}@if($row->issue)<br><span class="muted">{{ $row->issue }}</span>@endif</div></td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="empty-cell"><x-ui.empty-state>No rows match this filter.</x-ui.empty-state></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        {{ $rows->links() }}
    @endif
@endsection
