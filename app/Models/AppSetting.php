<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;

class AppSetting extends Model
{
    public const ID = 1;

    public $incrementing = false;

    protected $attributes = ['id' => self::ID];

    protected $fillable = ['whatsapp_waba_ids', 'template_map', 'updated_by', 'bonus_test_drive_amount', 'bonus_purchase_amount', 'retention_days', 'vehicle_brands', 'closing_message_ta'];

    protected function casts(): array
    {
        return [
            'whatsapp_waba_ids' => 'array',
            'template_map' => 'array',
            'bonus_test_drive_amount' => 'decimal:2',
            'bonus_purchase_amount' => 'decimal:2',
            'retention_days' => 'integer',
            'vehicle_brands' => 'array',
        ];
    }

    public static function singleton(): self
    {
        try {
            return self::firstOrCreate(['id' => self::ID]);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent insert can be invisible to the transaction's original MySQL snapshot.
            return self::whereKey(self::ID)->sharedLock()->first() ?? throw $exception;
        }
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
