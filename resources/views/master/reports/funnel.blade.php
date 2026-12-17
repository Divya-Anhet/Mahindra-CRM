    <section class="card" id="lead-funnel" aria-labelledby="lead-funnel-title">
        <h2 id="lead-funnel-title">Lead funnel</h2>
        <p>{{ $funnelLeadCount }} {{ \Illuminate\Support\Str::plural('lead', $funnelLeadCount) }} in scope. A lead can reach multiple stages.</p>
        <div class="table-responsive">
            <table class="resource-table" aria-label="Lead stages reached">
                <thead><tr><th scope="col">Stage reached</th><th scope="col">Leads</th><th scope="col">Share</th></tr></thead>
                <tbody>
                    @foreach($counts as $status => $total)
                        <tr>
                            <td data-label="Status"><a href="{{ route('admin.leads.index', array_merge(request()->only(['from', 'to', 'salesperson_id', 'stand_id', 'classification', 'purchase_interest', 'referral']), ['reached_status' => $status])) }}">{{ \App\Enums\LeadStatus::from($status)->label() }}</a></td>
                            <td data-label="Leads">{{ $total }}</td>
                            <td data-label="Share"><meter min="0" max="{{ max(1, $funnelLeadCount) }}" value="{{ $total }}" aria-label="{{ $total }} of {{ $funnelLeadCount }} leads"></meter></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
