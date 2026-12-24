<?php

use App\Services\FollowUpTasks;
use App\Services\HistoricalSalesAttribution;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\DeliveryStatuses;
use App\Services\WhatsAppJourney;
use App\Support\WhatsAppJourneySchema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('sanctum:prune-expired --hours=24')->daily();

$dayOne = filter_var(config('udo.follow_up_d1_minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$dayTwo = filter_var(config('udo.follow_up_d2_minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($dayOne !== false && $dayTwo !== false && $dayTwo > $dayOne) {
    Schedule::call(fn () => app(FollowUpTasks::class)->sendDueAlerts($dayOne, $dayTwo))
        ->name('udo-follow-up-escalations')->everyMinute()->withoutOverlapping(5);
}

Artisan::command('udo:preflight-whatsapp-rollback', function (): int {
    $blockers = WhatsAppJourneySchema::rollbackBlockers();
    if ($blockers !== []) {
        $this->error('WhatsApp journey history blocks schema rollback.');
        foreach ($blockers as $location) {
            $this->line($location);
        }

        return 1;
    }

    $this->info('No WhatsApp journey history was found in the rollback scope.');

    return 0;
})->purpose('Check all four WhatsApp journey migrations for historical data before schema rollback');

Artisan::command('udo:audit-sales-attribution', function (HistoricalSalesAttribution $attribution): int {
    $ambiguous = $attribution->ambiguousRecords();
    if ($ambiguous === []) {
        $this->info('No ambiguous historical booking or retail attribution records found.');

        return 0;
    }

    $this->warn(count($ambiguous).' ambiguous historical sales attribution record(s) found:');
    foreach ($ambiguous as $item) {
        $this->line(sprintf(
            '[%s #%d] lead #%d at %s — %s',
            $item['record_type'],
            $item['record_id'],
            $item['lead_id'],
            $item['event_at'],
            $item['reason'],
        ));
    }

    return 1;
})->purpose('Report historical bookings or retails whose responsible salesperson cannot be unambiguously reconstructed');

Schedule::call(fn () => app(OutboundMessageService::class)->resumeMissingCatalogues())
    ->name('udo-whatsapp-catalogues')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => app(DeliveryStatuses::class)->reconcilePending())
    ->name('udo-whatsapp-receipts')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    $outbound = app(OutboundMessageService::class);
    $outbound->resumeCommercialMessages();
    // The approval poller handles these when it runs the documented journey.
    if (! config('udo.whatsapp_documented_journey') || ! app(TemplateRegistry::class)->managesFirstContactApproval()) {
        $outbound->resumePurchaseAcknowledgements();
    }
})
    ->name('udo-whatsapp-commercial-mappings')->everyMinute()->withoutOverlapping();

Schedule::call(function (): void {
    $outbound = app(OutboundMessageService::class);
    $outbound->resumeApprovedFirstContacts();
    $outbound->resumeApprovedMessages();
    if (config('udo.whatsapp_documented_journey')) {
        app(WhatsAppJourney::class)->resumeMappedPrompts(app(TemplateRegistry::class));
    }
})
    ->name('udo-whatsapp-first-contact')->everyMinute()->withoutOverlapping(5)
    ->when(fn () => app(TemplateRegistry::class)->managesFirstContactApproval());
