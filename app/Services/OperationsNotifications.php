<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Jobs\SendSalespersonPush;
use App\Models\Bonus;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\StaffNotification;
use App\Models\StaffPushDevice;
use App\Models\TestDrive;
use App\Models\User;
use Illuminate\Support\Collection;

class OperationsNotifications
{
    public function leadCaptured(Lead $lead): void
    {
        $recipients = $this->activeAdminIds()->push($lead->salesperson_id);
        foreach ($recipients->filter()->unique() as $userId) {
            $this->write($userId, 'lead_created', 'New lead', "lead_created:{$lead->id}", $lead->id);
        }
    }

    public function testDriveScheduled(Lead $lead, TestDrive $drive): void
    {
        $recipients = $this->activeAdminIds()->push($lead->salesperson_id);
        if (config('udo.showroom_staff_enabled') && $drive->showroom_id !== null) {
            $recipients = $recipients->merge(User::where('role', StaffRole::ShowroomStaff)
                ->where('showroom_id', $drive->showroom_id)->where('active', true)->pluck('id'));
        }
        foreach ($recipients->filter()->unique() as $userId) {
            $this->write($userId, 'test_drive_scheduled', 'Test drive booked', "test_drive_scheduled:{$drive->id}", $lead->id, $drive->id);
        }
    }

    public function bonusCreated(Bonus $bonus): void
    {
        $this->activeAdminIds()->each(
            fn (int $id) => $this->write($id, 'bonus_pending', 'Referral bonus awaiting review', "bonus_pending:{$bonus->id}", $bonus->referrer_lead_id)
        );
    }

