<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Suppression extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['number_hash', 'reason', 'source_lead_id', 'created_at'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }

    public function sourceLead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'source_lead_id');
    }
}
