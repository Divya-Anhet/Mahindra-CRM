<?php

namespace App\Models;

use App\Services\TargetRules;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AutoStand extends Model
{
    protected $fillable = ['name', 'locality', 'lat', 'lng', 'auto_count', 'notes', 'active'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'auto_count' => 'integer',
            'lat' => 'float',
            'lng' => 'float',
            'last_visit_at' => 'datetime',
        ];
    }

    public function scopeInCategory(Builder $query, string $category, ?StandThreshold $thresholds): Builder
    {
        if ($thresholds?->weak_max === null || $thresholds->hot_min === null
            || ($category === 'warm' && (! config('udo.warm_category_enabled') || $thresholds->warm_max === null))) {
            return $query->whereRaw('1 = 0');
        }

        if (self::countsCustomers()) {
            return match ($category) {
                'weak' => $query->has('customers', '<=', $thresholds->weak_max),
                'hot' => $query->has('customers', '>=', $thresholds->hot_min),
                'warm' => $query->has('customers', '>', $thresholds->weak_max)->has('customers', '<=', $thresholds->warm_max),
            };
        }

        return match ($category) {
            'weak' => $query->where('auto_count', '<=', $thresholds->weak_max),
            'hot' => $query->where('auto_count', '>=', $thresholds->hot_min),
            'warm' => $query->whereBetween('auto_count', [$thresholds->weak_max + 1, $thresholds->warm_max]),
        };
    }

    public function category(?StandThreshold $thresholds): ?string
    {
        return $thresholds?->categoryFor(self::countsCustomers() ? $this->customerCount() : $this->auto_count);
    }

    /** Targets & rules decides whether stands are categorised by autos or by customers. */
    public static function countsCustomers(?CarbonInterface $on = null): bool
    {
        return app(TargetRules::class)->value('stand_count_basis', on: $on) === 'customers';
    }

    public function customerCount(): int
    {
        return (int) ($this->customers_count ?? $this->customers()->count());
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class, 'stand_id')->whereNull('customers.anonymized_at');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'stand_id');
    }

    public function qrCodes(): HasMany
    {
        return $this->hasMany(QrCode::class, 'stand_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'stand_id');
    }
}
