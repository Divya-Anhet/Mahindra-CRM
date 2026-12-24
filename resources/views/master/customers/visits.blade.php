@extends('layouts.contentNavbarLayout')

@section('title', 'Visit history')

@section('content')
    <div class="page-heading">
        <div><h1>Visit history</h1><p>Each visit keeps the location recorded when it was made.</p></div>
        <a class="btn btn-outline" href="{{ route('admin.customers.index') }}"><x-ui.icon name="left" /> Customers</a>
    </div>
    <form class="filters" method="GET" action="{{ route('admin.customer-visits.index') }}" data-busy-label="Filtering…">
        <x-ui.select name="salesperson_id" label="Salesperson">
            <option value="">Everyone</option>
            @foreach($salespeople as $person)
                <option value="{{ $person->id }}" @selected((int) ($filters['salesperson_id'] ?? 0) === $person->id)>{{ $person->name }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.input name="from" label="From" type="date" :value="$filters['from'] ?? null" />
        <x-ui.input name="to" label="To" type="date" :value="$filters['to'] ?? null" />
        <button class="btn btn-outline" type="submit"><x-ui.icon name="search" /> Filter</button>
    </form>
    <section class="card">@include('master.customers.visit-table', ['showCustomer' => true])</section>
    {{ $visits->links() }}
@endsection
