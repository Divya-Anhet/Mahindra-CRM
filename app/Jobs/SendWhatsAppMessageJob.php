<?php

namespace App\Jobs;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Models\CatalogAsset;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\TestDrive;
use App\Models\TestDriveSlot;
use App\Models\WhatsAppCampaign;
use App\Services\ChatbotFlowService;
use App\Services\LeadStateMachine;
use App\Services\OperationsNotifications;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\DeliveryStatuses;
use App\Services\WhatsApp\FaqAnswer;
use App\Services\WhatsApp\WhatsAppSendResult;
use App\Services\WhatsAppJourney;
use App\Services\WhatsAppReferralService;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SendWhatsAppMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $maxExceptions = 4;

    public function __construct(
        public readonly int $messageLogId,
        public readonly bool $isBulkCampaign = false,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function retryUntil(): ?CarbonImmutable
    {
        return $this->usesBulkRateLimit() ? CarbonImmutable::now('UTC')->addDay() : null;
    }

    public function middleware(): array
    {
        $middleware = [
            (new WithoutOverlapping((string) $this->messageLogId))->releaseAfter(15)->expireAfter(80),
        ];

        if ($this->isBulkCampaign) {
            $middleware[] = new RateLimited('whatsapp-bulk');
        }

        return $middleware;
    }

    private function usesBulkRateLimit(): bool
    {
        if (! $this->isBulkCampaign) {
            return false;
        }

        $configured = config('udo.whatsapp_bulk.rate_per_minute');

        return is_numeric($configured) && (int) $configured > 0;
    }

    public function handle(
        WhatsAppGateway $gateway,
        OutboundMessageService $outbound,
        LeadStateMachine $stateMachine,
        FaqAnswer $faqAnswer,
    ): void {
        $log = MessageLog::with('lead')->find($this->messageLogId);
        if ($log === null || $log->lead === null) {
            return;
        }

        if ($log->provider_id !== null || $log->status !== 'queued'
            || in_array($log->error_code, [TemplateRegistry::APPROVAL_PENDING, OutboundMessageService::COMMERCIAL_MAPPING_PENDING], true)) {
            return;
        }
        if (data_get($log->payload_redacted, 'catalog_dispatch_authorized') === true) {
            $this->markCatalogOutcomeUnknown($log);

            return;
        }
        if ($this->slotDispatchInFlight($log)) {
            $this->markSlotOutcomeUnknown($log);

            return;
        }
        if (data_get($log->payload_redacted, 'dispatch_in_flight') === true) {
            $this->markOutcomeUnknown($log);

            return;
        }

        $lead = $log->lead;
        if (data_get($log->payload_redacted, 'logical_template') === TemplateRegistry::PURCHASE_INTEREST_THANKS
            && ($consentId = data_get($log->payload_redacted, 'consent_id')) !== null
            && ! $lead->consents()->whereKey($consentId)->whereNull('withdrawn_at')->exists()) {
            $log->update(['status' => 'failed', 'error_code' => 'consent_withdrawn']);

            return;
        }
        if (data_get($log->payload_redacted, 'mapping_recovered') === true
            && ($lead->status === LeadStatus::Purchased
                || app(WhatsAppJourney::class)->currentDecision($lead, TemplateRegistry::PURCHASE_INTEREST) !== true)) {
            $log->update(['status' => 'failed', 'error_code' => 'interest_superseded']);

            return;
        }
        if (data_get($log->payload_redacted, 'commercial') === true) {
            if (! $lead->consents()->whereKey(data_get($log->payload_redacted, 'consent_id'))->whereNull('withdrawn_at')->exists()) {
                $log->update(['status' => 'failed', 'error_code' => 'commercial_consent_ended']);

                return;
            }
            if (! $outbound->commercialEnabled((string) data_get($log->payload_redacted, 'logical_template'))) {
                $log->update(['error_code' => OutboundMessageService::COMMERCIAL_MAPPING_PENDING]);

                return;
            }
        }

        // Re-check consent, suppression, and lead status at job execution time.
        $customerSession = $log->message_type === 'customer_session';
        $blockedReason = $customerSession
            ? $outbound->customerReplyBlockReason($lead)
            : $outbound->canSendToLead($lead);
        $recipientHash = data_get($log->payload_redacted, 'recipient_hash');
        if ($customerSession && $blockedReason === null && $recipientHash !== null
            && $recipientHash !== MobileNumber::hashForSuppression($lead->wa_number)) {
            $blockedReason = 'recipient_changed';
        }
        if ($blockedReason !== null) {
            $log->update([
                'status' => 'failed',
                'error_code' => $blockedReason,
                'error' => "Send blocked at runtime: {$blockedReason}.",
            ]);

            return;
        }

        $meta = $log->payload_redacted ?? [];
        $logicalName = (string) ($meta['logical_template'] ?? '');
        $language = (string) ($meta['language'] ?? $lead->language);
        $placeholders = is_array($meta['placeholders'] ?? null) ? $meta['placeholders'] : [];
        $assetId = isset($meta['asset_id']) ? (int) $meta['asset_id'] : null;
        $allowSession = (bool) ($meta['allow_session'] ?? false);
        $targetStatusValue = isset($meta['target_status']) ? (string) $meta['target_status'] : null;
        $testDriveId = isset($meta['test_drive_id']) ? (int) $meta['test_drive_id'] : null;
        if (! $this->isCurrentConfirmation($log->id, $testDriveId)) {
            $log->update([
                'status' => 'failed',
                'error_code' => 'slot_superseded',
                'error' => 'A newer test-drive slot replaced this confirmation.',
            ]);

            return;
        }

        $asset = null;
        if ($logicalName === TemplateRegistry::CATALOG && $assetId === null) {
            $log->update([
                'status' => 'failed',
                'error_code' => 'catalog_asset_missing',
                'error' => 'The queued catalog message has no associated asset.',
            ]);

            return;
        }
        if ($assetId !== null) {
            $asset = CatalogAsset::find($assetId);
            if ($asset === null || ! $asset->approved) {
                $log->update([
                    'status' => 'failed',
                    'error_code' => 'asset_unapproved',
                    'error' => 'Catalog asset is missing or no longer approved.',
                ]);

                return;
            }
        }

        // Catalog sends claim the asset separately after upload. For other sends a
        // worker crash between provider acceptance and saving the receipt must not resend.
        if ($asset === null) {
            $meta['dispatch_started_at'] = now('UTC')->timestamp;
            $meta['dispatch_in_flight'] = true;
            $claimed = MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')
                ->where(fn ($query) => $query->whereNull('payload_redacted->dispatch_in_flight')
                    ->orWhere('payload_redacted->dispatch_in_flight', false))
                ->update(['payload_redacted' => json_encode($meta, JSON_THROW_ON_ERROR)]);
            if ($claimed !== 1) {
                return;
            }
            $log->payload_redacted = $meta;
            $log->syncOriginalAttribute('payload_redacted');
        }

        if ($log->message_type === 'campaign_session') {
            $actualType = 'campaign_session';
            $result = $this->sendCampaign($gateway, $outbound, $lead, (int) ($meta['campaign_id'] ?? 0));
        } elseif ($logicalName === 'bulk_campaign' && ! $outbound->canSendBulk($lead)) {
            $actualType = 'template';
            $result = WhatsAppSendResult::permanentFailure('campaign_disabled', 'Bulk messaging is disabled.');
        } elseif ($log->message_type === 'customer_session') {
            $actualType = 'session_text';
            $result = $this->sendCustomerSession($gateway, $outbound, $lead, (string) ($meta['session_action'] ?? ''), (string) $log->transition_key);
        } elseif ($log->message_type === 'session_faq') {
            $actualType = 'session_faq';
            $result = $this->sendFaq($gateway, $outbound, $faqAnswer, $lead, $meta['faq_match'] ?? []);
        } else {
            $useSession = $allowSession && $outbound->hasOpenCustomerWindow($lead);
            [$actualType, $result] = $this->dispatchViaGateway($gateway, $lead, $log, $logicalName, $language, $placeholders, $asset, $useSession);

            if ($useSession && $result->errorCode === '131047' && ! $result->outcomeUncertain) {
                $this->clearCatalogAuthorization($log);
                [$actualType, $result] = $this->dispatchViaGateway($gateway, $lead, $log, $logicalName, $language, $placeholders, $asset, false);
            }
            $meta = $log->payload_redacted ?? $meta;
        }

        if (in_array($result->errorCode, ['catalog_dispatch_already_claimed', 'campaign_no_longer_queued'], true)) {
            return;
        }

        if ($logicalName === TemplateRegistry::TEST_DRIVE_SLOT_CHOICE
            && ($result->outcomeUncertain || $result->errorCode === 'cloud_receipt_missing')) {
            $this->markSlotOutcomeUnknown($log);

            return;
        }

        if (! $result->accepted && data_get($log->payload_redacted, 'catalog_dispatch_authorized') === true) {
            if ($result->outcomeUncertain || $result->errorCode === 'cloud_receipt_missing'
                || ($result->isTransientFailure() && ! in_array($result->errorCode, ['4', '80007', '130429', '131056', 'cloud_http_429'], true))) {
                $this->markCatalogOutcomeUnknown($log);

                return;
            }
            $this->clearCatalogAuthorization($log);
            $meta = $log->payload_redacted;
        }

        if ($result->outcomeUncertain || $result->errorCode === 'cloud_receipt_missing') {
            $this->markOutcomeUnknown($log);

            return;
        }

        if ($actualType === 'template' && $result->errorCode === '132001') {
            $templates = app(TemplateRegistry::class);
            if ($templates->managesFirstContactApproval() && ! $templates->templateApproved([
                'name' => (string) $log->template_name, 'language' => $language,
            ], refresh: true)) {
                $result = WhatsAppSendResult::permanentFailure(TemplateRegistry::APPROVAL_PENDING, 'Waiting for Meta to approve the WhatsApp template.');
            }
        }

        $endedDispatch = isset($meta['dispatch_in_flight'])
            ? ['payload_redacted' => array_replace($meta, ['dispatch_in_flight' => false])]
            : [];
        if ($result->errorCode === TemplateRegistry::APPROVAL_PENDING) {
            $log->update([...$endedDispatch, 'error_code' => $result->errorCode, 'error' => $result->errorMessage]);

            return;
        }

        if ($result->accepted) {
            DB::transaction(function () use ($log, $lead, $actualType, $result, $targetStatusValue, $testDriveId, $stateMachine, $outbound, $endedDispatch): void {
                $lockedLead = Lead::lockForUpdate()->findOrFail($lead->id);
                $lockedLog = MessageLog::lockForUpdate()->findOrFail($log->id);

                $lockedLog->update([
                    ...$endedDispatch,
                    'message_type' => $actualType,
                    'provider_id' => $result->providerId,
                    'status' => 'sent',
                    'error_code' => null,
                    'error' => null,
                    'sent_at' => CarbonImmutable::now('UTC'),
                ]);

                $catalogConsentId = data_get($log->payload_redacted, 'catalog_dispatch_consent_id');
                $currentDispatch = $catalogConsentId === null || (
                    $lockedLead->wa_number === $lead->wa_number
                    && $lockedLead->consents()->whereKey($catalogConsentId)->whereNull('withdrawn_at')->exists()
                );
                if ($currentDispatch && $targetStatusValue !== null && $this->isCurrentConfirmation($log->id, $testDriveId)) {
                    $targetStatus = LeadStatus::from($targetStatusValue);
                    if (LeadStateMachine::canTransition($lockedLead->status, $targetStatus)) {
                        $lockedLead = $stateMachine->transition($lockedLead, $targetStatus, null, [
                            'provider_id' => $result->providerId,
                            ...($testDriveId === null ? [] : ['test_drive_id' => $testDriveId]),
                        ]);

                        if ($targetStatus === LeadStatus::WhatsappSent && ! config('udo.whatsapp_documented_journey')) {
                            $outbound->queueCustomerTemplate($lockedLead, 'purchase_interest_question', 'interest:'.$lockedLead->id);
                        }
                        if ($targetStatus === LeadStatus::CatalogSent) {
                            if (config('udo.whatsapp_documented_journey')) {
                                $outbound->queueJourneyMessage($lockedLead, TemplateRegistry::PURCHASE_INTEREST);
                            } else {
                                $outbound->queueTestDriveQuestion($lockedLead, "catalog_sent:{$lockedLead->id}");
                            }
                        }
                        if ($targetStatus === LeadStatus::TestDriveScheduled && $testDriveId !== null) {
                            app(OperationsNotifications::class)->testDriveScheduled($lockedLead, TestDrive::findOrFail($testDriveId));
                            $outbound->queueBookingReferral($lockedLead, $testDriveId);
                        }
                    }
                }
            }, 3);

            if ($result->providerId !== null) {
                app(DeliveryStatuses::class)->reconcile($result->providerId);
            }

            return;
        }

        $deliveryAttempts = $this->usesBulkRateLimit()
            ? ((int) ($meta['bulk_delivery_attempts'] ?? 0)) + 1
            : $this->attempts();
        $willRetry = $result->isTransientFailure() && $deliveryAttempts < $this->tries;
        $failure = [
            ...$endedDispatch,
            ...($this->usesBulkRateLimit() ? ['payload_redacted' => array_replace($meta, ['bulk_delivery_attempts' => $deliveryAttempts, 'dispatch_in_flight' => false])] : []),
            'message_type' => $customerSession && $willRetry ? 'customer_session' : $actualType,
            'status' => $willRetry ? 'queued' : 'failed',
            'error_code' => $result->errorCode,
            'error' => $result->errorMessage,
        ];
        if ($asset !== null) {
            if (! MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')->update($log->fill($failure)->getDirty())) {
                return;
            }
        } else {
            $log->update($failure);
        }

        if ($willRetry) {
            $delays = $this->backoff();
            $delay = $delays[min(max(0, $deliveryAttempts - 1), count($delays) - 1)];
            $this->release($delay);

            return;
        }

        $this->fail(new RuntimeException($result->errorMessage ?? 'Permanent WhatsApp delivery failure.'));
    }

    public function failed(): void
    {
        $log = MessageLog::find($this->messageLogId);
        if ($log?->status === 'queued' && data_get($log->payload_redacted, 'catalog_dispatch_authorized') === true) {
            $this->markCatalogOutcomeUnknown($log);

            return;
        }
        if ($log?->status === 'queued' && $this->slotDispatchInFlight($log)) {
            $this->markSlotOutcomeUnknown($log);

            return;
        }
        if ($log?->status === 'queued' && data_get($log->payload_redacted, 'dispatch_in_flight') === true) {
            $this->markOutcomeUnknown($log);

            return;
        }

        MessageLog::whereKey($this->messageLogId)
            ->where('status', 'queued')
            ->whereNull('provider_id')
            ->update([
                'status' => 'failed',
                'error_code' => 'queue_failed',
                'error' => 'The WhatsApp queue job could not complete.',
            ]);
    }

    private function authorizeCatalogDispatch(MessageLog $log, CatalogAsset $asset, bool $useSession): ?WhatsAppSendResult
    {
        return DB::transaction(function () use ($log, $asset, $useSession): ?WhatsAppSendResult {
            // Approval changes lock this same asset row. The committed marker authorizes exactly one attempt.
            $lead = Lead::lockForUpdate()->findOrFail($log->lead_id);
            $current = CatalogAsset::lockForUpdate()->find($asset->id);
            $message = MessageLog::lockForUpdate()->findOrFail($log->id);
            if ($message->status !== 'queued' || $message->provider_id !== null
                || data_get($message->payload_redacted, 'catalog_dispatch_authorized') === true) {
                return WhatsAppSendResult::permanentFailure('catalog_dispatch_already_claimed', 'Catalog dispatch was already claimed.');
            }
            if ($current === null || ! $current->approved
                || $current->only(['storage_key', 'file_type', 'version']) !== $asset->only(['storage_key', 'file_type', 'version'])) {
                return WhatsAppSendResult::permanentFailure('asset_unapproved', 'The catalog version is no longer approved.');
            }
            $outbound = app(OutboundMessageService::class);
            $blocked = $outbound->canSendToLead($lead);
            if ($blocked !== null || $lead->wa_number !== $log->lead->wa_number) {
                return WhatsAppSendResult::permanentFailure($blocked ?? 'recipient_changed', 'The lead is no longer eligible to receive this catalog.');
            }
            if ($useSession && ! $outbound->hasOpenCustomerWindow($lead)) {
                return WhatsAppSendResult::permanentFailure('131047', 'The WhatsApp customer window closed during catalog preparation.');
            }

            $meta = [
                ...$message->payload_redacted,
                'catalog_dispatch_authorized' => true,
                'catalog_dispatch_consent_id' => $lead->consents()->whereNull('withdrawn_at')->max('id'),
            ];
            $message->update(['payload_redacted' => $meta]);
            $log->payload_redacted = $meta;

            return null;
        }, 3);
    }

    private function clearCatalogAuthorization(MessageLog $log): void
    {
        if (data_get($log->payload_redacted, 'catalog_dispatch_authorized') === true) {
            DB::transaction(function () use ($log): void {
                $message = MessageLog::lockForUpdate()->findOrFail($log->id);
                if ($message->status === 'queued') {
                    $meta = [...$message->payload_redacted, 'catalog_dispatch_authorized' => false];
                    $message->update(['payload_redacted' => $meta]);
                    $log->payload_redacted = $meta;
                }
            }, 3);
        }
    }

    private function markOutcomeUnknown(MessageLog $log): void
    {
        MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')->update([
            'status' => 'failed',
            'error_code' => MessageLog::OUTCOME_UNKNOWN,
            'error' => 'WhatsApp acceptance is uncertain. Check delivery before attempting another send.',
            'payload_redacted->dispatch_in_flight' => false,
        ]);
    }

    private function markCatalogOutcomeUnknown(MessageLog $log): void
    {
        MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')->update([
            'status' => 'failed',
            'error_code' => 'catalog_dispatch_outcome_unknown',
            'error' => 'The provider may have accepted this catalog. Delivery could not be confirmed; automatic resending is disabled.',
        ]);
    }

    private function slotDispatchInFlight(MessageLog $log): bool
    {
        return data_get($log->payload_redacted, 'logical_template') === TemplateRegistry::TEST_DRIVE_SLOT_CHOICE
            && data_get($log->payload_redacted, 'dispatch_in_flight') === true;
    }

    private function markSlotOutcomeUnknown(MessageLog $log): void
    {
        MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')->update([
            'status' => 'failed',
            'error_code' => 'slot_dispatch_outcome_unknown',
            'error' => 'WhatsApp acceptance could not be confirmed. The pending test drive can be assigned by staff.',
        ]);
    }

    private function sendFaq(WhatsAppGateway $gateway, OutboundMessageService $outbound, FaqAnswer $faqAnswer, Lead $lead, array $match): WhatsAppSendResult
    {
        if (! $outbound->canSendFaq($lead)) {
            return WhatsAppSendResult::permanentFailure('faq_ineligible', 'FAQ requires an eligible lead, consent and an open WhatsApp window.');
        }

        $answer = $faqAnswer->compose($match);
        $currentLead = $lead->fresh();
        if ($currentLead === null || ! $outbound->canSendFaq($currentLead)) {
            return WhatsAppSendResult::permanentFailure('faq_ineligible', 'The lead is no longer eligible for an FAQ reply.');
        }

        return $gateway->sendText($currentLead->wa_number, $answer."\n\nReply STOP to opt out.");
    }

    private function isCurrentConfirmation(int $messageLogId, ?int $testDriveId): bool
    {
        return $testDriveId === null || TestDrive::whereKey($testDriveId)
            ->where('confirmation_message_id', $messageLogId)
            ->exists();
    }

    private function authorizeBulkDispatch(Lead $recipient, bool $requiresSession): ?WhatsAppSendResult
    {
        // Re-read after provider I/O, using the same lead lock as STOP. Never hold it over HTTP.
        return DB::transaction(function () use ($recipient, $requiresSession): ?WhatsAppSendResult {
            $lead = Lead::lockForUpdate()->find($recipient->id);
            $message = MessageLog::lockForUpdate()->find($this->messageLogId);
            if ($message === null || $message->status !== 'queued' || $message->provider_id !== null) {
                return WhatsAppSendResult::permanentFailure('campaign_no_longer_queued', 'This campaign message is no longer queued.');
            }

            $outbound = app(OutboundMessageService::class);
            if ($lead === null || $message->lead_id !== $lead->id || $lead->wa_number !== $recipient->wa_number
                || ! $outbound->canSendBulk($lead)
                || ($requiresSession && ! $outbound->hasOpenCustomerWindow($lead))) {
                return WhatsAppSendResult::permanentFailure('campaign_ineligible', 'The recipient is no longer eligible for this campaign.');
            }

            return null;
        }, 3);
    }

    private function sendCampaign(WhatsAppGateway $gateway, OutboundMessageService $outbound, Lead $lead, int $campaignId): WhatsAppSendResult
    {
        $campaign = WhatsAppCampaign::find($campaignId);
        if (! $outbound->canSendBulk($lead) || $campaign === null || ! $outbound->hasOpenCustomerWindow($lead)) {
            return WhatsAppSendResult::permanentFailure('campaign_ineligible', 'Bulk messaging or the customer session is unavailable.');
        }

        $body = filled($campaign->body) ? $campaign->body."\n\nReply STOP to opt out." : 'Reply STOP to opt out.';
        $authorizeDispatch = fn () => $this->authorizeBulkDispatch($lead, requiresSession: true);

        return match ($campaign->attachment_type) {
            'pdf' => $gateway->sendDocument($lead->wa_number, 'local', $campaign->attachment_path, 'attachment.pdf', $body, $authorizeDispatch),
            'image' => $gateway->sendImage($lead->wa_number, 'local', $campaign->attachment_path, $body, $authorizeDispatch),
            default => $authorizeDispatch() ?? $gateway->sendText($lead->wa_number, $body),
        };
    }

    private function sendCustomerSession(WhatsAppGateway $gateway, OutboundMessageService $outbound, Lead $lead, string $action, string $key): WhatsAppSendResult
    {
        $chatbot = app(ChatbotFlowService::class);
        if (! $chatbot->whatsappEnabled() || ! $outbound->hasOpenCustomerWindow($lead)) {
            return WhatsAppSendResult::permanentFailure('window_closed', 'The customer messaging session is unavailable.');
        }

        return match ($action) {
            'chat_welcome' => $gateway->sendReplyButtons($lead->wa_number, $chatbot->welcomeMessage(), [
                ['id' => 'chat:sales', 'title' => 'Sales'],
                ['id' => 'chat:service', 'title' => 'Service'],
            ]),
            'chat_sales' => $gateway->sendText($lead->wa_number, implode("\n", array_filter([
                $chatbot->salesInfo(),
                $chatbot->salesContact() !== null ? 'Sales contact: '.$chatbot->salesContact() : null,
                $chatbot->hasSalesCallback($lead, $key)
                    ? 'Our sales team will follow up on your enquiry.'
                    : 'Sales callbacks are temporarily unavailable.',
            ]))),
            'chat_service' => $this->sendCustomerServiceSession($gateway, $lead, $chatbot),
            'chat_service_callback' => $chatbot->hasServiceCallback($lead->wa_number, $key)
                ? $gateway->sendText($lead->wa_number, $chatbot->serviceCallbackConfirmation())
                : WhatsAppSendResult::permanentFailure('service_unavailable', 'The service callback recipient is unavailable.'),
            default => WhatsAppSendResult::permanentFailure('unknown_session_action', 'Unknown customer session action.'),
        };
    }

    private function sendCustomerServiceSession(WhatsAppGateway $gateway, Lead $lead, ChatbotFlowService $chatbot): WhatsAppSendResult
    {
        $contact = $chatbot->serviceContact();
        $assignee = $chatbot->serviceAssignee();
        if ($contact === null && $assignee === null) {
            return WhatsAppSendResult::permanentFailure('service_unconfigured', 'Service contact is unavailable.');
        }

        $lines = array_filter([
            $contact !== null ? 'Contact Mahindra Service at '.$contact.'.' : null,
            $assignee !== null ? 'You can also request a callback from the service team.' : null,
        ]);

        if ($assignee !== null) {
            return $gateway->sendReplyButtons($lead->wa_number, implode("\n", $lines), [
                ['id' => 'chat:service_callback', 'title' => 'Request callback'],
            ]);
        }

        return $gateway->sendText($lead->wa_number, implode("\n", $lines));
    }

    /**
     * @param  array<string, scalar|null>  $placeholders
     * @return array{0: string, 1: WhatsAppSendResult}
     */
    private function dispatchViaGateway(
        WhatsAppGateway $gateway,
        Lead $lead,
        MessageLog $log,
        string $logicalName,
        string $language,
        array $placeholders,
        ?CatalogAsset $asset,
        bool $useSession,
    ): array {
        $disk = (string) config('udo.catalog_disk', 'local');
        $authorizeDispatch = $asset === null ? null : fn () => $this->authorizeCatalogDispatch($log, $asset, $useSession);

        if ($log->template_name === TemplateRegistry::FIRST_CONTACT_SESSION) {
            $intro = isset($placeholders['referrer_name']) ? $placeholders['referrer_name']." referred you to Mahindra UDO.\n" : '';

            return ['session_list', $useSession
                ? $gateway->sendInteractiveList(
                    $lead->wa_number,
                    $intro."Thank you for choosing CAI Mahindra. Which vehicle do you like?\nReply STOP to opt out.",
                    'Choose a vehicle',
                    [['title' => 'Vehicles', 'rows' => [['id' => 'model_select:UDO', 'title' => 'Mahindra UDO']]]],
                )
                : WhatsAppSendResult::permanentFailure('window_closed', 'The WhatsApp conversation window closed before the welcome could be sent.')];
        }

        if ($useSession && $logicalName === TemplateRegistry::CATALOG && $asset !== null) {
            if ($asset->file_type === 'pdf') {
                return [
                    'session_document',
                    $gateway->sendDocument($lead->wa_number, $disk, $asset->storage_key, $asset->original_name, ($placeholders['model_name'] ?? 'Mahindra UDO')."\nReply STOP to opt out.", $authorizeDispatch),
                ];
            }

            return [
                'session_image',
                $gateway->sendImage($lead->wa_number, $disk, $asset->storage_key, ($placeholders['model_name'] ?? 'Mahindra UDO')."\nReply STOP to opt out.", $authorizeDispatch),
            ];
        }

        if ($useSession && $logicalName === TemplateRegistry::PURCHASE_INTEREST_THANKS) {
            return ['session_text', $gateway->sendText($lead->wa_number,
                "Thank you for your interest in Mahindra. Our team will contact you shortly.\nReply STOP to opt out.")];
        }

        if ($useSession && $logicalName === TemplateRegistry::TEST_DRIVE_QUESTION) {
            return [
                'session_reply_buttons',
                $gateway->sendReplyButtons(
                    $lead->wa_number,
                    "Would you like to book a test drive?\nReply STOP to opt out.",
                    [
                        ['id' => 'test_drive_yes', 'title' => 'Yes'],
                        ['id' => 'test_drive_no', 'title' => 'No'],
                    ],
                ),
            ];
        }

        if ($useSession && in_array($logicalName, [TemplateRegistry::PURCHASE_INTEREST, TemplateRegistry::FINANCE_ASSISTANCE], true)) {
            $question = $logicalName === TemplateRegistry::PURCHASE_INTEREST
                ? 'Are you interested in purchasing a new Mahindra vehicle?'
                : 'Do you require assistance with vehicle finance?';

            return ['session_reply_buttons', $gateway->sendReplyButtons($lead->wa_number, $question."\nReply STOP to opt out.", [
                ['id' => $logicalName.':yes', 'title' => 'Yes'],
                ['id' => $logicalName.':no', 'title' => 'No'],
            ])];
        }

        if ($useSession && $logicalName === TemplateRegistry::TEST_DRIVE_FEEDBACK) {
            return ['session_text', $gateway->sendText(
                $lead->wa_number,
                "How was your Mahindra UDO test drive? Reply FEEDBACK followed by a rating from 1 to 5. You can add an optional comment after the rating.\nReply STOP to opt out.",
            )];
        }

        if ($useSession && $logicalName === TemplateRegistry::TEST_DRIVE_SLOT_CHOICE) {
            $drive = $lead->latestTestDrive;
            if ($lead->status !== LeadStatus::TestDriveRequested || config('udo.slot_strategy') !== 'driver_picked'
                || $drive === null || $drive->id !== (int) data_get($log->payload_redacted, 'slot_drive_id')
                || $drive->showroom_id !== null || $drive->attendance !== null) {
                return ['session_list', WhatsAppSendResult::permanentFailure('slot_superseded', 'The lead no longer needs a slot selection.')];
            }
            $rows = TestDriveSlot::available()->with('showroom:id,name')->orderBy('date')->orderBy('time_slot')->limit(10)->get()
                ->map(fn (TestDriveSlot $slot) => [
                    'id' => 'slot_select:'.$slot->id,
                    'title' => $slot->date->format('d M').' '.$slot->time_slot.' IST',
                    'description' => mb_substr($slot->showroom->name, 0, 72),
                ])->all();

            if ($rows === []) {
                return ['session_text', $gateway->sendText($lead->wa_number, "Your request was saved. Staff will confirm an available test-drive slot.\nReply STOP to opt out.")];
            }

            $log->update(['payload_redacted' => [
                ...$log->payload_redacted,
                'slot_offer' => [
                    'drive_id' => $drive->id,
                    'slot_ids' => array_map(fn (array $row): int => (int) substr($row['id'], strlen('slot_select:')), $rows),
                ],
            ]]);

            return ['session_list', $gateway->sendInteractiveList(
                $lead->wa_number, "Choose an available time for your Mahindra UDO test drive.\nReply STOP to opt out.",
                'Choose a slot', [['title' => 'Test-drive slots', 'rows' => $rows]],
            )];
        }

        if (in_array($logicalName, [TemplateRegistry::DECLINE_THANKS, TemplateRegistry::BOOKING_REFERRAL], true)) {
            $link = app(WhatsAppReferralService::class)->link($lead);
            if ($useSession) {
                $intro = $logicalName === TemplateRegistry::DECLINE_THANKS ? 'Thank you for your interest in Mahindra UDO.' : 'Thank you for booking a Mahindra UDO test drive.';
                if ($link !== null && config('udo.referral_intake') === 'web') {
                    return ['session_url_button', $gateway->sendUrlButton(
                        $lead->wa_number,
                        $intro."\nShare the referral form with someone interested in Mahindra UDO.\nReply STOP to opt out.",
                        'Open referral form',
                        $link,
                    )];
                }

                $referral = $link === null ? '' : "\nShare this link with someone who wants Mahindra UDO details: {$link}";
                if ($link !== null && str_starts_with($link, 'https://wa.me/')) {
                    $referral .= "\nAsk them to replace the name placeholder before sending.";
                }

                return ['session_text', $gateway->sendText($lead->wa_number, $intro.$referral."\nReply STOP to opt out.")];
            }
            if ($link !== null && app(TemplateRegistry::class)->managesFirstContactApproval()) {
                $placeholders['referral_url'] = $link;
            }
        }

        if ($log->payload_redacted['session_only'] ?? false) {
            return ['template', WhatsAppSendResult::permanentFailure('template_unmapped', 'The conversation window closed and no fallback template is configured.')];
        }

        $templates = app(TemplateRegistry::class);
        if ($templates->managesFirstContactApproval() && ! $templates->templateApproved([
            'name' => (string) $log->template_name, 'language' => $language,
        ], checkOnCacheMiss: true)) {
            return ['template', WhatsAppSendResult::permanentFailure(TemplateRegistry::APPROVAL_PENDING, 'Waiting for Meta to approve the WhatsApp template.')];
        }

        if ($logicalName === 'bulk_campaign') {
            $blocked = $this->authorizeBulkDispatch($lead, requiresSession: false);
            if ($blocked !== null) {
                return ['template', $blocked];
            }
        }

        $media = $asset !== null ? [
            'file_type' => $asset->file_type,
            'disk' => $disk,
            'storage_key' => $asset->storage_key,
            'filename' => $asset->original_name,
        ] : null;

        $quickReplies = match ($logicalName) {
            'purchase_interest_question' => ['purchase_interest:yes', 'purchase_interest:no'],
            'finance_question' => ['finance_assistance:yes', 'finance_assistance:no'],
            'vehicle_booking_question' => ['booking_response:yes', 'booking_response:no'],
            TemplateRegistry::FIRST_CONTACT, TemplateRegistry::FIRST_CONTACT_REFERRAL => [$templates->managesFirstContactApproval() ? 'open_udo_menu' : 'model_select:UDO'],
            TemplateRegistry::TEST_DRIVE_QUESTION => ['test_drive_yes', 'test_drive_no'],
            TemplateRegistry::PURCHASE_INTEREST, TemplateRegistry::FINANCE_ASSISTANCE => [$logicalName.':yes', $logicalName.':no'],
            default => [],
        };

        return [
            'template',
            $gateway->sendTemplate(
                $lead->wa_number,
                (string) $log->template_name,
                $language,
                TemplateRegistry::orderedBody($logicalName, $placeholders),
                $media,
                $quickReplies,
                namedParameters: $logicalName === TemplateRegistry::TEST_DRIVE_CONFIRMATION,
                authorizeDispatch: $authorizeDispatch,
            ),
        ];
    }
}
