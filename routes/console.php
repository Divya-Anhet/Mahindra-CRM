<?php

use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use Illuminate\Support\Facades\Schedule;

Schedule::command('sanctum:prune-expired --hours=24')->daily();

Schedule::call(function (): void {
    $outbound = app(OutboundMessageService::class);
    $outbound->resumeApprovedFirstContacts();
    $outbound->resumeApprovedMessages();
})
    ->name('udo-whatsapp-first-contact')->everyMinute()->withoutOverlapping(5)
    ->when(fn () => app(TemplateRegistry::class)->managesFirstContactApproval());
