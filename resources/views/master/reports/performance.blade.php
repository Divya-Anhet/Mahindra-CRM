    <section class="card" id="salesperson-performance" aria-labelledby="salesperson-performance-title">
        <h2 id="salesperson-performance-title">Salesperson performance</h2>
        <div class="table-responsive">
            <table class="resource-table" aria-label="Salesperson performance">
                <thead><tr><th scope="col">Salesperson</th><th scope="col">Visits</th><th scope="col">Leads</th><th scope="col">Test Drives Booked</th><th scope="col">Attended</th><th scope="col">Purchased</th><th scope="col">Referral leads</th></tr></thead>
                <tbody>
                    @forelse($people as $person)
                        <tr>
                            <th scope="row">{{ $person->name }}</th>
                            <td data-label="Visits">{{ $person->visits_count }}</td>
                            <td data-label="Leads">{{ $person->leads_count }}</td>
                            <td data-label="Test Drives Booked">{{ $person->booked_count }}</td>
                            <td data-label="Attended">{{ $person->attended_count }}</td>
                            <td data-label="Purchased">{{ $person->purchased_count }}</td>
                            <td data-label="Referral leads">{{ $person->referred_count }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty-cell"><x-ui.empty-state>No salespeople match these filters.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $people->links() }}
    </section>
