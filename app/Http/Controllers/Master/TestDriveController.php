<?php

namespace App\Http\Controllers\Master;

use App\Enums\LeadClassification;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\TestDriveAttendanceRequest;
use App\Http\Requests\TestDriveUpdateRequest;
use App\Http\Resources\TestDriveResource;
use App\Models\Showroom;
use App\Models\TestDrive;
use App\Models\User;
use App\Services\OperationsReport;
use App\Services\TestDriveFeedback;
use App\Services\TestDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class TestDriveController extends Controller
{
    public function index(Request $request, TestDriveFeedback $feedback, OperationsReport $reports)
    {
        $user = $request->user();

        $filters = $request->validate([
            'filter' => ['nullable', Rule::in(['confirmed', 'scheduled', 'pending', 'd1', 'd2'])],
            'booked_date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'stand_id' => ['nullable', 'integer', 'min:1'],
            'salesperson_id' => ['nullable', 'integer', 'min:1'],
            'classification' => ['nullable', Rule::enum(LeadClassification::class)],
        ]);
        $listScope = array_filter(Arr::except($filters, ['filter', 'booked_date']), fn ($value) => $value !== null);
        $leadScope = Arr::only($listScope, ['stand_id', 'salesperson_id', 'classification']);
        $stage = $filters['filter'] ?? null;
        $query = TestDrive::query()
            ->with(['lead.model:id,code,display_name', 'showroom:id,name,address,active', 'assignedStaff:id,name', 'recordedBy:id,name', 'confirmationMessage:id,status'])
            ->when($user->role === StaffRole::ShowroomStaff, fn ($query) => $query->where('showroom_id', $user->showroom_id))
            ->when($leadScope, fn ($query) => $query->whereHas('lead', fn ($lead) => $lead->where($leadScope)));

        match ($stage) {
            'confirmed' => $query->whereHas('lead', fn ($lead) => $lead->withConfirmedTestDriveInterest()),
            'pending' => $query->whereNull('attendance'),
            'd1' => $query->whereHas('followUpTasks', fn ($tasks) => $tasks->open()->whereNotNull('reminded_at')),
            'd2' => $query->whereHas('followUpTasks', fn ($tasks) => $tasks->open()->where('escalation_trigger', 'd2')),
            default => null,
        };
        if (isset($filters['booked_date'])) {
            $reports->testDriveEvents($query, null, ['from' => $filters['booked_date'], 'to' => $filters['booked_date']]);
        }

        $drives = $reports->testDriveEvents($query, $stage, $filters)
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

        return view('master.test_drives.index', compact('drives', 'showrooms', 'assignees', 'feedbackByDrive', 'listScope'));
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
