<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecureTransportHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->isSecure() && config('udo.hsts_max_age') > 0) {
            $response->headers->set('Strict-Transport-Security', 'max-age='.(int) config('udo.hsts_max_age'));
        }

        return $response;
    }
}
