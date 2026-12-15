<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\TestDriveSlot;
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
    public function handle(string $providerMessageId, string $waNumber, string $type, array $payload, ?CarbonImmutable $receivedAt = null): string
    {
        $normalized = MobileNumber::normalize($waNumber);
        if ($normalized === null) {
            Log::info('whatsapp.inbound.invalid_number', ['provider_id' => $providerMessageId]);

            return 'invalid_number';
        }

        $lead = Lead::where('wa_number', $normalized)->first();
        if ($type === 'text' && is_string($payload['text'] ?? null) && str_starts_with($payload['text'], 'Mahindra UDO referral ')) {
            if (MessageLog::where('direction', 'in')->where('provider_id', $providerMessageId)->exists()) {
                return 'duplicate_provider_id';
            }

            return app(WhatsAppReferralService::class)->accept($normalized, $payload['text'], $providerMessageId, $receivedAt)
                ? 'referral_captured'
                : 'unknown_lead';
        }

        if ($lead === null) {
            Log::info('whatsapp.inbound.unknown_lead', [
                'provider_id' => $providerMessageId,
            ]);

            return 'unknown_lead';
        }

        try {
            $outcome = DB::transaction(function () use ($providerMessageId, $lead, $type, $payload, $receivedAt): string {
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
                    'sent_at' => $receivedAt ?? (config('udo.whatsapp_driver') === 'cloud' ? null : CarbonImmutable::now('UTC')),
                ]);

                if ($this->isStopKeyword($payload)) {
                    $this->withdrawals->withdraw($lockedLead, 'whatsapp_stop');

                    return 'opted_out';
                }

                if ($this->outbound->canSendToLead($lockedLead) !== null) {
                    Log::info('whatsapp.inbound.ignored_terminal_or_suppressed', [
                        'lead_id' => $lockedLead->id,
                        'status' => $lockedLead->status->value,
                        'provider_id' => $providerMessageId,
                    ]);

                    return 'ignored';
                }

                $response = app(WhatsAppCustomerJourney::class)->reply($lockedLead, $this->valueFrom($payload), $providerMessageId);
                if ($response !== null) {
                    return $response;
                }
                if ($lockedLead->status === LeadStatus::Purchased) {
                    return 'ignored';
                }

                if ($type === 'text' && $receivedAt !== null && app(TemplateRegistry::class)->managesFirstContactApproval()) {
                    $welcome = $this->outbound->queueFirstContact($lockedLead);
                    if ($welcome?->wasRecentlyCreated) {
                        return 'first_contact_queued';
                    }
                }

                if ($lockedLead->status === LeadStatus::WhatsappSent) {
                    if ($this->valueFrom($payload) === 'open_udo_menu') {
                        $this->outbound->queueModelMenu($lockedLead);

                        return 'vehicle_menu_requested';
                    }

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

                    $this->outbound->queueCatalog($lockedLead, $model, "model_selected:{$lockedLead->id}:{$model->id}");

                    return 'model_selected';
                }

                if ($lockedLead->status === LeadStatus::CatalogSent) {
                    $decision = $this->resolveYesNo($payload);

                    if ($decision === 'yes') {
                        $lockedLead->update(['test_drive_response' => true]);
                        $drive = $this->testDrives->requestFromInbound($lockedLead);
                        if (config('udo.client_whatsapp_journey')) {
                            app(OperationsNotifications::class)->customerResponse($lockedLead, $lockedLead->salesperson_id,
                                'test_drive_requested', 'Customer confirmed test-drive interest', 'drive:'.$drive->id);
                            $this->outbound->queueCustomerTemplate($lockedLead, 'finance_question', 'drive:'.$drive->id);
                        }
                        match (config('udo.slot_strategy')) {
                            'fixed_next_day' => $this->testDrives->assignFixedNextDay($drive),
                            'driver_picked' => $this->outbound->queueTestDriveSlots($lockedLead->refresh(), "test_drive_slots:{$drive->id}"),
                            default => null,
                        };

                        return 'test_drive_requested';
                    }

                    if ($decision === 'no') {
                        $lockedLead->update(['test_drive_response' => false]);
                        $lockedLead = $this->stateMachine->transition($lockedLead, LeadStatus::TestDriveDeclined, null, [
                            'provider_id' => $providerMessageId,
                        ]);

                        $this->outbound->queueDeclineThanks($lockedLead, "test_drive_declined:{$lockedLead->id}");

                        return 'test_drive_declined';
                    }

                }

                if ($lockedLead->status === LeadStatus::TestDriveRequested && config('udo.slot_strategy') === 'driver_picked'
                    && $type === 'interactive' && preg_match('/\Aslot_select:([1-9][0-9]{0,17})\z/', $this->valueFrom($payload), $selection)) {
                    $drive = $lockedLead->testDrives()->whereNull('attendance')->latest('id')->first();
                    if ($drive === null || $drive->showroom_id !== null) {
                        return 'ignored';
                    }
                    $slot = TestDriveSlot::available()->find((int) $selection[1]);
                    if ($slot !== null && $this->testDrives->assignAvailableSlot($drive, $slot)) {
                        return 'test_drive_slot_selected';
                    }
                    $this->outbound->queueTestDriveSlots($lockedLead, 'test_drive_slots:'.hash('sha256', $providerMessageId));

                    return 'test_drive_slot_unavailable';
                }

                if ($type === 'text' && $this->outbound->queueFaq($lockedLead, $providerMessageId, (string) ($payload['text'] ?? ''))) {
                    return 'faq_queued';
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
        $raw = $this->valueFrom($payload);
        if ($raw === '') {
            return null;
        }

        $candidate = str_contains($raw, ':') ? trim(substr($raw, strpos($raw, ':') + 1)) : $raw;

        return VehicleModel::where('active', true)
            ->where(function ($query) use ($candidate): void {
                $query->whereRaw('LOWER(code) = ?', [strtolower($candidate)])
                    ->orWhereRaw('LOWER(display_name) = ?', [strtolower($candidate)]);
            })
            ->first();
    }

    private function valueFrom(array $payload): string
    {
        $raw = $payload['list_reply_id']
            ?? $payload['button_id']
            ?? $payload['model_code']
            ?? $payload['list_reply_title']
            ?? $payload['button_title']
            ?? $payload['text']
            ?? '';

        return is_string($raw) ? trim($raw) : '';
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
