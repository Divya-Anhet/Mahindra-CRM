<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerVisit;
use App\Models\User;
use App\Models\WorkActivity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Showroom attendance, work activities and the kilometres between their recorded locations.
 */
class FieldWork
{
    public function __construct(private readonly TargetRules $rules) {}

    /** Why attendance cannot be marked right now, or null when it can. */
    public function attendanceBlocker(User $user): ?string
    {
        return match (true) {
            $this->rules->value('attendance_radius_metres') === null => 'Showroom attendance has not been set up yet. Ask your admin.',
            $user->showroom === null || ! $user->showroom->active => 'You are not assigned to an active showroom. Ask your admin.',
            $user->showroom->lat === null || $user->showroom->lng === null => "The location of {$user->showroom->name} has not been saved. Ask your admin.",
            default => null,
        };
    }

    public function markAttendance(User $actor, float $lat, float $lng): Attendance
    {
        abort_unless($actor->role === StaffRole::Salesperson, 403);

        return DB::transaction(function () use ($actor, $lat, $lng): Attendance {
            $user = User::with('showroom')->lockForUpdate()->findOrFail($actor->id);
            $existing = $this->attendanceToday($user);
            if ($existing !== null) {
                return $existing;
            }
            $blocker = $this->attendanceBlocker($user);
            if ($blocker !== null) {
                throw ValidationException::withMessages(['location' => $blocker]);
            }

            $radius = (int) $this->rules->value('attendance_radius_metres');
            $exactDistance = self::metresBetween($lat, $lng, (float) $user->showroom->lat, (float) $user->showroom->lng);
            if ($exactDistance > $radius) {
                $displayDistance = max($radius + 1, (int) ceil($exactDistance));
                $away = $displayDistance >= 1000 ? number_format($exactDistance / 1000, 1).' km' : $displayDistance.' m';
                throw ValidationException::withMessages([
                    'location' => "You are {$away} from {$user->showroom->name}. Attendance needs you within {$radius} m. Move closer and try again.",
                ]);
            }
            $distance = (int) round($exactDistance);

            $attendance = Attendance::create([
                'salesperson_id' => $user->id, 'showroom_id' => $user->showroom_id, 'work_date' => $this->today()->toDateString(),
                'marked_at' => now('UTC'), 'lat' => $lat, 'lng' => $lng, 'distance_metres' => $distance,
            ]);
            AuditLog::record($actor, $attendance, null, $attendance->only(['showroom_id', 'work_date', 'distance_metres']), action: 'attendance.marked');

            return $attendance;
        }, 3);
    }

