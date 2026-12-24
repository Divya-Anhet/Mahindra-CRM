<?php

namespace App\Services;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Showroom;
use App\Models\TestDrive;
use App\Models\TestDriveSlot;
use App\Models\User;
use App\Models\WhatsAppFollowUpTask;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TestDriveService
{
    public function __construct(
        private readonly LeadStateMachine $stateMachine,
        private readonly OutboundMessageService $outbound,
    ) {}

    public function requestFromInbound(Lead $lead): TestDrive
    {
        return DB::transaction(function () use ($lead): TestDrive {
            $lockedLead = Lead::lockForUpdate()->findOrFail($lead->id);

            $existing = TestDrive::where('lead_id', $lockedLead->id)
                ->whereNull('attendance')
                ->lockForUpdate()
                ->first();

            if ($lockedLead->status === LeadStatus::CatalogSent) {
                $lockedLead = $this->stateMachine->transition($lockedLead, LeadStatus::TestDriveRequested);
            }

            if ($existing !== null) {
                $this->preserveConfirmedBooking($lockedLead);

                return $existing;
            }

            try {
                $drive = TestDrive::create([
                    'lead_id' => $lockedLead->id,
                    'booked_at' => CarbonImmutable::now('UTC'),
                ]);

                AuditLog::record(
                    actor: null,
                    record: $drive,
                    before: null,
                    after: [
                        'lead_id' => $drive->lead_id,
                        'booked_at' => $drive->booked_at->toIso8601String(),
                    ],
                    action: 'test_drive.requested',
                );
                if (! $this->hasDocumentedJourneyTestDriveTask($lockedLead)) {
                    app(FollowUpTasks::class)->assignForEvent($lockedLead, FollowUpTrigger::TestDriveRequested, $drive);
                }

                return $drive;
            } catch (UniqueConstraintViolationException) {
                return TestDrive::where('lead_id', $lockedLead->id)
                    ->whereNull('attendance')
                    ->firstOrFail();
            }
        }, 3);
    }

    public function preserveConfirmedBooking(Lead $lead): bool
    {
        return DB::transaction(function () use ($lead): bool {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            if (! in_array($locked->status, [LeadStatus::CatalogSent, LeadStatus::TestDriveRequested], true)) {
                return false;
            }

            $existing = $locked->testDrives()->whereNull('attendance')->whereNotNull('showroom_id')->lockForUpdate()->first();
            if (! in_array($existing?->confirmationMessage?->status, ['sent', 'delivered', 'read'], true)) {
                return false;
            }

            if ($locked->status === LeadStatus::CatalogSent) {
                $locked = $this->stateMachine->transition($locked, LeadStatus::TestDriveRequested);
            }
            $this->stateMachine->transition($locked, LeadStatus::TestDriveScheduled, context: ['test_drive_id' => $existing->id]);

            return true;
        }, 3);
    }

    public function assignOrConfirm(
        TestDrive $testDrive,
        Showroom $showroom,
        string $date,
        string $timeSlot,
        ?User $actor,
        ?string $notes = null,
        ?int $availableSlotId = null,
        ?int $assignedStaffId = null,
        bool $assignStaff = false,
        bool $keepCurrentSlot = false,
    ): TestDrive {
        if (! $showroom->active) {
            throw ValidationException::withMessages(['showroom_id' => 'Select an active showroom.']);
        }

        return DB::transaction(function () use ($testDrive, $showroom, $date, $timeSlot, $actor, $notes, $availableSlotId, $assignedStaffId, $assignStaff, $keepCurrentSlot): TestDrive {
            $lockedLead = Lead::lockForUpdate()->findOrFail($testDrive->lead_id);
            $lockedDrive = $lockedLead->testDrives()->lockForUpdate()->findOrFail($testDrive->id);
            $sameSlot = $lockedDrive->attendance === null && $lockedDrive->showroom_id === $showroom->id
                && $lockedDrive->date?->toDateString() === $date && $lockedDrive->time_slot === $timeSlot;
            if ($keepCurrentSlot && ! $sameSlot) {
                throw ValidationException::withMessages(['slot_choice' => 'The appointment has changed. Select an available slot.']);
            }

            if ($availableSlotId === null && ! $sameSlot && $actor !== null && preg_match('/\A[0-9]{2}:[0-9]{2}\z/', $timeSlot)) {
                $availableSlotId = TestDriveSlot::where('showroom_id', $showroom->id)->where('date', $date)
                    ->where('time_slot', $timeSlot)->lockForUpdate()->first()?->id;
            }
            $slot = $availableSlotId === null ? null : TestDriveSlot::available()->lockForUpdate()->find($availableSlotId);
            if ($availableSlotId !== null && ($slot === null || ($actor === null && $lockedDrive->showroom_id !== null)
                || $slot->showroom_id !== $showroom->id || $slot->date->toDateString() !== $date || $slot->time_slot !== $timeSlot)) {
                throw ValidationException::withMessages(['time_slot' => 'This test-drive slot is no longer available.']);
            }

            if ($lockedDrive->attendance === 'attended') {
                throw ValidationException::withMessages(['test_drive' => 'Completed test drives cannot be reassigned.']);
            }

            $assignee = $assignStaff
                ? $assignedStaffId
                : ($lockedDrive->showroom_id === $showroom->id ? $lockedDrive->assigned_staff_id : null);
            if ($assignStaff && $assignee !== null) {
                $staff = User::testDriveAssignees()->lockForUpdate()->find($assignee);
                if (! $staff || ($staff->role === StaffRole::ShowroomStaff && $staff->showroom_id !== $showroom->id)) {
                    throw ValidationException::withMessages(['assigned_staff_id' => 'Select an active admin or staff member assigned to this showroom.']);
                }
            }

            if ($lockedDrive->attendance === 'no_show') {
                $rescheduled = $this->createRescheduledDrive($lockedDrive, $lockedLead, $showroom, $date, $timeSlot, $actor, $notes, $assignee);
                $slot?->update(['test_drive_id' => $rescheduled->id]);

                return $rescheduled;
            }

            $before = [
                'booked_at' => $lockedDrive->booked_at->toIso8601String(),
                'showroom_id' => $lockedDrive->showroom_id,
                'date' => $lockedDrive->date?->format('Y-m-d'),
                'time_slot' => $lockedDrive->time_slot,
                'notes' => $lockedDrive->notes,
                'assigned_staff_id' => $lockedDrive->assigned_staff_id,
            ];

            if (! in_array($lockedLead->status, [LeadStatus::TestDriveRequested, LeadStatus::TestDriveScheduled, LeadStatus::NoShow], true)) {
                throw ValidationException::withMessages([
                    'test_drive' => "Cannot schedule test drive while lead status is {$lockedLead->status->value}.",
                ]);
            }

            // A request can wait overnight. The first slot determines the booking day.
            if ($lockedDrive->showroom_id === null || $lockedDrive->date === null || blank($lockedDrive->time_slot)) {
                $lockedDrive->booked_at = CarbonImmutable::now('UTC');
            }
            $lockedDrive->showroom_id = $showroom->id;
            $lockedDrive->date = $date;
            $lockedDrive->time_slot = $timeSlot;
            $lockedDrive->assigned_staff_id = $assignee;
            if ($notes !== null) {
                $lockedDrive->notes = $notes;
            }
            $slotChanged = $lockedDrive->isDirty(['showroom_id', 'date', 'time_slot']);
            $lockedDrive->save();
            if ($slotChanged) {
                TestDriveSlot::where('test_drive_id', $lockedDrive->id)->update(['test_drive_id' => null]);
            }
            $slot?->update(['test_drive_id' => $lockedDrive->id]);

            if ($slotChanged || $lockedDrive->confirmationMessage?->failedDefinitively() || $lockedDrive->confirmation_message_id === null) {
                $this->queueConfirmation($lockedDrive, $lockedLead);
            }

            AuditLog::record(
                actor: $actor,
                record: $lockedDrive,
                before: $before,
                after: [
                    'booked_at' => $lockedDrive->booked_at->toIso8601String(),
                    'showroom_id' => $lockedDrive->showroom_id,
                    'date' => $lockedDrive->date?->format('Y-m-d'),
                    'time_slot' => $lockedDrive->time_slot,
                    'notes' => $lockedDrive->notes,
                    'assigned_staff_id' => $lockedDrive->assigned_staff_id,
                ],
                action: 'test_drive.scheduled',
            );

            return $lockedDrive->refresh();
        }, 3);
    }

    public function assignFixedNextDay(TestDrive $drive): void
    {
        $requested = $drive->booked_at->copy()->timezone('Asia/Kolkata')->addDay();
        $slot = TestDriveSlot::available()
            ->where('showroom_id', (int) config('udo.fixed_booking_showroom_id'))
            ->where('date', $requested->toDateString())->where('time_slot', $requested->format('H:i'))->first();
        if ($slot !== null) {
            $this->assignAvailableSlot($drive, $slot);
        }
    }

    public function assignAvailableSlot(TestDrive $drive, TestDriveSlot $slot): bool
    {
        if ($slot->showroom === null) {
            return false;
        }
        try {
            $this->assignOrConfirm($drive, $slot->showroom, $slot->date->toDateString(), $slot->time_slot, null, availableSlotId: $slot->id);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function recordAttendance(
        TestDrive $testDrive,
        string $attendance,
        User $actor,
        ?string $notes = null,
    ): TestDrive {
        if (! in_array($attendance, ['attended', 'no_show'], true)) {
            throw ValidationException::withMessages(['attendance' => 'Attendance must be attended or no_show.']);
        }

        return DB::transaction(function () use ($testDrive, $attendance, $actor, $notes): TestDrive {
            $lockedLead = Lead::lockForUpdate()->findOrFail($testDrive->lead_id);
            $lockedDrive = $lockedLead->testDrives()->lockForUpdate()->findOrFail($testDrive->id);

            if ($lockedDrive->attendance !== null) {
                throw ValidationException::withMessages(['attendance' => 'Attendance has already been recorded for this test drive.']);
            }

            if ($lockedDrive->showroom_id === null || $lockedDrive->date === null || $lockedDrive->time_slot === null) {
                throw ValidationException::withMessages(['attendance' => 'Assign a showroom, date, and time slot before recording attendance.']);
            }

            if ($lockedLead->status !== LeadStatus::TestDriveScheduled) {
                throw ValidationException::withMessages([
                    'attendance' => "Cannot record attendance while lead status is {$lockedLead->status->value}.",
                ]);
            }

            $now = CarbonImmutable::now('UTC');
            $before = ['attendance' => null, 'attended_at' => null, 'recorded_by' => null];

            $lockedDrive->attendance = $attendance;
            $lockedDrive->attended_at = $now;
            $lockedDrive->recorded_by = $actor->id;
            if ($notes !== null) {
                $lockedDrive->notes = $notes;
            }
            $lockedDrive->save();

            $targetStatus = $attendance === 'attended'
                ? LeadStatus::TestDriveCompleted
                : LeadStatus::NoShow;

            $this->stateMachine->transition($lockedLead, $targetStatus, $actor, [
                'test_drive_id' => $lockedDrive->id,
                'attendance' => $attendance,
            ]);

            AuditLog::record(
                actor: $actor,
                record: $lockedDrive,
                before: $before,
                after: [
                    'attendance' => $attendance,
                    'attended_at' => $now->toIso8601String(),
                    'recorded_by' => $actor->id,
                ],
                action: 'attendance',
            );

            if ($attendance === 'attended') {
                if (config('udo.whatsapp_documented_journey')) {
                    $this->outbound->queueJourneyMessage($lockedLead, TemplateRegistry::TEST_DRIVE_FEEDBACK, $lockedDrive);
                } else {
                    $this->outbound->queueCustomerTemplate($lockedLead, 'test_drive_feedback_question', 'drive:'.$lockedDrive->id);
                }
            }

            return $lockedDrive->refresh();
        }, 3);
    }

    private function hasDocumentedJourneyTestDriveTask(Lead $lockedLead): bool
    {
        if (! config('udo.whatsapp_documented_journey')) {
            return false;
        }

        $scope = $lockedLead->consents()
            ->where('channel', 'staging_reenrollment')
            ->whereNull('withdrawn_at')
            ->max('id') ?? 0;

        return WhatsAppFollowUpTask::where('lead_id', $lockedLead->id)
            ->where('purpose', 'test_drive_response')
            ->where('journey_scope', $scope)
            ->exists();
    }

    private function createRescheduledDrive(
        TestDrive $previousDrive,
        Lead $lockedLead,
        Showroom $showroom,
        string $date,
        string $timeSlot,
        ?User $actor,
        ?string $notes,
        ?int $assignedStaffId,
    ): TestDrive {
        if ($lockedLead->status !== LeadStatus::NoShow
            || TestDrive::where('lead_id', $lockedLead->id)->whereNull('attendance')->exists()) {
            throw ValidationException::withMessages([
                'test_drive' => "Cannot reschedule while lead status is {$lockedLead->status->value}.",
            ]);
        }

        $rescheduled = TestDrive::create([
            'lead_id' => $lockedLead->id,
            'showroom_id' => $showroom->id,
            'date' => $date,
            'time_slot' => $timeSlot,
            'booked_at' => CarbonImmutable::now('UTC'),
            'notes' => $notes,
            'assigned_staff_id' => $assignedStaffId,
        ]);

        AuditLog::record(
            actor: $actor,
            record: $rescheduled,
            before: null,
            after: [
                'rescheduled_from_test_drive_id' => $previousDrive->id,
                'showroom_id' => $rescheduled->showroom_id,
                'date' => $rescheduled->date?->format('Y-m-d'),
                'time_slot' => $rescheduled->time_slot,
                'assigned_staff_id' => $rescheduled->assigned_staff_id,
            ],
            action: 'test_drive.rescheduled',
        );

        $this->queueConfirmation($rescheduled, $lockedLead);

        return $rescheduled;
    }

    private function queueConfirmation(TestDrive $drive, Lead $lead): void
    {
        $message = $this->outbound->queueTestDriveConfirmation($lead, $drive);
        $drive->confirmationMessage()->associate($message);
        $drive->save();
    }
}
