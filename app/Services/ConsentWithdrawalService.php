<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Suppression;
use App\Models\User;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ConsentWithdrawalService
{
    public function __construct(private readonly LeadStateMachine $stateMachine) {}

    public function withdrawUnknownNumber(string $number, string $providerMessageId): string
    {
        if (MessageLog::where('direction', 'in')->where('provider_id', $providerMessageId)->exists()) {
            return 'duplicate_provider_id';
        }

        return DB::transaction(function () use ($number, $providerMessageId): string {
            $hash = MobileNumber::hashForSuppression($number);
            $eventHash = hash('sha256', $providerMessageId);
            $reason = 'whatsapp_stop_unknown';
            // Lock any concurrently created Lead BEFORE Suppression to match withdraw()/anonymize() lock order.
            $concurrentLead = Lead::where('wa_number', $number)->lockForUpdate()->first();
            // The unique number row serializes STOP against another STOP or a consent release.
            Suppression::upsert([
                'number_hash' => $hash,
                'reason' => $reason,
                'created_at' => now('UTC'),
            ], ['number_hash'], ['number_hash']);
            $suppression = Suppression::where('number_hash', $hash)->lockForUpdate()->firstOrFail();
            if ($this->hasUnknownStop($number, $providerMessageId)) {
                return 'duplicate_provider_id';
            }

            $releasedAt = $suppression->released_at;
            if ($releasedAt !== null) {
                $suppression->released_at = null;
                $suppression->reason = $reason;
                $suppression->save();
            }
            AuditLog::record(null, $suppression, ['released_at' => $releasedAt?->toIso8601String()], [
                'released_at' => null, 'reason' => $reason, 'provider_event_hash' => $eventHash,
            ], action: 'suppression.stop_received');

            // Clear any in-progress chatbot menu state and withdraw any lead created concurrently.
            Cache::forget("wa_bot_state:{$hash}");
            if ($concurrentLead !== null) {
                $this->withdraw($concurrentLead, 'whatsapp_stop');
            }

            return 'opted_out';
        }, 3);
    }

    public function hasUnknownStop(string $number, string $providerMessageId): bool
    {
        return AuditLog::where('record_type', 'suppressions')
            ->whereIn('record_id', Suppression::select('id')->where('number_hash', MobileNumber::hashForSuppression($number)))
            ->where('action', 'suppression.stop_received')
            ->where('after_json->provider_event_hash', hash('sha256', $providerMessageId))
            ->exists();
    }

    public function withdraw(Lead $lead, string $reason, ?User $actor = null): Lead
    {
        return DB::transaction(function () use ($lead, $reason, $actor): Lead {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            if ($locked->wa_number === null) {
                return $locked;
            }
            $now = CarbonImmutable::now('UTC');

            $activeConsents = Consent::where('lead_id', $locked->id)
                ->whereNull('withdrawn_at')
                ->lockForUpdate()
                ->get();

            foreach ($activeConsents as $consent) {
                $consent->withdrawn_at = $now;
                $consent->withdraw_reason = $reason;
                $consent->save();

                AuditLog::record(
                    actor: $actor,
                    record: $consent,
                    before: ['withdrawn_at' => null, 'withdraw_reason' => null],
                    after: ['withdrawn_at' => $now->toIso8601String(), 'withdraw_reason' => $reason],
                    action: 'consent.withdrawn',
                );
            }

            $numberHash = MobileNumber::hashForSuppression($locked->wa_number);
            $suppression = Suppression::where('number_hash', $numberHash)->lockForUpdate()->first();
            if ($suppression === null) {
                $suppression = Suppression::create([
                    'number_hash' => $numberHash,
                    'reason' => $reason,
                    'source_lead_id' => $locked->id,
                    'created_at' => $now,
                ]);

                AuditLog::record(
                    actor: $actor,
                    record: $suppression,
                    before: null,
                    after: ['reason' => $reason, 'source_lead_id' => $locked->id],
                    action: 'suppression.created',
                );
            } elseif ($suppression->released_at !== null) {
                $releasedAt = $suppression->released_at;
                $suppression->released_at = null;
                $suppression->reason = $reason;
                $suppression->save();
                AuditLog::record($actor, $suppression, ['released_at' => $releasedAt->toIso8601String()], [
                    'released_at' => null, 'reason' => $reason,
                ], action: 'suppression.reactivated');
            }

            if ($locked->status === LeadStatus::Purchased) {
                $locked->last_activity_at = $now;
                $locked->save();

                AuditLog::record(
                    actor: $actor,
                    record: $locked,
                    before: ['consent_withdrawn' => false, 'status' => LeadStatus::Purchased->value],
                    after: [
                        'consent_withdrawn' => true,
                        'reason' => $reason,
                        'status' => LeadStatus::Purchased->value,
                    ],
                    action: 'lead.consent_withdrawn',
                );

                return $locked->refresh();
            }

            if ($locked->status !== LeadStatus::Lost) {
                return $this->stateMachine->transition($locked, LeadStatus::Lost, $actor, ['reason' => $reason]);
            }

            return $locked->refresh();
        }, 3);
    }
}
