<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Api\StaffTokenController;
use App\Http\Controllers\Controller;
use App\Http\Requests\StaffOtpRequest;
use App\Services\StaffAuthentication;
use App\Services\StaffOtp;
use Illuminate\Support\Facades\Auth;

class StaffOtpController extends Controller
{
    public function requestCode(StaffOtpRequest $request, StaffOtp $otp)
    {
        $otp->send($request->validated('mobile'));
        if ($request->routeIs('api.*')) {
            return response()->json(['message' => 'If this number can sign in, you will receive a code.'], 202);
        }

        $request->session()->put('staff_otp_mobile', $request->validated('mobile'));

        return redirect()->route('login')->with('success', 'If this number can sign in, you will receive a code.');
    }

    public function verify(StaffOtpRequest $request, StaffOtp $otp, StaffTokenController $tokens)
    {
        $user = $otp->verify($request->validated('mobile'), $request->validated('otp'));
        if ($request->routeIs('api.*')) {
            return $tokens->issue($user, StaffAuthentication::MOBILE_OTP_TOKEN);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->forget('staff_otp_mobile');
        $request->session()->put('staff_auth_mode', 'otp');

        return redirect()->intended(route('dashboard'));
    }
}
