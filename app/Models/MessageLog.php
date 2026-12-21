<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessageLog extends Model
{
    public const OUTCOME_UNKNOWN = 'dispatch_outcome_unknown';

    public function scopeBlocksRedispatch(Builder $query): Builder
    {
        return $query->where(fn (Builder $messages) => $messages
            ->whereIn('status', ['queued', 'sent', 'delivered', 'read'])
            ->orWhere('error_code', self::OUTCOME_UNKNOWN));
    }

    public function failedDefinitively(): bool
    {
        return $this->status === 'failed' && $this->error_code !== self::OUTCOME_UNKNOWN;
    }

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
        'provider_delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_redacted' => 'array',
            'sent_at' => 'datetime',
            'provider_delivered_at' => 'integer',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    public function scopeWithoutCatalogAuthorization(Builder $query): Builder
    {
        return $query->where(fn (Builder $logs) => $logs->whereNull('payload_redacted->catalog_dispatch_authorized')
            ->orWhere('payload_redacted->catalog_dispatch_authorized', false));
    }
}
