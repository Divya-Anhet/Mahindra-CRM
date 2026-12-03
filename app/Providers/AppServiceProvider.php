<?php

namespace App\Providers;

use App\Enums\StaffRole;
use App\Models\User;
use App\Support\MobileNumber;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('manage-master-data', fn (User $user): bool => $user->role === StaffRole::Admin);
        Gate::define('view-stands', fn (User $user): bool => in_array($user->role, [StaffRole::Admin, StaffRole::Salesperson], true));
        Gate::define('field-capture', fn (User $user): bool => in_array($user->role, [StaffRole::Admin, StaffRole::Salesperson], true));

        RateLimiter::for('staff-sign-in', function (Request $request): array {
            $mobile = MobileNumber::normalize(is_string($request->input('mobile')) ? $request->input('mobile') : null);
            $key = hash('sha256', $mobile ?? '');

            return [
                Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('mobile:'.$key),
            ];
        });

        RateLimiter::for('qr-lead-capture', function (Request $request): array {
            $token = (string) $request->route('token', '');
            $tokenKey = hash('sha256', $token);

            return [
                Limit::perMinute(30)->by('ip:'.$request->ip()),
                Limit::perMinute(20)->by('qr_token:'.$tokenKey),
            ];
        });
    }
}
