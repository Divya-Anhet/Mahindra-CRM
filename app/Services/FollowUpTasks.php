<?php

namespace App\Services;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\TestDrive;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FollowUpTasks
{
    public function __construct(private readonly OperationsNotifications $notifications) {}

    public function assign(Lead $lead, User $actor, array $input): FollowUpTask
    {
        return DB::transaction(function () use ($lead, $actor, $input): FollowUpTask {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            abort_if($locked->anonymized_at !== null, 409);
            if ($locked->salesperson_id === null || ! $locked->salesperson?->active) {
                throw ValidationException::withMessages(['subject' => 'This lead needs an active salesperson.']);
            }

            $task = FollowUpTask::create([
                ...$input,
                'due_at' => CarbonImmutable::createFromFormat('Y-m-d\TH:i', $input['due_at'], 'Asia/Kolkata')->utc(),
                'lead_id' => $locked->id,
                'salesperson_id' => $locked->salesperson_id,
                'status' => 'pending',
            ]);
            AuditLog::record($actor, $task, null, $this->state($task), action: 'follow_up.assigned');
            $this->notifications->followUp($task, $task->salesperson_id, 'task_assigned', 'New follow-up task assigned');

            return $task;
        }, 3);
    }

    public function assignForEvent(Lead $lead, FollowUpTrigger $trigger, ?TestDrive $drive = null): void
    {
        $minutes = filter_var(config("udo.follow_up_automation.minutes.{$trigger->value}"), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 525600],
        ]);
        if ($minutes === false) {
            return;
        }

        DB::transaction(function () use ($lead, $trigger, $drive, $minutes): void {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            if ($locked->anonymized_at !== null || $locked->status === LeadStatus::Lost) {
                return;
            }

            $assigneeId = match ($trigger) {
                FollowUpTrigger::Finance => config('udo.finance_recipient_id'),
                FollowUpTrigger::Exchange => config('udo.follow_up_automation.exchange_recipient_id'),
                default => $locked->salesperson_id,
            };
            $assignee = User::where('active', true)->whereIn('role', [StaffRole::Salesperson, StaffRole::Admin])->find((int) $assigneeId);
            if ($assignee === null) {
                return;
            }

            $managerId = User::where('active', true)->where('role', StaffRole::Admin)
                ->whereKey((int) config('udo.follow_up_automation.manager_id'))->value('id');
            $key = $trigger->value.($drive === null ? '' : ':'.$drive->id);
            $task = $locked->followUpTasks()->firstOrCreate(['automation_key' => $key], [
                'salesperson_id' => $assignee->id,
                'manager_id' => $managerId,
                'test_drive_id' => $drive?->id,
                'subject' => $trigger->subject(),
                'status' => 'pending',
                'due_at' => now('UTC')->addMinutes($minutes),
            ]);
            if ($task->wasRecentlyCreated) {
                AuditLog::record(null, $task, null, $this->state($task), action: 'follow_up.auto_assigned');
                $this->notifications->followUp($task, $task->salesperson_id, 'task_assigned', 'New follow-up task assigned');
            }
        }, 3);
    }

    public function update(FollowUpTask $task, User $actor, array $input): FollowUpTask
    {
        return DB::transaction(function () use ($task, $actor, $input): FollowUpTask {
            $locked = FollowUpTask::lockForUpdate()->findOrFail($task->id);
            abort_unless($actor->can('view-all-leads-reports') || $locked->salesperson_id === $actor->id, 404);
            abort_if($locked->lead->anonymized_at !== null, 409);
            $before = $this->state($locked);
            $locked->status = $input['status'];
            $locked->remarks = $input['remarks'] ?? null;
            $locked->completed_at = $locked->status === 'completed' ? ($locked->completed_at ?? now('UTC')) : null;
            if ($locked->isDirty()) {
                $locked->save();
                AuditLog::record($actor, $locked, $before, $this->state($locked), action: 'follow_up.updated');
            }
            if (($input['escalate'] ?? false) && ($locked->status === 'completed' || ! $this->escalate($locked, $actor))) {
                throw ValidationException::withMessages(['escalate' => 'Escalation requires an open task and an active escalation recipient.']);
            }

            return $locked;
        }, 3);
    }

    public function sendDueAlerts(int $dayOneMinutes, int $dayTwoMinutes): void
    {
        FollowUpTask::open()->where('due_at', '<=', now('UTC')->subMinutes($dayOneMinutes))
            ->whereHas('lead', fn ($query) => $query->whereNull('anonymized_at'))
            ->where(fn ($query) => $query->whereNull('reminded_at')->orWhere(fn ($escalations) => $escalations
                ->whereNull('escalated_at')->whereNotNull('manager_id')->where('due_at', '<=', now('UTC')->subMinutes($dayTwoMinutes))))
            ->eachById(function (FollowUpTask $task) use ($dayOneMinutes, $dayTwoMinutes): void {
                DB::transaction(function () use ($task, $dayOneMinutes, $dayTwoMinutes): void {
                    $locked = FollowUpTask::open()->lockForUpdate()->find($task->id);
                    if ($locked === null || $locked->lead->anonymized_at !== null) {
                        return;
                    }
                    $now = now('UTC');
                    if ($locked->reminded_at === null && $locked->due_at->lte($now->copy()->subMinutes($dayOneMinutes))
                        && $locked->salesperson?->active) {
                        $locked->update(['reminded_at' => $now]);
                        $this->notifications->followUp($locked, $locked->salesperson_id, 'task_d1', 'D+1 follow-up is pending');
                        AuditLog::record(null, $locked, null, $this->state($locked), action: 'follow_up.reminded');
                    }
                    if ($locked->due_at->lte($now->copy()->subMinutes($dayTwoMinutes))) {
                        $this->escalate($locked);
                    }
                }, 3);
            });
    }

    private function escalate(FollowUpTask $task, ?User $actor = null): bool
    {
        if ($task->escalated_at !== null) {
            return true;
        }
        if (! $task->manager?->active) {
            return false;
        }

        $task->update(['escalated_at' => now('UTC'), 'escalation_trigger' => $actor === null ? 'd2' : 'manual']);
        $this->notifications->followUp($task, $task->manager_id, 'task_escalated', 'Salesperson follow-up escalated');
        AuditLog::record($actor, $task, null, $this->state($task), action: 'follow_up.escalated');

        return true;
    }

    private function state(FollowUpTask $task): array
    {
        return [...$task->only(['lead_id', 'salesperson_id', 'manager_id', 'test_drive_id', 'status',
            'due_at', 'completed_at', 'reminded_at', 'escalated_at', 'escalation_trigger', 'automation_key']), 'has_remarks' => filled($task->remarks)];
    }
}
