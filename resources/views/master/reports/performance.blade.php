@extends('layouts.contentNavbarLayout')

@section('title', 'Salesperson performance')

@section('content')
    <div class="page-heading"><h1>Salesperson performance</h1></div>
    @include('master.reports.filters')
    <section class="card table-responsive">
        <table class="resource-table" aria-label="Salesperson performance">
            <thead><tr><th scope="col">Salesperson</th><th scope="col">Visits</th><th scope="col">Leads</th><th scope="col">Booked</th><th scope="col">Attended</th><th scope="col">Purchased</th><th scope="col">Referrals</th></tr></thead>
            <tbody>
                @forelse($people as $person)
                    <tr>
                        <th scope="row">{{ $person->name }}</th>
                        <td data-label="Visits">{{ $person->visits_count }}</td>
                        <td data-label="Leads">{{ $person->leads_count }}</td>
                        <td data-label="Booked">{{ $person->booked_count }}</td>
                        <td data-label="Attended">{{ $person->attended_count }}</td>
                        <td data-label="Purchased">{{ $person->purchased_count }}</td>
                        <td data-label="Referrals">{{ $person->referred_count }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="empty-cell"><x-ui.empty-state>No salespeople match these filters.</x-ui.empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
    {{ $people->links() }}
@endsection
