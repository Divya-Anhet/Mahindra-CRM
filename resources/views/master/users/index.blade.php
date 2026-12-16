@extends('layouts.contentNavbarLayout')

@section('title', 'Users')

@section('content')
    <div class="page-heading">
        <div><h1>Users</h1><p>Manage staff roles, showroom assignments and account status.</p></div>
        <a class="btn" href="{{ route('admin.users.create') }}"><x-ui.icon name="plus" /> Add user</a>
    </div>
    <section class="card" aria-label="User records">
        <div class="table-responsive">
            <table class="resource-table" role="table" aria-label="Users">
                <thead role="rowgroup"><tr role="row"><th scope="col">Name</th><th scope="col">Mobile</th><th scope="col">Role</th><th scope="col">Manager</th><th scope="col">Showroom</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                <tbody role="rowgroup">
                    @forelse($users as $user)
                        <tr role="row">
                            <td data-label="Name">{{ $user->name }}</td>
                            <td data-label="Mobile">{{ $user->mobile }}</td>
                            <td data-label="Role">{{ $user->role->label() }}</td>
                            <td data-label="Manager">{{ $user->manager?->name ?? '—' }}</td>
                            <td data-label="Showroom">{{ $user->showroom?->name ?? 'Unassigned' }}</td>
                            <td data-label="Status"><x-ui.badge :tone="$user->active ? 'positive' : 'neutral'">{{ $user->active ? 'Active' : 'Inactive' }}</x-ui.badge></td>
                            <td data-label="Action"><a href="{{ route('admin.users.edit', $user) }}" aria-label="Edit {{ $user->name }}">Edit <x-ui.icon name="right" /></a></td>
                        </tr>
                    @empty
                        <tr role="row"><td colspan="7" class="empty-cell"><x-ui.empty-state icon="users">No users found.</x-ui.empty-state></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $users->links('pagination::simple-bootstrap-5') }}
    </section>
@endsection
