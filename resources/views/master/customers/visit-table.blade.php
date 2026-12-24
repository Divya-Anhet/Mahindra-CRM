<div class="table-responsive">
    <table class="resource-table" aria-label="Customer visits">
        <thead><tr><th scope="col">Visited (IST)</th>@if($showCustomer)<th scope="col">Customer</th>@endif<th scope="col">Salesperson</th><th scope="col">Location</th><th scope="col">Notes</th></tr></thead>
        <tbody>
            @forelse($visits as $visit)
                <tr>
                    <td data-label="Visited (IST)">{{ \App\Support\DisplayTime::format($visit->visited_at) }}</td>
                    @if($showCustomer)
                        <td data-label="Customer">{{ $visit->customer->name }}</td>
                    @endif
                    <td data-label="Salesperson">{{ $visit->salesperson->name }}</td>
                    <td data-label="Location">
                        @if($visit->lat !== null)
                            <a href="https://www.openstreetmap.org/?mlat={{ $visit->lat }}&amp;mlon={{ $visit->lng }}#map=17/{{ $visit->lat }}/{{ $visit->lng }}" rel="noreferrer">View on map</a>
                        @else
                            Not recorded
                        @endif
                    </td>
                    <td data-label="Notes">{{ $visit->notes ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $showCustomer ? 5 : 4 }}" class="empty-cell"><x-ui.empty-state>No visits found.</x-ui.empty-state></td></tr>
            @endforelse
        </tbody>
    </table>
</div>
