<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\TravelClaim;
use App\Models\User;
use App\Models\WorkActivity;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Travel claims are calculated from the rules in force on the trip date. No payment is made here.
 */
class TravelClaims
{
    public const DISK = 'local';

    public function __construct(private readonly TargetRules $rules, private readonly FieldWork $fieldWork) {}

    /** Why an activity cannot be claimed, or null when it can. */
    public function blocker(WorkActivity $activity): ?string
    {
        $day = $this->tripDate($activity);

        return match (true) {
            $this->rules->value('claim_rate_per_km', on: $day) === null
                || in_array($this->rules->value('km_method', on: $day), [null, 'off'], true) => 'Travel claims were not open on this date.',
            ! in_array($activity->type, $this->rules->value('claim_work_types', on: $day) ?? [], true) => WorkActivity::TYPES[$activity->type].' trips are not eligible for a travel claim.',
            $activity->claim !== null && $activity->claim->status !== 'rejected' => 'This trip already has a travel claim.',
            ($this->fieldWork->kilometres($activity) ?? 0) <= 0 => $this->rules->value('km_method', on: $day) === 'entered'
                ? 'No kilometres were entered for this trip.'
                : 'There is no earlier recorded location that day to measure from.',
            default => null,
        };
    }

    /**
     * Policy rules applicable to one activity on its trip date.
     *
     * @return array{
     *     vehicle_types: array<int, string>,
     *     required_proof: array<int, string>,
     *     km_method: string|null,
     *     rate_per_km: string|null,
     *     claim_limit: string|null,
     *     claim_limit_period: string,
     *     approver: string|null,
     * }
     */
    public function policyFor(WorkActivity $activity): array
    {
        $day = $this->tripDate($activity);
        $rate = $this->rules->value('claim_rate_per_km', on: $day);
        $limit = $this->rules->value('claim_limit', on: $day);

        return [
            'vehicle_types' => $this->rules->value('claim_vehicle_types', on: $day) ?? [],
            'required_proof' => $this->rules->value('claim_proof', on: $day) ?? [],
            'km_method' => $this->rules->value('km_method', on: $day),
            'rate_per_km' => $rate === null ? null : (string) $rate,
            'claim_limit' => $limit === null ? null : (string) $limit,
            'claim_limit_period' => (string) ($this->rules->value('claim_limit_period', on: $day) ?? 'claim'),
            'approver' => $this->rules->value('claim_approver', on: $day),
        ];
    }

