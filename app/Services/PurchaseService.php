<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Purchase;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PurchaseService
{
    public function __construct(private readonly LeadStateMachine $stateMachine) {}

    public function recordVerifiedPurchase(Lead $lead, User $actor, ?string $notes = null): Purchase
    {
        return DB::transaction(function () use ($lead, $actor, $notes): Purchase {
            $lockedLead = Lead::lockForUpdate()->findOrFail($lead->id);

            if ($actor->role === StaffRole::ShowroomStaff) {
                $showroomId = $lockedLead->testDrives()->latest('booked_at')->orderByDesc('id')->value('showroom_id');
                abort_if($showroomId === null || $showroomId !== $actor->showroom_id, 404);
            }

            if (Purchase::where('lead_id', $lockedLead->id)->exists() || $lockedLead->status === LeadStatus::Purchased) {
                throw new ConflictHttpException('Verified purchase has already been recorded for this lead.');
            }

            if (! LeadStateMachine::canTransition($lockedLead->status, LeadStatus::Purchased)) {
                throw new DomainException("Cannot record verified purchase while lead status is {$lockedLead->status->value}.");
            }

            $now = CarbonImmutable::now('UTC');

            $this->stateMachine->transition($lockedLead, LeadStatus::Purchased, $actor, [
                'verified_by' => $actor->id,
                'defer_purchase_notification' => true,
            ]);

            $purchase = Purchase::create([
                'lead_id' => $lockedLead->id,
                'salesperson_id' => $lockedLead->salesperson_id,
                'verified_by' => $actor->id,
                'verified_at' => $now,
                'notes' => $notes,
            ]);

            AuditLog::record(
                actor: $actor,
                record: $purchase,
                before: null,
                after: [
                    'lead_id' => $lockedLead->id,
                    'salesperson_id' => $lockedLead->salesperson_id,
                    'verified_by' => $actor->id,
                    'verified_at' => $now->toIso8601String(),
                ],
                action: 'lead.purchased',
            );

            app(OutboundMessageService::class)->queuePurchaseNotification($lockedLead->refresh(), $purchase);

            return $purchase;
        }, 3);
    }
}
