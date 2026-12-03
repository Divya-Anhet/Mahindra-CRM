@extends('layouts.contentNavbarLayout')

@section('title', 'Staff sign-in')

@section('content')
    <div class="auth-layout">
        <div class="auth-aside"><p>UDO lead<br>management</p></div>
        <section class="auth-content" aria-labelledby="login-heading">
            <h1 id="login-heading">Staff sign-in</h1>
            @if($enabled)
                <p>Sign in with your staff mobile number and password.</p>
                @if($errors->any())
                    <x-ui.feedback type="error"><strong>Sign-in unsuccessful.</strong> Review the highlighted fields.</x-ui.feedback>
                @endif
                <form method="POST" action="{{ route('login') }}" data-busy-label="Signing in…">
                    @csrf
                    <div class="field">
                        <label for="mobile">Staff mobile number</label>
                        <input id="mobile" name="mobile" type="tel" autocomplete="username" maxlength="20" value="{{ old('mobile') }}" required
                            @error('mobile') aria-invalid="true" @enderror
                            aria-describedby="mobile-help{{ $errors->has('mobile') ? ' mobile-error' : '' }}">
                        <small id="mobile-help">Enter a 10-digit Indian mobile number or include the country code.</small>
                        <x-ui.field-error name="mobile" />
                    </div>
                    <div class="field">
                        <label for="password">Password</label>
                        <div class="password-field">
                            <input id="password" name="password" type="password" autocomplete="current-password" required
                                @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                            <button class="btn btn-outline" type="button" data-password-toggle="password" aria-controls="password" hidden>Show</button>
                        </div>
                        <x-ui.field-error name="password" />
                    </div>
                    <button class="btn form-submit" type="submit">Sign in <x-ui.icon name="right" /></button>
                </form>
            @else
                <p>Staff sign-in is pending configuration.</p>
            @endif
        </section>
    </div>
@endsection
