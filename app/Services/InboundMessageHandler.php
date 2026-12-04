<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\VehicleModel;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InboundMessageHandler
{
    public function __construct(
        private readonly LeadStateMachine $stateMachine,
        private readonly ConsentWithdrawalService $withdrawals,
        private readonly OutboundMessageService $outbound,
        private readonly TestDriveService $testDrives,
    ) {}

    /**
     * Handle a single inbound WhatsApp message idempotently inside a transaction.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(string $providerMessageId, string $waNumber, string $type, array $payload): string
    {
        $normalized = MobileNumber::normalize($waNumber);
        if ($normalized === null) {
            Log::info('whatsapp.inbound.invalid_number', ['provider_id' => $providerMessageId]);

            return 'invalid_number';
        }

        $lead = Lead::where('wa_number', $normalized)->first();
        if ($lead === null) {
            Log::info('whatsapp.inbound.unknown_lead', [
                'provider_id' => $providerMessageId,
                'wa_number' => $normalized,
            ]);

            return 'unknown_lead';
        }

        $postCommit = null;

        try {
            $outcome = DB::transaction(function () use ($providerMessageId, $lead, $type, $payload, &$postCommit): string {
                $duplicate = MessageLog::where('direction', 'in')
                    ->where('provider_id', $providerMessageId)
                    ->lockForUpdate()
                    ->exists();

                if ($duplicate) {
                    return 'duplicate_provider_id';
                }

                $lockedLead = Lead::lockForUpdate()->findOrFail($lead->id);

                MessageLog::create([
                    'lead_id' => $lockedLead->id,
                    'direction' => 'in',
                    'message_type' => $type,
                    'provider_id' => $providerMessageId,
                    'status' => 'delivered',
                    'payload_redacted' => $this->redactPayload($type, $payload),
                    'sent_at' => CarbonImmutable::now('UTC'),
                ]);

                if ($this->isStopKeyword($payload)) {
                    $this->withdrawals->withdraw($lockedLead, 'whatsapp_stop');

                    return 'opted_out';
                }

                if ($this->outbound->canSendToLead($lockedLead) !== null
                    || $lockedLead->status === LeadStatus::Purchased) {
                    Log::info('whatsapp.inbound.ignored_terminal_or_suppressed', [
                        'lead_id' => $lockedLead->id,
                        'status' => $lockedLead->status->value,
                        'provider_id' => $providerMessageId,
                    ]);

                    return 'ignored';
                }

                if ($lockedLead->status === LeadStatus::WhatsappSent) {
                    $model = $this->resolveSelectedModel($payload);
                    if ($model === null) {
                        Log::info('whatsapp.inbound.unrecognized_model_reply', [
                            'lead_id' => $lockedLead->id,
                            'provider_id' => $providerMessageId,
                        ]);

                        return 'ignored';
                    }

                    $lockedLead->model_id = $model->id;
                    $lockedLead->save();

                    $lockedLead = $this->stateMachine->transition($lockedLead, LeadStatus::ModelSelected, null, [
                        'model_id' => $model->id,
                        'model_code' => $model->code,
                        'provider_id' => $providerMessageId,
                    ]);

                    $postCommit = ['type' => 'catalog', 'lead' => $lockedLead, 'model' => $model, 'key' => "model_selected:{$lockedLead->id}:{$model->id}"];

                    return 'model_selected';
                }

                if ($lockedLead->status === LeadStatus::CatalogSent) {
                    $decision = $this->resolveYesNo($payload);

                    if ($decision === 'yes') {
                        $this->testDrives->requestFromInbound($lockedLead);

                        return 'test_drive_requested';
                    }

                    if ($decision === 'no') {
                        $lockedLead = $this->stateMachine->transition($lockedLead, LeadStatus::TestDriveDeclined, null, [
                            'provider_id' => $providerMessageId,
                        ]);

                        $postCommit = ['type' => 'decline_thanks', 'lead' => $lockedLead, 'key' => "test_drive_declined:{$lockedLead->id}"];

                        return 'test_drive_declined';
                    }

                    Log::info('whatsapp.inbound.unrecognized_yes_no', [
                        'lead_id' => $lockedLead->id,
                        'provider_id' => $providerMessageId,
                    ]);

                    return 'ignored';
                }

                Log::info('whatsapp.inbound.ignored_for_state', [
                    'lead_id' => $lockedLead->id,
                    'status' => $lockedLead->status->value,
                    'provider_id' => $providerMessageId,
                ]);

                return 'ignored';
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return 'duplicate_provider_id';
        }

        if ($postCommit !== null) {
            if ($postCommit['type'] === 'catalog') {
                $this->outbound->queueCatalog($postCommit['lead'], $postCommit['model'], $postCommit['key']);
            } elseif ($postCommit['type'] === 'decline_thanks') {
                $this->outbound->queueDeclineThanks($postCommit['lead'], $postCommit['key']);
            }
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isStopKeyword(array $payload): bool
    {
        $candidates = [
            $payload['text'] ?? null,
            $payload['body'] ?? null,
            $payload['button_id'] ?? null,
            $payload['button_title'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && in_array(strtolower(trim($candidate)), ['stop', 'unsubscribe'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveSelectedModel(array $payload): ?VehicleModel
    {
        $raw = $payload['list_reply_id']
            ?? $payload['button_id']
            ?? $payload['model_code']
            ?? $payload['list_reply_title']
            ?? $payload['button_title']
            ?? $payload['text']
            ?? '';

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $candidate = trim($raw);
        if (str_contains($candidate, ':')) {
            $candidate = trim(substr($candidate, strpos($candidate, ':') + 1));
        }

        return VehicleModel::where('active', true)
            ->where(function ($query) use ($candidate): void {
                $query->whereRaw('LOWER(code) = ?', [strtolower($candidate)])
                    ->orWhereRaw('LOWER(display_name) = ?', [strtolower($candidate)]);
            })
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveYesNo(array $payload): ?string
    {
        $candidates = [
            $payload['button_id'] ?? null,
            $payload['list_reply_id'] ?? null,
            $payload['button_title'] ?? null,
            $payload['text'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $value = strtolower(trim($candidate));
            if (in_array($value, ['yes', 'test_drive_yes', 'y'], true)) {
                return 'yes';
            }
            if (in_array($value, ['no', 'test_drive_no', 'n'], true)) {
                return 'no';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function redactPayload(string $type, array $payload): array
    {
        return array_filter([
            'type' => $type,
            'button_id' => isset($payload['button_id']) ? (string) $payload['button_id'] : null,
            'list_reply_id' => isset($payload['list_reply_id']) ? (string) $payload['list_reply_id'] : null,
            'keyword' => $this->isStopKeyword($payload) ? 'opt_out' : null,
        ], fn ($value): bool => $value !== null);
    }
}
