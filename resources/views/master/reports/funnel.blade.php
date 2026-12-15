    <section class="card" id="lead-funnel" aria-labelledby="lead-funnel-title">
        <h2 id="lead-funnel-title">Lead funnel</h2>
        <p>{{ $counts->sum() }} leads by current status</p>
        <div class="table-responsive">
            <table class="resource-table" aria-label="Lead status counts">
                <thead><tr><th scope="col">Status</th><th scope="col">Leads</th><th scope="col">Share</th></tr></thead>
                <tbody>
                    @foreach($counts as $status => $total)
                        <tr>
                            <td data-label="Status"><a href="{{ route('admin.leads.index', array_merge(request()->only(['from', 'to', 'salesperson_id', 'stand_id']), ['status' => $status])) }}">{{ ucfirst(str_replace('_', ' ', $status)) }}</a></td>
                            <td data-label="Leads">{{ $total }}</td>
                            <td data-label="Share"><meter min="0" max="{{ max(1, $counts->sum()) }}" value="{{ $total }}" aria-label="{{ $total }} of {{ $counts->sum() }} leads"></meter></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
