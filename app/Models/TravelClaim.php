<?php

namespace App\Models;

use App\Enums\StaffRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TravelClaim extends Model
{
    /** @var array<string, string> */
    public const STATUSES = ['pending' => 'Waiting for approval', 'accepted' => 'Accepted', 'rejected' => 'Rejected'];

    protected $fillable = [
        'work_activity_id', 'salesperson_id', 'trip_date', 'vehicle_type', 'km_method', 'kilometres', 'rate_per_km',
        'calculated_amount', 'amount', 'approver', 'proofs', 'status', 'decided_by', 'decided_at', 'decision_reason',
    ];

    protected function casts(): array
    {
        return [
            'trip_date' => 'date:Y-m-d', 'kilometres' => 'decimal:2', 'rate_per_km' => 'decimal:2',
            'calculated_amount' => 'decimal:2', 'amount' => 'decimal:2', 'proofs' => 'array', 'decided_at' => 'datetime',
        ];
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(WorkActivity::class, 'work_activity_id');
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->role) {
            StaffRole::Admin => $query,
            StaffRole::Manager => $query->whereIn('salesperson_id', $user->teamMembers()->select('id')),
            default => $query->where('salesperson_id', $user->id),
        };
    }

    /** An admin decides a manager-approved claim only when the salesperson has no active manager. */
    public function canBeDecidedBy(User $user): bool
    {
        if ($this->approver === 'manager' && $this->salesperson->manager?->active) {
            return $user->id === $this->salesperson->manager_id;
        }

        return $user->role === StaffRole::Admin;
    }
}
