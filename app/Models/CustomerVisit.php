<?php

namespace App\Models;

use App\Enums\StaffRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerVisit extends Model
{
    protected $fillable = ['customer_id', 'salesperson_id', 'visited_at', 'lat', 'lng', 'notes', 'submission_key'];

    protected function casts(): array
    {
        return ['visited_at' => 'datetime', 'lat' => 'float', 'lng' => 'float'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    /** A visit stays with the person who made it, even after the customer moves. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->role) {
            StaffRole::Admin => $query,
            StaffRole::Manager => $query->whereIn('salesperson_id', $user->teamMembers()->select('id')),
            default => $query->where('salesperson_id', $user->id),
        };
    }
}
