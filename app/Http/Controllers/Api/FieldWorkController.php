<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkActivityRequest;
use App\Http\Resources\WorkActivityResource;
use App\Models\Attendance;
use App\Models\WorkActivity;
use App\Services\FieldWork;
use App\Services\TargetRules;
use App\Support\DisplayTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FieldWorkController extends Controller
{
    /** What the app needs to know before it asks for location, kilometres or proof. */
    public function setup(Request $request, FieldWork $fieldWork, TargetRules $rules): JsonResponse
    {
        $method = $rules->value('km_method');
        $attendance = $fieldWork->attendanceToday($request->user());

        $showroom = $request->user()->showroom;
        $attendanceRadius = $rules->value('attendance_radius_metres');

        return response()->json(['data' => [
            'attendance' => $attendance === null ? null : $this->attendance($attendance),
            'attendance_blocker' => $attendance === null ? $fieldWork->attendanceBlocker($request->user()) : null,
            'showroom' => $showroom === null ? null : [
                'id' => $showroom->id,
                'name' => $showroom->name,
                'lat' => ! $showroom->active || $showroom->lat === null ? null : (float) $showroom->lat,
                'lng' => ! $showroom->active || $showroom->lng === null ? null : (float) $showroom->lng,
            ],
            'attendance_radius_metres' => $attendanceRadius === null ? null : (int) $attendanceRadius,
            'location_enabled' => $rules->visitLocationEnabled(),
            'visit_requires_location' => $rules->value('visit_requires_location', on: now(config('udo.display_timezone', 'Asia/Kolkata'))->startOfMonth()) === true,
            'near_me_radius_km' => ($radius = $rules->value('near_me_radius_km')) === null ? null : (float) $radius,
            'work_types' => WorkActivity::TYPES,
            'enter_kilometres' => $method === 'entered',
            'claims_open' => $method !== null && $rules->value('claim_rate_per_km') !== null,
            'vehicle_types' => $rules->value('claim_vehicle_types') ?? [],
            'required_proof' => $rules->value('claim_proof') ?? [],
        ]]);
    }

    public function markAttendance(Request $request, FieldWork $fieldWork): JsonResponse
    {
        $point = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $attendance = $fieldWork->markAttendance($request->user(), (float) $point['lat'], (float) $point['lng']);

        return response()->json(['data' => $this->attendance($attendance)], $attendance->wasRecentlyCreated ? 201 : 200);
    }

    public function index(Request $request, FieldWork $fieldWork): AnonymousResourceCollection
    {
        $activities = WorkActivity::visibleTo($request->user())
            ->with(['customer:id,name', 'claim'])->latest('happened_at')->latest('id')->paginate(20);
        $fieldWork->preloadKilometres($activities->getCollection());

        return WorkActivityResource::collection($activities);
    }

    public function store(WorkActivityRequest $request, FieldWork $fieldWork): JsonResponse
    {
        $activity = $fieldWork->record($request->user(), $request->validated());

        return (new WorkActivityResource($activity->load(['customer:id,name', 'claim'])))
            ->response()->setStatusCode($activity->wasRecentlyCreated ? 201 : 200);
    }

    private function attendance(Attendance $attendance): array
    {
        return [
            'id' => $attendance->id,
            'work_date' => $attendance->work_date->toDateString(),
            'marked_at_ist' => DisplayTime::format($attendance->marked_at),
            'distance_metres' => $attendance->distance_metres,
        ];
    }
}
