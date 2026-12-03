<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StandThreshold extends Model
{
    public const ID = 1;

    public $incrementing = false;

    protected $attributes = ['id' => self::ID];

    protected $fillable = ['weak_max', 'warm_max', 'hot_min', 'updated_by'];

    protected function casts(): array
    {
        return ['weak_max' => 'integer', 'warm_max' => 'integer', 'hot_min' => 'integer'];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function categoryFor(int $count): ?string
    {
        if ($this->weak_max === null || $this->hot_min === null) {
            return null;
        }

        return match (true) {
            $count <= $this->weak_max => 'weak',
            $count >= $this->hot_min => 'hot',
            config('udo.warm_category_enabled') && $this->warm_max !== null && $count <= $this->warm_max => 'warm',
            default => null,
        };
    }
}
