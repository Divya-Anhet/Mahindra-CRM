<?php

namespace App\Models;

use App\Enums\LeadStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Lead extends Model
{
    protected $fillable = [
        'name',
        'wa_number',
        'language',
        'source',
        'stand_id',
        'salesperson_id',
        'visit_id',
        'qr_code_id',
        'status',
        'submission_key',
        'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => LeadStatus::class,
            'last_activity_at' => 'datetime',
        ];
    }

    public function stand(): BelongsTo
    {
        return $this->belongsTo(AutoStand::class, 'stand_id');
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    public function qrCode(): BelongsTo
    {
        return $this->belongsTo(QrCode::class, 'qr_code_id');
    }

    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class, 'lead_id');
    }

    public function latestConsent(): HasOne
    {
        return $this->hasOne(Consent::class, 'lead_id')->latestOfMany('granted_at');
    }
}
