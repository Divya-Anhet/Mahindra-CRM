<?php

namespace App\Http\Middleware;

use App\Services\StaffAuthentication;
use App\Services\StaffOtp;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $token = $user->currentAccessToken();
        $verifiedOtp = $request->hasSession()
            ? $request->session()->get('staff_auth_mode') === 'otp'
            : $token instanceof PersonalAccessToken && $token->name === 'staff-otp';

        if ($user->canSignIn() && (StaffAuthentication::localPasswordsEnabled() || (StaffOtp::enabled() && $verifiedOtp))) {
            $response = $next($request);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        if ($request->hasSession()) {
            StaffAuthentication::endWebSession($request);

            return redirect()->route('login');
        }

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        abort(401, 'Unauthenticated.');
    }
}
