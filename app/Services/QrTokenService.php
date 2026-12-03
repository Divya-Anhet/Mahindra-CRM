<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\QrCode;
use App\Models\User;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class QrTokenService
{
    /**
     * Issue a fresh opaque QR token for an open visit, revoking any earlier active tokens on that visit.
     *
     * @return array{qr_code: QrCode, token: string, qr_url: string}
     */
    public function issue(Visit $visit, User $actor): array
    {
        $rawToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $tokenHash = hash('sha256', $rawToken);
        $publicBase = rtrim((string) (config('udo.public_url') ?: config('app.url')), '/');

        if ($publicBase === '') {
            throw new RuntimeException('UDO_PUBLIC_URL or APP_URL must be configured.');
        }

        $qrCode = DB::transaction(function () use ($visit, $actor, $tokenHash): QrCode {
            $lockedVisit = Visit::with(['stand', 'salesperson'])->lockForUpdate()->findOrFail($visit->id);

            if ($lockedVisit->ended_at !== null) {
                throw ValidationException::withMessages(['visit' => 'Cannot issue a QR code for an ended visit.']);
            }

            if (! $lockedVisit->stand?->active) {
                throw ValidationException::withMessages(['visit' => 'Cannot issue a QR code for an inactive stand.']);
            }

            if (! $lockedVisit->salesperson?->active || $lockedVisit->salesperson->role === StaffRole::ShowroomStaff) {
                throw ValidationException::withMessages(['visit' => 'Salesperson is not permitted to issue a QR code.']);
            }

            $now = CarbonImmutable::now('UTC');
            $this->revokeActiveCodes($lockedVisit, $actor, 'reissued', $now);

            $qrCode = QrCode::create([
                'public_id' => (string) Str::ulid(),
                'token_hash' => $tokenHash,
                'visit_id' => $lockedVisit->id,
                'salesperson_id' => $lockedVisit->salesperson_id,
                'stand_id' => $lockedVisit->stand_id,
                'issued_at' => $now,
                'expires_at' => $this->computeExpiry($now),
            ]);

            AuditLog::record(
                actor: $actor,
                record: $qrCode,
                before: null,
                after: [
                    'public_id' => $qrCode->public_id,
                    'visit_id' => $qrCode->visit_id,
                    'stand_id' => $qrCode->stand_id,
                    'salesperson_id' => $qrCode->salesperson_id,
                    'expires_at' => $qrCode->expires_at->toIso8601String(),
                ],
                action: 'qr.issued',
            );

            return $qrCode;
        }, 3);

        return [
            'qr_code' => $qrCode,
            'token' => $rawToken,
            'qr_url' => $publicBase.'/p/q/'.$rawToken,
        ];
    }

    public function revokeForVisit(Visit $visit, ?User $actor, string $reason = 'revoked'): int
    {
        return DB::transaction(function () use ($visit, $actor, $reason): int {
            $lockedVisit = Visit::lockForUpdate()->findOrFail($visit->id);

            return $this->revokeActiveCodes($lockedVisit, $actor, $reason, CarbonImmutable::now('UTC'));
        }, 3);
    }

    public function resolve(string $rawToken, bool $lockForUpdate = false): ?QrCode
    {
        if ($rawToken === '' || preg_match('/\A[A-Za-z0-9_-]{32,128}\z/', $rawToken) !== 1) {
            return null;
        }

        $query = QrCode::with(['visit', 'salesperson', 'stand'])
            ->where('token_hash', hash('sha256', $rawToken));

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $qrCode = $query->first();

        if ($qrCode === null) {
            return null;
        }

        $now = CarbonImmutable::now('UTC');

        if ($qrCode->isRevoked() || $qrCode->isExpired($now)) {
            return null;
        }

        if ($qrCode->visit === null || $qrCode->visit->ended_at !== null) {
            return null;
        }

        if ($qrCode->stand === null || ! $qrCode->stand->active) {
            return null;
        }

        if ($qrCode->salesperson === null
            || ! $qrCode->salesperson->active
            || $qrCode->salesperson->role === StaffRole::ShowroomStaff) {
            return null;
        }

        return $qrCode;
    }

    private function revokeActiveCodes(Visit $visit, ?User $actor, string $reason, CarbonImmutable $now): int
    {
        $activeCodes = QrCode::where('visit_id', $visit->id)
            ->whereNull('revoked_at')
            ->lockForUpdate()
            ->get();

        foreach ($activeCodes as $code) {
            $code->revoked_at = $now;
            $code->revoked_reason = $reason;
            $code->save();

            AuditLog::record(
                actor: $actor,
                record: $code,
                before: ['revoked_at' => null, 'revoked_reason' => null],
                after: ['revoked_at' => $now->toIso8601String(), 'revoked_reason' => $reason],
                action: 'qr.revoked',
            );
        }

        return $activeCodes->count();
    }

    private function computeExpiry(CarbonImmutable $nowUtc): CarbonImmutable
    {
        $mode = (string) config('udo.qr_expiry_mode', 'end_of_day_ist');

        if ($mode === 'end_of_day_ist') {
            return $nowUtc->setTimezone('Asia/Kolkata')->endOfDay()->utc();
        }

        if ($mode === 'hours') {
            $hours = config('udo.qr_expiry_hours');
            if (! is_int($hours) || $hours < 1) {
                throw new RuntimeException('UDO_QR_EXPIRY_HOURS must be a positive integer when UDO_QR_EXPIRY_MODE=hours.');
            }

            return $nowUtc->addHours($hours);
        }

        throw new RuntimeException("Unsupported UDO_QR_EXPIRY_MODE: {$mode}.");
    }
}
