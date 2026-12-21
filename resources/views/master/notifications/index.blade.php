@extends('layouts.contentNavbarLayout')

@section('title', 'Notifications')

@section('content')
    <div class="page-heading"><h1>Notifications</h1></div>
    <section class="card">
        @forelse($notifications as $notification)
            <div class="page-heading">
                <div>
                    <h2>{{ $notification->subject }}</h2>
                    <p>{{ \App\Support\DisplayTime::format($notification->created_at) }}</p>
                    @if(in_array($notification->type, ['service_callback', 'chat_sales'], true) && $notification->callback_phone)
                        <a href="tel:{{ $notification->callback_phone }}">Call {{ $notification->callback_phone }}</a>
                    @endif
                    @if($notification->type === 'bonus_pending' && auth()->user()->can('manage-master-data'))
                        <a href="{{ route('admin.referrals.tree', ['status' => 'pending']).'#bonus-approvals' }}">Review bonuses</a>
                    @elseif($notification->lead_id && auth()->user()->can('manage-test-drives'))
                        <a href="{{ route('admin.leads.show', $notification->lead_id) }}">Open lead</a>
                    @endif
                </div>
                @if($notification->read_at === null)
                    <form method="POST" action="{{ route('notifications.read', $notification->id) }}">
                        @csrf
                        <button class="btn btn-outline" type="submit">Mark read</button>
                    </form>
                @endif
            </div>
        @empty
            <x-ui.empty-state>No notifications yet.</x-ui.empty-state>
        @endforelse
    </section>
    {{ $notifications->links() }}
@endsection
