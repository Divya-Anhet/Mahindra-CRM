@extends('layouts.contentNavbarLayout')

@section('title', 'Referrals')

@section('content')
    <div class="page-heading">
        <h1>Referrals</h1>
        @isset($bonuses)<a class="btn btn-outline" href="#bonus-approvals">Bonus approvals</a>@endisset
    </div>
    @isset($edges)
    @if($shareLink)
        <div class="card" style="margin-block-end: var(--s4);">
            <x-ui.input name="share-link" label="Shareable referral link" :value="$shareLink" readonly />
        </div>
    @endif
    <section class="card" aria-labelledby="referral-connections-heading">
        <div class="page-heading">
            <h2 id="referral-connections-heading">{{ $root ? 'Referrals from '.$root->name : 'Referral connections' }}</h2>
            @if($root)<a class="btn btn-outline" href="{{ route('admin.referrals.tree') }}">All referrals</a>@endif
        </div>
        <div class="table-responsive">
            <table class="resource-table" aria-label="Referral connections">
                <thead><tr><th scope="col">Referrer</th><th scope="col">Referred driver</th><th scope="col">Lead status</th><th scope="col">Bonuses</th></tr></thead>
                <tbody>
                    @forelse($edges as $edge)
                        <tr>
                            <td data-label="Referrer"><a href="{{ route('admin.referrals.tree', ['lead_id' => $edge->referrer_lead_id]) }}">{{ $edge->referrer->name }}</a></td>
                            <td data-label="Referred driver">
                                @if($edge->referred)
                                    <a href="{{ route('admin.leads.show', $edge->referred) }}">{{ $edge->referred->name }}</a><br>
                                    <a href="{{ route('admin.referrals.tree', ['lead_id' => $edge->referred_lead_id]) }}">View their referrals</a>
                                @else Archived lead @endif
                            </td>
                            <td data-label="Lead status">{{ $edge->referred ? ucfirst(str_replace('_', ' ', $edge->referred->status->value)) : '—' }}</td>
                            <td data-label="Bonuses">
                                @forelse($edge->bonuses as $bonus)
                                    <div>{{ ucfirst(str_replace('_', ' ', $bonus->type)) }} · {{ ucfirst(str_replace('_', ' ', $bonus->status)) }}</div>
                                @empty —
                                @endforelse
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty-cell"><x-ui.empty-state>No accepted referrals in this view.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $edges->links() }}
    </section>
    @endisset
    @isset($bonuses)
        @include('master.bonuses.index')
    @endisset
@endsection
