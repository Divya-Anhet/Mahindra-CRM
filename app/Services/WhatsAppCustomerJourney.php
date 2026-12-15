<?php

namespace App\Services;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadStatus;
use App\Models\AuditLog;
use App\Models\FollowUpTask;
use App\Models\Lead;

class WhatsAppCustomerJourney
{
    public function __construct(
        private readonly OutboundMessageService $outbound,
        private readonly OperationsNotifications $notifications,
    ) {}

    public function reply(Lead $lead, string $input, string $providerId): ?string
    {
        if (! config('udo.client_whatsapp_journey')) {
            return null;
        }
        $key = hash('sha256', $providerId);

        if (preg_match('/\A(purchase_interest|finance_assistance|booking_response):(yes|no)\z/', $input, $match)) {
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
            if (! $this->wasSent($lead, $question)) {
                return null;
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
                $recipient = (int) config('udo.finance_recipient_id');
                $this->notifications->customerResponse($lead, $recipient ?: null, 'finance_assistance', 'Customer requested finance assistance', $key);
            }

            return $field.'_recorded';
        }

        $hasRating = preg_match('/\A(?:rate:|rating\s+)([1-5])(?:\s+(.{1,1000}))?\z/isu', $input, $match) === 1;
        $hasReview = preg_match('/\A(negative feedback|review)\s+(.{1,1000})\z/isu', $input, $review) === 1;
        if ($hasRating || $hasReview) {
            $drive = $lead->testDrives()->where('attendance', 'attended')->latest('id')->lockForUpdate()->first();
            if ($drive === null || ! $this->wasSent($lead, 'test_drive_feedback_question', 'drive:'.$drive->id)) {
                return null;
            }
            $rating = $hasRating ? (int) $match[1] : $drive->customer_rating;
            $feedback = isset($review[2]) ? trim($review[2]) : (isset($match[2]) ? trim($match[2]) : $drive->customer_feedback);
            $negative = isset($review[1]) && mb_strtolower($review[1]) === 'negative feedback';
            foreach (config('udo.negative_feedback_terms', []) as $term) {
                $negative = $negative || ($feedback !== null && mb_stripos($feedback, $term) !== false);
            }
            $before = $drive->only(['customer_rating']);
            $drive->update(['customer_rating' => $rating, 'customer_feedback' => $feedback, 'feedback_at' => now('UTC')]);
            AuditLog::record(null, $drive, $before, ['customer_rating' => $rating, 'has_feedback' => filled($feedback)], action: 'test_drive.customer_feedback');
            $threshold = (int) config('udo.low_rating_threshold');
            $manager = FollowUpTask::where('test_drive_id', $drive->id)->whereNotNull('manager_id')->latest('id')->value('manager_id')
                ?? ((int) config('udo.feedback_manager_id') ?: null);
            if ($negative || ($rating !== null && $threshold >= 1 && $threshold <= 5 && $rating <= $threshold)) {
                $this->notifications->customerResponse($lead, $manager, 'test_drive_feedback_alert', 'Test-drive feedback needs review', 'drive:'.$drive->id);
            }

            return 'test_drive_feedback_recorded';
        }

        if (in_array(strtolower($input), ['hi', 'hello'], true)) {
            return $this->outbound->queueCustomerSession($lead, 'chat_welcome', $key) ? 'chat_welcome_queued' : null;
        }
        if ($input === 'chat:sales') {
            $this->notifications->customerResponse($lead, $lead->salesperson_id, 'chat_sales', 'Customer asked to speak to Sales', $key);
            $this->outbound->queueCustomerSession($lead, 'chat_sales', $key);

            return 'chat_sales_requested';
        }
        if ($input === 'chat:service' && filled(config('udo.service_contact'))) {
            $this->outbound->queueCustomerSession($lead, 'chat_service', $key);

            return 'chat_service_requested';
        }

        return null;
    }

    private function wasSent(Lead $lead, string $logical, ?string $key = null): bool
    {
        return $lead->messageLogs()->where('direction', 'out')->whereNotNull('sent_at')
            ->where('payload_redacted->logical_template', $logical)
            ->when($key, fn ($query) => $query->where('transition_key', $key))->exists();
    }
}
