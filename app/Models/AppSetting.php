9562123<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppSetting extends Model
{
    public const ID = 1;

    public $incrementing = false;

    protected $attributes = ['id' => self::ID];

    protected $fillable = ['whatsapp_waba_ids', 'template_map', 'updated_by', 'bonus_test_drive_amount', 'bonus_purchase_amount', 'retention_days'];

    protected function casts(): array
    {
        return [
            'whatsapp_waba_ids' => 'array',
            'template_map' => 'array',
            'bonus_test_drive_amount' => 'decimal:2',
            'bonus_purchase_amount' => 'decimal:2',
            'retention_days' => 'integer',
        ];
    }

    public static function singleton(): self
    {
        return self::firstOrCreate(['id' => self::ID]);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
