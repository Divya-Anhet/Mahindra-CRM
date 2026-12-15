<?php

use App\Services\FollowUpTasks;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use Illuminate\Support\Facades\Schedule;

Schedule::command('sanctum:prune-expired --hours=24')->daily();

$dayOne = filter_var(config('udo.follow_up_d1_minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$dayTwo = filter_var(config('udo.follow_up_d2_minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($dayOne !== false && $dayTwo !== false && $dayTwo > $dayOne) {
    Schedule::call(fn () => app(FollowUpTasks::class)->sendDueAlerts($dayOne, $dayTwo))
        ->name('udo-follow-up-escalations')->everyMinute()->withoutOverlapping(5);
}

Schedule::call(function (): void {
    $outbound = app(OutboundMessageService::class);
    $outbound->resumeApprovedFirstContacts();
    $outbound->resumeApprovedMessages();
})
    ->name('udo-whatsapp-first-contact')->everyMinute()->withoutOverlapping(5)
    ->when(fn () => app(TemplateRegistry::class)->managesFirstContactApproval());
