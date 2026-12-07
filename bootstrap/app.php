<?php

use App\Http\Middleware\CorrelateRequest;
use App\Http\Middleware\EnsureActiveStaff;
use App\Http\Middleware\EnsureStaffAccess;
use App\Http\Middleware\SecureTransportHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxies = env('TRUSTED_PROXIES');
        if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
            $proxies = trim($trustedProxies) === '*'
                ? '*'
                : array_values(array_filter(array_map('trim', explode(',', $trustedProxies))));
            $middleware->trustProxies(at: $proxies);
        }

        $middleware->prepend(CorrelateRequest::class);
        $middleware->append(SecureTransportHeaders::class);
        $middleware->alias([
            'staff.active' => EnsureActiveStaff::class,
            'staff.access' => EnsureStaffAccess::class,
        ]);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureActiveStaff::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureStaffAccess::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['otp']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
