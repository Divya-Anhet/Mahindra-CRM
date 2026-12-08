<section class="module-section" id="bonus-approvals" aria-labelledby="bonus-approvals-heading">
    <div class="page-heading"><h2 id="bonus-approvals-heading">Bonus approvals</h2></div>
    @if($unconfigured)
        <x-ui.feedback type="warning">Some bonuses are waiting for an amount. Set the approved amounts in <a href="{{ route('admin.settings.show') }}">Workspace settings</a>.</x-ui.feedback>
    @endif
    <form method="GET" action="{{ route(request()->routeIs('admin.bonuses.index') ? 'admin.bonuses.index' : 'admin.referrals.tree') }}#bonus-approvals" class="card form-grid">
        @if(request()->filled('lead_id'))<input type="hidden" name="lead_id" value="{{ request('lead_id') }}">@endif
        <x-ui.select name="status" label="Status">
            <option value="">All statuses</option>
            @foreach($statuses as $status)
                <option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst(str_replace('_', ' ', $status)) }}</option>
            @endforeach
        </x-ui.select>
        <div class="actions"><button class="btn" type="submit">Filter</button></div>
    </form>
    @forelse($bonuses as $bonus)
        <section class="card" style="margin-block-start: var(--s4);">
            <div class="page-heading">
                <div>
                    <h2>{{ $bonus->referrer->name }}</h2>
                    <p>{{ $bonus->type === 'test_drive' ? 'Attendance' : 'Purchase' }} · {{ $bonus->referral->referred?->name ?? 'Archived lead' }}</p>
                </div>
                <x-ui.badge>{{ ucfirst(str_replace('_', ' ', $bonus->status)) }}</x-ui.badge>
            </div>
            <p>{{ $bonus->amount === null ? 'Amount pending' : $bonus->currency.' '.$bonus->amount }} · {{ \App\Support\DisplayTime::format($bonus->created_at) }}</p>
            @if($bonus->payment_ref)<p>Payment reference {{ $bonus->payment_ref }}</p>@endif
            @if($bonus->notes)<p>{{ $bonus->notes }}</p>@endif
            @if($bonus->status === 'paid')
                @foreach($bonus->adjustments as $reversal)
                    <p>Reversal {{ $bonus->currency }} {{ $reversal->amount }} · {{ $reversal->payment_ref }} · {{ $reversal->reason }}</p>
                @endforeach
                <details>
                    <summary>Record a payment reversal</summary>
                    <form method="POST" action="{{ route('admin.bonuses.reverse', $bonus) }}">
                        @csrf
                        <div class="form-grid">
                            <x-ui.input name="amount" :id="'reversal-'.$bonus->id.'-amount'" label="Reversed amount (INR)" type="number" min="0.01" step="0.01" required />
                            <x-ui.input name="payment_ref" :id="'reversal-'.$bonus->id.'-ref'" label="Reversal reference" maxlength="120" required />
                            <x-ui.input name="reason" :id="'reversal-'.$bonus->id.'-reason'" label="Reason" maxlength="1000" required />
                        </div>
                        <button class="btn btn-outline" type="submit">Save reversal record</button>
                    </form>
                </details>
            @endif
            @if(in_array($bonus->status, ['pending', 'approved', 'on_hold'], true))
                <form method="POST" action="{{ route('admin.bonuses.update', $bonus) }}">
                    @csrf
                    @method('PATCH')
                    <div class="form-grid">
                        <x-ui.select name="status" label="Decision" :id="'bonus-'.$bonus->id.'-status'" required>
                            @if($bonus->status !== 'approved')<option value="approved">Approve</option>@endif
                            @if($bonus->status === 'approved')<option value="paid">Record payment</option>@endif
                            @if($bonus->status !== 'on_hold')<option value="on_hold">Hold</option>@endif
                            <option value="rejected">Reject</option>
                        </x-ui.select>
                        <x-ui.input name="notes" label="Reason or notes" :id="'bonus-'.$bonus->id.'-notes'" maxlength="1000" help="Required for a hold or rejection." />
                        @if($bonus->status === 'approved')
                            <x-ui.input name="payment_ref" label="Payment reference" :id="'bonus-'.$bonus->id.'-payment-ref'" maxlength="120" help="Required when recording payment." />
                        @endif
                    </div>
                    <div class="actions"><button class="btn btn-outline" type="submit">Save decision</button></div>
                </form>
            @endif
        </section>
    @empty
        <x-ui.empty-state>No referral bonuses match this view.</x-ui.empty-state>
    @endforelse
    {{ $bonuses->links() }}
</section>
