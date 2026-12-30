<?php

namespace App\Services;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\Suppression;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\WhatsAppFollowUpTask;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FollowUpTasks
{
    public function __construct(private readonly OperationsNotifications $notifications) {}

    public function assign(Lead $lead, User $actor, array $input): FollowUpTask
    {
        return DB::transaction(function () use ($lead, $actor, $input): FollowUpTask {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            if ($actor->role === StaffRole::Manager) {
                abort_unless($locked->salesperson?->manager_id === $actor->id, 404);
                if (isset($input['manager_id']) && (int) $input['manager_id'] !== $actor->id) {
                    throw ValidationException::withMessages(['manager_id' => 'Managers can assign escalations only to themselves.']);
                }
                $input['manager_id'] ??= $actor->id;
            }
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

            $assignee = match ($trigger) {
                FollowUpTrigger::Finance => $this->notifications->financeRecipient(),
                FollowUpTrigger::Exchange => User::where('active', true)
                    ->whereIn('role', [StaffRole::Salesperson, StaffRole::Admin])
                    ->find((int) config('udo.follow_up_automation.exchange_recipient_id')),
                default => User::where('active', true)
                    ->whereIn('role', [StaffRole::Salesperson, StaffRole::Admin])
                    ->find((int) $locked->salesperson_id),
            };
            if ($assignee === null || $this->handledByWhatsAppTask($locked, $trigger, $assignee->id)) {
                return;
            }

            $managerId = $this->resolveManagerId($assignee);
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

    /** A customer who asks again while a request is open keeps the same task. */
    public function requestFromCustomer(Lead $lead, ?User $fallbackAssignee = null, ?string $salesCallbackKey = null): ?FollowUpTask
    {
        return DB::transaction(function () use ($lead, $fallbackAssignee, $salesCallbackKey): ?FollowUpTask {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            if ($locked->anonymized_at !== null || $locked->status === LeadStatus::Lost
                || ($locked->wa_number !== null && Suppression::active()
                    ->where('number_hash', MobileNumber::hashForSuppression($locked->wa_number))->exists())) {
                return null;
            }

            $assignee = $this->resolveCustomerRequestAssignee($locked, $fallbackAssignee);
            if ($assignee === null) {
                return null;
            }
            $task = $locked->followUpTasks()->open()->customerRequests()->lockForUpdate()->first();
            if ($task === null) {
                $minutes = app(TargetRules::class)->value('follow_up_due_minutes');
                $task = $locked->followUpTasks()->create([
                    'automation_key' => 'customer_request:'.Str::ulid(),
                    'salesperson_id' => $assignee->id,
                    'manager_id' => $this->resolveManagerId($assignee),
                    'subject' => 'Customer asked for a follow-up',
                    'status' => 'pending',
                    'due_at' => $minutes === null
                        ? CarbonImmutable::now((string) config('udo.display_timezone', 'Asia/Kolkata'))->endOfDay()->utc()
                        : now('UTC')->addMinutes((int) $minutes),
                ]);
                AuditLog::record(null, $task, null, $this->state($task), action: 'follow_up.customer_requested');
            } else {
                $this->reassignCustomerRequest($task, $assignee, notify: $salesCallbackKey === null);
            }

            if ($salesCallbackKey !== null) {
                $this->notifications->salesCallback($locked, $assignee, $salesCallbackKey);
            }

            return $task;
        }, 3);
    }

    /** Called inside the allocation transaction while the lead row is locked. */
    public function reassignOpenCustomerRequests(Lead $lead, User $salesperson, User $actor): void
    {
        if ($lead->status === LeadStatus::Lost) {
            return;
        }

        $tasks = $lead->followUpTasks()->open()->customerRequests()->where('salesperson_id', '!=', $salesperson->id)
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($tasks as $task) {
            $this->reassignCustomerRequest($task, $salesperson, $actor);
        }
    }

    private function reassignCustomerRequest(FollowUpTask $task, User $salesperson, ?User $actor = null, bool $notify = true): void
    {
        if ($task->salesperson_id === $salesperson->id) {
            return;
        }

        $before = $this->state($task);
        $task->update([
            'salesperson_id' => $salesperson->id,
            'manager_id' => $this->resolveManagerId($salesperson),
            'reminded_at' => null,
            'escalated_at' => null,
            'escalation_trigger' => null,
        ]);
        AuditLog::record($actor, $task, $before, $this->state($task), action: 'follow_up.reassigned');
        if ($notify) {
            $this->notifications->followUp($task, $salesperson->id, 'task_assigned', 'Follow-up task reassigned', (string) Str::ulid());
        }
    }

    private function resolveCustomerRequestAssignee(Lead $lead, ?User $fallbackAssignee): ?User
    {
        $activeSalesperson = fn (?int $id): ?User => $id === null
            ? null
            : User::where('active', true)->where('role', StaffRole::Salesperson)->find($id);

        // Read the current owner even when the caller's transaction already has a MySQL snapshot.
        $customer = $lead->customer()->whereNull('anonymized_at')->sharedLock()->first(['salesperson_id']);

        return $activeSalesperson($customer?->salesperson_id)
            ?? $activeSalesperson($lead->salesperson_id)
            ?? ($fallbackAssignee !== null ? $activeSalesperson($fallbackAssignee->id) : null)
            ?? app(ChatbotFlowService::class)->salesAssignee();
    }

    public function linkWhatsAppTask(WhatsAppFollowUpTask $entry, Lead $lead, ?TestDrive $drive = null): ?FollowUpTask
    {
        if ($entry->assigned_staff_id === null) {
            return null;
        }
        $trigger = match ($entry->purpose) {
            'purchase_interest' => FollowUpTrigger::PurchaseInterest,
            'test_drive_response' => FollowUpTrigger::TestDriveRequested,
            'finance_assistance' => FollowUpTrigger::Finance,
            default => null,
        };
        if ($trigger === null) {
            return null;
        }
        $linked = $entry->followUpTask()->first();
        if ($linked !== null) {
            return $linked;
        }
        $existing = $entry->journey_scope === 0 && ($trigger !== FollowUpTrigger::TestDriveRequested || $drive !== null)
            ? $lead->followUpTasks()->whereNull('whatsapp_follow_up_task_id')->where('salesperson_id', $entry->assigned_staff_id)
                ->where('automation_key', $trigger->value.($drive === null ? '' : ':'.$drive->id))->first()
            : null;
        if ($existing !== null) {
            $existing->update(['whatsapp_follow_up_task_id' => $entry->id]);
            if ($entry->status === 'completed' && $existing->status !== 'completed') {
                $existing->update(['status' => 'completed', 'completed_at' => $entry->updated_at]);
            } elseif ($existing->status === 'completed' && $entry->status !== 'completed') {
                $entry->update(['status' => 'completed']);
            }

            return $existing;
        }
        $minutes = filter_var(config("udo.follow_up_automation.minutes.{$trigger->value}"), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 525600]]);

        return $lead->followUpTasks()->create([
            'whatsapp_follow_up_task_id' => $entry->id,
            'salesperson_id' => $entry->assigned_staff_id,
            'manager_id' => $this->resolveManagerId($lead->salesperson ?? $entry->assignedStaff),
            'test_drive_id' => $drive?->id,
            'subject' => $entry->purposeLabel(),
            'status' => $entry->status,
            'due_at' => $minutes === false ? null : $entry->created_at?->copy()->addMinutes($minutes),
            'completed_at' => $entry->status === 'completed' ? $entry->updated_at : null,
        ]);
    }

    public function update(FollowUpTask $task, User $actor, array $input): FollowUpTask
    {
        return DB::transaction(function () use ($task, $actor, $input): FollowUpTask {
            Lead::lockForUpdate()->findOrFail($task->lead_id);
            $locked = FollowUpTask::visibleTo($actor)->lockForUpdate()->findOrFail($task->id);
            abort_if($locked->lead->anonymized_at !== null, 409);
            $remarks = isset($input['remarks']) ? trim((string) $input['remarks']) : '';
            if ($locked->isCustomerRequest() && ($input['status'] === 'completed' || $locked->status === 'completed')) {
                abort_unless($locked->canRecordCustomerOutcome($actor), 403);
                if ($input['status'] === 'completed' && $remarks === '') {
                    throw ValidationException::withMessages([
                        'remarks' => 'Record the follow-up outcome before closing this task.',
                    ]);
                }
            }
            $before = $this->state($locked);
            $locked->status = $input['status'];
            $locked->remarks = $remarks === '' ? null : $remarks;
            if (isset($input['due_at'])) {
                $locked->due_at = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $input['due_at'], 'Asia/Kolkata')->utc();
            }
            $locked->completed_at = $locked->status === 'completed' ? ($locked->completed_at ?? now('UTC')) : null;
            if ($locked->isDirty()) {
                $locked->save();
                if ($locked->whatsapp_follow_up_task_id !== null) {
                    WhatsAppFollowUpTask::whereKey($locked->whatsapp_follow_up_task_id)->update([
                        'status' => $locked->status === 'completed' ? 'completed' : 'pending',
                    ]);
                }
                AuditLog::record($actor, $locked, $before, $this->state($locked), action: 'follow_up.updated');
            }
            if (($input['escalate'] ?? false) && ($locked->status === 'completed' || ! $this->escalate($locked, $actor))) {
                throw ValidationException::withMessages(['escalate' => 'Escalation requires an open task and an active escalation recipient.']);
            }

            return $locked;
        }, 3);
    }

