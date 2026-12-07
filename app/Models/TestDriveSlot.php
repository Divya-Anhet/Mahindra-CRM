<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TestDriveSlot extends Model
{
    protected $fillable = ['showroom_id', 'date', 'time_slot', 'active', 'test_drive_id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'active' => 'boolean'];
    }

    public function showroom(): BelongsTo
    {
        return $this->belongsTo(Showroom::class);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        $now = now('Asia/Kolkata');

        return $query->where('active', true)->whereNull('test_drive_id')
            ->whereHas('showroom', fn (Builder $showrooms) => $showrooms->where('active', true))
            ->where(fn (Builder $future) => $future
                ->where('date', '>', $now->toDateString())
                ->orWhere(fn (Builder $today) => $today->where('date', $now->toDateString())->where('time_slot', '>', $now->format('H:i'))));
    }
}
