<?php

namespace App\Jobs;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Models\CatalogAsset;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\TestDrive;
use App\Services\LeadStateMachine;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\FaqAnswer;
use App\Services\WhatsApp\WhatsAppSendResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SendWhatsAppMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public function __construct(public readonly int $messageLogId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->messageLogId))->releaseAfter(15)->expireAfter(80)];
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

        if ($log->provider_id !== null || $log->status !== 'queued') {
            return;
        }

        $lead = $log->lead;

        // Re-check consent, suppression, and lead status at job execution time.
        $blockedReason = $outbound->canSendToLead($lead);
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

        if ($log->message_type === 'session_faq') {
            $actualType = 'session_faq';
            $result = $this->sendFaq($gateway, $outbound, $faqAnswer, $lead, $meta['faq_match'] ?? []);
        } else {
            $useSession = $allowSession && $outbound->hasOpenCustomerWindow($lead);
            [$actualType, $result] = $this->dispatchViaGateway($gateway, $lead, $log, $logicalName, $language, $placeholders, $asset, $useSession);

            if ($useSession && $result->errorCode === '131047') {
                [$actualType, $result] = $this->dispatchViaGateway($gateway, $lead, $log, $logicalName, $language, $placeholders, $asset, false);
            }
        }

        if ($result->accepted) {
            DB::transaction(function () use ($log, $lead, $actualType, $result, $targetStatusValue, $testDriveId, $stateMachine, $outbound): void {
                $lockedLog = MessageLog::lockForUpdate()->findOrFail($log->id);
                $lockedLead = Lead::lockForUpdate()->findOrFail($lead->id);

                $lockedLog->update([
                    'message_type' => $actualType,
                    'provider_id' => $result->providerId,
                    'status' => 'sent',
                    'error_code' => null,
                    'error' => null,
                    'sent_at' => CarbonImmutable::now('UTC'),
                ]);

                if ($targetStatusValue !== null && $this->isCurrentConfirmation($log->id, $testDriveId)) {
                    $targetStatus = LeadStatus::from($targetStatusValue);
                    if (LeadStateMachine::canTransition($lockedLead->status, $targetStatus)) {
                        $lockedLead = $stateMachine->transition($lockedLead, $targetStatus, null, [
                            'provider_id' => $result->providerId,
                            ...($testDriveId === null ? [] : ['test_drive_id' => $testDriveId]),
                        ]);

                        if ($targetStatus === LeadStatus::CatalogSent) {
                            $outbound->queueTestDriveQuestion($lockedLead, "catalog_sent:{$lockedLead->id}");
                        }
                    }
                }
            }, 3);

            return;
        }

        $willRetry = $result->isTransientFailure() && $this->attempts() < $this->tries;
        $log->update([
            'message_type' => $actualType,
            'status' => $willRetry ? 'queued' : 'failed',
            'error_code' => $result->errorCode,
            'error' => $result->errorMessage,
        ]);

        if ($willRetry) {
            $delays = $this->backoff();
            $delay = $delays[min($this->attempts() - 1, count($delays) - 1)];
            $this->release($delay);

            return;
        }

        $this->fail(new RuntimeException($result->errorMessage ?? 'Permanent WhatsApp delivery failure.'));
    }

    public function failed(): void
    {
        MessageLog::whereKey($this->messageLogId)
            ->where('status', 'queued')
            ->whereNull('provider_id')
            ->update([
                'status' => 'failed',
                'error_code' => 'queue_failed',
                'error' => 'The WhatsApp queue job could not complete.',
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

        if ($useSession && $logicalName === TemplateRegistry::CATALOG && $asset !== null) {
            if ($asset->file_type === 'pdf') {
                return [
                    'session_document',
                    $gateway->sendDocument($lead->wa_number, $disk, $asset->storage_key, $asset->original_name, ($placeholders['model_name'] ?? 'Mahindra UDO')."\nReply STOP to opt out."),
                ];
            }

            return [
                'session_image',
                $gateway->sendImage($lead->wa_number, $disk, $asset->storage_key, ($placeholders['model_name'] ?? 'Mahindra UDO')."\nReply STOP to opt out."),
            ];
        }

        if ($useSession && $logicalName === TemplateRegistry::TEST_DRIVE_QUESTION) {
            return [
                'session_reply_buttons',
                $gateway->sendReplyButtons(
                    $lead->wa_number,
                    "Would you like to book a Mahindra UDO test drive?\nReply STOP to opt out.",
                    [
                        ['id' => 'test_drive_yes', 'title' => 'Yes'],
                        ['id' => 'test_drive_no', 'title' => 'No'],
                    ],
                ),
            ];
        }

        $media = $asset !== null ? [
            'file_type' => $asset->file_type,
            'disk' => $disk,
            'storage_key' => $asset->storage_key,
            'filename' => $asset->original_name,
        ] : null;

        $quickReplies = match ($logicalName) {
            TemplateRegistry::FIRST_CONTACT => ['model_select:UDO'],
            TemplateRegistry::TEST_DRIVE_QUESTION => ['test_drive_yes', 'test_drive_no'],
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
            ),
        ];
    }
}
