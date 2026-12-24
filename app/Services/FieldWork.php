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
            $distance = (int) round(self::metresBetween($lat, $lng, (float) $user->showroom->lat, (float) $user->showroom->lng));
            if ($distance > $radius) {
                $away = $distance >= 1000 ? number_format($distance / 1000, 1).' km' : $distance.' m';
                throw ValidationException::withMessages([
                    'location' => "You are {$away} from {$user->showroom->name}. Attendance needs you within {$radius} m. Move closer and try again.",
                ]);
            }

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
            if ($input['type'] === 'showroom') {
                // The showroom position is already known, so the phone is not asked for it.
                $input = [...$input, 'lat' => $actor->showroom?->lat, 'lng' => $actor->showroom?->lng];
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
            ->where('work_date', $day->toDateString())->where('marked_at', '<', $activity->happened_at)->first();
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
