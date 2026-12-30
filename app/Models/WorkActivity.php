<?php

namespace App\Models;

use App\Enums\StaffRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WorkActivity extends Model
{
    /** @var array<string, string> */
    public const TYPES = ['showroom' => 'Showroom', 'field_work' => 'Field work', 'test_drive' => 'Test drive', 'other' => 'Other'];

    protected $fillable = ['salesperson_id', 'type', 'transport', 'customer_id', 'customer_visit_id', 'happened_at', 'lat', 'lng', 'km_entered', 'notes', 'submission_key'];

    private bool $kilometresPreloaded = false;

    private ?float $preloadedKilometres = null;

    protected function casts(): array
    {
        return ['happened_at' => 'datetime', 'lat' => 'float', 'lng' => 'float', 'km_entered' => 'float'];
    }

    public function setPreloadedKilometres(?float $kilometres): void
    {
        $this->kilometresPreloaded = true;
        $this->preloadedKilometres = $kilometres;
    }

    public function hasPreloadedKilometres(): bool
    {
        return $this->kilometresPreloaded;
    }

    public function preloadedKilometres(): ?float
    {
        return $this->preloadedKilometres;
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function claim(): HasOne
    {
        return $this->hasOne(TravelClaim::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->role) {
            StaffRole::Admin => $query,
            StaffRole::Manager => $query->whereIn('salesperson_id', $user->teamMembers()->select('id')),
            default => $query->where('salesperson_id', $user->id),
        };
    }
}
