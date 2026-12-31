<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\CatalogAsset;
use App\Models\Consent;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Purchase;
use App\Models\Suppression;
use App\Models\TestDrive;
use App\Models\VehicleModel;
use App\Services\WhatsApp\FaqKnowledge;
use App\Support\MobileNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class OutboundMessageService
{
    public const FAQ_REPLY = 'faq_reply';

    public const COMMERCIAL_MAPPING_PENDING = 'commercial_mapping_pending';

    public function __construct(
        private readonly TemplateRegistry $templates,
        private readonly FaqKnowledge $faqKnowledge,
    ) {}

    public function hasOpenCustomerWindow(Lead $lead): bool
    {
        return MessageLog::where('lead_id', $lead->id)
            ->where('direction', 'in')
            ->where('sent_at', '>', now('UTC')->subHours(24))
            ->where('sent_at', '<=', now('UTC'))
            ->exists();
    }

    public function canSendToLead(Lead $lead): ?string
    {
        return $this->deliveryBlockReason($lead, customerReply: false);
    }

    public function customerReplyBlockReason(Lead $lead): ?string
    {
        return $this->deliveryBlockReason($lead, customerReply: true);
    }

    private function deliveryBlockReason(Lead $lead, bool $customerReply): ?string
    {
        if ($lead->wa_number === null) {
            return 'data_erasure';
        }

        if ($lead->status === LeadStatus::Lost) {
            return 'lead_lost';
        }

        $hasActiveConsent = Consent::where('lead_id', $lead->id)
            ->whereNull('withdrawn_at')
            ->exists();

        // A customer can ask for help without opting into outbound messaging.
        // Never use this exception for a withdrawal or a business-initiated send.
        if (! $hasActiveConsent && (! $customerReply
            || ! in_array($lead->source, ['whatsapp', 'manual', 'website'], true)
            || $lead->consents()->exists())) {
            return 'consent_withdrawn';
        }

        $hash = MobileNumber::hashForSuppression($lead->wa_number);
        if (Suppression::active()->where('number_hash', $hash)->exists()) {
            return 'suppressed';
        }

        return null;
    }

    public function canSendBulk(Lead $lead): bool
    {
        return config('udo.whatsapp_bulk.enabled')
            && $this->canSendToLead($lead) === null
            && $lead->consents()->whereNull('withdrawn_at')->whereIn('purpose', config('udo.whatsapp_bulk.consent_purposes', []))->exists();
    }

    public function canSendFaq(Lead $lead): bool
    {
        return config('udo.faq.enabled')
            && $lead->language === 'en'
            && in_array($lead->status, [
                LeadStatus::CatalogSent,
                LeadStatus::TestDriveRequested,
                LeadStatus::TestDriveScheduled,
            ], true)
            && $this->canSendToLead($lead) === null
            && $this->hasOpenCustomerWindow($lead);
    }

    public function queueFaq(Lead $lead, string $providerMessageId, string $question): bool
    {
        if (! $this->canSendFaq($lead)) {
            return false;
        }

        $match = $this->faqKnowledge->match($question);
        if ($match === null) {
            return false;
        }

        $log = MessageLog::create([
            'lead_id' => $lead->id,
            'direction' => 'out',
            'template_name' => self::FAQ_REPLY,
            'message_type' => 'session_faq',
            'status' => 'queued',
            'payload_redacted' => [
                'faq_match' => $match,
                'timing' => ['queued_at_ms' => (int) round(microtime(true) * 1000)],
            ],
            'transition_key' => 'faq:'.hash('sha256', $providerMessageId),
        ]);

        SendWhatsAppMessageJob::dispatch($log->id)->afterCommit();

        return true;
    }

    public function queueFirstContact(Lead $lead): ?MessageLog
    {
        if (! $this->templates->managesFirstContactApproval()) {
            return $this->createFirstContact($lead);
        }

        return DB::transaction(function () use ($lead): ?MessageLog {
            $lead = Lead::lockForUpdate()->findOrFail($lead->id);
            if (($lead->qr_code_id === null && $lead->referrer_lead_id === null)
                || ! in_array($lead->status, [LeadStatus::New, LeadStatus::WhatsappSent], true)) {
                return null;
            }

            $previous = $lead->messageLogs()->where('direction', 'out')
                ->where('transition_key', "lead_captured:{$lead->id}")
                ->where(fn ($query) => $query->where('status', 'queued')->orWhere('error_code', MessageLog::OUTCOME_UNKNOWN)
                    ->orWhere('provider_id', 'not like', 'wamid.fake.%'))
                ->first();
            if ($previous !== null) {
                return $previous;
            }

            if ($this->hasOpenCustomerWindow($lead)) {
                $session = ['name' => TemplateRegistry::FIRST_CONTACT_SESSION, 'language' => $lead->language];
                $message = $this->createFirstContact($lead, $session);
                if ($message === null || $message->error_code !== 'window_closed') {
                    return $message;
                }
            }

            $template = $this->templates->resolve(
                $lead->referrer_lead_id === null ? TemplateRegistry::FIRST_CONTACT : TemplateRegistry::FIRST_CONTACT_REFERRAL,
                $lead->language,
            );

            return $template !== null && $this->templates->templateApproved($template)
                ? $this->createFirstContact($lead, $template)
                : null;
        }, 3);
    }

    public function resumeApprovedFirstContacts(): void
    {
        foreach ([TemplateRegistry::FIRST_CONTACT => 'qr_code_id', TemplateRegistry::FIRST_CONTACT_REFERRAL => 'referrer_lead_id'] as $name => $source) {
            $languages = Lead::whereNotNull($source)->where('status', LeadStatus::New)
                ->whereHas('consents', fn ($query) => $query->whereNull('withdrawn_at'))
                ->distinct()->pluck('language');
            foreach ($languages as $language) {
                $template = $this->templates->resolve($name, $language);
                if ($template === null) {
                    continue;
                }
                $eligible = Lead::whereNotNull($source)->where('status', LeadStatus::New)->where('language', $language)
                    ->whereHas('consents', fn ($query) => $query->whereNull('withdrawn_at'))
                    ->whereDoesntHave('messageLogs', fn ($query) => $query->where('direction', 'out')
                        ->where('template_name', $template['name'])->whereNotNull('transition_key'));
                if (! (clone $eligible)->exists() || ! $this->templates->templateApproved($template, refresh: true)) {
                    continue;
                }
                $eligible->eachById(fn (Lead $lead) => $this->queueFirstContact($lead));
            }
        }
    }

    public function resumeApprovedMessages(): void
    {
        $approvals = [];
        MessageLog::where('direction', 'out')->where('status', 'queued')->whereNull('provider_id')
            ->where('error_code', TemplateRegistry::APPROVAL_PENDING)
            ->whereNotNull('template_name')->with('lead')->eachById(function (MessageLog $log) use (&$approvals): void {
                $isBulk = data_get($log->payload_redacted, 'logical_template') === 'bulk_campaign'
                    || $log->message_type === 'campaign_session';
                $blockedReason = $this->canSendToLead($log->lead);
                if ($blockedReason === null && $isBulk && ! $this->canSendBulk($log->lead)) {
                    $blockedReason = 'bulk_not_eligible';
                }
                if ($blockedReason !== null) {
                    MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')
                        ->where('error_code', TemplateRegistry::APPROVAL_PENDING)
                        ->update([
                            'status' => 'failed',
                            'error_code' => $blockedReason,
                            'error' => "Send blocked before approval: {$blockedReason}.",
                        ]);

                    return;
                }

                $language = (string) ($log->payload_redacted['language'] ?? $log->lead->language);
                $key = $log->template_name.':'.$language;
                $canUseSession = ($log->payload_redacted['allow_session'] ?? false) && $this->hasOpenCustomerWindow($log->lead);
                if (! $canUseSession && ! ($approvals[$key] ??= $this->templates->templateApproved([
                    'name' => $log->template_name, 'language' => $language,
                ], refresh: true))) {
                    return;
                }

                DB::transaction(function () use ($log, $isBulk): void {
                    $resumed = MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')
                        ->where('error_code', TemplateRegistry::APPROVAL_PENDING)
                        ->update(['error_code' => null, 'error' => null]);
                    if ($resumed === 1) {
                        SendWhatsAppMessageJob::dispatch($log->id, isBulkCampaign: $isBulk)->afterCommit();
                    }
                }, 3);
            });
    }

    public function resumeCommercialMessages(): void
    {
        MessageLog::where('direction', 'out')->where('status', 'queued')->whereNull('provider_id')
            ->where('error_code', self::COMMERCIAL_MAPPING_PENDING)->with('lead')
            ->eachById(function (MessageLog $log): void {
                $lead = $log->lead;
                $payload = $log->payload_redacted;
                $logical = $payload['logical_template'];
                $pending = MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')
                    ->where('error_code', self::COMMERCIAL_MAPPING_PENDING);
                if ($this->canSendToLead($lead) !== null
                    || ! $lead->consents()->whereKey($payload['consent_id'])->whereNull('withdrawn_at')->exists()) {
                    $pending->update(['status' => 'failed', 'error_code' => 'commercial_consent_ended']);

                    return;
                }
                $candidates = in_array($logical, [TemplateRegistry::PURCHASE_UPDATE, 'vehicle_purchased'], true)
                    ? [TemplateRegistry::PURCHASE_UPDATE, 'vehicle_purchased'] : [$logical];
                foreach ($candidates as $candidate) {
                    if (! $this->commercialEnabled($candidate)
                        || ($template = $this->templates->resolve($candidate, $lead->language)) === null) {
                        continue;
                    }
                    DB::transaction(function () use ($pending, $log, $template, $payload, $candidate): void {
                        $updated = $pending->update([
                            'template_name' => $template['name'],
                            'payload_redacted' => json_encode([...$payload, 'language' => $template['language'], 'logical_template' => $candidate], JSON_THROW_ON_ERROR),
                            'error_code' => null,
                            'error' => null,
                        ]);
                        if ($updated === 1) {
                            SendWhatsAppMessageJob::dispatch($log->id)->afterCommit();
                        }
                    }, 3);

                    return;
                }
            });
    }

    public function commercialEnabled(string $logical): bool
    {
        return (bool) config($logical === TemplateRegistry::PURCHASE_UPDATE
            ? 'udo.whatsapp_documented_journey' : 'udo.client_whatsapp_journey');
    }

    public function queueReturningWelcome(Lead $lead, int $consentId): ?MessageLog
    {
        return $this->createFirstContact($lead, transitionKey: "lead_reenrolled:{$consentId}");
    }

    private function createFirstContact(Lead $lead, ?array $template = null, ?string $transitionKey = null): ?MessageLog
    {
        $referral = $lead->referrer_lead_id !== null;

        return $this->queueSend(
            lead: $lead,
            logicalName: $referral ? TemplateRegistry::FIRST_CONTACT_REFERRAL : TemplateRegistry::FIRST_CONTACT,
            transitionKey: $transitionKey ?? "lead_captured:{$lead->id}",
            placeholders: [
                'driver_name' => $lead->name,
                'stand_name' => $lead->stand?->name ?? '',
                ...($referral ? ['referrer_name' => $lead->referrer?->name ?? 'A Mahindra UDO customer'] : []),
            ],
            allowSession: ($template['name'] ?? null) === TemplateRegistry::FIRST_CONTACT_SESSION,
            targetStatusOnAccept: LeadStatus::WhatsappSent,
            templateOverride: $template,
        );
    }

    public function queueModelMenu(Lead $lead, int $page = 1, ?string $navigationReplyId = null): ?MessageLog
    {
        if (! $this->hasOpenCustomerWindow($lead)) {
            return null;
        }

        $page = max(1, $page);
        $rawKey = $page === 1 ? "vehicle_menu:{$lead->id}" : "vehicle_menu:{$lead->id}:p{$page}";
        if ($navigationReplyId !== null) {
            $rawKey .= ':'.hash('sha256', $navigationReplyId);
        }

        // Allow safe recovery after a definitive failure (never after accepted/queued or uncertain outcomes).
        return DB::transaction(function () use ($lead, $rawKey, $page): ?MessageLog {
            $locked = Lead::lockForUpdate()->find($lead->id);
            if ($locked === null) {
                return null;
            }
            $renewal = $locked->consents()->where('channel', 'staging_reenrollment')->whereNull('withdrawn_at')->max('id');
            $effectiveKey = $renewal !== null ? "renewed:{$renewal}:".hash('sha256', $rawKey) : $rawKey;
            $existing = MessageLog::where('lead_id', $locked->id)
                ->where('template_name', TemplateRegistry::FIRST_CONTACT_SESSION)
                ->where('transition_key', $effectiveKey)
                ->lockForUpdate()
                ->first();
            if ($existing !== null
                && $existing->status === 'failed'
                && $existing->provider_id === null
                && $existing->error_code !== MessageLog::OUTCOME_UNKNOWN) {
                $existing->update(['transition_key' => null]);
            }

            return $this->queueSend(
                lead: $locked,
                logicalName: TemplateRegistry::FIRST_CONTACT,
                transitionKey: $rawKey,
                placeholders: $page > 1 ? ['menu_page' => $page] : [],
                allowSession: true,
                templateOverride: ['name' => TemplateRegistry::FIRST_CONTACT_SESSION, 'language' => $locked->language],
            );
        }, 3);
    }

    public function resumeMissingCatalogues(): void
    {
        Lead::where('status', LeadStatus::ModelSelected)
            ->whereHas('messageLogs', fn ($logs) => $logs->where('direction', 'out')
                ->where('status', 'failed')
                ->where('payload_redacted->logical_template', TemplateRegistry::CATALOG)
                ->whereIn('error_code', ['no_approved_catalog_asset', 'template_unmapped']))
            ->whereExists(fn ($assets) => $assets->selectRaw('1')->from('catalog_assets')
                ->whereColumn('catalog_assets.model_id', 'leads.model_id')
                ->whereColumn('catalog_assets.language', 'leads.language')
                ->where('approved', true))
            ->eachById(fn (Lead $candidate) => $this->resumeCatalogue($candidate->id));
    }

    private function resumeCatalogue(int $leadId): void
    {
        DB::transaction(function () use ($leadId): void {
            $lead = Lead::lockForUpdate()->find($leadId);
            if ($lead === null || $lead->status !== LeadStatus::ModelSelected || $this->canSendToLead($lead) !== null) {
                return;
            }

            $model = $lead->model;
            if ($model === null || ! $model->active) {
                return;
            }

            $blockingAttempt = $lead->messageLogs()->where('direction', 'out')
                ->where('payload_redacted->logical_template', TemplateRegistry::CATALOG)
                ->where(fn ($logs) => $logs->whereNotNull('provider_id')
                    ->orWhere('status', '!=', 'failed')
                    ->orWhereNotIn('error_code', ['no_approved_catalog_asset', 'template_unmapped'])
                    ->orWhereNull('error_code'))
                ->exists();
            if ($blockingAttempt) {
                return;
            }

            $asset = $this->approvedCatalogue($lead, $model);
            if ($asset === null || (! $this->hasOpenCustomerWindow($lead)
                && $this->templates->resolve(TemplateRegistry::CATALOG, $lead->language, $asset->file_type) === null)) {
                return;
            }

            $lastWindowFailure = $lead->messageLogs()->where('direction', 'out')
                ->where('payload_redacted->logical_template', TemplateRegistry::CATALOG)
                ->where('status', 'failed')->whereNull('provider_id')
                ->where('error_code', 'template_unmapped')->whereNotNull('transition_key')
                ->latest('id')->value('id');
            $transitionKey = "model_selected:{$lead->id}:{$model->id}";
            if ($lastWindowFailure !== null) {
                $transitionKey .= ":retry:{$lastWindowFailure}";
            }
            $this->queueCatalogueAsset($lead, $model, $asset, $transitionKey);
        }, 3);
    }

    private function approvedCatalogue(Lead $lead, VehicleModel $model): ?CatalogAsset
    {
        return CatalogAsset::where('model_id', $model->id)
            ->where('language', $lead->language)
            ->where('approved', true)
            ->latest('id')
            ->first();
    }

    public function queueCatalog(Lead $lead, VehicleModel $model, string $transitionKey): ?MessageLog
    {
        $asset = $this->approvedCatalogue($lead, $model);

        if ($asset === null) {
            return MessageLog::create([
                'lead_id' => $lead->id,
                'direction' => 'out',
                'template_name' => TemplateRegistry::CATALOG,
                'message_type' => 'media',
                'status' => 'failed',
                'error_code' => 'no_approved_catalog_asset',
                'error' => 'No approved catalog asset available for the selected model and language.',
                'payload_redacted' => [
                    'logical_template' => TemplateRegistry::CATALOG,
                    'model_code' => $model->code,
                    'language' => $lead->language,
                ],
                'transition_key' => null,
            ]);
        }

        return $this->queueCatalogueAsset($lead, $model, $asset, $transitionKey);
    }

    private function queueCatalogueAsset(Lead $lead, VehicleModel $model, CatalogAsset $asset, string $transitionKey): ?MessageLog
    {
        return $this->queueSend(
            lead: $lead,
            logicalName: TemplateRegistry::CATALOG,
            transitionKey: $transitionKey,
            placeholders: [
                'driver_name' => $lead->name,
                'model_name' => $model->display_name,
            ],
            asset: $asset,
            allowSession: true,
            targetStatusOnAccept: LeadStatus::CatalogSent,
        );
    }

    public function queueTestDriveQuestion(Lead $lead, string $transitionKey): ?MessageLog
    {
        return $this->queueSend(
            lead: $lead,
            logicalName: TemplateRegistry::TEST_DRIVE_QUESTION,
            transitionKey: $transitionKey,
            placeholders: [
                'driver_name' => $lead->name,
                'model_name' => $lead->model?->display_name ?? 'Mahindra UDO',
            ],
            allowSession: true,
        );
    }

    public function queueJourneyMessage(Lead $lead, string $purpose, ?TestDrive $drive = null, ?MessageLog $retryAfter = null): ?MessageLog
    {
        return $this->queueSend(
            lead: $lead,
            logicalName: $purpose,
            transitionKey: "journey:{$purpose}:".($drive?->id ?? $lead->id).($retryAfter === null ? '' : ":retry:{$retryAfter->id}"),
            placeholders: [],
            allowSession: $purpose !== TemplateRegistry::PURCHASE_UPDATE && $retryAfter?->error_code !== '131047',
            feedbackDriveId: $drive?->id,
            commercial: $purpose === TemplateRegistry::PURCHASE_UPDATE,
        );
    }

    public function queueFeedbackSession(Lead $lead, TestDrive $drive, string $purpose): ?MessageLog
    {
        if (! $this->hasOpenCustomerWindow($lead)) {
            return null;
        }

        return $this->queueSend(
            lead: $lead,
            logicalName: $purpose,
            transitionKey: "feedback_session:{$purpose}:{$drive->id}",
            placeholders: [],
            allowSession: true,
            templateOverride: ['name' => $purpose.'_session', 'language' => $lead->language ?: 'en'],
            feedbackDriveId: $drive->id,
        );
    }

    public function queueTestDriveConfirmation(Lead $lead, TestDrive $testDrive): ?MessageLog
    {
        $testDrive->loadMissing('showroom');

        return $this->queueSend(
            lead: $lead,
            logicalName: TemplateRegistry::TEST_DRIVE_CONFIRMATION,
            transitionKey: "test_drive_confirmation:{$testDrive->id}:".($testDrive->confirmation_message_id ?? 0),
            placeholders: [
                'driver_name' => $lead->name,
                'date' => $testDrive->date?->format('Y-m-d') ?? '',
                'time_slot' => $testDrive->time_slot ?? '',
                'showroom_name' => $testDrive->showroom?->name ?? '',
                'showroom_address' => $testDrive->showroom?->address ?? '',
            ],
            allowSession: false,
            targetStatusOnAccept: LeadStatus::TestDriveScheduled,
            testDriveId: $testDrive->id,
        );
    }

    public function queueDeclineThanks(Lead $lead, string $transitionKey): ?MessageLog
    {
        return DB::transaction(function () use ($lead, $transitionKey): ?MessageLog {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            if ($this->canSendToLead($locked) !== null) {
                return null;
            }

            $renewal = $locked->consents()->where('channel', 'staging_reenrollment')->whereNull('withdrawn_at')->max('id');
            $existing = $locked->messageLogs()->where('direction', 'out')
                ->whereIn('payload_redacted->logical_template', [TemplateRegistry::DECLINE_THANKS, TemplateRegistry::BOOKING_REFERRAL])
                ->when($renewal !== null, fn ($logs) => $logs->where(fn ($current) => $current
                    ->where('transition_key', 'like', "renewed:{$renewal}:%")
                    ->orWhere('payload_redacted->staging_consent_id', $renewal)))
                ->blocksRedispatch()
                ->latest('id')->first();
            if ($existing !== null) {
                return $existing;
            }

            return $this->queueSend(
                lead: $locked,
                logicalName: TemplateRegistry::DECLINE_THANKS,
                transitionKey: $transitionKey,
                placeholders: [
                    'driver_name' => $locked->name,
                ],
                allowSession: $this->templates->managesFirstContactApproval() || config('udo.whatsapp_documented_journey'),
            );
        }, 3);
    }

    public function queueBookingReferral(Lead $lead, int $driveId): void
    {
        if (! config('udo.referral_after_booking') || config('udo.whatsapp_documented_journey')) {
            return;
        }

        $this->queueSend($lead, TemplateRegistry::BOOKING_REFERRAL, "booking_referral:{$driveId}", [
            'driver_name' => $lead->name,
        ], allowSession: true);
    }

    public function queueTestDriveSlots(Lead $lead, int $driveId, string $transitionKey): void
    {
        $this->queueSend($lead, TemplateRegistry::TEST_DRIVE_SLOT_CHOICE, $transitionKey, [], allowSession: true, slotDriveId: $driveId);
    }

    public function queuePurchaseNotification(Lead $lead, ?Purchase $purchase = null): ?MessageLog
    {
        return DB::transaction(function () use ($lead, $purchase): ?MessageLog {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            if ($this->canSendToLead($locked) !== null) {
                return null;
            }

            $docEnabled = (bool) config('udo.whatsapp_documented_journey');
            $clientEnabled = (bool) config('udo.client_whatsapp_journey');
            if (! $docEnabled && ! $clientEnabled) {
                return null;
            }

            $renewal = $locked->consents()
                ->where('channel', 'staging_reenrollment')
                ->whereNull('withdrawn_at')
                ->max('id');
            $alreadyActive = $locked->messageLogs()
                ->where('direction', 'out')
                ->when($renewal !== null, fn ($logs) => $logs->where(fn ($current) => $current
                    ->where('transition_key', 'like', "renewed:{$renewal}:%")
                    ->orWhere('payload_redacted->staging_consent_id', $renewal)))
                ->whereIn('payload_redacted->logical_template', [TemplateRegistry::PURCHASE_UPDATE, 'vehicle_purchased'])
                ->blocksRedispatch()
                ->exists();
            if ($alreadyActive) {
                return null;
            }

            $docTemplate = $docEnabled ? $this->templates->resolve(TemplateRegistry::PURCHASE_UPDATE, $locked->language) : null;
            $clientTemplate = $clientEnabled ? $this->templates->resolve('vehicle_purchased', $locked->language) : null;

            if ($docEnabled) {
                if ($docTemplate !== null) {
                    return $this->queueJourneyMessage($locked, TemplateRegistry::PURCHASE_UPDATE);
                }
                if ($clientEnabled && $clientTemplate !== null) {
                    $eventKey = $purchase !== null ? 'purchase:'.$purchase->id : 'purchase_lead:'.$locked->id;

                    return $this->queueSend($locked, 'vehicle_purchased', $eventKey, [], commercial: true);
                }

                return $this->queueJourneyMessage($locked, TemplateRegistry::PURCHASE_UPDATE);
            }

            $eventKey = $purchase !== null ? 'purchase:'.$purchase->id : 'purchase_lead:'.$locked->id;

            return $this->queueSend($locked, 'vehicle_purchased', $eventKey, [], commercial: true);
        }, 3);
    }

    public function queueCustomerTemplate(Lead $lead, string $logical, string $eventKey): ?MessageLog
    {
        $commercial = in_array($logical, ['vehicle_booking_question', 'advance_payment_received', 'order_confirmed'], true);
        if (! config('udo.client_whatsapp_journey') || (! $commercial && $this->templates->resolve($logical, $lead->language) === null)) {
            return null;
        }

        return $this->queueSend($lead, $logical, $eventKey, [], commercial: $commercial);
    }

    public function queuePurchaseInterestAcknowledgement(Lead $lead): ?MessageLog
    {
        $consentId = $lead->consents()->whereNull('withdrawn_at')->max('id');
        if ($consentId === null) {
            return null;
        }
        $existing = $lead->messageLogs()->where('direction', 'out')
            ->where('payload_redacted->logical_template', TemplateRegistry::PURCHASE_INTEREST_THANKS)
            ->where('payload_redacted->consent_id', $consentId)->oldest('id')->first();

        return $existing ?? $this->queueSend($lead, TemplateRegistry::PURCHASE_INTEREST_THANKS, "purchase_interest_thanks:{$consentId}", [], allowSession: true);
    }

    public function resumePurchaseAcknowledgements(): void
    {
        $purpose = TemplateRegistry::PURCHASE_INTEREST_THANKS;
        if (! config('udo.whatsapp_documented_journey') && ! config('udo.client_whatsapp_journey')) {
            return;
        }

        MessageLog::where('direction', 'out')->where('status', 'failed')->whereNull('provider_id')
            ->where('error_code', 'template_unmapped')->where('payload_redacted->logical_template', $purpose)
            ->eachById(function (MessageLog $candidate) use ($purpose): void {
                DB::transaction(function () use ($candidate, $purpose): void {
                    $lead = Lead::lockForUpdate()->find($candidate->lead_id);
                    $log = MessageLog::whereKey($candidate->id)->where('status', 'failed')
                        ->whereNull('provider_id')->where('error_code', 'template_unmapped')->lockForUpdate()->first();
                    if ($log === null || $lead === null || $lead->status === LeadStatus::Purchased
                        || $this->canSendToLead($lead) !== null
                        || app(WhatsAppJourney::class)->currentDecision($lead, TemplateRegistry::PURCHASE_INTEREST) !== true) {
                        return;
                    }

                    $consent = $lead->consents()->whereNull('withdrawn_at')->latest('id')->first();
                    $meta = $log->payload_redacted;
                    $boundId = $meta['consent_id'] ?? $meta['staging_consent_id'] ?? null;
                    // Legacy unmapped rows had no consent ID. Only an unambiguous original grant is safe.
                    if ($consent === null || ($boundId !== null && (int) $boundId !== $consent->id)
                        || ($boundId === null && ($lead->consents()->count() !== 1 || $consent->granted_at === null
                            || $consent->granted_at->gt($log->created_at)))) {
                        return;
                    }
                    $template = $this->templates->resolve($purpose, $lead->language);
                    if ($template === null || $lead->messageLogs()->where('direction', 'out')
                        ->where('payload_redacted->logical_template', $purpose)
                        ->where('payload_redacted->consent_id', $consent->id)->blocksRedispatch()->exists()) {
                        return;
                    }

                    $log->update([
                        'template_name' => $template['name'], 'status' => 'queued', 'message_type' => 'template',
                        'error_code' => null, 'error' => null,
                        'transition_key' => $log->transition_key ?? "purchase_interest_thanks:{$consent->id}",
                        'payload_redacted' => [...$meta, 'consent_id' => $consent->id, 'language' => $template['language'],
                            'session_only' => false, 'allow_session' => false, 'mapping_recovered' => true],
                    ]);
                    SendWhatsAppMessageJob::dispatch($log->id)->afterCommit();
                }, 3);
            });
    }

    public function queueCustomerSession(Lead $lead, string $action, string $key, ?int $consentId = null): bool
    {
        if ($this->customerReplyBlockReason($lead) !== null || ! $this->hasOpenCustomerWindow($lead)) {
            return false;
        }

        $payload = [
            'session_action' => $action,
            'recipient_hash' => MobileNumber::hashForSuppression($lead->wa_number),
            ...($consentId === null ? [] : ['consent_id' => $consentId]),
            'timing' => ['queued_at_ms' => (int) round(microtime(true) * 1000)],
        ];

        try {
            $log = MessageLog::firstOrCreate([
                'lead_id' => $lead->id,
                'template_name' => $action,
                'transition_key' => $key,
            ], [
                'direction' => 'out',
                'message_type' => 'customer_session',
                'status' => 'queued',
                'payload_redacted' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            $log = MessageLog::where('lead_id', $lead->id)
                ->where('template_name', $action)
                ->where('transition_key', $key)
                ->firstOrFail();
        }

        if ($log->wasRecentlyCreated) {
            SendWhatsAppMessageJob::dispatch($log->id)->afterCommit();

            return true;
        }

        if ($action === 'journey_closing') {
            DB::transaction(function () use ($log, $payload): void {
                $locked = MessageLog::whereKey($log->id)->lockForUpdate()->first();
                if ($locked === null || ! $locked->failedDefinitively() || $locked->provider_id !== null
                    || data_get($locked->payload_redacted, 'dispatch_in_flight') === true) {
                    return;
                }

                $locked->update([
                    'message_type' => 'customer_session',
                    'status' => 'queued',
                    'error_code' => null,
                    'error' => null,
                    'payload_redacted' => $payload,
                ]);

                SendWhatsAppMessageJob::dispatch($locked->id)->afterCommit();
            }, 3);
        }

        return true;
    }

    public function queueReferrerNotice(Lead $referrer, string $template, string $eventKey, array $fields): void
    {
        if (! config('udo.referrer_whatsapp_notices') || $this->templates->resolve($template, $referrer->language) === null) {
            return;
        }

        $this->queueSend($referrer, $template, $eventKey, $fields);
    }

    /**
     * @param  array<string, scalar|null>  $placeholders
     */
    private function queueSend(
        Lead $lead,
        string $logicalName,
        string $transitionKey,
        array $placeholders,
        ?CatalogAsset $asset = null,
        bool $allowSession = false,
        ?LeadStatus $targetStatusOnAccept = null,
        ?int $testDriveId = null,
        ?array $templateOverride = null,
        ?int $feedbackDriveId = null,
        ?int $slotDriveId = null,
        bool $commercial = false,
    ): ?MessageLog {
        $blockedReason = $this->canSendToLead($lead);
        if ($blockedReason !== null) {
            return null;
        }

        $rawTransitionKey = $transitionKey;
        $activeConsentId = $lead->consents()->whereNull('withdrawn_at')->max('id');
        if ($feedbackDriveId === null && preg_match('/\Adrive:([1-9][0-9]*)\z/', $rawTransitionKey, $driveMatch)) {
            $feedbackDriveId = (int) $driveMatch[1];
        }

        $renewal = $lead->consents()->where('channel', 'staging_reenrollment')->whereNull('withdrawn_at')->max('id');
        if ($renewal !== null && ! str_starts_with($transitionKey, 'lead_reenrolled:')) {
            $transitionKey = "renewed:{$renewal}:".hash('sha256', $transitionKey);
        }

        // A template remap must not bypass the original event's uncertain send.
        $uncertain = $lead->messageLogs()->where('direction', 'out')->where('transition_key', $transitionKey)
            ->where('error_code', MessageLog::OUTCOME_UNKNOWN)->first();
        if ($uncertain !== null) {
            return $uncertain;
        }

        if ($asset !== null && ! $asset->approved) {
            return MessageLog::create([
                'lead_id' => $lead->id,
                'direction' => 'out',
                'template_name' => $logicalName,
                'message_type' => 'media',
                'status' => 'failed',
                'error_code' => 'asset_unapproved',
                'error' => 'Unapproved catalog assets cannot be sent.',
                'payload_redacted' => [
                    'logical_template' => $logicalName,
                    'asset_id' => $asset->id,
                ],
                'transition_key' => null,
            ]);
        }

        $preferredLanguage = $lead->language ?: 'en';
        $template = $templateOverride ?? $this->templates->resolve($logicalName, $preferredLanguage, $asset?->file_type);
        $waitingForMapping = $commercial && $template === null;
        $sessionOnly = $template === null && $allowSession && $this->hasOpenCustomerWindow($lead);
        if ($template === null && ! $sessionOnly && ! $waitingForMapping) {
            return MessageLog::create([
                'lead_id' => $lead->id,
                'direction' => 'out',
                'template_name' => $logicalName,
                'message_type' => 'template',
                'status' => 'failed',
                'error_code' => 'template_unmapped',
                'error' => "Template '{$logicalName}' is not mapped in app_settings.",
                'payload_redacted' => [
                    'logical_template' => $logicalName,
                    ...($logicalName === TemplateRegistry::PURCHASE_INTEREST_THANKS ? ['consent_id' => $activeConsentId] : []),
                    'language' => $preferredLanguage,
                    'placeholders' => $placeholders,
                    ...($feedbackDriveId === null ? [] : ['feedback_drive_id' => $feedbackDriveId]),
                    ...($renewal === null ? [] : ['staging_consent_id' => $renewal]),
                ],
                'transition_key' => null,
            ]);
        }

        $template ??= ['name' => $logicalName.($waitingForMapping ? '_mapping_pending' : '_session'), 'language' => $preferredLanguage];

        $existing = MessageLog::where('lead_id', $lead->id)
            ->where('template_name', $template['name'])
            ->where('transition_key', $transitionKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $bookingConsentId = in_array($logicalName, [TemplateRegistry::TEST_DRIVE_QUESTION, TemplateRegistry::TEST_DRIVE_SLOT_CHOICE], true)
            ? $lead->consents()->whereNull('withdrawn_at')->max('id')
            : null;
        try {
            $log = DB::transaction(function () use ($lead, $template, $logicalName, $transitionKey, $placeholders, $asset, $allowSession, $sessionOnly, $targetStatusOnAccept, $testDriveId, $feedbackDriveId, $slotDriveId, $bookingConsentId, $activeConsentId, $renewal, $commercial, $waitingForMapping): MessageLog {
                return MessageLog::create([
                    'lead_id' => $lead->id,
                    'direction' => 'out',
                    'template_name' => $template['name'],
                    'message_type' => $allowSession ? 'session_or_template' : 'template',
                    'status' => 'queued',
                    'error_code' => $waitingForMapping ? self::COMMERCIAL_MAPPING_PENDING : null,
                    'payload_redacted' => [
                        'logical_template' => $logicalName,
                        'language' => $template['language'],
                        'placeholders' => $placeholders,
                        'asset_id' => $asset?->id,
                        'allow_session' => $allowSession,
                        'session_only' => $sessionOnly,
                        'target_status' => $targetStatusOnAccept?->value,
                        'test_drive_id' => $testDriveId,
                        ...($commercial ? ['commercial' => true] : []),
                        ...($slotDriveId === null ? [] : ['slot_drive_id' => $slotDriveId]),
                        ...($bookingConsentId === null ? [] : ['booking_consent_id' => $bookingConsentId]),
                        ...($activeConsentId === null ? [] : ['consent_id' => $activeConsentId]),
                        ...($renewal === null ? [] : ['staging_consent_id' => $renewal]),
                        ...($feedbackDriveId === null ? [] : ['feedback_drive_id' => $feedbackDriveId]),
                        'timing' => ['queued_at_ms' => (int) round(microtime(true) * 1000)],
                    ],
                    'transition_key' => $transitionKey,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return MessageLog::where('lead_id', $lead->id)
                ->where('template_name', $template['name'])
                ->where('transition_key', $transitionKey)
                ->first();
        }

        if (! $waitingForMapping) {
            SendWhatsAppMessageJob::dispatch($log->id)->afterCommit();
        }

        return $log;
    }
}
