<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Visit extends Model
{
    protected $fillable = ['salesperson_id', 'stand_id', 'started_at', 'ended_at', 'notes', 'observed_count', 'lat', 'lng'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'observed_count' => 'integer',
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function stand(): BelongsTo
    {
        return $this->belongsTo(AutoStand::class, 'stand_id');
    }

    public function qrCodes(): HasMany
    {
        return $this->hasMany(QrCode::class, 'visit_id');
    }

    public function latestQrCode(): HasOne
    {
        return $this->hasOne(QrCode::class, 'visit_id')->latestOfMany();
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'visit_id');
    }

    public function durationSeconds(?CarbonInterface $at = null): int
    {
        $end = $this->ended_at ?? ($at ?? now('UTC'));

        return max(0, $end->getTimestamp() - $this->started_at->getTimestamp());
    }
}
