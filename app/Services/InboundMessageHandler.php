<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Models\ChatbotDelivery;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\TestDriveSlot;
use App\Models\VehicleModel;
use App\Support\MobileNumber;
use App\Support\UdoLanguage;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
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

        $chatbot = app(ChatbotFlowService::class);
        $isStop = $this->isStopKeyword($payload);
        // A Sales name submission creates a lead before its acknowledgement reaches Meta.
        $retryConfirmation = $lead !== null && ! $isStop && $type === 'text'
            && Cache::has($chatbot->confirmationKey($normalized, $providerMessageId));
        if ($lead === null || $retryConfirmation) {
            if ($isStop) {
                // Always honor STOP immediately for unknown numbers, even on minor provider timestamp skew.
                return $this->withdrawals->withdrawUnknownNumber($normalized, $providerMessageId);
            }

            if ($chatbot->whatsappEnabled()) {
                $strictProvider = (bool) ($payload['provider_event'] ?? false) || config('udo.whatsapp_driver') === 'cloud';
                if ($strictProvider && ($receivedAt === null || $receivedAt->gt(CarbonImmutable::now('UTC')))) {
                    return 'ignored';
                }

                if ($retryConfirmation && $this->outbound->customerReplyBlockReason($lead) !== null) {
                    return 'ignored';
                }
                $outcome = $chatbot->handleUnknownWhatsApp($normalized, $type, $payload, $providerMessageId, $receivedAt);
                if ($outcome !== 'unknown_lead') {
                    return $outcome;
                }
            }

            Log::info('whatsapp.inbound.unknown_lead', [
                'provider_id' => $providerMessageId,
            ]);

            return 'unknown_lead';
        }

        try {
            $outcome = DB::transaction(function () use ($providerMessageId, $lead, $normalized, $type, $payload, $receivedAt): string {
                $lockedLead = Lead::lockForUpdate()->findOrFail($lead->id);
                if ($lockedLead->wa_number !== $normalized) {
                    return 'unknown_lead';
                }

                // The lead lock serializes its replies. The unique inbound ID index also protects across leads.
                $duplicate = MessageLog::where('direction', 'in')
                    ->where('provider_id', $providerMessageId)
                    ->exists()
                    || Cache::has('wa_bot_msg:'.hash('sha256', $providerMessageId))
                    || ChatbotDelivery::where('event_hash', hash('sha256', $providerMessageId))->exists()
                    || ($this->isStopKeyword($payload) && $this->withdrawals->hasUnknownStop($normalized, $providerMessageId));

                if ($duplicate) {
                    return 'duplicate_provider_id';
                }

                $messageAt = $receivedAt;
                if ($messageAt === null && ! ($payload['provider_event'] ?? false) && config('udo.whatsapp_driver') !== 'cloud') {
                    $messageAt = CarbonImmutable::now('UTC');
                }
                $replyTo = $payload['reply_to'] ?? null;

                MessageLog::create([
                    'lead_id' => $lockedLead->id,
                    'direction' => 'in',
                    'message_type' => $type,
                    'provider_id' => $providerMessageId,
                    'status' => 'delivered',
                    'payload_redacted' => $this->redactPayload($type, $payload),
                    'sent_at' => $messageAt,
                ]);

                if ($this->isStopKeyword($payload)) {
                    $this->withdrawals->withdraw($lockedLead, 'whatsapp_stop');

                    return 'opted_out';
                }

                $input = $this->valueFrom($payload);
                $customerJourney = app(WhatsAppCustomerJourney::class);
                $chat = $customerJourney->replyToChat($lockedLead, $input, $providerMessageId, $messageAt);
                if ($chat !== null) {
                    return $chat;
                }

                if ($this->outbound->canSendToLead($lockedLead) !== null) {
                    Log::info('whatsapp.inbound.ignored_terminal_or_suppressed', [
                        'lead_id' => $lockedLead->id,
                        'status' => $lockedLead->status->value,
                        'provider_id' => $providerMessageId,
                    ]);

                    return 'ignored';
                }

                $journey = config('udo.whatsapp_documented_journey') ? app(WhatsAppJourney::class) : null;
                if ($journey !== null && $type === 'text') {
                    $feedback = $journey->feedback($lockedLead, (string) ($payload['text'] ?? ''), $messageAt, $replyTo, $providerMessageId);
                    if ($feedback !== null) {
                        return $feedback;
                    }
                }
                if ($journey !== null && in_array($type, ['interactive', 'button'], true)) {
                    $feedback = $journey->feedbackSelection($lockedLead, $type, $payload, $messageAt, $replyTo, $providerMessageId);
                    if ($feedback !== null) {
                        return $feedback;
                    }
                }
                if ($lockedLead->status !== LeadStatus::Purchased) {
                    $journey?->retryOutstandingOffers($lockedLead);
                    if ($journey !== null && in_array($type, ['interactive', 'button'], true)) {
                        $answer = $journey->answer($lockedLead, $this->valueFrom($payload), $messageAt, $replyTo);
                        if ($answer !== null) {
                            return $answer;
                        }
                    }
                }

                if ($type === 'text' && $receivedAt !== null && app(TemplateRegistry::class)->managesFirstContactApproval()) {
                    $welcome = $this->outbound->queueFirstContact($lockedLead);
                    if ($welcome?->wasRecentlyCreated) {
                        return 'first_contact_queued';
                    }
                }

                $response = $customerJourney->reply(
                    $lockedLead,
                    $input,
                    $providerMessageId,
                    $messageAt,
                    $replyTo,
                    (bool) ($payload['provider_event'] ?? false),
                );
                if ($response !== null) {
                    return $response;
                }
                if ($lockedLead->status === LeadStatus::Purchased) {
                    return 'ignored';
                }

                // A customer can tap the welcome before the worker saves its receipt
                // and advances the lead from new to whatsapp_sent.
                if (in_array($lockedLead->status, [LeadStatus::New, LeadStatus::WhatsappSent], true)
                    && in_array($type, ['button', 'interactive'], true)
                    && ($input === 'open_udo_menu' || str_starts_with($input, 'model_select:') || str_starts_with($input, 'model_menu_page:'))) {
                    $prompts = $journey ?? app(WhatsAppJourney::class);
                    $welcome = $prompts->latestAttempt($lockedLead, TemplateRegistry::FIRST_CONTACT, TemplateRegistry::FIRST_CONTACT_REFERRAL);
                    if ($welcome === null || ! $prompts->belongsToActiveBookingConsent($lockedLead, $welcome)
                        || ! $prompts->canAnswer($welcome, $messageAt, $replyTo)) {
                        return 'ignored';
                    }
                }

                if ($lockedLead->status === LeadStatus::WhatsappSent) {
                    if ($input === 'open_udo_menu') {
                        $this->outbound->queueModelMenu($lockedLead);

                        return 'vehicle_menu_requested';
                    }
                    if ($type === 'interactive' && preg_match('/\Amodel_menu_page:([1-9][0-9]*)\z/', $input, $pageMatch) === 1) {
                        $this->outbound->queueModelMenu($lockedLead, (int) $pageMatch[1], $providerMessageId);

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
                    $decision = match ($type) {
                        'text' => match (strtolower(trim((string) ($payload['text'] ?? '')))) {
                            'yes', 'y', UdoLanguage::text($lockedLead->language, 'Yes') => 'yes',
                            'no', 'n', UdoLanguage::text($lockedLead->language, 'No') => 'no',
                            default => null,
                        },
                        'interactive', 'button' => match ($payload['button_id'] ?? null) {
                            'test_drive_yes' => 'yes',
                            'test_drive_no' => 'no',
                            default => null,
                        },
                        default => null,
                    };
                    if ($decision !== null && ! app(WhatsAppJourney::class)->readyForTestDriveAnswer($lockedLead, $messageAt, $replyTo)) {
                        return 'ignored';
                    }

                    if ($decision !== null) {
                        if ($journey !== null) {
                            $journey->recordDecision($lockedLead, 'test_drive_response', $decision === 'yes');
                            $journey->queueFinanceIfReady($lockedLead);
                        } elseif (config('udo.client_whatsapp_journey')) {
                            app(WhatsAppJourney::class)->storeConsentScopedDecision($lockedLead, 'test_drive_response', $decision === 'yes');
                        }
                    }

                    if ($decision === 'yes') {
                        $drive = $this->testDrives->requestFromInbound($lockedLead);
                        if ($journey !== null) {
                            app(FollowUpTasks::class)->attachWhatsAppTestDrive($lockedLead, $drive);
                        }
                        if ($journey === null && config('udo.client_whatsapp_journey')) {
                            $notifications = app(OperationsNotifications::class);
                            $recipient = $notifications->followUpRecipient($lockedLead);
                            if ($recipient === null || $recipient !== $lockedLead->salesperson_id) {
                                $task = app(WhatsAppJourney::class)->createFollowUp($lockedLead, 'test_drive_response');
                                app(FollowUpTasks::class)->attachWhatsAppTestDrive($lockedLead, $drive);
                                $recipient = $task->assigned_staff_id;
                            }
                            $notifications->notifyFollowUp($lockedLead, $recipient,
                                'test_drive_requested', 'Customer confirmed test-drive interest', 'test_drive_requested:drive:'.$drive->id);
                            if (config('udo.slot_strategy') !== 'driver_picked') {
                                $this->outbound->queueCustomerTemplate($lockedLead, 'finance_question', 'drive:'.$drive->id);
                            }
                        }
                        if ($drive->showroom_id === null) {
                            match (config('udo.slot_strategy')) {
                                'fixed_next_day' => $this->testDrives->assignFixedNextDay($drive),
                                'driver_picked' => $this->outbound->queueTestDriveSlots($lockedLead->refresh(), $drive->id, "test_drive_slots:{$drive->id}"),
                                default => null,
                            };
                        }

                        return 'test_drive_requested';
                    }

                    if ($decision === 'no') {
                        if ($this->testDrives->preserveConfirmedBooking($lockedLead)) {
                            return 'test_drive_already_scheduled';
                        }
                        $lockedLead = $this->stateMachine->transition($lockedLead, LeadStatus::TestDriveDeclined, null, [
                            'provider_id' => $providerMessageId,
                        ]);

                        if ($journey === null) {
                            $this->outbound->queueDeclineThanks($lockedLead, "test_drive_declined:{$lockedLead->id}");
                        }

                        return 'test_drive_declined';
                    }

                }

                if ($lockedLead->status === LeadStatus::TestDriveRequested && config('udo.slot_strategy') === 'driver_picked'
                    && $type === 'interactive' && is_string($payload['list_reply_id'] ?? null)
                    && preg_match('/\Aslot_select:([1-9][0-9]{0,17})\z/', $payload['list_reply_id'], $selection)) {
                    $drive = $lockedLead->testDrives()->whereNull('attendance')->lockForUpdate()->latest('id')->first();
                    if ($drive === null || $drive->showroom_id !== null) {
                        return 'ignored';
                    }
                    $booking = app(WhatsAppJourney::class);
                    if ($replyTo === null || $messageAt === null) {
                        return 'ignored';
                    }
                    $offers = $booking->slotOffers($lockedLead, $drive->id);
                    $attempt = (clone $offers)->latest('id')->lockForUpdate()->first();
                    $accepted = (clone $offers)->whereNotNull('provider_id')->where('message_type', 'session_list')->latest('id')->lockForUpdate()->first();
                    $offer = (clone $offers)->where('provider_id', $replyTo)->where('message_type', 'session_list')->lockForUpdate()->first();
                    if ($offer === null) {
                        $booking->canAnswer($attempt, $messageAt, $replyTo);

                        return 'ignored';
                    }
                    if ($accepted === null || ! $booking->belongsToActiveBookingConsent($lockedLead, $offer)
                        || ! $booking->referencesPrompt($offer, $messageAt, $replyTo)
                        || ($accepted->id !== $offer->id && $accepted->status !== 'failed')) {
                        return 'ignored';
                    }
                    $manifest = data_get($offer->payload_redacted, 'slot_offer');
                    if ($manifest !== null && ((int) data_get($manifest, 'drive_id') !== $drive->id
                        || ! in_array((int) $selection[1], (array) data_get($manifest, 'slot_ids'), true))) {
                        return 'ignored';
                    }
                    if ($attempt?->error_code === 'slot_dispatch_outcome_unknown' && $attempt->id > $offer->id) {
                        return 'test_drive_slot_unavailable';
                    }
                    $slot = $manifest === null || $accepted->id !== $offer->id || ! in_array($offer->status, ['sent', 'delivered', 'read'], true)
                        ? null
                        : TestDriveSlot::available()->find((int) $selection[1]);
                    if ($slot !== null && $this->testDrives->assignAvailableSlot($drive, $slot)) {
                        return 'test_drive_slot_selected';
                    }
                    if ($attempt?->status !== 'queued' && $attempt?->error_code !== 'slot_dispatch_outcome_unknown') {
                        $this->outbound->queueTestDriveSlots($lockedLead, $drive->id, 'test_drive_slots:'.hash('sha256', $providerMessageId));
                    }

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
        } catch (UniqueConstraintViolationException $exception) {
            if (MessageLog::where('direction', 'in')->where('provider_id', $providerMessageId)->exists()) {
                return 'duplicate_provider_id';
            }

            throw $exception;
        }

        if (in_array($outcome, ['purchase_interest_recorded', 'finance_assistance_recorded', 'test_drive_declined'], true)) {
            app(WhatsAppJourney::class)->sendClosingMessage($lead);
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
            if (is_string($candidate) && in_array(strtolower(trim($candidate)), ['stop', 'unsubscribe', 'optout', 'opt-out', 'opt out'], true)) {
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
     * @return array<string, mixed>
     */
    private function redactPayload(string $type, array $payload): array
    {
        $replyTo = $payload['reply_to'] ?? null;

        return array_filter([
            'type' => $type,
            'button_id' => isset($payload['button_id']) ? (string) $payload['button_id'] : null,
            'list_reply_id' => isset($payload['list_reply_id']) ? (string) $payload['list_reply_id'] : null,
            'reply_to' => is_string($replyTo) && $replyTo !== '' ? $replyTo : null,
            'keyword' => $this->isStopKeyword($payload) ? 'opt_out' : null,
        ], fn ($value): bool => $value !== null);
    }
}
