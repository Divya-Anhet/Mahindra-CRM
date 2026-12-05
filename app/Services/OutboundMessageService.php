<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\CatalogAsset;
use App\Models\Consent;
use App\Models\Lead;
use App\Models\MessageLog;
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
        if ($lead->status === LeadStatus::Lost) {
            return 'lead_lost';
        }

        $hasActiveConsent = Consent::where('lead_id', $lead->id)
            ->whereNull('withdrawn_at')
            ->exists();

        if (! $hasActiveConsent) {
            return 'consent_withdrawn';
        }

        $hash = MobileNumber::hashForSuppression($lead->wa_number);
        if (Suppression::where('number_hash', $hash)->exists()) {
            return 'suppressed';
        }

        return null;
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
            'payload_redacted' => ['faq_match' => $match],
            'transition_key' => 'faq:'.hash('sha256', $providerMessageId),
        ]);

        SendWhatsAppMessageJob::dispatch($log->id)->afterCommit();

        return true;
    }

    public function queueFirstContact(Lead $lead): ?MessageLog
    {
        return $this->queueSend(
            lead: $lead,
            logicalName: TemplateRegistry::FIRST_CONTACT,
            transitionKey: "lead_captured:{$lead->id}",
            placeholders: [
                'driver_name' => $lead->name,
                'stand_name' => $lead->stand?->name ?? '',
            ],
            allowSession: false,
            targetStatusOnAccept: LeadStatus::WhatsappSent,
        );
    }

    public function queueCatalog(Lead $lead, VehicleModel $model, string $transitionKey): ?MessageLog
    {
        $asset = CatalogAsset::where('model_id', $model->id)
            ->where('language', $lead->language)
            ->where('approved', true)
            ->orderByDesc('id')
            ->first();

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
        return $this->queueSend(
            lead: $lead,
            logicalName: TemplateRegistry::DECLINE_THANKS,
            transitionKey: $transitionKey,
            placeholders: [
                'driver_name' => $lead->name,
            ],
            allowSession: false,
        );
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
    ): ?MessageLog {
        $blockedReason = $this->canSendToLead($lead);
        if ($blockedReason !== null) {
            return null;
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

        $template = $this->templates->resolve($logicalName, $lead->language, $asset?->file_type);
        if ($template === null) {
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
                    'language' => $lead->language,
                    'placeholders' => $placeholders,
                ],
                'transition_key' => null,
            ]);
        }

        $existing = MessageLog::where('lead_id', $lead->id)
            ->where('template_name', $template['name'])
            ->where('transition_key', $transitionKey)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            $log = DB::transaction(function () use ($lead, $template, $logicalName, $transitionKey, $placeholders, $asset, $allowSession, $targetStatusOnAccept, $testDriveId): MessageLog {
                return MessageLog::create([
                    'lead_id' => $lead->id,
                    'direction' => 'out',
                    'template_name' => $template['name'],
                    'message_type' => $allowSession ? 'session_or_template' : 'template',
                    'status' => 'queued',
                    'payload_redacted' => [
                        'logical_template' => $logicalName,
                        'language' => $template['language'],
                        'placeholders' => $placeholders,
                        'asset_id' => $asset?->id,
                        'allow_session' => $allowSession,
                        'target_status' => $targetStatusOnAccept?->value,
                        'test_drive_id' => $testDriveId,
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

        SendWhatsAppMessageJob::dispatch($log->id)->afterCommit();

        return $log;
    }
}
