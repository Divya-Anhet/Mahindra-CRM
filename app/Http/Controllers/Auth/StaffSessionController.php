<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\StaffLoginRequest;
use App\Services\StaffAuthentication;
use App\Services\StaffOtp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class StaffSessionController extends Controller
{
    public function create(): View
    {
        return view('auth.login', ['enabled' => StaffAuthentication::passwordsEnabled(), 'otpEnabled' => StaffOtp::enabled()]);
    }

    public function store(StaffLoginRequest $request, StaffAuthentication $authentication): RedirectResponse
    {
        Auth::guard('web')->login($authentication->verify($request->validated(), forWeb: true));
        $request->session()->regenerate();
        $request->session()->put('staff_auth_mode', StaffAuthentication::activePasswordMode());

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        StaffAuthentication::endWebSession($request);

        return redirect()->route('login');
    }
}
