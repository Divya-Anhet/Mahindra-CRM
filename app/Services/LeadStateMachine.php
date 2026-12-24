<?php

namespace App\Services;

use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class LeadStateMachine
{
    public function __construct(private readonly BonusService $bonuses) {}

    /**
     * Allowed lead status transitions per §06.
     *
     * @var array<string, list<LeadStatus>>
     */
    private const TRANSITIONS = [
        LeadStatus::New->value => [LeadStatus::WhatsappSent, LeadStatus::Lost],
        LeadStatus::WhatsappSent->value => [LeadStatus::ModelSelected, LeadStatus::Lost],
        LeadStatus::ModelSelected->value => [LeadStatus::CatalogSent, LeadStatus::Lost],
        LeadStatus::CatalogSent->value => [
            LeadStatus::TestDriveRequested,
            LeadStatus::TestDriveDeclined,
            LeadStatus::Lost,
        ],
        LeadStatus::TestDriveDeclined->value => [LeadStatus::Lost],
        LeadStatus::TestDriveRequested->value => [LeadStatus::TestDriveScheduled, LeadStatus::Lost],
        LeadStatus::TestDriveScheduled->value => [
            LeadStatus::TestDriveCompleted,
            LeadStatus::NoShow,
            LeadStatus::Lost,
        ],
        LeadStatus::TestDriveCompleted->value => [LeadStatus::Purchased, LeadStatus::Lost],
        LeadStatus::NoShow->value => [LeadStatus::TestDriveScheduled, LeadStatus::Lost],
        LeadStatus::Purchased->value => [],
        LeadStatus::Lost->value => [],
    ];

    /**
     * @return list<LeadStatus>
     */
    public static function allowedNext(LeadStatus $from): array
    {
        return self::TRANSITIONS[$from->value] ?? [];
    }

    public static function canTransition(LeadStatus $from, LeadStatus $to): bool
    {
        return in_array($to, self::allowedNext($from), true);
    }

    public function transition(Lead $lead, LeadStatus $target, ?User $actor = null, array $context = []): Lead
    {
        return DB::transaction(function () use ($lead, $target, $actor, $context): Lead {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            $from = $locked->status;

            if (! self::canTransition($from, $target)) {
                throw new DomainException("Transition from {$from->value} to {$target->value} is not allowed.");
            }

            $now = now('UTC');
            $locked->status = $target;
            $classification = $locked->classification;
            if ($target === LeadStatus::Purchased) {
                $locked->classification = LeadClassification::Retail;
            } elseif ($target === LeadStatus::TestDriveRequested && $classification === LeadClassification::Enquiry) {
                $locked->classification = LeadClassification::TestDrive;
            }
            if ($locked->isDirty('classification')) {
                AuditLog::record($actor, $locked, ['classification' => $classification->value],
                    ['classification' => $locked->classification->value, 'salesperson_id' => $locked->salesperson_id], action: 'lead.classification');
            }
            $locked->last_activity_at = $now;
            $locked->save();

            $deferPurchaseNotification = (bool) ($context['defer_purchase_notification'] ?? false);
            unset($context['defer_purchase_notification']);

            AuditLog::record(
                actor: $actor,
                record: $locked,
                before: ['status' => $from->value],
                after: array_merge(['status' => $target->value], $context),
                action: 'lead.status',
            );

            match ($target) {
                LeadStatus::TestDriveCompleted => $this->bonuses->createForReferral($locked, 'test_drive'),
                LeadStatus::Purchased => $this->bonuses->createForReferral($locked, 'purchase'),
                default => null,
            };

            if ($target === LeadStatus::Purchased && ! $deferPurchaseNotification) {
                app(OutboundMessageService::class)->queuePurchaseNotification($locked);
            }

            return $locked->refresh();
        }, 3);
    }
}
