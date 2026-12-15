<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Consent extends Model
{
    protected $fillable = [
        'lead_id',
        'consent_text_id',
        'purpose',
        'text_version',
        'channel',
        'granted_at',
        'withdrawn_at',
        'withdraw_reason',
    ];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'whatsapp_journey_answers' => 'array',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function consentText(): BelongsTo
    {
        return $this->belongsTo(ConsentText::class, 'consent_text_id');
    }
}