    /**
     * @param  array<string, UploadedFile>  $files
     */
    public function submit(WorkActivity $activity, User $actor, string $vehicleType, array $files): TravelClaim
    {
        $day = $this->tripDate($activity);
        $writtenPaths = [];
        try {
            return DB::transaction(function () use ($activity, $actor, $vehicleType, $files, $day, &$writtenPaths): TravelClaim {
                $stored = [];
                // Serializes claims so two submissions cannot share the same remaining limit.
                User::whereKey($actor->id)->lockForUpdate()->first();
                $trip = WorkActivity::where('salesperson_id', $actor->id)->with('claim')->lockForUpdate()->findOrFail($activity->id);
                $blocker = $this->blocker($trip);
                if ($blocker !== null) {
                    throw ValidationException::withMessages(['activity' => $blocker]);
                }
                $eligible = collect($this->rules->value('claim_vehicle_types', on: $day) ?? [])
                    ->first(fn (string $type): bool => mb_strtolower($type) === mb_strtolower(trim($vehicleType)));
                if ($eligible === null) {
                    throw ValidationException::withMessages(['vehicle_type' => 'This vehicle type is not eligible for a travel claim.']);
                }
                $required = $this->rules->value('claim_proof', on: $day) ?? [];
                foreach ($required as $proof) {
                    if (! isset($files[$proof])) {
                        throw ValidationException::withMessages([$proof => 'Add the '.$this->proofLabel($proof).'.']);
                    }
                }

                $kilometres = $this->fieldWork->kilometres($trip);
                $rate = (float) $this->rules->value('claim_rate_per_km', on: $day);
                $calculated = round($kilometres * $rate, 2);
                $remaining = $this->remaining($actor, $trip, $day);
                if ($remaining !== null && $remaining <= 0) {
                    throw ValidationException::withMessages(['activity' => 'The travel claim limit for this period has been reached.']);
                }

                $previousProofs = is_array($trip->claim?->proofs)
                    ? array_values(array_filter($trip->claim->proofs, 'is_string'))
                    : [];

                foreach ($files as $proof => $file) {
                    $extension = $file->extension() ?: 'bin';
                    $path = Storage::disk(self::DISK)->putFileAs(
                        "travel-claims/{$actor->id}",
                        $file,
                        Str::ulid().'.'.$extension,
                    );
                    if (! is_string($path) || $path === '' || ! Storage::disk(self::DISK)->exists($path)) {
                        throw ValidationException::withMessages([
                            $proof => 'Could not save the '.$this->proofLabel($proof).'. Please try again.',
                        ]);
                    }
                    $stored[$proof] = $path;
                    $writtenPaths[] = $path;
                }
                $claim = TravelClaim::updateOrCreate(['work_activity_id' => $trip->id], [
                    'salesperson_id' => $actor->id,
                    'trip_date' => $day->toDateString(),
                    'vehicle_type' => $eligible,
                    'km_method' => $this->rules->value('km_method', on: $day),
                    'kilometres' => $kilometres,
                    'rate_per_km' => $rate,
                    'calculated_amount' => $calculated,
                    'amount' => $remaining === null ? $calculated : min($calculated, $remaining),
                    'approver' => $this->rules->value('claim_approver', on: $day),
                    'proofs' => $stored === [] ? null : $stored,
                    'status' => 'pending', 'decided_by' => null, 'decided_at' => null, 'decision_reason' => null,
                ]);
                AuditLog::record($actor, $claim, null, [
                    ...$claim->only(['work_activity_id', 'vehicle_type', 'km_method', 'kilometres', 'rate_per_km', 'calculated_amount', 'amount']),
                    'trip_date' => $day->toDateString(), 'proofs' => array_keys($stored),
                ], action: 'travel_claim.submitted');

                $staleFiles = array_values(array_diff(
                    array_unique([...$previousProofs, ...$writtenPaths]),
                    array_values($stored),
                ));
                if ($staleFiles !== []) {
                    DB::afterCommit(static function () use ($staleFiles): void {
                        try {
                            Storage::disk(self::DISK)->delete($staleFiles);
                        } catch (Throwable) {
                            // Best-effort cleanup after commit; never disrupt the committed claim.
                        }
                    });
                }

                return $claim;
            }, 3);
        } catch (Throwable $exception) {
            if ($writtenPaths !== []) {
                try {
                    Storage::disk(self::DISK)->delete(array_values(array_unique($writtenPaths)));
                } catch (Throwable) {
                    // Never mask the original failure with a cleanup error.
                }
            }
            throw $exception;
        }
    }

    public function decide(TravelClaim $claim, User $actor, bool $accept, ?string $reason): TravelClaim
    {
        $trimmed = trim((string) $reason);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'reason' => 'Give a reason for '.($accept ? 'accepting' : 'rejecting').' this claim.',
            ]);
        }

        return DB::transaction(function () use ($claim, $actor, $accept, $trimmed): TravelClaim {
            $locked = TravelClaim::lockForUpdate()->findOrFail($claim->id);
            abort_unless($locked->canBeDecidedBy($actor), 403);
            abort_if($locked->status !== 'pending', 409, 'This claim has already been decided.');
            $locked->update([
                'status' => $accept ? 'accepted' : 'rejected', 'decided_by' => $actor->id,
                'decided_at' => now('UTC'), 'decision_reason' => $trimmed,
            ]);
            AuditLog::record($actor, $locked, ['status' => 'pending'], $locked->only(['status', 'amount', 'decision_reason']), action: 'travel_claim.decided');

            return $locked;
        }, 3);
    }

    public function proofLabel(string $proof): string
    {
        return ['odometer_photo' => 'odometer photo', 'receipt' => 'receipt or ticket'][$proof] ?? $proof;
    }

    private function remaining(User $user, WorkActivity $trip, CarbonImmutable $day): ?float
    {
        $limit = $this->rules->value('claim_limit', on: $day);
        if ($limit === null) {
            return null;
        }
        $period = $this->rules->value('claim_limit_period', on: $day) ?? 'claim';
        if ($period === 'claim') {
            return (float) $limit;
        }
        $used = TravelClaim::where('salesperson_id', $user->id)->where('status', '!=', 'rejected')->where('work_activity_id', '!=', $trip->id)
            ->whereBetween('trip_date', $period === 'day'
                ? [$day->toDateString(), $day->toDateString()]
                : [$day->startOfMonth()->toDateString(), $day->endOfMonth()->toDateString()])
            ->sum('amount');

        return round((float) $limit - (float) $used, 2);
    }

    private function tripDate(WorkActivity $activity): CarbonImmutable
    {
        return CarbonImmutable::instance($activity->happened_at)
            ->setTimezone((string) config('udo.display_timezone', 'Asia/Kolkata'))->startOfDay();
    }
}
