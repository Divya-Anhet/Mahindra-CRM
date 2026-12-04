<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Showroom;
use App\Models\TestDrive;
use App\Models\User;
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

            if ($existing !== null) {
                return $existing;
            }

            if ($lockedLead->status === LeadStatus::CatalogSent) {
                $this->stateMachine->transition($lockedLead, LeadStatus::TestDriveRequested);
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

                return $drive;
            } catch (UniqueConstraintViolationException) {
                return TestDrive::where('lead_id', $lockedLead->id)
                    ->whereNull('attendance')
                    ->firstOrFail();
            }
        }, 3);
    }

    public function assignOrConfirm(
        TestDrive $testDrive,
        Showroom $showroom,
        string $date,
        string $timeSlot,
        User $actor,
        ?string $notes = null,
    ): TestDrive {
        if (! $showroom->active) {
            throw ValidationException::withMessages(['showroom_id' => 'Select an active showroom.']);
        }

        $result = DB::transaction(function () use ($testDrive, $showroom, $date, $timeSlot, $actor, $notes): array {
            $lockedDrive = TestDrive::lockForUpdate()->findOrFail($testDrive->id);
            $lockedLead = Lead::lockForUpdate()->findOrFail($lockedDrive->lead_id);

            if ($lockedDrive->attendance === 'attended') {
                throw ValidationException::withMessages(['test_drive' => 'Completed test drives cannot be reassigned.']);
            }

            if ($lockedDrive->attendance === 'no_show') {
                return $this->createRescheduledDrive($lockedDrive, $lockedLead, $showroom, $date, $timeSlot, $actor, $notes);
            }

            $before = [
                'showroom_id' => $lockedDrive->showroom_id,
                'date' => $lockedDrive->date?->format('Y-m-d'),
                'time_slot' => $lockedDrive->time_slot,
                'notes' => $lockedDrive->notes,
            ];

            $lockedDrive->showroom_id = $showroom->id;
            $lockedDrive->date = $date;
            $lockedDrive->time_slot = $timeSlot;
            if ($notes !== null) {
                $lockedDrive->notes = $notes;
            }
            $lockedDrive->save();

            if ($lockedLead->status === LeadStatus::TestDriveRequested) {
                $lockedLead = $this->stateMachine->transition($lockedLead, LeadStatus::TestDriveScheduled, $actor, [
                    'showroom_id' => $showroom->id,
                    'date' => $date,
                    'time_slot' => $timeSlot,
                ]);
            } elseif ($lockedLead->status !== LeadStatus::TestDriveScheduled) {
                throw ValidationException::withMessages([
                    'test_drive' => "Cannot schedule test drive while lead status is {$lockedLead->status->value}.",
                ]);
            }

            AuditLog::record(
                actor: $actor,
                record: $lockedDrive,
                before: $before,
                after: [
                    'showroom_id' => $lockedDrive->showroom_id,
                    'date' => $lockedDrive->date?->format('Y-m-d'),
                    'time_slot' => $lockedDrive->time_slot,
                    'notes' => $lockedDrive->notes,
                ],
                action: 'test_drive.scheduled',
            );

            return ['drive' => $lockedDrive->refresh(), 'lead' => $lockedLead];
        }, 3);

        $this->outbound->queueTestDriveConfirmation($result['lead'], $result['drive']);

        return $result['drive'];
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
            $lockedDrive = TestDrive::lockForUpdate()->findOrFail($testDrive->id);
            $lockedLead = Lead::lockForUpdate()->findOrFail($lockedDrive->lead_id);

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

            return $lockedDrive->refresh();
        }, 3);
    }

    /**
     * @return array{drive: TestDrive, lead: Lead}
     */
    private function createRescheduledDrive(
        TestDrive $previousDrive,
        Lead $lockedLead,
        Showroom $showroom,
        string $date,
        string $timeSlot,
        User $actor,
        ?string $notes,
    ): array {
        if ($lockedLead->status !== LeadStatus::NoShow) {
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
        ]);

        $lockedLead = $this->stateMachine->transition($lockedLead, LeadStatus::TestDriveScheduled, $actor, [
            'rescheduled_from_test_drive_id' => $previousDrive->id,
            'test_drive_id' => $rescheduled->id,
            'showroom_id' => $showroom->id,
            'date' => $date,
            'time_slot' => $timeSlot,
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
            ],
            action: 'test_drive.rescheduled',
        );

        return ['drive' => $rescheduled, 'lead' => $lockedLead];
    }
}
