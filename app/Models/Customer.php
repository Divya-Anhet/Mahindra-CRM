<?php

namespace App\Models;

use App\Enums\StaffRole;
use App\Support\MobileNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Customer extends Model
{
    protected $fillable = ['name', 'mobile', 'address', 'lat', 'lng', 'stand_id', 'lead_id', 'salesperson_id', 'source', 'anonymized_at'];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'anonymized_at' => 'datetime',
            'last_visit_at' => 'datetime',
            'distance_metres' => 'float',
        ];
    }

    public function stand(): BelongsTo
    {
        return $this->belongsTo(AutoStand::class, 'stand_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerAllocation::class);
    }

    public function currentAllocation(): HasOne
    {
        return $this->hasOne(CustomerAllocation::class)->latestOfMany('id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(CustomerVisit::class);
    }

    /** Admins see every customer, managers their team's, and salespeople their own. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->role) {
            StaffRole::Admin => $query,
            StaffRole::Manager => $query->whereIn('customers.salesperson_id', $user->teamMembers()->select('id')),
            default => $query->where('customers.salesperson_id', $user->id),
        };
    }

    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        if ($search === null || trim($search) === '') {
            return $query;
        }
        $number = MobileNumber::normalizeDriver($search);

        return $query->where(fn (Builder $match) => $match
            ->whereLike('customers.name', '%'.trim($search).'%')
            ->when($number !== null, fn (Builder $q) => $q->orWhere('customers.mobile', $number))
            ->orWhereHas('stand', fn (Builder $stand) => $stand->whereLike('name', '%'.trim($search).'%')));
    }

    public function visibleMobile(?User $viewer): ?string
    {
        $mayViewFull = config('udo.lead_number_visibility') === 'full'
            && ($viewer?->role === StaffRole::Admin
                || ($viewer?->role === StaffRole::Salesperson && $this->salesperson_id === $viewer->id));

        return $mayViewFull ? $this->mobile : MobileNumber::mask($this->mobile);
    }
}
