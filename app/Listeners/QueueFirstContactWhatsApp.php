<?php

namespace App\Listeners;

use App\Events\LeadCaptured;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;

class QueueFirstContactWhatsApp
{
    public function __construct(
        private readonly OutboundMessageService $outbound,
        private readonly TemplateRegistry $templates,
    ) {}

    public function handle(LeadCaptured $event): void
    {
        $lead = $event->lead;
        if ($this->outbound->queueFirstContact($lead) !== null || ! $this->templates->managesFirstContactApproval()) {
            return;
        }

        // On a cold cache, check Meta after the response and outside the lead lock.
        // The scheduler still handles pending reviews and interrupted requests.
        defer(function () use ($lead): void {
            $template = $this->templates->resolve(
                $lead->referrer_lead_id === null ? TemplateRegistry::FIRST_CONTACT : TemplateRegistry::FIRST_CONTACT_REFERRAL,
                $lead->language,
            );
            if ($template !== null && $this->templates->templateApproved($template, checkOnCacheMiss: true)) {
                $this->outbound->queueFirstContact($lead);
            }
        }, 'udo-first-contact:'.$lead->id);
    }
}
