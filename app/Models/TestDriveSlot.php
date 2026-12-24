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
            ->whereNotExists(TestDrive::query()->selectRaw('1')->whereNull('attendance')
                ->whereColumn('test_drives.showroom_id', 'test_drive_slots.showroom_id')
                ->whereColumn('test_drives.date', 'test_drive_slots.date')
                ->whereColumn('test_drives.time_slot', 'test_drive_slots.time_slot'))
            ->where(fn (Builder $future) => $future
                ->where('date', '>', $now->toDateString())
                ->orWhere(fn (Builder $today) => $today->where('date', $now->toDateString())->where('time_slot', '>', $now->format('H:i'))));
    }
}
