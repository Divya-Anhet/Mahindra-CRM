<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\TestDriveAttendanceRequest;
use App\Http\Requests\TestDriveUpdateRequest;
use App\Http\Resources\TestDriveResource;
use App\Models\Showroom;
use App\Models\TestDrive;
use App\Models\User;
use App\Services\TestDriveFeedback;
use App\Services\TestDriveService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TestDriveController extends Controller
{
    public function index(Request $request, TestDriveFeedback $feedback)
    {
        $user = $request->user();

        $filters = $request->validate([
            'filter' => ['nullable', Rule::in(['confirmed', 'scheduled', 'pending', 'd1', 'd2'])],
            'booked_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $drives = TestDrive::query()
            ->with(['lead.model:id,code,display_name', 'showroom:id,name,address,active', 'assignedStaff:id,name', 'recordedBy:id,name', 'confirmationMessage:id,status'])
            ->when($user->role === StaffRole::ShowroomStaff, fn ($query) => $query->where('showroom_id', $user->showroom_id))
            ->when(isset($filters['booked_date']), function ($query) use ($filters): void {
                $day = CarbonImmutable::parse($filters['booked_date'], 'Asia/Kolkata');
                $query->where('booked_at', '>=', $day->utc())->where('booked_at', '<', $day->addDay()->utc());
            })
            ->when(isset($filters['filter']), fn ($query) => match ($filters['filter']) {
                'confirmed' => $query->whereHas('lead', fn ($lead) => $lead->where('test_drive_response', true)),
                'scheduled' => $query->whereNotNull('date')->whereNotNull('showroom_id')->whereNull('attendance'),
                'pending' => $query->whereNull('attendance'),
                'd1' => $query->whereHas('followUpTasks', fn ($tasks) => $tasks->open()->whereNotNull('reminded_at')),
                'd2' => $query->whereHas('followUpTasks', fn ($tasks) => $tasks->open()->where('escalation_trigger', 'd2')),
            })
            ->orderByDesc('booked_at')
            ->orderByDesc('id')
            ->paginate(20)->withQueryString();

        $feedbackByDrive = $feedback->preloadForDrives($drives->getCollection());

        if ($request->routeIs('api.*')) {
            return TestDriveResource::collection($drives);
        }

        $showrooms = Showroom::query()
            ->where('active', true)
            ->when($user->role === StaffRole::ShowroomStaff, fn ($query) => $query->where('id', $user->showroom_id))
            ->orderBy('name')
            ->get(['id', 'name', 'address']);

        $assignees = $user->role === StaffRole::Admin
            ? User::testDriveAssignees()->with('showroom:id,name')->orderBy('name')->get(['id', 'name', 'role', 'showroom_id'])
            : collect();

        return view('master.test_drives.index', compact('drives', 'showrooms', 'assignees', 'feedbackByDrive'));
    }

    public function update(TestDriveUpdateRequest $request, TestDrive $testDrive, TestDriveService $service)
    {
        $user = $request->user();
        $validated = $request->validated();

        if ($user->role === StaffRole::ShowroomStaff) {
            abort_if($testDrive->showroom_id !== $user->showroom_id, 404);
            abort_if((int) $validated['showroom_id'] !== $user->showroom_id, 403, 'Showroom staff can manage only their own showroom.');
        }

        $assignStaff = array_key_exists('assigned_staff_id', $validated);
        abort_if($assignStaff && $user->role !== StaffRole::Admin, 403);

        $showroom = Showroom::findOrFail((int) $validated['showroom_id']);
        $updated = $service->assignOrConfirm(
            testDrive: $testDrive,
            showroom: $showroom,
            date: $validated['date'],
            timeSlot: $validated['time_slot'],
            actor: $user,
            notes: $validated['notes'] ?? null,
            assignedStaffId: isset($validated['assigned_staff_id']) ? (int) $validated['assigned_staff_id'] : null,
            assignStaff: $assignStaff,
        );

        $updated->load(['lead:id,name,wa_number,status', 'showroom:id,name,address', 'assignedStaff:id,name', 'recordedBy:id,name', 'confirmationMessage:id,status']);

        return $request->routeIs('api.*')
            ? (new TestDriveResource($updated))->response()->setStatusCode(200)
            : redirect()->route('admin.test-drives.index')->with('success', 'Test drive slot saved.');
    }

    public function attendance(TestDriveAttendanceRequest $request, TestDrive $testDrive, TestDriveService $service)
    {
        $user = $request->user();
        if ($user->role === StaffRole::ShowroomStaff) {
            abort_if($testDrive->showroom_id !== $user->showroom_id, 404);
        }

        $validated = $request->validated();
        $updated = $service->recordAttendance(
            testDrive: $testDrive,
            attendance: $validated['attendance'],
            actor: $user,
            notes: $validated['notes'] ?? null,
        );

        $updated->load(['lead:id,name,wa_number,status', 'showroom:id,name,address', 'assignedStaff:id,name', 'recordedBy:id,name', 'confirmationMessage:id,status']);

        return $request->routeIs('api.*')
            ? new TestDriveResource($updated)
            : redirect()->route('admin.test-drives.index')->with('success', 'Test drive attendance recorded.');
    }
}
