@extends('layouts.contentNavbarLayout')

@section('title', 'Travel claims')

@section('content')
    <div class="page-heading">
        <div><h1>Travel claims</h1><p>Amounts use the rate from the trip date. The CRM records the decision and does not make a payment.</p></div>
        <a class="btn btn-outline" href="{{ route('admin.field-work') }}">Attendance and activities</a>
    </div>
    <form class="filters" method="GET" action="{{ route('admin.travel-claims.index') }}">
        <x-ui.select name="status" label="Status">
            <option value="">All claims</option>
            @foreach(\App\Models\TravelClaim::STATUSES as $key => $label)
                <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
            @endforeach
        </x-ui.select>
        <button class="btn btn-outline" type="submit">Show</button>
    </form>
    <section class="card table-responsive">
        <table class="resource-table" aria-label="Travel claims">
            <thead><tr><th scope="col">Trip</th><th scope="col">Salesperson</th><th scope="col">Distance</th><th scope="col">Amount</th><th scope="col">Proof</th><th scope="col">Decision</th></tr></thead>
            <tbody>
                @forelse($claims as $claim)
                    <tr>
                        <td data-label="Trip"><div>{{ $claim->trip_date->format('d M Y') }}<br>{{ \App\Models\WorkActivity::TYPES[$claim->activity->type] }}@if($claim->activity->customer), {{ $claim->activity->customer->name }}@endif</div></td>
                        <td data-label="Salesperson">{{ $claim->salesperson->name }}</td>
                        <td data-label="Distance"><div>{{ $claim->kilometres }} km, {{ $claim->vehicle_type }}<br><span class="muted">{{ $claim->km_method === 'entered' ? 'Entered by salesperson' : 'Estimated' }}</span></div></td>
                        <td data-label="Amount"><div>₹{{ $claim->amount }}<br><span class="muted">₹{{ $claim->rate_per_km }} per km @if($claim->amount !== $claim->calculated_amount), reduced from ₹{{ $claim->calculated_amount }} by the limit @endif</span></div></td>
                        <td data-label="Proof"><div>
                            @forelse($claim->proofs ?? [] as $proof => $path)
                                <a href="{{ route('admin.travel-claims.proof', [$claim, $proof]) }}">{{ ['odometer_photo' => 'Odometer photo', 'receipt' => 'Receipt or ticket'][$proof] ?? $proof }}</a><br>
                            @empty
                                None
                            @endforelse
                        </div></td>
                        <td data-label="Decision"><div>
                            @if($claim->status === 'pending' && $claim->canBeDecidedBy(auth()->user()))
                                @php $submitted = (int) old('claim_id') === $claim->id; @endphp
                                <form method="POST" action="{{ route('admin.travel-claims.update', $claim) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="claim_id" value="{{ $claim->id }}">
                                    <div class="field">
                                        <label for="reason-{{ $claim->id }}">Reason</label>
                                        <input id="reason-{{ $claim->id }}" name="reason" type="text" maxlength="500" required value="{{ $submitted ? old('reason') : '' }}">
                                        <small class="muted">Required for both accepting and rejecting a claim.</small>
                                        @if($submitted)
                                            <x-ui.field-error name="reason" />
                                        @endif
                                    </div>
                                    <div class="actions">
                                        <button class="btn" type="submit" name="decision" value="accept">Accept</button>
                                        <button class="btn btn-outline" type="submit" name="decision" value="reject">Reject</button>
                                    </div>
                                </form>
                            @else
                                <x-ui.badge :tone="$claim->status === 'accepted' ? 'positive' : 'neutral'">{{ \App\Models\TravelClaim::STATUSES[$claim->status] }}</x-ui.badge>
                                @if($claim->decidedBy)<br>{{ $claim->decidedBy->name }}@endif
                                @if($claim->decision_reason)<br>{{ $claim->decision_reason }}@endif
                            @endif
                        </div></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty-cell"><x-ui.empty-state>No travel claims found.</x-ui.empty-state></td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
    {{ $claims->links() }}
@endsection
