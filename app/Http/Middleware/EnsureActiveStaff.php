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

        if (StaffAuthentication::localPasswordsEnabled() && $user->canSignIn()) {
            if ($channel === 'web' && ! $user->role->supportsWebSignIn()) {
                StaffAuthentication::endWebSession($request);

                return redirect()->route('login')->withErrors(['mobile' => StaffAuthentication::MOBILE_SIGN_IN_MESSAGE]);
            }

            $response = $next($request);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        if ($request->hasSession()) {
            StaffAuthentication::endWebSession($request);

            return redirect()->route('login');
        }

        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        abort(401, 'Unauthenticated.');
    }
}
