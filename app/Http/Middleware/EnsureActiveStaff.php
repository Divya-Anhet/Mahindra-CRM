<?php

namespace App\Http\Middleware;

use App\Services\StaffAuthentication;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (StaffAuthentication::localPasswordsEnabled() && $user->canSignIn()) {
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
