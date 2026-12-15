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

class OperationsNotifications
{
    public function leadCaptured(Lead $lead): void
    {
        if ($lead->salesperson_id !== null) {
            $this->write($lead->salesperson_id, 'lead_created', 'New lead', "lead_created:{$lead->id}", $lead->id);
        }
    }

    public function testDriveScheduled(Lead $lead, TestDrive $drive): void
    {
        $recipients = collect([$lead->salesperson_id]);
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
        User::where('role', StaffRole::Admin)->where('active', true)->pluck('id')->each(
            fn (int $id) => $this->write($id, 'bonus_pending', 'Referral bonus awaiting review', "bonus_pending:{$bonus->id}", $bonus->referrer_lead_id)
        );
    }

    public function customerResponse(Lead $lead, ?int $recipient, string $type, string $subject, string $key): void
    {
        if ($recipient !== null && User::whereKey($recipient)->where('active', true)->exists()) {
            $this->write($recipient, $type, $subject, "{$type}:{$key}", $lead->id);
        }
    }

    public function followUp(FollowUpTask $task, int $recipient, string $type, string $subject): void
    {
        $this->write($recipient, $type, $subject, "{$type}:{$task->id}", $task->lead_id, $task->test_drive_id);
    }

    private function write(int $userId, string $type, string $subject, string $key, int $leadId, ?int $driveId = null): void
    {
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
