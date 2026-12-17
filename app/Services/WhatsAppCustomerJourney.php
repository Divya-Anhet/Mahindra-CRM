<?php

namespace App\Services;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\TestDrive;
use Carbon\CarbonImmutable;

class WhatsAppCustomerJourney
{
    public function __construct(
        private readonly OutboundMessageService $outbound,
        private readonly OperationsNotifications $notifications,
    ) {}

    public function reply(
        Lead $lead,
        string $input,
        string $providerId,
        ?CarbonImmutable $receivedAt = null,
        ?string $replyTo = null,
        bool $providerEvent = false,
    ): ?string {
        $chatbot = app(ChatbotFlowService::class);
        $clientJourney = (bool) config('udo.client_whatsapp_journey');
        if (! $clientJourney && ! $chatbot->whatsappEnabled()) {
            return null;
        }
        $strictProvider = $providerEvent || config('udo.whatsapp_driver') === 'cloud';
        if ($strictProvider && ($receivedAt === null || $receivedAt->gt(CarbonImmutable::now('UTC')))) {
            return 'ignored';
        }
        $key = hash('sha256', $providerId);

        if ($clientJourney && preg_match('/\A(purchase_interest|finance_assistance|booking_response):(yes|no)\z/', $input, $match)) {
            [, $field, $value] = $match;
            if ($lead->status === LeadStatus::Purchased) {
                return null;
            }
            if (config('udo.whatsapp_documented_journey') && in_array($field, ['purchase_interest', 'finance_assistance'], true)) {
                return null;
            }
            $question = match ($field) {
                'purchase_interest' => 'purchase_interest_question',
                'finance_assistance' => 'finance_question',
                'booking_response' => 'vehicle_booking_question',
            };
            $consent = $this->activeConsent($lead);
            $effectiveAt = ($receivedAt ?? CarbonImmutable::now('UTC'))->utc();
            if ($consent === null || $effectiveAt->gt(CarbonImmutable::now('UTC'))
                || ($consent->granted_at !== null && $effectiveAt->lt(CarbonImmutable::instance($consent->granted_at)->utc()))) {
                return 'ignored';
            }
            $prompt = $this->activePrompt($lead, $question, replyTo: $replyTo, requireProviderId: $strictProvider);
            if ($prompt === null) {
                return $replyTo !== null ? 'ignored' : null;
            }
            $earliestPromptTs = data_get($prompt->payload_redacted, 'dispatch_started_at');
            $earliestPromptTs = is_int($earliestPromptTs) ? $earliestPromptTs : $prompt->sent_at?->timestamp;
            if ($earliestPromptTs === null || $effectiveAt->timestamp < $earliestPromptTs) {
                return 'ignored';
            }
            $answer = $value === 'yes';
            $journey = app(WhatsAppJourney::class);
            $previous = $journey->currentDecision($lead, $field);
            if ($previous === $answer) {
                return $field.'_recorded';
            }

            $journey->storeConsentScopedDecision($lead, $field, $answer);
            AuditLog::record(null, $lead, [$field => $previous], [$field => $answer], action: 'lead.customer_response');
            if ($field === 'purchase_interest' && $answer) {
                $this->notifications->customerResponse($lead, $lead->salesperson_id, 'purchase_interest', 'Customer is interested in purchasing', $key);
                app(FollowUpTasks::class)->assignForEvent($lead, FollowUpTrigger::PurchaseInterest);
                $this->outbound->queueCustomerTemplate($lead, 'purchase_interest_thanks', $key);
                if ($lead->status === LeadStatus::WhatsappSent) {
                    $this->outbound->queueModelMenu($lead);
                }
            } elseif ($field === 'purchase_interest') {
                $this->outbound->queueDeclineThanks($lead, 'interest_declined:'.$key);
            } elseif ($field === 'finance_assistance' && $answer) {
                app(FollowUpTasks::class)->assignForEvent($lead, FollowUpTrigger::Finance);
                $recipient = $this->notifications->financeRecipient()?->id ?? $lead->salesperson_id;
                $this->notifications->customerResponse($lead, $recipient, 'finance_assistance', 'Customer requested finance assistance', "consent:{$consent->id}");
            } elseif ($field === 'finance_assistance') {
                $this->outbound->queueDeclineThanks($lead, 'finance_declined:'.$key);
            }

            return $field.'_recorded';
        }

        $hasRating = preg_match('/\A(?:rate:|rating\s+)([1-5])(?:\s+(.{1,1000}))?\z/isu', $input, $match) === 1;
        $hasReview = preg_match('/\A(negative feedback|review)\s+(.{1,1000})\z/isu', $input, $review) === 1;
        if ($clientJourney && ($hasRating || $hasReview)) {
            return $this->handleFeedback($lead, $providerId, $receivedAt, $replyTo, $hasRating, $hasReview, $match ?? [], $review ?? []);
        }

        if (! $chatbot->whatsappEnabled()) {
            return null;
        }

        if (in_array(strtolower(trim($input)), ['hi', 'hello'], true)) {
            return $this->outbound->queueCustomerSession($lead, 'chat_welcome', $key) ? 'chat_welcome_queued' : null;
        }
        if ($input === 'chat:sales') {
            $recipient = $lead->salesperson_id ?? $chatbot->salesAssignee()?->id;
            $this->notifications->customerResponse($lead, $recipient, 'chat_sales', 'Customer asked to speak to Sales', $key);
            $this->outbound->queueCustomerSession($lead, 'chat_sales', $key);

            return 'chat_sales_requested';
        }
        if ($input === 'chat:service' && ($chatbot->serviceContact() !== null || $chatbot->serviceAssignee() !== null)) {
            $this->outbound->queueCustomerSession($lead, 'chat_service', $key);

            return 'chat_service_requested';
        }
        if ($input === 'chat:service_callback' && $chatbot->serviceAssignee() !== null) {
            $chatbot->captureServiceCallback([
                'name' => $lead->name,
                'wa_number' => $lead->wa_number,
                'submission_key' => $chatbot->deterministicUuid($providerId),
                'phone_contact_requested' => true,
            ], channel: 'whatsapp', existingLead: $lead);
            $this->outbound->queueCustomerSession($lead, 'chat_service_callback', $key);

            return 'chat_service_callback_requested';
        }

        return null;
    }

