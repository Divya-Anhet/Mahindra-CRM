<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageLog extends Model
{
    protected $fillable = [
        'lead_id',
        'direction',
        'template_name',
        'message_type',
        'provider_id',
        'status',
        'error_code',
        'error',
        'payload_redacted',
        'transition_key',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_redacted' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }
}
