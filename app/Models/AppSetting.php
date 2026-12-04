<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppSetting extends Model
{
    public const ID = 1;

    public $incrementing = false;

    protected $attributes = ['id' => self::ID];

    protected $fillable = ['whatsapp_waba_ids', 'template_map', 'updated_by'];

    protected function casts(): array
    {
        return [
            'whatsapp_waba_ids' => 'array',
            'template_map' => 'array',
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
