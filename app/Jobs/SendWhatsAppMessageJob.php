<?php

namespace App\Jobs;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Models\CatalogAsset;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\TestDrive;
use App\Models\TestDriveSlot;
use App\Models\VehicleModel;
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
use App\Support\UdoLanguage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendWhatsAppMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $maxExceptions = 4;

    public function __construct(
        public readonly int $messageLogId,
        public readonly bool $isBulkCampaign = false,
    ) {
        $queue = config($isBulkCampaign ? 'udo.whatsapp_queues.bulk' : 'udo.whatsapp_queues.interactive');
        if (is_string($queue) && trim($queue) !== '') {
            $this->onQueue(trim($queue));
        }
    }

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
        $workerStartedAtMs = (int) round(microtime(true) * 1000);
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
        $sessionConsentId = data_get($log->payload_redacted, 'consent_id');
        if ($customerSession && $blockedReason === null && $sessionConsentId !== null
            && (int) $lead->consents()->whereNull('withdrawn_at')->max('id') !== (int) $sessionConsentId) {
            $blockedReason = 'consent_withdrawn';
        }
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
        if (in_array($logicalName, [TemplateRegistry::TEST_DRIVE_FEEDBACK, TemplateRegistry::TEST_DRIVE_FEEDBACK_THANKS], true)
            && ($consentId = data_get($meta, 'consent_id')) !== null
            && ! $lead->consents()->whereKey($consentId)->whereNull('withdrawn_at')->exists()) {
            $log->update(['status' => 'failed', 'error_code' => 'consent_withdrawn']);

            return;
        }
        if ($logicalName === TemplateRegistry::TEST_DRIVE_QUESTION && config('udo.whatsapp_documented_journey')
            && app(WhatsAppJourney::class)->currentDecision($lead, TemplateRegistry::PURCHASE_INTEREST) === false) {
            $log->update(['status' => 'failed', 'error_code' => 'purchase_interest_declined']);

            return;
        }
        $language = (string) ($meta['language'] ?? $lead->language);
        if (UdoLanguage::base($language) !== UdoLanguage::base($lead->language)) {
            $log->update(['status' => 'failed', 'error_code' => 'language_changed', 'error' => 'The lead language changed before delivery.']);

            return;
        }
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

        $metaRequestAtMs = (int) round(microtime(true) * 1000);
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
            // A mapped confirmation can use its approved copy in an open chat.
            // Unlike ordinary session messages it still requires Meta approval.
            $mappedSession = TemplateRegistry::supportsApprovedSession($logicalName)
                && app(TemplateRegistry::class)->managesFirstContactApproval();
            $useSession = ($allowSession || $mappedSession) && $outbound->hasOpenCustomerWindow($lead);
            [$actualType, $result] = $this->dispatchViaGateway($gateway, $lead, $log, $logicalName, $language, $placeholders, $asset, $useSession);

            if ($useSession && $actualType !== 'template' && ! $result->accepted && $result->errorCode === '131047' && ! $result->outcomeUncertain) {
                $this->clearCatalogAuthorization($log);
                $freshLead = $lead->fresh();
                if ($freshLead === null || $freshLead->wa_number !== $lead->wa_number || $outbound->canSendToLead($freshLead) !== null) {
                    $result = WhatsAppSendResult::permanentFailure(
                        $freshLead === null || $freshLead->wa_number !== $lead->wa_number ? 'recipient_changed' : ($outbound->canSendToLead($freshLead) ?? 'consent_withdrawn'),
                        'Recipient is no longer eligible for fallback template delivery.',
                    );
                } else {
                    [$actualType, $result] = $this->dispatchViaGateway($gateway, $freshLead, $log, $logicalName, $language, $placeholders, $asset, false);
                }
            }
            $meta = $log->payload_redacted ?? $meta;
        }
        $metaCompletedAtMs = (int) round(microtime(true) * 1000);
        $existingTiming = is_array($meta['timing'] ?? null) ? $meta['timing'] : [];
        $queuedAtMs = isset($existingTiming['queued_at_ms']) && is_int($existingTiming['queued_at_ms'])
            ? $existingTiming['queued_at_ms']
            : ($log->created_at !== null ? (int) $log->created_at->getTimestampMs() : $workerStartedAtMs);
        $timing = [
            ...$existingTiming,
            'queued_at_ms' => $queuedAtMs,
            'worker_started_at_ms' => $workerStartedAtMs,
            'meta_request_at_ms' => $metaRequestAtMs,
            'meta_completed_at_ms' => $metaCompletedAtMs,
            'queue_wait_ms' => max(0, $workerStartedAtMs - $queuedAtMs),
            'app_prep_ms' => max(0, $metaRequestAtMs - $workerStartedAtMs),
            'meta_http_ms' => max(0, $metaCompletedAtMs - $metaRequestAtMs),
            'app_total_ms' => max(0, $metaCompletedAtMs - $queuedAtMs),
        ];
        $meta['timing'] = $timing;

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

        if ($actualType === 'template' && in_array($result->errorCode, ['132001', '132015', '132016'], true)) {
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
            DB::transaction(function () use ($log, $lead, $endedDispatch, $result): void {
                $lockedLead = Lead::lockForUpdate()->find($lead->id);
                if ($lockedLead === null || $lockedLead->anonymized_at !== null) {
                    MessageLog::whereKey($log->id)->whereNull('provider_id')->update([
                        'payload_redacted' => [],
                        'status' => 'failed',
                        'error_code' => 'data_erasure',
                        'error' => null,
                    ]);

                    return;
                }

                MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')->update([
                    ...$endedDispatch,
                    'error_code' => $result->errorCode,
                    'error' => $result->errorMessage,
                ]);
            }, 3);

            return;
        }

        if ($result->accepted) {
            DB::transaction(function () use ($log, $lead, $actualType, $result, $targetStatusValue, $testDriveId, $stateMachine, $outbound, $endedDispatch, $meta, $timing): void {
                $lockedLead = Lead::lockForUpdate()->findOrFail($lead->id);
                $lockedLog = MessageLog::lockForUpdate()->findOrFail($log->id);

                $isAnonymized = $lockedLead->anonymized_at !== null;
                $finalPayload = $endedDispatch !== []
                    ? array_replace($endedDispatch['payload_redacted'], ['timing' => $timing])
                    : array_replace($lockedLog->payload_redacted ?? $meta, ['timing' => $timing]);
                $lockedLog->update([
                    'payload_redacted' => $isAnonymized ? [] : $finalPayload,
                    'message_type' => $actualType,
                    'provider_id' => $result->providerId,
                    'status' => 'sent',
                    'error_code' => null,
                    'error' => null,
                    'sent_at' => CarbonImmutable::now('UTC'),
                ]);

                if ($isAnonymized) {
                    return;
                }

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
                            if (config('udo.slot_strategy') === 'driver_picked') {
                                $journey = app(WhatsAppJourney::class);
                                if (config('udo.whatsapp_documented_journey')) {
                                    $journey->queueFinanceIfReady($lockedLead);
                                } elseif (config('udo.client_whatsapp_journey')
                                    && $journey->currentDecision($lockedLead, 'test_drive_response') === true
                                    && $journey->currentDecision($lockedLead, 'finance_assistance') === null
                                    && $journey->latestAttempt($lockedLead, 'finance_question') === null) {
                                    $outbound->queueCustomerTemplate($lockedLead, 'finance_question', 'drive:'.$testDriveId);
                                }
                            }
                            $outbound->queueBookingReferral($lockedLead, $testDriveId);
                        }
                    }
                }
            }, 3);

            if ($result->providerId !== null) {
                app(DeliveryStatuses::class)->reconcile($result->providerId);
            }
            Log::info('whatsapp.delivery.timing', [
                'message_log_id' => $log->id,
                'lead_id' => $lead->id,
                'logical_template' => $logicalName !== '' ? $logicalName : ($meta['session_action'] ?? $log->template_name),
                'message_type' => $actualType,
                'queue' => $this->queue ?? 'default',
                'status' => 'sent',
                'queue_wait_ms' => $timing['queue_wait_ms'],
                'app_prep_ms' => $timing['app_prep_ms'],
                'meta_http_ms' => $timing['meta_http_ms'],
                'app_total_ms' => $timing['app_total_ms'],
            ]);
            $this->closeJourney($log);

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
        $skipFollowUp = DB::transaction(function () use ($log, $lead, $asset, $failure): bool {
            $lockedLead = Lead::lockForUpdate()->find($lead->id);
            if ($lockedLead === null || $lockedLead->anonymized_at !== null) {
                MessageLog::whereKey($log->id)->whereNull('provider_id')->update([
                    'payload_redacted' => [],
                    'status' => 'failed',
                    'error_code' => 'data_erasure',
                    'error' => null,
                ]);

                return true;
            }
            if ($asset !== null) {
                $updated = MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')
                    ->update($log->fill($failure)->getDirty());
            } else {
                $updated = MessageLog::whereKey($log->id)->where('status', 'queued')->whereNull('provider_id')
                    ->update($failure);
            }

            return $updated === 0;
        }, 3);

        if ($skipFollowUp) {
            return;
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
        $log = MessageLog::with('lead')->find($this->messageLogId);
        $this->recordFailure($log);
    }

    /** A referral sent after the final answer can complete the enquiry. */
    private function closeJourney(MessageLog $log): void
    {
        $log->refresh();
        if ($log->lead === null || ! in_array($log->status, ['sent', 'delivered', 'read'], true)) {
            return;
        }

        $logical = data_get($log->payload_redacted, 'logical_template');
        if (in_array($logical, [TemplateRegistry::DECLINE_THANKS, TemplateRegistry::BOOKING_REFERRAL], true)) {
            app(WhatsAppJourney::class)->sendClosingMessage($log->lead);
        }
    }

    private function recordFailure(?MessageLog $log): void
    {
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
            if ($current === null || ! $current->approved || $current->language !== $lead->language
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

        return $gateway->sendText($currentLead->wa_number, $answer);
    }

    private function isCurrentConfirmation(int $messageLogId, ?int $testDriveId): bool
    {
        return $testDriveId === null || TestDrive::whereKey($testDriveId)
            ->where('confirmation_message_id', $messageLogId)
            ->exists();
    }

    private function authorizeBulkDispatch(Lead $recipient, bool $requiresSession, ?string $templateLanguage = null): ?WhatsAppSendResult
    {
        // Re-read after provider I/O, using the same lead lock as STOP. Never hold it over HTTP.
        return DB::transaction(function () use ($recipient, $requiresSession, $templateLanguage): ?WhatsAppSendResult {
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

            if ($templateLanguage !== null && UdoLanguage::base($templateLanguage) !== UdoLanguage::base($lead->language)) {
                return WhatsAppSendResult::permanentFailure('language_changed', 'The lead language changed before delivery.');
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

        $body = filled($campaign->body) ? $campaign->body : null;
        if ($body === null && ! in_array($campaign->attachment_type, ['pdf', 'image'], true)) {
            return WhatsAppSendResult::permanentFailure('campaign_empty', 'The campaign has no message or attachment.');
        }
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
        $text = fn (string $value): string => UdoLanguage::text($lead->language, $value);
        if (! $chatbot->whatsappEnabled() || ! $outbound->hasOpenCustomerWindow($lead)) {
            return WhatsAppSendResult::permanentFailure('window_closed', 'The customer messaging session is unavailable.');
        }

        return match ($action) {
            'chat_welcome' => $gateway->sendReplyButtons($lead->wa_number, $text($chatbot->welcomeMessage()), [
                ['id' => 'chat:sales', 'title' => $text('Sales')],
                ['id' => 'chat:service', 'title' => $text('Service')],
            ]),
            'chat_menu' => $gateway->sendReplyButtons($lead->wa_number, $text('How can we assist you today?'), [
                ['id' => 'chat:sales', 'title' => $text('Sales')],
                ['id' => 'chat:service', 'title' => $text('Service')],
            ]),
            'journey_closing' => ($closing = WhatsAppJourney::closingText($lead->language)) === null
                ? WhatsAppSendResult::permanentFailure('closing_unconfigured', 'The closing message has no approved wording for this language.')
                : $gateway->sendText($lead->wa_number, $closing),
            'chat_sales' => $gateway->sendText($lead->wa_number, implode("\n", array_filter([
                $text($chatbot->salesInfo()),
                $chatbot->salesContact() !== null ? $text('Sales contact').': '.$chatbot->salesContact() : null,
                $chatbot->hasSalesCallback($lead, $key)
                    ? $text('Our sales team will follow up on your enquiry.')
                    : $text('Sales callbacks are temporarily unavailable.'),
            ]))),
            'chat_service' => $this->sendCustomerServiceSession($gateway, $lead, $chatbot),
            'chat_service_callback' => $chatbot->hasServiceCallback($lead->wa_number, $key)
                ? $gateway->sendText($lead->wa_number, $text($chatbot->serviceCallbackConfirmation()))
                : WhatsAppSendResult::permanentFailure('service_unavailable', 'The service callback recipient is unavailable.'),
            default => WhatsAppSendResult::permanentFailure('unknown_session_action', 'Unknown customer session action.'),
        };
    }

    private function sendCustomerServiceSession(WhatsAppGateway $gateway, Lead $lead, ChatbotFlowService $chatbot): WhatsAppSendResult
    {
        $text = fn (string $value): string => UdoLanguage::text($lead->language, $value);
        $contact = $chatbot->serviceContact();
        $assignee = $chatbot->serviceAssignee();
        if ($contact === null && $assignee === null) {
            return WhatsAppSendResult::permanentFailure('service_unconfigured', 'Service contact is unavailable.');
        }

        $lines = array_filter([
            $contact !== null ? $text('Contact Mahindra Service at').' '.$contact.'.' : null,
            $assignee !== null ? $text('You can also request a callback from the service team.') : null,
        ]);

        if ($assignee !== null) {
            return $gateway->sendReplyButtons($lead->wa_number, implode("\n", $lines), [
                ['id' => 'chat:service_callback', 'title' => $text('Request callback')],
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
        $text = fn (string $value): string => UdoLanguage::text($lead->language, $value);
        $authorizeDispatch = $asset === null ? null : fn () => $this->authorizeCatalogDispatch($log, $asset, $useSession);
        $clearAuthorization = $asset === null ? null : fn () => $this->clearCatalogAuthorization($log);

        if ($log->template_name === TemplateRegistry::FIRST_CONTACT_SESSION) {
            $intro = isset($placeholders['referrer_name']) ? str_replace(':name', $placeholders['referrer_name'], $text(':name referred you to Mahindra UDO.'))."\n" : '';
            if (! $useSession) {
                return ['session_list', WhatsAppSendResult::permanentFailure('window_closed', 'The WhatsApp conversation window closed before the welcome could be sent.')];
            }

            $models = VehicleModel::where('active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'code', 'display_name']);
            $rows = [];
            if ($models->isEmpty()) {
                return ['session_list', WhatsAppSendResult::permanentFailure('no_active_vehicle_models', 'No active vehicle models are configured.')];
            } elseif ($models->count() <= 10) {
                foreach ($models as $model) {
                    $rows[] = ['id' => 'model_select:'.$model->code, 'title' => mb_substr($model->display_name, 0, 24)];
                }
            } else {
                // Respect Meta's 10-row interactive list cap by paginating 9 active models per page plus a navigation row.
                $pageSize = 9;
                $totalPages = (int) ceil($models->count() / $pageSize);
                $page = max(1, min($totalPages, (int) ($placeholders['menu_page'] ?? 1)));
                $slice = $models->slice(($page - 1) * $pageSize, $pageSize);
                foreach ($slice as $model) {
                    $rows[] = ['id' => 'model_select:'.$model->code, 'title' => mb_substr($model->display_name, 0, 24)];
                }
                $nextPage = $page < $totalPages ? $page + 1 : 1;
                $rows[] = [
                    'id' => 'model_menu_page:'.$nextPage,
                    'title' => mb_substr($page < $totalPages ? $text('More vehicles') : $text('Back to first vehicles'), 0, 24),
                ];
            }

            return ['session_list', $gateway->sendInteractiveList(
                $lead->wa_number,
                $intro.$text('Thank you for choosing CAI Mahindra. Which vehicle do you like?'),
                $text('Choose a vehicle'),
                [['title' => $text('Vehicles'), 'rows' => $rows]],
            )];
        }

        if ($useSession && $logicalName === TemplateRegistry::CATALOG && $asset !== null) {
            if ($asset->file_type === 'pdf') {
                return [
                    'session_document',
                    $gateway->sendDocument($lead->wa_number, $disk, $asset->storage_key, $asset->original_name, $placeholders['model_name'] ?? 'Mahindra UDO', $authorizeDispatch, $clearAuthorization),
                ];
            }

            return [
                'session_image',
                $gateway->sendImage($lead->wa_number, $disk, $asset->storage_key, $placeholders['model_name'] ?? 'Mahindra UDO', $authorizeDispatch, $clearAuthorization),
            ];
        }

        if ($useSession && $logicalName === TemplateRegistry::PURCHASE_INTEREST_THANKS) {
            return ['session_text', $gateway->sendText($lead->wa_number,
                $text('Thank you for your interest in Mahindra. Our team will contact you shortly.'))];
        }

        if ($useSession && $logicalName === TemplateRegistry::TEST_DRIVE_QUESTION) {
            return [
                'session_reply_buttons',
                $gateway->sendReplyButtons(
                    $lead->wa_number,
                    $text('Would you like to book a test drive?'),
                    [
                        ['id' => 'test_drive_yes', 'title' => $text('Yes')],
                        ['id' => 'test_drive_no', 'title' => $text('No')],
                    ],
                ),
            ];
        }

        if ($useSession && in_array($logicalName, [TemplateRegistry::PURCHASE_INTEREST, TemplateRegistry::FINANCE_ASSISTANCE], true)) {
            $question = $logicalName === TemplateRegistry::PURCHASE_INTEREST
                ? $text('Are you interested in purchasing a new Mahindra vehicle?')
                : $text('Do you require assistance with vehicle finance?');

            return ['session_reply_buttons', $gateway->sendReplyButtons($lead->wa_number, $question, [
                ['id' => $logicalName.':yes', 'title' => $text('Yes')],
                ['id' => $logicalName.':no', 'title' => $text('No')],
            ])];
        }

        if ($logicalName === TemplateRegistry::TEST_DRIVE_FEEDBACK_THANKS) {
            return ['session_text', $useSession
                ? $gateway->sendText($lead->wa_number, $text('Thanks for your feedback. To tell us more, reply to this message with a comment.'))
                : WhatsAppSendResult::permanentFailure('window_closed', 'The feedback conversation window closed.')];
        }

        if ($logicalName === TemplateRegistry::TEST_DRIVE_FEEDBACK && $useSession) {
            $rows = [];
            foreach (['Very poor', 'Poor', 'Okay', 'Good', 'Excellent'] as $index => $label) {
                $rating = $index + 1;
                $rows[] = [
                    'id' => "feedback_rate:{$log->id}:{$rating}",
                    'title' => str_repeat('⭐', $rating).' '.$rating,
                    'description' => $text($label),
                ];
            }

            return ['session_list', $gateway->sendInteractiveList(
                $lead->wa_number, $text('How was your Mahindra UDO test drive?'),
                $text('Rate test drive'), [['title' => $text('Test-drive rating'), 'rows' => $rows]],
            )];
        }

        if ($logicalName === TemplateRegistry::TEST_DRIVE_FEEDBACK) {
            if ($log->template_name === TemplateRegistry::TEST_DRIVE_FEEDBACK.'_session') {
                return ['session_list', WhatsAppSendResult::permanentFailure('window_closed', 'The feedback conversation window closed.')];
            }

            $registry = app(TemplateRegistry::class);
            $invitation = $registry->resolve(TemplateRegistry::TEST_DRIVE_FEEDBACK_INVITATION, $lead->language);
            if ($invitation !== null) {
                $approved = ! $registry->managesFirstContactApproval() || $registry->templateApproved($invitation, checkOnCacheMiss: true);
                $current = $lead->fresh();
                $outbound = app(OutboundMessageService::class);
                $consentId = data_get($log->payload_redacted, 'consent_id');
                if ($current === null || $current->wa_number !== $lead->wa_number
                    || $outbound->canSendToLead($current) !== null
                    || ($consentId !== null && ! $current->consents()->whereKey($consentId)->whereNull('withdrawn_at')->exists())) {
                    return ['feedback_invitation', WhatsAppSendResult::permanentFailure('consent_withdrawn', 'Feedback consent is no longer active.')];
                }
                if (UdoLanguage::base($current->language) !== UdoLanguage::base($language)) {
                    return ['feedback_invitation', WhatsAppSendResult::permanentFailure('language_changed', 'The lead language changed before feedback delivery.')];
                }
                if ($approved) {
                    $log->payload_redacted = [...$log->payload_redacted, 'feedback_invitation_template' => $invitation['name']];

                    return ['feedback_invitation', $gateway->sendTemplate(
                        $current->wa_number, $invitation['name'], $invitation['language'], quickReplies: ["feedback_open:{$log->id}"],
                    )];
                }
            }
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
                return ['session_text', $gateway->sendText($lead->wa_number, $text('Your request was saved. Staff will confirm an available test-drive slot.'))];
            }

            $log->update(['payload_redacted' => [
                ...$log->payload_redacted,
                'slot_offer' => [
                    'drive_id' => $drive->id,
                    'slot_ids' => array_map(fn (array $row): int => (int) substr($row['id'], strlen('slot_select:')), $rows),
                ],
            ]]);

            return ['session_list', $gateway->sendInteractiveList(
                $lead->wa_number, $text('We received your Mahindra UDO test-drive request. Choose an available time to confirm your appointment.'),
                $text('Choose a slot'), [['title' => $text('Test-drive slots'), 'rows' => $rows]],
            )];
        }

        if (in_array($logicalName, [TemplateRegistry::DECLINE_THANKS, TemplateRegistry::BOOKING_REFERRAL], true)) {
            $link = app(WhatsAppReferralService::class)->link($lead);
            if ($useSession) {
                $intro = $logicalName === TemplateRegistry::DECLINE_THANKS ? $text('Thank you for your interest in Mahindra UDO.') : $text('Thank you for booking a Mahindra UDO test drive.');
                if ($logicalName === TemplateRegistry::DECLINE_THANKS && $link !== null) {
                    $intro .= ' '.$text('You may be eligible for rewards through our referral programme.');
                }
                if ($link !== null && config('udo.referral_intake') === 'web') {
                    return ['session_url_button', $gateway->sendUrlButton(
                        $lead->wa_number,
                        $intro."\n".$text('Share the referral form with someone interested in Mahindra UDO.'),
                        $text('Open referral form'),
                        $link,
                    )];
                }

                $referral = $link === null ? '' : "\n".$text('Share this link with someone who wants Mahindra UDO details').": {$link}";
                if ($link !== null && str_starts_with($link, 'https://wa.me/')) {
                    $referral .= "\n".$text('Ask them to replace the name placeholder before sending.');
                }

                return ['session_text', $gateway->sendText($lead->wa_number, $intro.$referral)];
            }
            if ($link !== null && app(TemplateRegistry::class)->managesFirstContactApproval()) {
                $placeholders['referral_url'] = $link;
            }
        }

        if ($log->payload_redacted['session_only'] ?? false) {
            return ['template', WhatsAppSendResult::permanentFailure('template_unmapped', 'The conversation window closed and no fallback template is configured.')];
        }

        $templates = app(TemplateRegistry::class);
        $copy = [];
        if ($templates->managesFirstContactApproval()) {
            $copy = $templates->approvedCopy([
                'name' => (string) $log->template_name, 'language' => $language,
            ], checkOnCacheMiss: true);
            if ($copy === null) {
                return ['template', WhatsAppSendResult::permanentFailure(TemplateRegistry::APPROVAL_PENDING, 'Waiting for Meta to approve the WhatsApp template.')];
            }
        }

        if ($logicalName === 'bulk_campaign') {
            $blocked = $this->authorizeBulkDispatch($lead, requiresSession: false, templateLanguage: $language);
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

        $parameters = TemplateRegistry::orderedBody($logicalName, $placeholders);
        $named = $logicalName === TemplateRegistry::TEST_DRIVE_CONFIRMATION;

        // Re-verify fresh lead eligibility after any preceding approval lookup or rejected session I/O
        // so a concurrent STOP, consent withdrawal, erasure, or number change blocks template dispatch.
        $current = $lead->fresh();
        $outbound = app(OutboundMessageService::class);
        $consentId = data_get($log->payload_redacted, 'consent_id');
        if ($current === null || $current->wa_number !== $lead->wa_number) {
            return ['template', WhatsAppSendResult::permanentFailure('recipient_changed', 'The recipient changed during preparation.')];
        }
        $blocked = $outbound->canSendToLead($current);
        if ($blocked !== null || ($consentId !== null && ! $current->consents()->whereKey($consentId)->whereNull('withdrawn_at')->exists())) {
            return ['template', WhatsAppSendResult::permanentFailure($blocked ?? 'consent_withdrawn', 'Consent is no longer active.')];
        }
        if (TemplateRegistry::supportsApprovedSession($logicalName)
            && ! $this->isCurrentConfirmation($log->id, data_get($log->payload_redacted, 'test_drive_id'))) {
            return ['template', WhatsAppSendResult::permanentFailure('slot_superseded', 'A newer test-drive slot replaced this confirmation.')];
        }

        if (TemplateRegistry::supportsApprovedSession($logicalName) && $templates->managesFirstContactApproval()) {
            $body = $useSession ? TemplateRegistry::sessionBody($copy, $parameters, $named, $quickReplies) : null;
            if ($body !== null && $outbound->hasOpenCustomerWindow($current)) {
                if ($quickReplies === []) {
                    return ['session_text', $gateway->sendText($current->wa_number, $body)];
                }

                $buttons = array_map(fn ($id, $title) => ['id' => $id, 'title' => $title], $quickReplies, $copy['buttons']);

                return ['session_reply_buttons', $gateway->sendReplyButtons($current->wa_number, $body, $buttons)];
            }
        }

        return [
            'template',
            $gateway->sendTemplate(
                $current->wa_number,
                (string) $log->template_name,
                $language,
                $parameters,
                $media,
                $quickReplies,
                namedParameters: $named,
                authorizeDispatch: $authorizeDispatch,
                clearAuthorization: $clearAuthorization,
            ),
        ];
    }
}
