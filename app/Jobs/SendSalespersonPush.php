<?php

namespace App\Jobs;

use App\Models\StaffNotification;
use App\Models\StaffPushDevice;
use App\Services\FcmPush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendSalespersonPush implements ShouldQueue
{
    use Queueable;

    public $tries = 3;

    public function __construct(public int $notificationId, public int $deviceId) {}

    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(FcmPush $push): void
    {
        if (! config('services.fcm.enabled')) {
            return;
        }

        $notice = StaffNotification::find($this->notificationId);
        if (! $notice || $notice->read_at !== null || $notice->created_at->lt(now()->subMinutes(15))) {
            return;
        }

        $device = StaffPushDevice::forSalesperson($notice->user_id)->find($this->deviceId);
        if ($device) {
            try {
                $push->send($notice, $device);
            } catch (Throwable $exception) {
                if (config('queue.default') === 'sync') {
                    logger()->warning('fcm.push.unavailable');

                    return;
                }

                throw $exception;
            }
        }
    }
}