    public function attachWhatsAppTestDrive(Lead $lead, TestDrive $drive): void
    {
        $scope = $lead->consents()->where('channel', 'staging_reenrollment')->whereNull('withdrawn_at')->max('id') ?? 0;
        $entry = WhatsAppFollowUpTask::where('lead_id', $lead->id)->where('purpose', 'test_drive_response')
            ->where('journey_scope', $scope)->first();
        $entry?->followUpTask()->whereNull('test_drive_id')->update(['test_drive_id' => $drive->id]);
    }

    public function sendDueAlerts(int $dayOneMinutes, int $dayTwoMinutes): void
    {
        FollowUpTask::open()->where('due_at', '<=', now('UTC')->subMinutes($dayOneMinutes))
            ->whereHas('lead', fn ($query) => $query->whereNull('anonymized_at'))
            ->where(fn ($query) => $query->whereNull('reminded_at')->orWhere(fn ($escalations) => $escalations
                ->whereNull('escalated_at')->where('due_at', '<=', now('UTC')->subMinutes($dayTwoMinutes))))
            ->eachById(function (FollowUpTask $task) use ($dayOneMinutes, $dayTwoMinutes): void {
                DB::transaction(function () use ($task, $dayOneMinutes, $dayTwoMinutes): void {
                    $lead = Lead::lockForUpdate()->find($task->lead_id);
                    $locked = FollowUpTask::open()->lockForUpdate()->find($task->id);
                    if ($locked === null || $locked->due_at === null || $lead === null || $lead->anonymized_at !== null) {
                        return;
                    }
                    if ($locked->whatsapp_follow_up_task_id !== null && $locked->salesperson_id !== $lead->salesperson_id
                        && $this->notifications->followUpRecipient($lead) !== $locked->salesperson_id
                        && ($locked->whatsappFollowUpTask?->purpose !== 'finance_assistance'
                            || $this->notifications->financeRecipient()?->id !== $locked->salesperson_id)) {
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
        $manager = $this->escalationRecipients(new Collection([$task]))[$task->id] ?? null;
        if ($manager === null) {
            return false;
        }

        $task->update([
            'manager_id' => $manager->id,
            'escalated_at' => now('UTC'),
            'escalation_trigger' => $actor === null ? 'd2' : 'manual',
        ]);
        $this->notifications->followUp($task, $manager->id, 'task_escalated', 'Salesperson follow-up escalated');
        AuditLog::record($actor, $task, null, $this->state($task), action: 'follow_up.escalated');

        return true;
    }

    /**
     * @param  Collection<int, FollowUpTask>  $tasks
     * @return array<int, User|null>
     */
    public function escalationRecipients(Collection $tasks): array
    {
        $eligibleTasks = $tasks->whereNull('escalated_at');
        if ($eligibleTasks->isEmpty()) {
            return [];
        }

        $eligibleTasks->loadMissing(['salesperson', 'lead.salesperson']);
        $fallbackId = (int) config('udo.follow_up_automation.manager_id');
        $explicitIds = $eligibleTasks->mapWithKeys(fn (FollowUpTask $task) => [
            $task->id => $task->whatsapp_follow_up_task_id === null ? $task->manager_id : null,
        ]);
        $assignedIds = $eligibleTasks->mapWithKeys(fn (FollowUpTask $task) => [
            $task->id => ($task->whatsapp_follow_up_task_id === null ? $task->salesperson : $task->lead->salesperson)?->manager_id,
        ]);
        $ids = collect([$fallbackId])->merge($explicitIds->values())->merge($assignedIds->values())->filter()->unique();
        $managers = User::where('active', true)->whereIn('role', [StaffRole::Manager, StaffRole::Admin])
            ->whereKey($ids->all())->get(['id', 'name'])->keyBy('id');

        return $eligibleTasks->mapWithKeys(function (FollowUpTask $task) use ($explicitIds, $assignedIds, $managers, $fallbackId): array {
            $manager = $managers->get($explicitIds[$task->id])
                ?? $managers->get($assignedIds[$task->id])
                ?? $managers->get($fallbackId);

            return [$task->id => $manager];
        })->all();
    }

    private function resolveManagerId(?User $salesperson): ?int
    {
        $assignedManagerId = $salesperson?->manager_id;
        if ($assignedManagerId !== null) {
            $assigned = User::where('active', true)
                ->whereIn('role', [StaffRole::Manager, StaffRole::Admin])
                ->whereKey($assignedManagerId)
                ->value('id');
            if ($assigned !== null) {
                return (int) $assigned;
            }
        }

        $fallbackId = (int) config('udo.follow_up_automation.manager_id');

        return $fallbackId > 0
            ? User::where('active', true)->whereIn('role', [StaffRole::Manager, StaffRole::Admin])->whereKey($fallbackId)->value('id')
            : null;
    }

    public function completeWhatsAppTask(int $taskId, User $actor, bool $allowAdmin = false): WhatsAppFollowUpTask
    {
        return DB::transaction(function () use ($taskId, $actor, $allowAdmin): WhatsAppFollowUpTask {
            $entry = WhatsAppFollowUpTask::findOrFail($taskId);
            $lead = Lead::lockForUpdate()->findOrFail($entry->lead_id);
            $entry = WhatsAppFollowUpTask::lockForUpdate()->findOrFail($taskId);
            $isOwner = $entry->assigned_staff_id === $actor->id && $lead->salesperson_id === $actor->id;
            $isFinanceAssignee = $entry->purpose === 'finance_assistance'
                && $entry->assigned_staff_id === $actor->id
                && $this->notifications->financeRecipient()?->id === $actor->id;
            $isAdmin = $allowAdmin && $actor->can('view-all-leads-reports');
            $isManager = $allowAdmin && $actor->role === StaffRole::Manager && $lead->salesperson?->manager_id === $actor->id;

            if ($allowAdmin) {
                abort_unless($isAdmin || $isManager || $isOwner || $isFinanceAssignee, 404);
                abort_if($lead->anonymized_at !== null, 409);
            } else {
                abort_unless(($isOwner || $isFinanceAssignee) && $lead->anonymized_at === null, 404);
            }

            if ($entry->status !== 'completed') {
                $task = $this->linkWhatsAppTask($entry, $lead);
                if ($task !== null && $task->status !== 'completed') {
                    $this->update($task, $actor, ['status' => 'completed', 'remarks' => $task->remarks]);
                }
                $entry->update(['status' => 'completed']);
                AuditLog::record($actor, $entry, ['status' => 'pending'], ['status' => 'completed'], action: 'follow_up.completed');
            }

            return $entry;
        }, 3);
    }

    private function handledByWhatsAppTask(Lead $locked, FollowUpTrigger $trigger, int $assigneeId): bool
    {
        $purpose = match ($trigger) {
            FollowUpTrigger::PurchaseInterest => 'purchase_interest',
            FollowUpTrigger::TestDriveRequested => 'test_drive_response',
            FollowUpTrigger::Finance => 'finance_assistance',
            default => null,
        };
        if ($purpose === null) {
            return false;
        }
        $scope = $locked->consents()
            ->where('channel', 'staging_reenrollment')
            ->whereNull('withdrawn_at')
            ->max('id') ?? 0;

        return WhatsAppFollowUpTask::where('lead_id', $locked->id)
            ->where('purpose', $purpose)
            ->where('journey_scope', $scope)
            ->when($trigger === FollowUpTrigger::Finance, fn ($query) => $query->where('assigned_staff_id', $assigneeId))
            ->exists();
    }

    private function state(FollowUpTask $task): array
    {
        return [...$task->only(['lead_id', 'salesperson_id', 'manager_id', 'test_drive_id', 'status',
            'due_at', 'completed_at', 'reminded_at', 'escalated_at', 'escalation_trigger', 'automation_key']), 'has_remarks' => filled($task->remarks)];
    }
}
