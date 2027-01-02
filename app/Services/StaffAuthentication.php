<?php

namespace App\Services;

use App\Models\User;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class StaffAuthentication
{
    public const MODE_PASSWORD = 'password';

    public const MODE_LOCAL_PASSWORD = 'local-password';

    public const MOBILE_PASSWORD_TOKEN = 'phase-one';

    public const MOBILE_PRODUCTION_PASSWORD_TOKEN = 'staff-password';

    public const MOBILE_OTP_TOKEN = 'staff-otp';

    public const DEFAULT_MOBILE_TOKEN_EXPIRY_DAYS = 30;

    public const INVALID_CREDENTIALS_MESSAGE = 'Invalid mobile number or password.';

    public static function localPasswordsEnabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('udo.auth_mode') === self::MODE_LOCAL_PASSWORD;
    }

    public static function productionPasswordsEnabled(): bool
    {
        return config('udo.auth_mode') === self::MODE_PASSWORD;
    }

    public static function passwordsEnabled(): bool
    {
        return self::productionPasswordsEnabled() || self::localPasswordsEnabled();
    }

    public static function activePasswordMode(): ?string
    {
        if (self::productionPasswordsEnabled()) {
            return self::MODE_PASSWORD;
        }

        if (self::localPasswordsEnabled()) {
            return self::MODE_LOCAL_PASSWORD;
        }

        return null;
    }

    public static function mobileTokenName(): string
    {
        return self::productionPasswordsEnabled()
            ? self::MOBILE_PRODUCTION_PASSWORD_TOKEN
            : self::MOBILE_PASSWORD_TOKEN;
    }

    public static function mobileTokenExpiresAt(): ?CarbonImmutable
    {
        if (! self::productionPasswordsEnabled()) {
            return null;
        }

        $configured = config('udo.mobile_token_expiry_days');
        $days = filter_var($configured, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 365],
        ]);

        return CarbonImmutable::now('UTC')->addDays($days !== false ? $days : self::DEFAULT_MOBILE_TOKEN_EXPIRY_DAYS);
    }

    public function verify(array $credentials, bool $forWeb = false): User
    {
        if (! self::passwordsEnabled()) {
            Log::warning('auth.login.blocked', ['reason' => 'password_auth_disabled']);
            abort(503, 'Staff sign-in is pending configuration.');
        }

        $mobile = MobileNumber::normalize($credentials['mobile'] ?? null);
        $user = $mobile !== null ? User::where('mobile', $mobile)->first() : null;
        $hash = $user?->password ?? '$2y$12$A6abNsdiwajPqNk5ZXM0c.mz43E4oPKztS/Z77tV5Sb8xB9QvWCBC';
        $matches = Hash::check($credentials['password'], $hash);

        if (! $matches || ! $user?->password || ! $user->canSignIn()) {
            Log::warning('auth.login.failed', [
                'mobile' => MobileNumber::mask($mobile),
                'user_id' => $user?->id,
            ]);

            throw ValidationException::withMessages(['mobile' => self::INVALID_CREDENTIALS_MESSAGE]);
        }

        if ($forWeb && ! $user->role->supportsWebSignIn()) {
            Log::warning('auth.login.blocked', ['reason' => 'mobile_only_role', 'actor_id' => $user->id]);

            throw ValidationException::withMessages(['mobile' => self::INVALID_CREDENTIALS_MESSAGE]);
        }

        Log::info('auth.login.succeeded', [
            'actor_id' => $user->id,
            'role' => $user->role->value,
        ]);

        return $user;
    }

    public static function endWebSession(Request $request): void
    {
        $actorId = Auth::guard('web')->id();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($actorId !== null) {
            Log::info('auth.logout', ['actor_id' => $actorId, 'channel' => 'web']);
        }
    }
}
