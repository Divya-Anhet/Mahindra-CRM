<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Bonus;
use App\Models\BonusAdjustment;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BonusService
{
    public const STATUSES = ['pending', 'approved', 'on_hold', 'rejected', 'paid'];

    public function __construct(private readonly OutboundMessageService $outbound) {}

    public function paginate(?string $status, string $pageName = 'page'): LengthAwarePaginator
    {
        return Bonus::with(['referrer:id,name', 'referral.referred:id,name', 'adjustments'])
            ->when($status, fn ($query) => $query->where('status', $status))
            ->latest('id')->paginate(25, pageName: $pageName)->withQueryString();
    }

    public function hasUnconfiguredAmounts(): bool
    {
        return Bonus::whereNull('amount')->whereIn('status', ['pending', 'on_hold'])->exists();
    }

    public function createForReferral(Lead $lead, string $type): void
    {
        $referral = $lead->receivedReferral()->first();
        if ($referral === null || $referral->status !== 'accepted') {
            return;
        }

        $bonus = $referral->bonuses()->firstOrCreate(['type' => $type], [
            'referrer_lead_id' => $referral->referrer_lead_id,
            'amount' => $this->configuredAmount($type),
            'currency' => 'INR',
            'status' => 'pending',
        ]);

        if ($bonus->wasRecentlyCreated) {
            AuditLog::record(null, $bonus, null, $bonus->only(['type', 'amount', 'currency', 'status']), action: 'bonus.created');
            app(OperationsNotifications::class)->bonusCreated($bonus);
            $this->outbound->queueReferrerNotice(
                $referral->referrer,
                $type === 'test_drive' ? TemplateRegistry::BONUS_ATTENDANCE : TemplateRegistry::BONUS_PURCHASE,
                "bonus_created:{$bonus->id}",
                ['referred_name' => $lead->name],
            );
        }
    }

    public function decide(Bonus $bonus, string $status, User $actor, ?string $notes, ?string $paymentRef): Bonus
    {
        return DB::transaction(function () use ($bonus, $status, $actor, $notes, $paymentRef): Bonus {
            $locked = Bonus::query()->lockForUpdate()->findOrFail($bonus->id);
            $allowed = match ($locked->status) {
                'pending' => ['approved', 'on_hold', 'rejected'],
                'approved' => ['paid', 'on_hold', 'rejected'],
                'on_hold' => ['approved', 'rejected'],
                default => [],
            };
            if (! in_array($status, $allowed, true)) {
                throw ValidationException::withMessages(['status' => 'This bonus cannot move to the requested status.']);
            }

            $fields = ['status', 'amount', 'decided_by', 'decided_at', 'notes', 'paid_at', 'payment_ref'];
            $before = $locked->only($fields);
            if ($status === 'approved') {
                $locked->amount ??= $this->configuredAmount($locked->type);
                if ($locked->amount === null) {
                    throw ValidationException::withMessages(['amount' => 'Configure the bonus amount before approving this bonus.']);
                }
            }

            $now = now('UTC');
            $locked->fill([
                'status' => $status,
                'decided_by' => $actor->id,
                'decided_at' => $now,
                'notes' => $notes,
                'paid_at' => $status === 'paid' ? $now : null,
                'payment_ref' => $status === 'paid' ? $paymentRef : null,
            ])->save();
            AuditLog::record($actor, $locked, $before, $locked->only($fields), action: 'bonus.'.$status);
            $this->outbound->queueReferrerNotice(
                $locked->referrer, TemplateRegistry::BONUS_PAYOUT_UPDATE, "bonus:{$locked->id}:{$status}",
                ['bonus_type' => $locked->type, 'bonus_status' => $status],
            );

            return $locked;
        }, 3);
    }

    private function configuredAmount(string $type): ?string
    {
        $settings = AppSetting::singleton();

        return match ($type) {
            'test_drive' => $settings->bonus_test_drive_amount,
            'purchase' => $settings->bonus_purchase_amount,
        };
    }

    public function recordReversal(Bonus $bonus, User $actor, string $amount, string $paymentRef, string $reason): BonusAdjustment
    {
        return DB::transaction(function () use ($bonus, $actor, $amount, $paymentRef, $reason): BonusAdjustment {
            $locked = Bonus::lockForUpdate()->findOrFail($bonus->id);
            if ($locked->status !== 'paid' || $locked->amount === null) {
                throw ValidationException::withMessages(['amount' => 'Only recorded payments can have a reversal.']);
            }
            $existing = $locked->adjustments()->where('payment_ref', $paymentRef)->first();
            if ($existing !== null) {
                if ((float) $existing->amount === (float) $amount && $existing->reason === $reason) {
                    return $existing;
                }
                throw ValidationException::withMessages(['payment_ref' => 'That payment reference already identifies a different reversal.']);
            }
            $paid = (int) round((float) $locked->amount * 100);
            $reversed = (int) round((float) $locked->adjustments()->sum('amount') * 100);
            $requested = (int) round((float) $amount * 100);
            if ($requested <= 0 || $requested > $paid - $reversed) {
                throw ValidationException::withMessages(['amount' => 'The reversal must be positive and cannot exceed the outstanding paid amount.']);
            }
            $adjustment = $locked->adjustments()->create([
                'recorded_by' => $actor->id, 'amount' => $amount, 'payment_ref' => $paymentRef, 'reason' => $reason,
            ]);
            AuditLog::record($actor, $adjustment, null, $adjustment->only(['bonus_id', 'amount', 'payment_ref', 'reason']), action: 'bonus.reversal_recorded');

            return $adjustment;
        }, 3);
    }
}
