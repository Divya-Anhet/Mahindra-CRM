<?php

namespace App\Http\Middleware;

use App\Services\StaffAuthentication;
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
            && in_array($token->name, [StaffAuthentication::MOBILE_PASSWORD_TOKEN, StaffAuthentication::MOBILE_OTP_TOKEN], true);
        $allowedChannel = ! $mobileToken || $user->role->supportsMobileSignIn();

        if (StaffAuthentication::localPasswordsEnabled() && $user->canSignIn() && $allowedChannel) {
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
