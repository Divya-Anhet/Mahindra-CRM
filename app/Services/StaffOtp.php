<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class StaffOtp
{
    public static function enabled(): bool
    {
        $url = parse_url((string) config('udo.otp_delivery_url'));

        return config('udo.auth_mode') === 'otp'
            && is_array($url) && ($url['scheme'] ?? null) === 'https' && ! empty($url['host'])
            && ! isset($url['user']) && ! isset($url['pass']) && config('udo.otp_delivery_token') && config('app.key');
    }

    public function send(string $mobile): void
    {
        abort_unless(self::enabled(), 503, 'Staff sign-in is pending configuration.');
        $user = User::where('mobile', $mobile)->first();
        if (! $user?->canSignIn()) {
            return;
        }

        $key = $this->key($mobile);
        try {
            Cache::lock($key.':lock', 15)->block(2, function () use ($key, $mobile): void {
                $otp = (string) random_int(100000, 999999);
                $response = Http::withToken(config('udo.otp_delivery_token'))->withoutRedirecting()
                    ->connectTimeout(3)->timeout(8)
                    ->post(config('udo.otp_delivery_url'), ['mobile' => $mobile, 'otp' => $otp, 'expires_in' => 300]);
                if ($response->successful()) {
                    Cache::put($key, $this->codeHash($mobile, $otp), now()->addMinutes(5));
                } else {
                    Log::warning('auth.otp.delivery_unavailable', ['http_status' => $response->status()]);
                }
            });
        } catch (ConnectionException|LockTimeoutException) {
            Log::warning('auth.otp.delivery_unavailable');
        }
    }

    public function verify(string $mobile, string $otp): User
    {
        abort_unless(self::enabled(), 503, 'Staff sign-in is pending configuration.');
        $key = $this->key($mobile);
        try {
            $verified = Cache::lock($key.':lock', 15)->block(2, function () use ($key, $mobile, $otp): bool {
                $stored = Cache::get($key);
                if (! is_string($stored) || ! hash_equals($stored, $this->codeHash($mobile, $otp))) {
                    return false;
                }
                Cache::forget($key);

                return true;
            });
        } catch (LockTimeoutException) {
            $verified = false;
        }
        $user = $verified ? User::where('mobile', $mobile)->first() : null;

        if (! $user?->canSignIn()) {
            throw ValidationException::withMessages(['otp' => 'The code is invalid or expired. Request a new code if needed.']);
        }

        return $user;
    }

    private function key(string $mobile): string
    {
        return 'udo:staff-otp:'.hash_hmac('sha256', $mobile, (string) config('app.key'));
    }

    private function codeHash(string $mobile, string $otp): string
    {
        return hash_hmac('sha256', $mobile.':'.$otp, (string) config('app.key'));
    }
}
