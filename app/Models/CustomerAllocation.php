<?php

namespace App\Models;

use App\Enums\StaffRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerAllocation extends Model
{
    public const ALLOCATED = 'allocated';

    public const ENQUIRY = 'enquiry';

    protected $fillable = ['customer_id', 'salesperson_id', 'allocated_for', 'source', 'allocated_by', 'ended_at'];

    protected function casts(): array
    {
        return ['allocated_for' => 'date:Y-m-d', 'ended_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->role) {
            StaffRole::Admin => $query,
            StaffRole::Manager => $query->whereIn('salesperson_id', $user->teamMembers()->select('id')),
            default => $query->where('salesperson_id', $user->id),
        };
    }

    /**
     * Allocations held at the end of a period. A later move does not change an earlier period.
     */
    public function scopeHeldFor(Builder $query, CarbonImmutable $from, CarbonImmutable $to, bool $includeEnquiries): Builder
    {
        return $query
            ->whereBetween('allocated_for', [$from->toDateString(), $to->toDateString()])
            ->when(! $includeEnquiries, fn (Builder $q) => $q->where('source', self::ALLOCATED))
            ->where(fn (Builder $q) => $q->whereNull('ended_at')
                ->orWhere('ended_at', '>=', $to->startOfDay()->addDay()->utc()));
    }
}
