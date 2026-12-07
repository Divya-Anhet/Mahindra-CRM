<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Referral extends Model
{
    protected $fillable = ['referrer_lead_id', 'referred_lead_id', 'number_hash', 'status', 'reason'];

    protected $hidden = ['number_hash'];

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'referrer_lead_id');
    }

    public function referred(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'referred_lead_id');
    }

    public function bonuses(): HasMany
    {
        return $this->hasMany(Bonus::class);
    }
}