    /**
     * @param  array<int, string>  $match
     * @param  array<int, string>  $review
     */
    private function handleFeedback(
        Lead $lead,
        string $providerId,
        ?CarbonImmutable $receivedAt,
        ?string $replyTo,
        bool $hasRating,
        bool $hasReview,
        array $match,
        array $review,
    ): ?string {
        $consent = $this->activeConsent($lead);
        if ($consent === null || $receivedAt === null || $receivedAt->gt(CarbonImmutable::now('UTC'))) {
            return 'ignored';
        }

        $submittedAt = $receivedAt->utc();
        if ($consent->granted_at !== null && $submittedAt->lt(CarbonImmutable::instance($consent->granted_at)->utc())) {
            return 'ignored';
        }

        $prompt = $this->activePrompt($lead, 'test_drive_feedback_question', replyTo: $replyTo);
        if ($prompt === null) {
            return null;
        }

        $earliestPromptTs = data_get($prompt->payload_redacted, 'dispatch_started_at');
        $earliestPromptTs = is_int($earliestPromptTs) ? $earliestPromptTs : $prompt->sent_at?->timestamp;
        if ($earliestPromptTs === null || $submittedAt->timestamp < $earliestPromptTs) {
            return 'ignored';
        }

        $drive = $this->resolvePromptTargetDrive($lead, $consent, $prompt);
        if ($drive === null) {
            return 'ignored';
        }
        if ($drive->feedback_rating !== null || filled($drive->feedback_text)) {
            return 'ignored';
        }
        if ($hasRating && $drive->customer_rating !== null) {
            return 'ignored';
        }
        if ($hasReview && ! $hasRating && filled($drive->customer_feedback)) {
            return 'ignored';
        }

        $rating = $hasRating ? (int) $match[1] : $drive->customer_rating;
        $feedback = isset($review[2]) ? trim($review[2]) : (isset($match[2]) ? trim($match[2]) : $drive->customer_feedback);
        $negative = isset($review[1]) && mb_strtolower($review[1]) === 'negative feedback';
        foreach (config('udo.negative_feedback_terms', []) as $term) {
            $negative = $negative || ($feedback !== null && mb_stripos($feedback, $term) !== false);
        }

        $before = $drive->only(['customer_rating']);
        $drive->update([
            'customer_rating' => $rating,
            'customer_feedback' => $feedback,
            'feedback_at' => $submittedAt,
        ]);

        $inboundLog = $lead->messageLogs()->where('direction', 'in')->where('provider_id', $providerId)->first();
        if ($inboundLog !== null) {
            $inboundLog->forceFill([
                'payload_redacted' => [...($inboundLog->payload_redacted ?? []), 'feedback_drive_id' => $drive->id],
            ])->save();
        }

        AuditLog::record(null, $drive, $before, [
            'customer_rating' => $rating,
            'has_feedback' => filled($feedback),
            'feedback_at' => $submittedAt->toIso8601String(),
        ], action: 'test_drive.customer_feedback');

        $threshold = (int) config('udo.low_rating_threshold');
        $assignedManagerId = $lead->salesperson?->manager?->active && in_array($lead->salesperson->manager->role, [StaffRole::Manager, StaffRole::Admin], true)
            ? $lead->salesperson->manager_id
            : null;
        $manager = FollowUpTask::where('test_drive_id', $drive->id)->whereNotNull('manager_id')->latest('id')->value('manager_id')
            ?? $assignedManagerId
            ?? ((int) config('udo.feedback_manager_id') ?: null);
        if ($negative || ($rating !== null && $threshold >= 1 && $threshold <= 5 && $rating <= $threshold)) {
            $this->notifications->customerResponse($lead, $manager, 'test_drive_feedback_alert', 'Test-drive feedback needs review', 'drive:'.$drive->id, $drive->id);
        }

        return 'test_drive_feedback_recorded';
    }

