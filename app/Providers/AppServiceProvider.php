<?php

namespace App\Providers;

use App\Contracts\VahanLookupGateway;
use App\Contracts\WhatsAppGateway;
use App\Enums\StaffRole;
use App\Events\LeadCaptured;
use App\Listeners\QueueFirstContactWhatsApp;
use App\Models\User;
use App\Services\Vahan\CashfreeVahanLookupGateway;
use App\Services\Vahan\NullVahanLookupGateway;
use App\Services\Vahan\StampMitraSandboxLookupGateway;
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

        $this->app->singleton(VahanLookupGateway::class, function (): VahanLookupGateway {
            return match (config('udo.vahan.driver', 'disabled')) {
                'disabled', 'null' => new NullVahanLookupGateway,
                'cashfree' => new CashfreeVahanLookupGateway,
                'stampmitra' => new StampMitraSandboxLookupGateway,
                default => throw new InvalidArgumentException('Unsupported UDO_VAHAN_DRIVER configured.'),
            };
        });
    }

    public function boot(): void
    {
        $isAdmin = static fn (User $user): bool => $user->role === StaffRole::Admin;
        $isManagerOrAdmin = static fn (User $user): bool => $isAdmin($user) || $user->role === StaffRole::Manager;
        $fieldStaff = static fn (User $user): bool => $isAdmin($user) || $user->role === StaffRole::Salesperson;
        $testDriveStaff = static fn (User $user): bool => $isAdmin($user)
            || ($user->role === StaffRole::ShowroomStaff && $user->canSignIn());

        Gate::define('manage-master-data', $isAdmin);
        Gate::define('view-stands', $fieldStaff);
        Gate::define('field-capture', $fieldStaff);
        Gate::define('view-own-leads', $fieldStaff);
        Gate::define('view-all-leads-reports', $isAdmin);
        Gate::define('view-team-leads-reports', $isManagerOrAdmin);
        Gate::define('view-lead-detail', static fn (User $user): bool => $isManagerOrAdmin($user) || $testDriveStaff($user));
        Gate::define('manage-test-drives', $testDriveStaff);
        Gate::define('confirm-attendance', $testDriveStaff);
        Gate::define('mark-purchase', $testDriveStaff);
        Gate::define('manage-bonuses', $isAdmin);
        Gate::define('manage-data-rights', $isAdmin);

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

        RateLimiter::for('qr-plate-scan', function (Request $request): array {
            $token = (string) $request->route('token', '');
            $tokenKey = hash('sha256', $token);

            return [
                Limit::perMinute(15)->by('plate-ip:'.$request->ip()),
                Limit::perMinute(12)->by('plate-token:'.$tokenKey),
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

        RateLimiter::for('whatsapp-bulk', function (object $job): Limit {
            if (! ($job->isBulkCampaign ?? false)) {
                return Limit::none();
            }

            $configured = config('udo.whatsapp_bulk.rate_per_minute');
            $perMinute = is_numeric($configured) ? (int) $configured : 0;

            return $perMinute > 0
                ? Limit::perMinute($perMinute)->by('whatsapp-bulk')
                : Limit::none();
        });
    }
}