    public function financeRecipient(): ?User
    {
        $id = filter_var(config('udo.finance_recipient_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return null;
        }

        return User::where('active', true)
            ->whereIn('role', [StaffRole::Salesperson, StaffRole::Admin])
            ->find($id);
    }

    public function followUpRecipient(Lead $lead): ?int
    {
        $owner = $lead->salesperson()->first();
        if ($owner?->active && $owner->role === StaffRole::Salesperson) {
            return $owner->id;
        }

        // A Sales callback contact does not have access to another salesperson's lead.
        $manager = $owner?->manager()->where('active', true)
            ->whereIn('role', [StaffRole::Manager, StaffRole::Admin])->first();

        return $manager?->id ?? User::where('active', true)->where('role', StaffRole::Admin)
            ->whereKey((int) config('udo.follow_up_automation.manager_id'))->value('id');
    }

    public function whatsappFollowUp(Lead $lead, string $purpose, int $journeyScope, ?int $recipientId): void
    {
        $subject = match ($purpose) {
            'purchase_interest' => 'Purchase follow-up requested',
            'test_drive_response' => 'Test drive requested',
            'finance_assistance' => 'Finance follow-up requested',
        };
        $key = "whatsapp_follow_up:{$purpose}:{$lead->id}";
        $this->notifyFollowUp($lead, $recipientId, 'whatsapp_follow_up', $subject, $journeyScope === 0 ? $key : "{$key}:{$journeyScope}");
    }

    public function notifyFollowUp(Lead $lead, ?int $recipient, string $type, string $subject, string $key): void
    {
        if ($recipient !== null && User::whereKey($recipient)->where('active', true)->exists()) {
            $this->write($recipient, $type, $subject, $key, $lead->id);

            return;
        }

        // Unassigned WhatsApp tasks remain actionable in the administrator's pending list.
        $this->activeAdminIds()->each(fn (int $admin) => $this->write(
            $admin, $type, $subject.' (unassigned)', $key, $lead->id,
        ));
    }

    public function lowTestDriveRating(Lead $lead, TestDrive $drive, bool $lowRating = true): void
    {
        $recipients = $this->activeAdminIds();
        $managerId = $this->linkedManagerId($lead);
        if ($managerId !== null) {
            $recipients = $recipients->push($managerId);
        }

        foreach ($recipients->filter()->unique() as $id) {
            $subject = $lowRating ? 'Low test drive rating' : 'Negative test-drive feedback';
            $this->write($id, 'low_test_drive_rating', $subject, "low_test_drive_rating:{$drive->id}", $lead->id, $drive->id);
        }
    }

    private function linkedManagerId(Lead $lead): ?int
    {
        return $lead->salesperson()->first()?->manager()->where('active', true)
            ->whereIn('role', [StaffRole::Manager, StaffRole::Admin])->value('id');
    }

    public function feedbackAlert(Lead $lead, TestDrive $drive): void
    {
        $manager = $this->linkedManagerId($lead);
        $admins = $this->activeAdminIds();
        $taskManager = FollowUpTask::where('lead_id', $lead->id)->where('test_drive_id', $drive->id)
            ->whereNotNull('manager_id')->latest('id')->value('manager_id');
        $fallback = filter_var(config('udo.feedback_manager_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        // Only the current team manager and active admins may open this lead.
        $recipients = $admins->filter(fn (int $id) => $id === $taskManager);
        if ($manager !== null) {
            $recipients->push($manager);
        }
        if ($recipients->isEmpty()) {
            $recipients = $admins->containsStrict($fallback) ? collect([$fallback]) : $admins;
        }
        foreach ($recipients->unique() as $id) {
            $this->customerResponse($lead, $id, 'test_drive_feedback_alert', 'Test-drive feedback needs review', 'drive:'.$drive->id, $drive->id);
        }
    }

    public function customerResponse(Lead $lead, ?int $recipient, string $type, string $subject, string $key, ?int $driveId = null): void
    {
        if ($recipient !== null && User::whereKey($recipient)->where('active', true)->exists()) {
            $this->write($recipient, $type, $subject, "{$type}:{$key}", $lead->id, $driveId);
        }
    }

    public function followUp(FollowUpTask $task, int $recipient, string $type, string $subject, ?string $occurrence = null): void
    {
        $key = "{$type}:{$task->id}".($occurrence === null ? '' : ':'.$occurrence);
        $this->write($recipient, $type, $subject, $key, $task->lead_id, $task->test_drive_id);
    }

    public function salesCallback(Lead $lead, User $recipient, string $key): void
    {
        StaffNotification::firstOrCreate(['user_id' => $recipient->id, 'event_key' => 'chat_sales:'.$key], [
            'type' => 'chat_sales', 'subject' => 'Customer asked to speak to Sales', 'lead_id' => $lead->id,
            // Only the owner can open the lead. Give the configured backup just the callback number.
            'callback_phone' => $recipient->id === $lead->salesperson_id ? null : $lead->wa_number,
        ]);
    }

    public function serviceCallback(User $assignee, string $channel, string $eventKey, string $phone, ?Lead $lead = null): bool
    {
        if (! $assignee->active) {
            return false;
        }

        $subject = $channel === 'whatsapp'
            ? 'Service callback requested via WhatsApp'
            : 'Service callback requested via website';

        return StaffNotification::firstOrCreate(['user_id' => $assignee->id, 'event_key' => $eventKey], [
            'type' => 'service_callback', 'subject' => $subject, 'lead_id' => $lead?->id, 'callback_phone' => $phone,
        ])->wasRecentlyCreated;
    }

    /** @return Collection<int, int> */
    private function activeAdminIds(): Collection
    {
        return User::where('role', StaffRole::Admin)->where('active', true)->pluck('id');
    }

    private function write(int $userId, string $type, string $subject, string $key, ?int $leadId = null, ?int $driveId = null): void
    {
        if ($driveId !== null && in_array($type, ['low_test_drive_rating', 'test_drive_feedback_alert'], true)) {
            $alreadyAlerted = StaffNotification::where('user_id', $userId)
                ->where(fn ($query) => $query
                    ->where(fn ($byDrive) => $byDrive->where('test_drive_id', $driveId)
                        ->whereIn('type', ['low_test_drive_rating', 'test_drive_feedback_alert']))
                    ->orWhereIn('event_key', ["low_test_drive_rating:{$driveId}", "test_drive_feedback_alert:drive:{$driveId}"]))
                ->exists();
            if ($alreadyAlerted) {
                return;
            }
        }

        $notification = StaffNotification::firstOrCreate(['user_id' => $userId, 'event_key' => $key], [
            'type' => $type, 'subject' => $subject, 'lead_id' => $leadId, 'test_drive_id' => $driveId,
        ]);

        if ($notification->wasRecentlyCreated && config('services.fcm.enabled')
            && in_array($type, ['lead_created', 'test_drive_scheduled'], true)) {
            StaffPushDevice::forSalesperson($userId)->pluck('id')->each(
                fn (int $deviceId) => SendSalespersonPush::dispatch($notification->id, $deviceId)->afterCommit()
            );
        }
    }
}
