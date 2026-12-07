<?php

namespace App\Providers;

use App\Contracts\WhatsAppGateway;
use App\Enums\StaffRole;
use App\Events\LeadCaptured;
use App\Listeners\QueueFirstContactWhatsApp;
use App\Models\User;
use App\Services\WhatsApp\CloudWhatsAppGateway;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Support\MobileNumber;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(WhatsAppGateway::class, function (): WhatsAppGateway {
            return match (config('udo.whatsapp_driver', 'fake')) {
                'fake' => new FakeWhatsAppGateway,
                'cloud' => new CloudWhatsAppGateway,
                default => throw new InvalidArgumentException('Unsupported UDO_WHATSAPP_DRIVER configured.'),
            };
        });
    }

    public function boot(): void
    {
        Gate::define('manage-master-data', fn (User $user): bool => $user->role === StaffRole::Admin);
        Gate::define('view-stands', fn (User $user): bool => in_array($user->role, [StaffRole::Admin, StaffRole::Salesperson], true));
        Gate::define('field-capture', fn (User $user): bool => in_array($user->role, [StaffRole::Admin, StaffRole::Salesperson], true));
        Gate::define('manage-test-drives', function (User $user): bool {
            if ($user->role === StaffRole::Admin) {
                return true;
            }

            return $user->role === StaffRole::ShowroomStaff
                && (bool) config('udo.showroom_staff_enabled')
                && $user->showroom_id !== null;
        });

        Event::listen(LeadCaptured::class, QueueFirstContactWhatsApp::class);

        RateLimiter::for('staff-sign-in', function (Request $request): array {
            $mobile = MobileNumber::normalize(is_string($request->input('mobile')) ? $request->input('mobile') : null);
            $key = hash('sha256', $mobile ?? '');

            return [
                Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('mobile:'.$key),
            ];
        });

        RateLimiter::for('staff-otp-request', function (Request $request): array {
            $mobile = hash('sha256', MobileNumber::normalize($request->string('mobile')->toString()) ?? '');

            return [Limit::perMinute(10)->by($request->ip()), Limit::perMinute(1)->by($mobile), Limit::perHour(5)->by($mobile)];
        });

        RateLimiter::for('staff-otp-verify', function (Request $request): array {
            $mobile = hash('sha256', MobileNumber::normalize($request->string('mobile')->toString()) ?? '');

            return [Limit::perMinute(20)->by($request->ip()), Limit::perMinutes(5, 5)->by($mobile)];
        });

        RateLimiter::for('qr-lead-capture', function (Request $request): array {
            $token = (string) $request->route('token', '');
            $tokenKey = hash('sha256', $token);

            return [
                Limit::perMinute(30)->by('ip:'.$request->ip()),
                Limit::perMinute(20)->by('qr_token:'.$tokenKey),
            ];
        });

        RateLimiter::for('whatsapp-webhook', function (Request $request): array {
            return [
                Limit::perMinute(120)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('referral-capture', fn (Request $request): array => [
            Limit::perMinute(15)->by('referral-ip:'.$request->ip()),
        ]);
    }
}
