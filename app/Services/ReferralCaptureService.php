<?php

namespace App\Services;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadStatus;
use App\Events\LeadCaptured;
use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\Suppression;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ReferralCaptureService
{
    public function __construct(private readonly OutboundMessageService $outbound) {}

    public function canRefer(Lead $referrer): bool
    {
        return $this->outbound->canSendToLead($referrer) === null;
    }

    public function capture(
        Lead $referrer,
        ConsentText $consent,
        string $number,
        string $name,
        string $submissionKey,
        ?string $providerId = null,
        ?CarbonImmutable $receivedAt = null,
        bool $validateOnly = false,
    ): string {
        $hash = MobileNumber::hashForSuppression($number);

        try {
            return DB::transaction(function () use ($referrer, $consent, $number, $name, $submissionKey, $providerId, $receivedAt, $hash, $validateOnly): string {
                $active = ConsentText::where('active', true)->latest('id')->lockForUpdate()->first();
                $locked = Lead::lockForUpdate()->findOrFail($referrer->id);
                if ($active?->id !== $consent->id || ! $this->canRefer($locked)) {
                    return 'unavailable';
                }

                $existing = Lead::where('wa_number', $number)->first();
                if ($existing?->submission_key === $submissionKey && $existing->referrer_lead_id === $locked->id
                    && $existing->name === $name) {
                    return 'replay';
                }

                $reason = match (true) {
                    $locked->wa_number === $number => 'self_referral',
                    $existing !== null => 'already_registered',
                    Suppression::active()->where('number_hash', $hash)->exists() => 'suppressed',
                    default => null,
                };
                if ($reason !== null) {
                    $this->recordRejection($locked, $hash, $reason);

                    return 'ineligible';
                }

                if ($validateOnly) {
                    return 'eligible';
                }

                $now = $receivedAt ?? CarbonImmutable::now('UTC');
                $lead = Lead::create([
                    'name' => $name, 'wa_number' => $number, 'source' => 'referral', 'language' => 'en',
                    'referrer_lead_id' => $locked->id, 'salesperson_id' => $locked->salesperson_id,
                    'status' => LeadStatus::New, 'submission_key' => $submissionKey, 'last_activity_at' => $now,
                ]);
                $referral = $locked->referrals()->create([
                    'referred_lead_id' => $lead->id, 'number_hash' => $hash, 'status' => 'accepted',
                ]);
                $grant = Consent::create([
                    'lead_id' => $lead->id, 'consent_text_id' => $consent->id, 'purpose' => $consent->purpose,
                    'text_version' => $consent->version, 'channel' => $providerId === null ? 'referral_form' : 'whatsapp_referral',
                    'granted_at' => $now,
                ]);
                if ($providerId !== null) {
                    $lead->messageLogs()->create([
                        'direction' => 'in', 'message_type' => 'text', 'provider_id' => $providerId,
                        'status' => 'delivered', 'payload_redacted' => ['type' => 'referral_opt_in'], 'sent_at' => $now,
                    ]);
                }
                AuditLog::record(null, $lead, null, ['source' => 'referral', 'referral_id' => $referral->id, 'referrer_lead_id' => $locked->id], action: 'lead.captured');
                AuditLog::record(null, $grant, null, $grant->only(['lead_id', 'consent_text_id', 'text_version', 'channel']), action: 'consent.granted');
                app(OperationsNotifications::class)->leadCaptured($lead);
                app(FollowUpTasks::class)->assignForEvent($lead, FollowUpTrigger::NewLead);
                $this->outbound->queueReferrerNotice($locked, TemplateRegistry::REFERRAL_ACCEPTED, "referral_accepted:{$referral->id}", [
                    'referred_name' => $lead->name,
                ]);
                DB::afterCommit(fn () => LeadCaptured::dispatch($lead));

                return 'created';
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $existing = Lead::where('wa_number', $number)->first();
            if ($existing?->submission_key === $submissionKey && $existing->referrer_lead_id === $referrer->id
                && $existing->name === $name) {
                return 'replay';
            }
            $this->recordRejection($referrer, $hash, $existing === null ? 'duplicate_submission' : 'already_registered');

            return 'ineligible';
        }
    }

    private function recordRejection(Lead $referrer, string $hash, string $reason): void
    {
        $referrer->referrals()->create(['number_hash' => $hash, 'status' => 'rejected', 'reason' => $reason]);
    }
}
