@extends('layouts.contentNavbarLayout')

@section('title', $user->exists ? 'Edit user' : 'Add user')

@section('content')
    <a class="back-link" href="{{ route('admin.users.index') }}"><x-ui.icon name="left" /> Users</a>
    <div class="page-heading"><h1>@yield('title')</h1></div>
    <section class="card narrow">
        @if($user->exists && $user->created_at)
            <p class="record-meta">Created {{ \App\Support\DisplayTime::format($user->created_at) }}@if($user->updated_at) · Updated {{ \App\Support\DisplayTime::format($user->updated_at) }}@endif</p>
        @endif
        <form method="POST" action="{{ $user->exists ? route('admin.users.update', $user) : route('admin.users.store') }}" data-busy-label="Saving…">
            @csrf
            @if($user->exists)
                @method('PATCH')
            @endif
            <div class="form-grid">
                <x-ui.input name="name" label="Name" :value="$user->name" maxlength="150" required />
                <x-ui.input name="mobile" label="Mobile number" type="tel" :value="$user->mobile" help="Enter a 10-digit Indian mobile number or include the country code." maxlength="20" required />
                <x-ui.select name="role" label="Role" required>
                    <option value="">Select a role</option>
                    @foreach($roles as $role)
                        <option value="{{ $role->value }}" @selected(old('role', $user->role?->value) === $role->value)>{{ $role->label() }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.select name="showroom_id" label="Showroom" :help="config('udo.showroom_staff_enabled') ? 'Required for showroom staff.' : null">
                    <option value="">Unassigned</option>
                    @foreach($showrooms as $showroom)
                        <option value="{{ $showroom->id }}" @selected((string) old('showroom_id', $user->showroom_id) === (string) $showroom->id)>{{ $showroom->name }}{{ $showroom->active ? '' : ' (inactive)' }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.select name="manager_id" label="Reporting manager" help="Optional for salespeople; receives D+2 task escalations.">
                    <option value="">Unassigned</option>
                    @foreach($managers as $manager)
                        <option value="{{ $manager->id }}" @selected((string) old('manager_id', $user->manager_id) === (string) $manager->id)>{{ $manager->name }} ({{ $manager->role->label() }})</option>
                    @endforeach
                </x-ui.select>
                <div class="span-all">@include('master.status', ['active' => $user->active])</div>
                @if($localPasswords)
                    @if($productionPasswords ?? false)
                        <x-ui.input name="password" label="Password" type="password" autocomplete="new-password" minlength="12" maxlength="72" help="Optional. Use at least 12 characters including uppercase, lowercase, and a number. Changing the password signs this user out everywhere." />
                        <x-ui.input name="password_confirmation" label="Confirm password" type="password" autocomplete="new-password" maxlength="72" />
                    @else
                        <x-ui.input name="password" label="Local password" type="password" autocomplete="new-password" minlength="8" maxlength="72" help="Optional. Use exactly 8 digits or at least 12 characters." />
                        <x-ui.input name="password_confirmation" label="Confirm local password" type="password" autocomplete="new-password" maxlength="72" />
                    @endif
                @endif
            </div>
            <div class="actions">
                <button class="btn" type="submit">Save user</button>
                <a href="{{ route('admin.users.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
