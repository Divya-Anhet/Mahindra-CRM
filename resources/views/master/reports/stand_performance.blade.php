    <section class="card" id="stand-performance" aria-labelledby="stand-performance-title">
        <h2 id="stand-performance-title">Stand performance</h2>
        <div class="table-responsive">
            <table class="resource-table" aria-label="Stand performance">
                <thead><tr><th scope="col">Auto stand</th><th scope="col">Visits</th><th scope="col">Leads</th><th scope="col">Test Drives Booked</th><th scope="col">Attended</th><th scope="col">Purchased</th><th scope="col">Referral leads</th></tr></thead>
                <tbody>
                    @forelse($standPerformance as $stand)
                        <tr>
                            <th scope="row">{{ $stand->name }}</th>
                            <td data-label="Visits">{{ $stand->visits_count }}</td>
                            <td data-label="Leads">{{ $stand->leads_count }}</td>
                            <td data-label="Test Drives Booked">{{ $stand->booked_count }}</td>
                            <td data-label="Attended">{{ $stand->attended_count }}</td>
                            <td data-label="Purchased">{{ $stand->purchased_count }}</td>
                            <td data-label="Referral leads">{{ $stand->referred_count }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty-cell"><x-ui.empty-state>No auto stands match these filters.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $standPerformance->links() }}
    </section>
