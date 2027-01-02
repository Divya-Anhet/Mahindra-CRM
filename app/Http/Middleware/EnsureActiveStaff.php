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
    public function handle(Request $request, Closure $next, ?string $channel = null): Response
    {
        $user = $request->user();

        $token = $user->currentAccessToken();

        $mobileToken = $token instanceof PersonalAccessToken
            && in_array($token->name, [
                StaffAuthentication::MOBILE_PASSWORD_TOKEN,
                StaffAuthentication::MOBILE_PRODUCTION_PASSWORD_TOKEN,
                StaffAuthentication::MOBILE_OTP_TOKEN,
            ], true);
        $allowedChannel = ! $mobileToken || $user->role->supportsMobileSignIn();

        $modeAllowed = $token instanceof PersonalAccessToken
            ? match ($token->name) {
                StaffAuthentication::MOBILE_OTP_TOKEN => StaffOtp::enabled(),
                StaffAuthentication::MOBILE_PRODUCTION_PASSWORD_TOKEN => StaffAuthentication::productionPasswordsEnabled(),
                default => StaffAuthentication::localPasswordsEnabled(),
            }
        : match ($request->hasSession() ? $request->session()->get('staff_auth_mode') : null) {
            'otp' => StaffOtp::enabled(),
            StaffAuthentication::MODE_PASSWORD => StaffAuthentication::productionPasswordsEnabled(),
            StaffAuthentication::MODE_LOCAL_PASSWORD => StaffAuthentication::localPasswordsEnabled(),
            default => app()->environment(['local', 'testing']) && StaffAuthentication::passwordsEnabled(),
        };

        if ($modeAllowed && $user->canSignIn() && $allowedChannel) {
            if ($channel === 'web' && ! $user->role->supportsWebSignIn()) {
                StaffAuthentication::endWebSession($request);

                return redirect()->route('login')->withErrors(['mobile' => StaffAuthentication::INVALID_CREDENTIALS_MESSAGE]);
            }

            $response = $next($request);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        if ($channel === 'web') {
            StaffAuthentication::endWebSession($request);

            return redirect()->route('login');
        }

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        abort(401, 'Unauthenticated.');
    }
}