    private function resolvePromptTargetDrive(Lead $lead, Consent $consent, MessageLog $prompt): ?TestDrive
    {
        $targetDriveId = data_get($prompt->payload_redacted, 'feedback_drive_id');
        if ($targetDriveId === null && is_string($prompt->transition_key)
            && preg_match('/\Adrive:([1-9][0-9]*)\z/', $prompt->transition_key, $match)) {
            $targetDriveId = (int) $match[1];
        }

        if ($targetDriveId !== null) {
            return $lead->testDrives()
                ->whereKey((int) $targetDriveId)
                ->where('attendance', 'attended')
                ->lockForUpdate()
                ->first();
        }

        if (! is_string($prompt->transition_key)) {
            return null;
        }

        $drives = $lead->testDrives()
            ->where('attendance', 'attended')
            ->latest('id')
            ->lockForUpdate()
            ->get();

        return $drives->first(function (TestDrive $drive) use ($consent, $prompt): bool {
            $rawKey = 'drive:'.$drive->id;

            return $prompt->transition_key === $rawKey
                || $prompt->transition_key === "renewed:{$consent->id}:".hash('sha256', $rawKey);
        });
    }

    private function wasSent(Lead $lead, string $logical, ?string $key = null): bool
    {
        return $this->activePrompt($lead, $logical, $key) !== null;
    }

    private function activeConsent(Lead $lead): ?Consent
    {
        return $lead->consents()->whereNull('withdrawn_at')->latest('id')->first();
    }

    private function activePrompt(Lead $lead, string $logical, ?string $key = null, ?string $replyTo = null, bool $requireProviderId = false): ?MessageLog
    {
        $consent = $this->activeConsent($lead);
        if ($consent === null) {
            return null;
        }

        $isRenewal = $consent->channel === 'staging_reenrollment';
        $grantedAt = $consent->granted_at !== null ? CarbonImmutable::instance($consent->granted_at)->utc() : null;

        return $lead->messageLogs()
            ->where('direction', 'out')
            ->whereNotNull('sent_at')
            ->whereIn('status', ['sent', 'delivered', 'read'])
            ->where('payload_redacted->logical_template', $logical)
            ->when($requireProviderId, fn ($query) => $query->whereNotNull('provider_id'))
            ->when($replyTo !== null, fn ($query) => $query->where('provider_id', $replyTo))
            ->where(function ($query) use ($consent, $isRenewal, $grantedAt): void {
                $query->where('payload_redacted->consent_id', $consent->id);
                if ($isRenewal) {
                    $query->orWhere('payload_redacted->staging_consent_id', $consent->id)
                        ->orWhere('transition_key', 'like', "renewed:{$consent->id}:%")
                        ->orWhere(function ($legacy) use ($grantedAt): void {
                            $legacy->whereNull('payload_redacted->consent_id')
                                ->whereNull('payload_redacted->staging_consent_id');
                            if ($grantedAt !== null) {
                                $legacy->where('sent_at', '>=', $grantedAt);
                            }
                        });
                } else {
                    $query->orWhere(function ($legacy) use ($grantedAt): void {
                        $legacy->whereNull('payload_redacted->consent_id')
                            ->whereNull('payload_redacted->staging_consent_id')
                            ->where(function ($nonRenewal): void {
                                $nonRenewal->whereNull('transition_key')
                                    ->orWhere('transition_key', 'not like', 'renewed:%');
                            });
                        if ($grantedAt !== null) {
                            $legacy->where('sent_at', '>=', $grantedAt);
                        }
                    });
                }
            })
            ->when($key !== null, function ($query) use ($consent, $key): void {
                $renewedKey = "renewed:{$consent->id}:".hash('sha256', $key);
                $query->where(function ($matching) use ($key, $renewedKey): void {
                    $matching->where('transition_key', $key)
                        ->orWhere('transition_key', $renewedKey);
                    if (preg_match('/\Adrive:([1-9][0-9]*)\z/', $key, $driveMatch)) {
                        $matching->orWhere('payload_redacted->feedback_drive_id', (int) $driveMatch[1]);
                    }
                });
            })
            ->latest('id')
            ->first();
    }
}
