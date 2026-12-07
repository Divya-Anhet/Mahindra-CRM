<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bonus extends Model
{
    protected $fillable = [
        'referral_id', 'referrer_lead_id', 'type', 'amount', 'currency',
        'status', 'decided_by', 'decided_at', 'paid_at', 'payment_ref', 'notes',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'decided_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(Referral::class);
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'referrer_lead_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(BonusAdjustment::class);
    }
}
