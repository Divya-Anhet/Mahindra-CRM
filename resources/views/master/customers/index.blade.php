@extends('layouts.contentNavbarLayout')

@section('title', 'Customers')

@section('content')
    @php
        $canAllocate = auth()->user()->can('manage-master-data');
        $filtered = $filters['search'] || $filters['stand_id'] || $filters['holder'];
    @endphp
    <div class="page-heading">
        <div><h1>Customers</h1><p>{{ number_format($customers->total()) }} {{ $filtered ? 'matching' : 'total' }} {{ \Illuminate\Support\Str::plural('customer', $customers->total()) }}</p></div>
        <div class="actions">
            <a class="btn btn-outline" href="{{ route('admin.customer-visits.index') }}">Visit history</a>
            @if($canAllocate)
                <a class="btn" href="{{ route('admin.customer-imports.index') }}"><x-ui.icon name="plus" /> Import customers</a>
            @endif
        </div>
    </div>

    <form class="filters" method="GET" action="{{ route('admin.customers.index') }}" data-busy-label="Filtering…">
        <x-ui.input name="search" label="Name, mobile or stand" :value="$filters['search']" maxlength="150" />
        <x-ui.select name="stand_id" label="Auto stand">
            <option value="">All stands</option>
            @foreach($stands as $stand)
                <option value="{{ $stand->id }}" @selected($filters['stand_id'] === $stand->id)>{{ $stand->name }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select name="holder" label="Salesperson">
            <option value="">Everyone</option>
            @if($canAllocate)
                <option value="none" @selected($filters['holder'] === 'none')>Not allocated</option>
            @endif
            @foreach($salespeople as $person)
                <option value="{{ $person->id }}" @selected($filters['holder'] === (string) $person->id)>{{ $person->name }}</option>
            @endforeach
        </x-ui.select>
        <button class="btn btn-outline" type="submit"><x-ui.icon name="search" /> Filter</button>
        @if($filtered)
            <a class="btn btn-outline" href="{{ route('admin.customers.index') }}">Clear filters</a>
        @endif
    </form>

    @if($canAllocate)
        <form id="allocate-customers" class="card" method="POST" action="{{ route('admin.customers.allocate') }}" aria-labelledby="allocate-title" data-busy-label="Allocating…">
            @csrf
            @foreach($filters as $name => $value)
                @if($value !== null) <input type="hidden" name="{{ $name }}" value="{{ $value }}"> @endif
            @endforeach
            <h2 id="allocate-title">Allocate or move customers</h2>
            <p class="muted">Select customers in the list, or enter a number to allocate that many unallocated customers from this filter.</p>
            <div class="form-grid module-section">
                <x-ui.select name="to_salesperson_id" label="Allocate to" required>
                    <option value="">Select a salesperson</option>
                    @foreach($salespeople as $person)
                        <option value="{{ $person->id }}" @selected((string) old('to_salesperson_id') === (string) $person->id)>{{ $person->name }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.input name="allocated_for" label="Date to visit" type="date" :value="$today->toDateString()" :min="$today->toDateString()" required />
                <x-ui.input name="next_count" label="Number of customers (optional)" type="number" min="1" max="500" step="1" help="Used only when no customers are selected." />
            </div>
            <x-ui.field-error name="customer_ids" />
            <div class="actions"><button class="btn" type="submit">Allocate</button></div>
        </form>
    @endif

    <section class="card table-responsive module-section">
        <table class="resource-table" aria-label="Customers">
            <thead><tr><th scope="col">Customer</th><th scope="col">Auto stand</th><th scope="col">Salesperson</th><th scope="col">Allocated for</th><th scope="col">Last visit (IST)</th></tr></thead>
            <tbody>
                @forelse($customers as $customer)
                    <tr>
                        <td data-label="Customer"><div>
                            @if($canAllocate)
                                <label class="checkbox-row">
                                    <input type="checkbox" form="allocate-customers" name="customer_ids[]" value="{{ $customer->id }}" @checked(in_array((string) $customer->id, (array) old('customer_ids', [])))>
                                    Select {{ $customer->name }}
                                </label>
                            @endif
                            <a href="{{ route('admin.customers.show', $customer) }}">{{ $customer->name }}</a><br>{{ $customer->visibleMobile(auth()->user()) ?? '—' }}
                        </div></td>
                        <td data-label="Auto stand">{{ $customer->stand?->name ?? '—' }}</td>
                        <td data-label="Salesperson">{{ $customer->salesperson?->name ?? 'Not allocated' }}</td>
                        <td data-label="Allocated for">{{ $customer->currentAllocation?->allocated_for->format('d M Y') ?? '—' }}</td>
                        <td data-label="Last visit (IST)">{{ \App\Support\DisplayTime::format($customer->last_visit_at) ?? 'Not visited' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty-cell"><x-ui.empty-state>{{ $filtered ? 'No customers match these filters.' : 'No customers yet. Import the customer file to start.' }}</x-ui.empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
    {{ $customers->links() }}
@endsection
