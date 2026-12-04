<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VehicleModel extends Model
{
    protected $fillable = ['code', 'display_name', 'active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function catalogAssets(): HasMany
    {
        return $this->hasMany(CatalogAsset::class, 'model_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'model_id');
    }
}
