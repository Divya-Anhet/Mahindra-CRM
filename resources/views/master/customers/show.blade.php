@extends('layouts.contentNavbarLayout')

@section('title', $customer->name)

@section('content')
    <div class="page-heading">
        <div><h1>{{ $customer->name }}</h1><p>{{ $customer->visibleMobile(auth()->user()) ?? 'No mobile number' }}</p></div>
        <a class="btn btn-outline" href="{{ route('admin.customers.index') }}"><x-ui.icon name="left" /> Customers</a>
    </div>

    <section class="card narrow" aria-labelledby="customer-details-title">
        <h2 id="customer-details-title">Details</h2>
        <dl class="profile">
            <div><dt>Salesperson</dt><dd>{{ $customer->salesperson?->name ?? 'Not allocated' }}</dd></div>
            <div><dt>Auto stand</dt><dd>{{ $customer->stand?->name ?? '—' }}</dd></div>
            <div><dt>Address</dt><dd>{{ $customer->address ?? '—' }}</dd></div>
            <div><dt>Enquiry</dt><dd>@if($customer->lead)<a href="{{ route('admin.leads.show', $customer->lead) }}">Open lead</a>@else No enquiry yet @endif</dd></div>
        </dl>
        @can('manage-master-data')
            @if($customer->anonymized_at === null)
                <details class="settings-language" @if($errors->any()) open @endif>
                    <summary>Edit address and stand</summary>
                    <form method="POST" action="{{ route('admin.customers.update', $customer) }}" data-busy-label="Saving…">
                        @csrf
                        @method('PATCH')
                        <p class="muted">Past visits keep the location recorded at the time.</p>
                        <x-ui.input name="address" label="Address" type="textarea" rows="3" maxlength="500" :value="$customer->address" />
                        <x-ui.select name="stand_id" label="Auto stand">
                            <option value="">No stand</option>
                            @foreach($stands as $stand)
                                <option value="{{ $stand->id }}" @selected((int) old('stand_id', $customer->stand_id) === $stand->id)>{{ $stand->name }}</option>
                            @endforeach
                        </x-ui.select>
                        <div class="form-grid">
                            <x-ui.input name="lat" label="Latitude" type="number" step="any" min="-90" max="90" :value="$customer->lat" />
                            <x-ui.input name="lng" label="Longitude" type="number" step="any" min="-180" max="180" :value="$customer->lng" />
                        </div>
                        <div class="actions"><button class="btn" type="submit">Save details</button></div>
                    </form>
                </details>
            @endif
        @endcan
    </section>

    <section class="card module-section" aria-labelledby="customer-visits-title">
        <h2 id="customer-visits-title">Visits</h2>
        @include('master.customers.visit-table', ['showCustomer' => false])
    </section>
    {{ $visits->links() }}

    <section class="card module-section" aria-labelledby="customer-allocations-title">
        <h2 id="customer-allocations-title">Allocation history</h2>
        <div class="table-responsive">
            <table class="resource-table">
                <thead><tr><th scope="col">Salesperson</th><th scope="col">Allocated for</th><th scope="col">Reason</th><th scope="col">Until</th></tr></thead>
                <tbody>
                    @forelse($customer->allocations as $allocation)
                        <tr>
                            <td data-label="Salesperson">{{ $allocation->salesperson->name }}</td>
                            <td data-label="Allocated for">{{ $allocation->allocated_for->format('d M Y') }}</td>
                            <td data-label="Reason">{{ $allocation->source === 'enquiry' ? 'New enquiry' : 'Allocated' }}</td>
                            <td data-label="Until">{{ \App\Support\DisplayTime::format($allocation->ended_at) ?? 'Current' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty-cell"><x-ui.empty-state>Not allocated yet.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
