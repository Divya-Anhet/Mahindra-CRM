<?php

namespace App\Jobs;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Models\CatalogAsset;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Services\LeadStateMachine;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\WhatsAppSendResult;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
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

    public function handle(
        WhatsAppGateway $gateway,
        OutboundMessageService $outbound,
        LeadStateMachine $stateMachine,
    ): void {
        $log = MessageLog::with('lead')->find($this->messageLogId);
        if ($log === null || $log->lead === null) {
            return;
        }

        if (in_array($log->status, ['sent', 'delivered', 'read'], true)) {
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

        $useSession = $allowSession && $outbound->hasOpenCustomerWindow($lead);
        [$actualType, $result] = $this->dispatchViaGateway($gateway, $lead, $log, $logicalName, $language, $placeholders, $asset, $useSession);

        if ($result->accepted) {
            $followUpCatalogLead = null;

            DB::transaction(function () use ($log, $lead, $actualType, $result, $targetStatusValue, $stateMachine, &$followUpCatalogLead): void {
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

                if ($targetStatusValue !== null) {
                    $targetStatus = LeadStatus::from($targetStatusValue);
                    if (LeadStateMachine::canTransition($lockedLead->status, $targetStatus)) {
                        $lockedLead = $stateMachine->transition($lockedLead, $targetStatus, null, [
                            'provider_id' => $result->providerId,
                        ]);

                        if ($targetStatus === LeadStatus::CatalogSent) {
                            $followUpCatalogLead = $lockedLead;
                        }
                    }
                }
            }, 3);

            if ($followUpCatalogLead !== null) {
                $outbound->queueTestDriveQuestion($followUpCatalogLead, "catalog_sent:{$followUpCatalogLead->id}");
            }

            return;
        }

        $log->update([
            'message_type' => $actualType,
            'status' => 'failed',
            'error_code' => $result->errorCode,
            'error' => $result->errorMessage,
        ]);

        if ($result->isTransientFailure()) {
            if ($this->attempts() >= $this->tries) {
                $this->fail(new RuntimeException($result->errorMessage ?? 'Transient WhatsApp delivery error after retries.'));

                return;
            }

            $delays = $this->backoff();
            $delay = $delays[min($this->attempts() - 1, count($delays) - 1)];
            $this->release($delay);

            return;
        }

        $this->fail(new RuntimeException($result->errorMessage ?? 'Permanent WhatsApp delivery failure.'));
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
                    $gateway->sendDocument($lead->wa_number, $disk, $asset->storage_key, $asset->original_name, $placeholders['model_name'] ?? null),
                ];
            }

            return [
                'session_image',
                $gateway->sendImage($lead->wa_number, $disk, $asset->storage_key, $placeholders['model_name'] ?? null),
            ];
        }

        if ($useSession && $logicalName === TemplateRegistry::TEST_DRIVE_QUESTION) {
            return [
                'session_reply_buttons',
                $gateway->sendReplyButtons(
                    $lead->wa_number,
                    'Would you like to book a Mahindra UDO test drive?',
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

        return [
            'template',
            $gateway->sendTemplate($lead->wa_number, (string) $log->template_name, $language, $placeholders, $media),
        ];
    }
}
