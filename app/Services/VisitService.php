<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\User;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VisitService
{
    public function __construct(private readonly QrTokenService $qrTokens) {}

    /**
     * Start a new visit or return the caller's existing open visit on the same stand (race-safe via open_key).
     *
     * @return array{visit: Visit, created: bool}
     */
    public function startOrGetOpen(User $salesperson, AutoStand $stand, ?string $notes = null, array $observations = []): array
    {
        $existing = Visit::where('salesperson_id', $salesperson->id)
            ->where('stand_id', $stand->id)
            ->whereNull('ended_at')
            ->first();

        if ($existing !== null) {
            return ['visit' => $existing, 'created' => false];
        }

        try {
            $visit = DB::transaction(function () use ($salesperson, $stand, $notes, $observations): Visit {
                $visit = Visit::create([
                    'salesperson_id' => $salesperson->id,
                    'stand_id' => $stand->id,
                    'started_at' => CarbonImmutable::now('UTC'),
                    'notes' => $notes,
                    ...Arr::only($observations, ['observed_count', 'lat', 'lng']),
                ]);

                AuditLog::record(
                    actor: $salesperson,
                    record: $visit,
                    before: null,
                    after: [
                        'salesperson_id' => $visit->salesperson_id,
                        'stand_id' => $visit->stand_id,
                        'started_at' => $visit->started_at->toIso8601String(),
                    ],
                    action: 'visit.started',
                );

                return $visit;
            }, 3);

            return ['visit' => $visit, 'created' => true];
        } catch (UniqueConstraintViolationException) {
            $winning = Visit::where('salesperson_id', $salesperson->id)
                ->where('stand_id', $stand->id)
                ->whereNull('ended_at')
                ->firstOrFail();

            return ['visit' => $winning, 'created' => false];
        }
    }

    public function update(Visit $visit, array $data, User $actor): Visit
    {
        return DB::transaction(function () use ($visit, $data, $actor): Visit {
            $locked = Visit::lockForUpdate()->findOrFail($visit->id);
            $before = [
                'ended_at' => $locked->ended_at?->toIso8601String(),
                'notes' => $locked->notes,
                'observed_count' => $locked->observed_count,
            ];

            $endingNow = array_key_exists('ended_at', $data) && $data['ended_at'] !== null;
            if ($endingNow) {
                if ($locked->ended_at !== null) {
                    throw ValidationException::withMessages(['ended_at' => 'This visit has already ended.']);
                }

                $endedAt = CarbonImmutable::parse($data['ended_at'])->utc();
                if ($endedAt->lt($locked->started_at)) {
                    throw ValidationException::withMessages(['ended_at' => 'End time cannot be earlier than the visit start time.']);
                }

                $locked->ended_at = $endedAt;
            }

            if (array_key_exists('notes', $data)) {
                $locked->notes = $data['notes'];
            }
            if (array_key_exists('observed_count', $data)) {
                $locked->observed_count = $data['observed_count'];
            }

            $locked->save();

            if ($endingNow) {
                $this->qrTokens->revokeForVisit($locked, $actor, 'visit_ended');
            }

            AuditLog::record(
                actor: $actor,
                record: $locked,
                before: $before,
                after: [
                    'ended_at' => $locked->ended_at?->toIso8601String(),
                    'notes' => $locked->notes,
                    'observed_count' => $locked->observed_count,
                ],
                action: 'visit.updated',
            );

            return $locked->refresh();
        }, 3);
    }
}
