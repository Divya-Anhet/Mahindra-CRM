<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TargetRule extends Model
{
    public const EVERYONE = 0;

    protected $fillable = ['key', 'scope_id', 'salesperson_id', 'effective_from', 'value', 'updated_by'];

    protected function casts(): array
    {
        return ['scope_id' => 'integer', 'effective_from' => 'date:Y-m-d', 'value' => 'json'];
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