    public function attendanceToday(User $user): ?Attendance
    {
        return Attendance::where('salesperson_id', $user->id)->where('work_date', $this->today()->toDateString())->first();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function record(User $actor, array $input): WorkActivity
    {
        abort_unless($actor->role === StaffRole::Salesperson, 403);

        return DB::transaction(function () use ($actor, $input): WorkActivity {
            User::whereKey($actor->id)->lockForUpdate()->first();
            $existing = WorkActivity::where('submission_key', $input['submission_key'])->first();
            if ($existing !== null) {
                if ($existing->salesperson_id !== $actor->id) {
                    throw ValidationException::withMessages(['submission_key' => 'This submission key has already been used.']);
                }

                return $existing;
            }
            if (isset($input['customer_id'])
                && ! Customer::whereKey($input['customer_id'])->where('salesperson_id', $actor->id)->whereNull('anonymized_at')->exists()) {
                throw ValidationException::withMessages(['customer_id' => 'Choose one of your customers.']);
            }

            // Defense in depth: standalone non-test-drive activities must never store staff coordinates.
            if ($input['type'] !== 'test_drive' || ! $this->rules->visitLocationEnabled()) {
                unset($input['lat'], $input['lng']);
            }

            return $this->store($actor, $input);
        }, 3);
    }

    /** A customer visit is field work, so it also appears as an activity. */
    public function recordVisit(User $actor, CustomerVisit $visit, array $input): void
    {
        $this->store($actor, [
            'type' => 'field_work', 'customer_id' => $visit->customer_id, 'customer_visit_id' => $visit->id,
            'happened_at' => $visit->visited_at, 'lat' => $visit->lat, 'lng' => $visit->lng,
            'transport' => $input['transport'] ?? null, 'km_entered' => $input['km_entered'] ?? null,
            'submission_key' => $visit->submission_key,
        ]);
    }

    /**
     * Kilometres for one activity under the method in force on that day. Null when they cannot be worked out.
     */
    public function kilometres(WorkActivity $activity): ?float
    {
        $day = CarbonImmutable::instance($activity->happened_at)->setTimezone($this->timezone());
        $method = $this->rules->value('km_method', on: $day);
        if ($method === 'entered') {
            return $activity->km_entered;
        }
        if ($method !== 'estimated' || $activity->lat === null) {
            return null;
        }

        $start = $day->startOfDay()->utc();
        $attendance = Attendance::where('salesperson_id', $activity->salesperson_id)
            ->where('work_date', $day->toDateString())->where('marked_at', '<=', $activity->happened_at)->first();
        $previous = WorkActivity::where('salesperson_id', $activity->salesperson_id)->whereNotNull('lat')
            ->where('happened_at', '>=', $start)
            ->where(fn ($query) => $query->where('happened_at', '<', $activity->happened_at)
                ->orWhere(fn ($tie) => $tie->where('happened_at', $activity->happened_at)->where('id', '<', $activity->id)))
            ->latest('happened_at')->latest('id')->first();
        $from = match (true) {
            $previous === null => $attendance,
            $attendance === null || $previous->happened_at->gte($attendance->marked_at) => $previous,
            default => $attendance,
        };

        return $from === null ? null : round(self::metresBetween($from->lat, $from->lng, $activity->lat, $activity->lng) / 1000, 2);
    }

    /**
     * Accumulated daily kilometres for one salesperson on an IST date under that day's km_method.
     */
    public function dailyKilometres(int $salespersonId, CarbonImmutable $date): ?float
    {
        return $this->dailyKilometresFor([$salespersonId], $date)[$salespersonId] ?? null;
    }

    /**
     * Batched accumulated daily kilometres for multiple salespeople on an IST date (avoids N+1 queries).
     *
     * @param  array<int, int>  $salespersonIds
     * @return array<int, float|null>
     */
    public function dailyKilometresFor(array $salespersonIds, CarbonImmutable $date): array
    {
        if ($salespersonIds === []) {
            return [];
        }

        $day = $date->setTimezone($this->timezone())->startOfDay();
        $method = $this->rules->value('km_method', on: $day);
        if (! in_array($method, ['entered', 'estimated'], true)) {
            return array_fill_keys($salespersonIds, null);
        }

        $startUtc = $day->utc();
        $endUtc = $day->addDay()->utc();
        $activitiesByPerson = WorkActivity::whereIn('salesperson_id', $salespersonIds)
            ->where('happened_at', '>=', $startUtc)
            ->where('happened_at', '<', $endUtc)
            ->orderBy('happened_at')
            ->orderBy('id')
            ->get(['id', 'salesperson_id', 'happened_at', 'lat', 'lng', 'km_entered'])
            ->groupBy('salesperson_id');

        $attendanceByPerson = $method === 'estimated'
            ? Attendance::whereIn('salesperson_id', $salespersonIds)
                ->where('work_date', $day->toDateString())
                ->get(['salesperson_id', 'marked_at', 'lat', 'lng'])
                ->keyBy('salesperson_id')
            : collect();

        $totals = [];
        foreach ($salespersonIds as $id) {
            $activities = $activitiesByPerson->get($id, collect());
            if ($method === 'entered') {
                $entered = $activities->whereNotNull('km_entered');
                $totals[$id] = $entered->isEmpty() ? null : round((float) $entered->sum('km_entered'), 2);

                continue;
            }

            $points = collect();
            $attendance = $attendanceByPerson->get($id);
            if ($attendance !== null) {
                $points->push([
                    'at' => $attendance->marked_at->getTimestamp(),
                    'tie' => 0,
                    'lat' => (float) $attendance->lat,
                    'lng' => (float) $attendance->lng,
                ]);
            }
            foreach ($activities->whereNotNull('lat')->whereNotNull('lng') as $activity) {
                $points->push([
                    'at' => $activity->happened_at->getTimestamp(),
                    'tie' => $activity->id,
                    'lat' => (float) $activity->lat,
                    'lng' => (float) $activity->lng,
                ]);
            }

            $ordered = $points->sort(fn (array $a, array $b): int => [$a['at'], $a['tie']] <=> [$b['at'], $b['tie']])->values();
            if ($ordered->count() < 2) {
                $totals[$id] = null;

                continue;
            }

            $totalMetres = 0.0;
            for ($i = 1; $i < $ordered->count(); $i++) {
                $totalMetres += self::metresBetween(
                    $ordered[$i - 1]['lat'],
                    $ordered[$i - 1]['lng'],
                    $ordered[$i]['lat'],
                    $ordered[$i]['lng'],
                );
            }
            $totals[$id] = round($totalMetres / 1000, 2);
        }

        return $totals;
    }

    public static function metresBetween(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 2 * 6371000 * asin(min(1, sqrt($a)));
    }

    private function store(User $actor, array $input): WorkActivity
    {
        $activity = WorkActivity::create([
            'happened_at' => now('UTC'),
            ...array_intersect_key($input, array_flip(['type', 'transport', 'customer_id', 'customer_visit_id', 'happened_at', 'lat', 'lng', 'km_entered', 'notes', 'submission_key'])),
            'salesperson_id' => $actor->id,
        ]);
        AuditLog::record($actor, $activity, null, [
            ...$activity->only(['type', 'transport', 'customer_id', 'km_entered']), 'has_location' => $activity->lat !== null,
        ], action: 'work_activity.recorded');

        return $activity;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::today($this->timezone());
    }

    private function timezone(): string
    {
        return (string) config('udo.display_timezone', 'Asia/Kolkata');
    }
}
