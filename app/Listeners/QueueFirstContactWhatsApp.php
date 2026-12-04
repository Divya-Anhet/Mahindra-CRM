<?php

namespace App\Listeners;

use App\Events\LeadCaptured;
use App\Services\OutboundMessageService;

class QueueFirstContactWhatsApp
{
    public function __construct(private readonly OutboundMessageService $outbound) {}

    public function handle(LeadCaptured $event): void
    {
        $this->outbound->queueFirstContact($event->lead);
    }
}
