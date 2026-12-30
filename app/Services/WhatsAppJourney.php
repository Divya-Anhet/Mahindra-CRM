<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\TestDrive;
use App\Models\WhatsAppFollowUpTask;
use App\Services\WhatsApp\PromptStillSending;
use App\Support\UdoLanguage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WhatsAppJourney
{
    private const RETRYABLE_FEEDBACK_ERRORS = ['130429', '131000', '131016', '131047', 'provider_failed'];

    public const DEFAULT_CLOSING_TEXT = 'Thank you for contacting Mahindra. Please type Hi in the text box.';

    public const DEFAULT_CLOSING_TEXT_TA = 'Mahindra-வைத் தொடர்பு கொண்டதற்கு நன்றி. தயவுசெய்து உரை பெட்டியில் Hi என டைப் செய்யவும்.';

    public function __construct(
        private readonly OutboundMessageService $outbound,
        private readonly OperationsNotifications $notifications,
    ) {}

    public function recordDecision(Lead $lead, string $purpose, bool $answer): void
    {
        $this->storeConsentScopedDecision($lead, $purpose, $answer);
        if ($answer) {
            $entry = $this->createFollowUp($lead, $purpose);
            if ($entry->wasRecentlyCreated) {
                $this->notifications->whatsappFollowUp($lead, $purpose, $entry->journey_scope, $entry->assigned_staff_id);
            }
        } else {
            $this->offerReferral($lead);
        }
    }

    /** Sent once the QR enquiry is complete and any required referral has been sent. */
    public function sendClosingMessage(Lead $lead): void
    {
        DB::transaction(function () use ($lead): void {
            $locked = Lead::lockForUpdate()->find($lead->id);
            if ($locked === null || ! in_array($locked->source, ['qr', 'general_qr'], true)
                || ! app(ChatbotFlowService::class)->whatsappEnabled()
                || ! $this->isFinished($locked) || self::closingText($locked->language) === null) {
                return;
            }
            // When the customer declined, the preceding referral/decline thank-you must have succeeded before closing.
            if ($this->declinedAny($locked)) {
                $sentDeclineThanks = $this->attempts($locked, TemplateRegistry::DECLINE_THANKS, TemplateRegistry::BOOKING_REFERRAL)
                    ->whereIn('status', ['sent', 'delivered', 'read'])
                    ->exists();
                if (! $sentDeclineThanks) {
                    return;
                }
            }
            $this->outbound->queueCustomerSession($locked, 'journey_closing', 'journey_closing:'.($this->activeRenewal($locked)?->id ?? 0));
        }, 3);
    }

    public function queueFeedbackClosing(Lead $lead, TestDrive $drive): void
    {
        if (! in_array($lead->source, ['qr', 'general_qr'], true)
            || ! app(ChatbotFlowService::class)->whatsappEnabled()
            || self::closingText($lead->language) === null) {
            return;
        }

        $consentId = $lead->consents()->whereNull('withdrawn_at')->max('id');
        if ($consentId !== null) {
            $this->outbound->queueCustomerSession(
                $lead, 'journey_closing', "feedback_closing:{$consentId}:{$drive->id}", consentId: $consentId,
            );
        }
    }

    /** Tamil uses the built-in Tamil closing message unless an admin saves custom wording in settings. */
    public static function closingText(?string $language): ?string
    {
        return match (UdoLanguage::base($language)) {
            'en' => self::DEFAULT_CLOSING_TEXT,
            'ta' => filled($tamil = AppSetting::singleton()->closing_message_ta) ? trim($tamil) : self::DEFAULT_CLOSING_TEXT_TA,
            default => null,
        };
    }

    public function closingMessageSent(Lead $lead): bool
    {
        $key = 'journey_closing:'.($this->activeRenewal($lead)?->id ?? 0);
        $consentId = $lead->consents()->whereNull('withdrawn_at')->max('id');

        return $lead->messageLogs()->where('direction', 'out')->where('template_name', 'journey_closing')
            ->where(fn ($logs) => $logs->where('transition_key', $key)
                ->when($consentId !== null, fn ($logs) => $logs->orWhere('transition_key', 'like', "feedback_closing:{$consentId}:%")))
            ->whereIn('status', ['sent', 'delivered', 'read'])->exists();
    }

    private function isFinished(Lead $lead): bool
    {
        if ($this->decision($lead, 'test_drive_response') === true
            || in_array($lead->status, [LeadStatus::TestDriveRequested, LeadStatus::TestDriveScheduled, LeadStatus::TestDriveCompleted, LeadStatus::NoShow], true)) {
            return false;
        }

        // In the documented journey a declined test drive can still be followed by a finance question.
        return $this->decision($lead, 'finance_assistance') !== null
            || $this->decision($lead, 'purchase_interest') === false
            || (! config('udo.whatsapp_documented_journey') && $this->decision($lead, 'test_drive_response') === false);
    }

    public function createFollowUp(Lead $lead, string $purpose): WhatsAppFollowUpTask
    {
        $finance = $purpose === TemplateRegistry::FINANCE_ASSISTANCE ? $this->notifications->financeRecipient() : null;
        $assigneeId = $finance?->id ?? $this->notifications->followUpRecipient($lead);
        $entry = WhatsAppFollowUpTask::firstOrCreate([
            'lead_id' => $lead->id,
            'purpose' => $purpose,
            'journey_scope' => $this->activeRenewal($lead)?->id ?? 0,
        ], ['assigned_staff_id' => $assigneeId]);
        app(FollowUpTasks::class)->linkWhatsAppTask($entry, $lead);

        return $entry;
    }

    public function currentDecision(Lead $lead, string $purpose): ?bool
    {
        return $this->decision($lead, $purpose);
    }

    public function storeConsentScopedDecision(Lead $lead, string $purpose, bool $answer): ?bool
    {
        $previous = $this->decision($lead, $purpose);
        $renewal = $this->activeRenewal($lead);
        if ($renewal !== null) {
            $answers = $renewal->whatsapp_journey_answers ?? [];
            $answers[$purpose] = $answer;
            $renewal->forceFill(['whatsapp_journey_answers' => $answers])->save();
        } else {
            $lead->forceFill([$purpose => $answer]);
        }
        $lead->forceFill(['last_activity_at' => now('UTC')])->save();

        return $previous;
    }

    private function activeRenewal(Lead $lead): ?Consent
    {
        return $lead->consents()->where('channel', 'staging_reenrollment')->whereNull('withdrawn_at')->latest('id')->first();
    }

    private function decision(Lead $lead, string $purpose): ?bool
    {
        $renewal = $this->activeRenewal($lead);

        return $renewal === null ? $lead->{$purpose} : ($renewal->whatsapp_journey_answers[$purpose] ?? null);
    }

    private function declinedAny(Lead $lead): bool
    {
        foreach (['purchase_interest', 'test_drive_response', 'finance_assistance'] as $purpose) {
            if ($this->decision($lead, $purpose) === false) {
                return true;
            }
        }

        return false;
    }

    public function latestAttempt(Lead $lead, string ...$purposes): ?MessageLog
    {
        return $this->attempts($lead, ...$purposes)->latest('id')->first();
    }

    private function attempts(Lead $lead, string ...$purposes): HasMany
    {
        $renewal = $lead->consents()->where('channel', 'staging_reenrollment')->whereNull('withdrawn_at')->max('id');

        return $lead->messageLogs()->where('direction', 'out')
            ->when($renewal !== null, fn ($logs) => $logs->where(fn ($current) => $current
                ->where('transition_key', 'like', "renewed:{$renewal}:%")
                ->orWhere('payload_redacted->staging_consent_id', $renewal)))
            ->whereIn('payload_redacted->logical_template', $purposes);
    }

    public function slotOffers(Lead $lead, int $driveId): HasMany
    {
        return $this->attempts($lead, TemplateRegistry::TEST_DRIVE_SLOT_CHOICE)
            ->where(fn ($logs) => $logs->where('payload_redacted->slot_drive_id', $driveId)
                ->orWhere('payload_redacted->slot_offer->drive_id', $driveId)
                ->orWhere(fn ($legacy) => $legacy->whereNull('payload_redacted->slot_drive_id')
                    ->whereNull('payload_redacted->slot_offer')));
    }

    public function canAnswer(?MessageLog $attempt, ?CarbonImmutable $receivedAt, ?string $replyTo): bool
    {
        if ($attempt === null || $receivedAt === null || $receivedAt->gt(now('UTC'))) {
            return false;
        }

        $this->deferIfSending($attempt, $receivedAt);

        if ($attempt->provider_id === null || $attempt->sent_at === null
            || ! in_array($attempt->status, ['sent', 'delivered', 'read'], true)) {
            return false;
        }

        return $this->referencesPrompt($attempt, $receivedAt, $replyTo);
    }

    public function deferIfSending(MessageLog $attempt, CarbonImmutable $receivedAt): void
    {
        $startedAt = data_get($attempt->payload_redacted, 'dispatch_started_at');
        if ($attempt->status === 'queued' && $attempt->provider_id === null
            && data_get($attempt->payload_redacted, 'dispatch_in_flight') === true
            && is_int($startedAt) && $receivedAt->timestamp >= $startedAt) {
            // Roll back inbound deduplication and let the provider redeliver once the send is saved.
            throw new PromptStillSending;
        }
    }

    public function referencesPrompt(MessageLog $prompt, ?CarbonImmutable $receivedAt, ?string $replyTo): bool
    {
        $startedAt = data_get($prompt->payload_redacted, 'dispatch_started_at');
        $earliest = is_int($startedAt) ? $startedAt : $prompt->sent_at?->timestamp;

        return $receivedAt !== null && $receivedAt->lte(now('UTC')) && $earliest !== null && $prompt->provider_id !== null
            && ($replyTo === null || $replyTo === $prompt->provider_id)
            && $receivedAt->timestamp >= $earliest;
    }

    public function belongsToActiveBookingConsent(Lead $lead, MessageLog $prompt): bool
    {
        $consent = $lead->consents()->whereNull('withdrawn_at')->latest('id')->first();
        if ($consent === null) {
            return false;
        }

        $consentId = data_get($prompt->payload_redacted, 'booking_consent_id')
            ?? data_get($prompt->payload_redacted, 'consent_id')
            ?? data_get($prompt->payload_redacted, 'staging_consent_id');

        return $consentId !== null
            ? (int) $consentId === $consent->id
            : ($prompt->sent_at ?? $prompt->created_at)?->gte($consent->granted_at) === true;
    }

    private function needsRetry(?MessageLog $attempt): bool
    {
        return $attempt === null || $attempt->failedDefinitively();
    }

    private function offerReferral(Lead $lead): void
    {
        $purposes = [TemplateRegistry::DECLINE_THANKS, TemplateRegistry::BOOKING_REFERRAL];
        if ($this->attempts($lead, ...$purposes)->blocksRedispatch()->exists()) {
            return;
        }

        $attempt = $this->latestAttempt($lead, ...$purposes);
        $this->outbound->queueDeclineThanks($lead, "journey_referral:{$lead->id}:".($attempt?->id ?? 0));
    }

    public function readyForTestDriveAnswer(Lead $lead, ?CarbonImmutable $receivedAt = null, ?string $replyTo = null): bool
    {
        if ($lead->status !== LeadStatus::CatalogSent || $this->decision($lead, 'test_drive_response') !== null) {
            return false;
        }

        $documentedJourney = config('udo.whatsapp_documented_journey');
        $purchaseInterest = $documentedJourney ? $this->decision($lead, TemplateRegistry::PURCHASE_INTEREST) : null;
        if ($purchaseInterest === false) {
            return false;
        }

        $purchase = $this->latestAttempt($lead, TemplateRegistry::PURCHASE_INTEREST);
        $testDrive = $this->latestAttempt($lead, TemplateRegistry::TEST_DRIVE_QUESTION);
        $purchaseIsNewer = $purchase !== null && ($testDrive === null || $purchase->id > $testDrive->id);
        // Preserve an active legacy question when the additional journey steps are enabled.
        if ($documentedJourney && $purchaseInterest === null && ($purchaseIsNewer || $testDrive === null)) {
            if ($this->needsRetry($purchase)) {
                $this->outbound->queueJourneyMessage($lead, TemplateRegistry::PURCHASE_INTEREST, retryAfter: $purchase);
            }

            return false;
        }

        if ($purchaseIsNewer || $this->needsRetry($testDrive) || ! $this->belongsToActiveBookingConsent($lead, $testDrive)
            || ($testDrive->sent_at !== null && $testDrive->provider_id === null)) {
            $this->outbound->queueTestDriveQuestion($lead, "catalog_sent:{$lead->id}:".($testDrive?->id ?? 0));

            return false;
        }

        return $replyTo !== null && $this->canAnswer($testDrive, $receivedAt, $replyTo);
    }

    public function retryOutstandingOffers(Lead $lead): void
    {
        if ($this->declinedAny($lead)) {
            $this->offerReferral($lead);
        }

        $this->queueFinanceIfReady($lead);
    }

    public function queueFinanceIfReady(Lead $lead): void
    {
        $requested = $this->decision($lead, 'test_drive_response');
        if ($requested === null || $this->decision($lead, 'finance_assistance') !== null) {
            return;
        }

        // A slot selection is itself an inbound message. Recovery must wait for
        // the confirmation to be accepted, just like the original request.
        if ($requested && config('udo.slot_strategy') === 'driver_picked'
            && in_array($lead->status, [LeadStatus::CatalogSent, LeadStatus::TestDriveRequested], true)) {
            return;
        }

        $finance = $this->latestAttempt($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        if ($this->needsRetry($finance)) {
            $this->outbound->queueJourneyMessage($lead, TemplateRegistry::FINANCE_ASSISTANCE, retryAfter: $finance);
        }
    }

    public function resumeMappedPrompts(TemplateRegistry $templates): void
    {
        $this->outbound->resumePurchaseAcknowledgements();
        $purposes = [
            TemplateRegistry::PURCHASE_INTEREST,
            TemplateRegistry::TEST_DRIVE_QUESTION,
            TemplateRegistry::FINANCE_ASSISTANCE,
            TemplateRegistry::DECLINE_THANKS,
            TemplateRegistry::TEST_DRIVE_FEEDBACK,
        ];
        Lead::where('status', '!=', LeadStatus::Lost)
            ->whereHas('messageLogs', fn ($logs) => $logs->where('direction', 'out')->where('status', 'failed')
                ->where(fn ($failure) => $failure
                    ->where(fn ($mapping) => $mapping->where('error_code', 'template_unmapped')
                        ->whereIn('payload_redacted->logical_template', $purposes))
                    ->orWhere(fn ($feedback) => $feedback->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_FEEDBACK)
                        ->whereNotNull('provider_id')->whereIn('error_code', self::RETRYABLE_FEEDBACK_ERRORS))))
            ->eachById(function (Lead $candidate) use ($purposes, $templates): void {
                DB::transaction(function () use ($candidate, $purposes, $templates): void {
                    $lead = Lead::lockForUpdate()->find($candidate->id);
                    if ($lead === null || $this->outbound->canSendToLead($lead) !== null) {
                        return;
                    }

                    foreach ($purposes as $purpose) {
                        if ($lead->status === LeadStatus::Purchased && $purpose !== TemplateRegistry::TEST_DRIVE_FEEDBACK) {
                            continue;
                        }
                        $attempt = $this->latestAttempt($lead, $purpose);
                        if ($purpose === TemplateRegistry::TEST_DRIVE_FEEDBACK && $attempt?->status === 'failed'
                            && $attempt->provider_id !== null && in_array($attempt->error_code, self::RETRYABLE_FEEDBACK_ERRORS, true)) {
                            $this->retryFeedback($lead, $attempt, deliveryFailure: true);

                            continue;
                        }
                        if ($attempt?->status !== 'failed' || $attempt->error_code !== 'template_unmapped'
                            || $templates->resolve($purpose, $lead->language) === null) {
                            continue;
                        }

                        match ($purpose) {
                            TemplateRegistry::PURCHASE_INTEREST, TemplateRegistry::TEST_DRIVE_QUESTION => $lead->status === LeadStatus::CatalogSent
                                ? $this->readyForTestDriveAnswer($lead) : null,
                            TemplateRegistry::FINANCE_ASSISTANCE => $this->queueFinanceIfReady($lead),
                            TemplateRegistry::DECLINE_THANKS => $this->declinedAny($lead)
                                ? $this->offerReferral($lead) : null,
                            TemplateRegistry::TEST_DRIVE_FEEDBACK => $this->retryFeedback($lead, $attempt),
                        };
                    }
                }, 3);
            });
    }

    private function retryFeedback(Lead $lead, MessageLog $attempt, bool $deliveryFailure = false): void
    {
        $driveQuery = $lead->testDrives()->whereKey(data_get($attempt->payload_redacted, 'feedback_drive_id'))
            ->where('attendance', 'attended')
            ->whereNull('feedback_rating')
            ->whereNull('feedback_text');
        if (Schema::hasColumn('test_drives', 'customer_rating')) {
            $driveQuery->whereNull('customer_rating')
                ->whereNull('customer_feedback')
                ->whereNull('feedback_at');
        }
        $drive = $driveQuery->first();
        if ($drive === null) {
            return;
        }

        if ($deliveryFailure) {
            $acceptedAttempts = $lead->messageLogs()->where('direction', 'out')->whereNotNull('provider_id')
                ->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_FEEDBACK)
                ->where('payload_redacted->feedback_drive_id', $drive->id)->count();
            if ($acceptedAttempts >= 3 || $attempt->updated_at->gt(now('UTC')->subMinutes(5 * $acceptedAttempts))) {
                return;
            }
        }

        if (($attempt->error_code !== '131047' && $this->outbound->hasOpenCustomerWindow($lead))
            || app(TemplateRegistry::class)->resolve(TemplateRegistry::TEST_DRIVE_FEEDBACK, $lead->language) !== null) {
            $this->outbound->queueJourneyMessage($lead, TemplateRegistry::TEST_DRIVE_FEEDBACK, $drive, $attempt);
        }
    }

    public function answer(Lead $lead, string $value, ?CarbonImmutable $receivedAt, ?string $replyTo): ?string
    {
        if (! preg_match('/\A(purchase_interest|finance_assistance):(yes|no)\z/', $value, $reply)) {
            return null;
        }

        $purpose = $reply[1];
        if ($replyTo === null && $this->activeRenewal($lead) !== null) {
            return 'ignored';
        }

        $ready = $purpose === TemplateRegistry::PURCHASE_INTEREST
            ? $lead->status === LeadStatus::CatalogSent
            : $this->decision($lead, 'test_drive_response') !== null;
        if (! $ready || $this->decision($lead, $purpose) !== null) {
            return 'ignored';
        }

        $attempt = $this->latestAttempt($lead, $purpose);
        if ($this->needsRetry($attempt)) {
            $this->outbound->queueJourneyMessage($lead, $purpose, retryAfter: $attempt);

            return 'ignored';
        }
        if (! $this->canAnswer($attempt, $receivedAt, $replyTo)) {
            return 'ignored';
        }

        $answer = $reply[2] === 'yes';
        $this->recordDecision($lead, $purpose, $answer);
        if ($purpose === TemplateRegistry::PURCHASE_INTEREST && $answer) {
            $this->outbound->queuePurchaseInterestAcknowledgement($lead);
            $this->outbound->queueTestDriveQuestion($lead, "catalog_sent:{$lead->id}");
        }

        return $purpose.'_recorded';
    }

    public function feedback(Lead $lead, string $message, ?CarbonImmutable $receivedAt, ?string $replyTo, ?string $providerMessageId = null): ?string
    {
        if (! preg_match('/\Afeedback\s+([1-5])(?:\s+(.{1,1000}))?\z/isu', trim($message), $reply)) {
            return $this->feedbackComment($lead, $message, $receivedAt, $replyTo);
        }

        $request = $replyTo === null ? $this->latestAttempt($lead, TemplateRegistry::TEST_DRIVE_FEEDBACK)
            : $this->attempts($lead, TemplateRegistry::TEST_DRIVE_FEEDBACK)->where('provider_id', $replyTo)->first();
        $drive = $this->feedbackDrive($lead, $request, $receivedAt, $replyTo);
        if ($drive === null || $drive->hasRecordedFeedback()) {
            return 'ignored';
        }

        $result = $this->recordFeedback($lead, $drive, (int) $reply[1], isset($reply[2]) ? trim($reply[2]) : null, $receivedAt, $providerMessageId);
        $this->queueFeedbackClosing($lead, $drive);

        return $result;
    }

    public function feedbackSelection(Lead $lead, string $type, array $payload, ?CarbonImmutable $receivedAt, ?string $replyTo, string $providerMessageId): ?string
    {
        $opening = in_array($type, ['button', 'interactive'], true)
            && preg_match('/\Afeedback_open:([1-9][0-9]{0,17})\z/', (string) ($payload['button_id'] ?? ''), $selection);
        if (! $opening && ($type !== 'interactive'
            || ! preg_match('/\Afeedback_rate:([1-9][0-9]{0,17}):([1-5])\z/', (string) ($payload['list_reply_id'] ?? ''), $selection))) {
            return null;
        }

        $request = $this->attempts($lead, TemplateRegistry::TEST_DRIVE_FEEDBACK)->whereKey($selection[1])->first();
        $drive = $this->feedbackDrive($lead, $request, $receivedAt, $replyTo);
        if ($request === null || $drive === null || $drive->hasRecordedFeedback()
            || $request->message_type !== ($opening ? 'feedback_invitation' : 'session_list')) {
            return 'ignored';
        }

        if ($opening) {
            $menu = $this->outbound->queueFeedbackSession($lead, $drive, TemplateRegistry::TEST_DRIVE_FEEDBACK);

            return $menu !== null ? 'test_drive_feedback_menu' : 'ignored';
        }

        $result = $this->recordFeedback($lead, $drive, (int) $selection[2], null, $receivedAt, $providerMessageId);
        $this->outbound->queueFeedbackSession($lead, $drive, TemplateRegistry::TEST_DRIVE_FEEDBACK_THANKS);
        $this->queueFeedbackClosing($lead, $drive);

        return $result;
    }

    private function feedbackDrive(Lead $lead, ?MessageLog $request, ?CarbonImmutable $receivedAt, ?string $replyTo): ?TestDrive
    {
        $consent = $lead->consents()->whereNull('withdrawn_at')->latest('id')->first();
        if ($consent === null || $request === null
            || ! $this->belongsToActiveBookingConsent($lead, $request)
            || ! $this->canAnswer($request, $receivedAt, $replyTo)
            || $receivedAt->lt($consent->granted_at)) {
            return null;
        }

        return $lead->testDrives()->whereKey(data_get($request->payload_redacted, 'feedback_drive_id'))
            ->where('attendance', 'attended')->lockForUpdate()->first();
    }

    private function feedbackComment(Lead $lead, string $message, ?CarbonImmutable $receivedAt, ?string $replyTo): ?string
    {
        if ($replyTo === null) {
            return null;
        }
        $prompt = $this->attempts($lead, TemplateRegistry::TEST_DRIVE_FEEDBACK_THANKS)->where('provider_id', $replyTo)->first();
        if ($prompt === null) {
            return null;
        }

        $drive = $this->feedbackDrive($lead, $prompt, $receivedAt, $replyTo);
        $comment = trim($message);
        if ($drive === null || $drive->feedback_rating === null || $drive->feedback_text !== null
            || $comment === '' || mb_strlen($comment) > 1000) {
            return 'ignored';
        }

        $drive->forceFill(['feedback_text' => $comment])->save();
        AuditLog::record(null, $drive, ['has_feedback' => false], ['has_feedback' => true], action: 'test_drive.feedback_comment');
        if (app(TestDriveFeedback::class)->isNegative($comment)) {
            $this->notifications->lowTestDriveRating($lead, $drive, false);
        }

        $this->queueFeedbackClosing($lead, $drive);

        return 'test_drive_feedback_comment_recorded';
    }

    private function recordFeedback(Lead $lead, TestDrive $drive, int $rating, ?string $text, CarbonImmutable $receivedAt, ?string $providerMessageId): string
    {
        $text = $text === '' ? null : $text;
        $submittedAt = $receivedAt->utc();
        $before = $drive->only(['feedback_rating']);
        $updates = ['feedback_rating' => $rating, 'feedback_text' => $text];
        if (Schema::hasColumn('test_drives', 'feedback_at')) {
            $updates['feedback_at'] = $submittedAt;
        }
        $drive->forceFill($updates)->save();
        if ($providerMessageId !== null) {
            $inboundLog = $lead->messageLogs()->where('direction', 'in')->where('provider_id', $providerMessageId)->first();
            if ($inboundLog !== null) {
                $inboundLog->forceFill([
                    'payload_redacted' => [...($inboundLog->payload_redacted ?? []), 'feedback_drive_id' => $drive->id],
                ])->save();
            }
        }
        AuditLog::record(null, $drive, $before, [
            'feedback_rating' => $rating,
            'has_feedback' => $text !== null,
            'feedback_at' => $submittedAt->toIso8601String(),
        ], action: 'test_drive.feedback');
        $threshold = filter_var(config('udo.whatsapp_feedback_alert_below'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 5],
        ]);
        $lowRating = $threshold !== false && $rating < $threshold;
        if ($lowRating || app(TestDriveFeedback::class)->isNegative($text)) {
            $this->notifications->lowTestDriveRating($lead, $drive, $lowRating);
        }

        return 'test_drive_feedback_recorded';
    }
}
