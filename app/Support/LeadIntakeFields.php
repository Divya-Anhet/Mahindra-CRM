<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Lead;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class LeadIntakeFields
{
    public const OPTIONS = [
        'driver_age_range' => [
            'under_18' => 'Under 18',
            '18_24' => '18–24',
            '25_34' => '25–34',
            '35_44' => '35–44',
            '45_54' => '45–54',
            '55_64' => '55–64',
            '65_plus' => '65+',
        ],
        'owner_or_driver' => ['owner' => 'Vehicle owner', 'driver' => 'Driver'],
        'fuel_type' => ['petrol_cng' => 'Petrol + CNG', 'lpg' => 'LPG', 'diesel' => 'Diesel', 'ev' => 'Electric Vehicle (EV)'],
        'usage' => ['passenger' => 'Passenger', 'cargo' => 'Cargo'],
        'condition' => ['stock' => 'As It Is (Stock)', 'modified' => 'Modified'],
        'purchase_preference' => ['exchange' => 'Exchange', 'buy_new' => 'Buy New'],
        'payment_preference' => ['finance' => 'Finance assistance', 'cash' => 'Cash in Hand'],
    ];

    public const LABELS = [
        'driver_age' => 'Driver age',
        'driver_age_range' => 'Driver age range',
        'owner_or_driver' => 'Owner or driver',
        'registration_number' => 'Vehicle registration number',
        'brand' => 'Current vehicle brand',
        'fuel_type' => 'Engine / fuel type',
        'vehicle_age' => 'Existing vehicle age (years)',
        'usage' => 'Usage',
        'condition' => 'Vehicle condition',
        'purchase_preference' => 'Purchase preference',
        'payment_preference' => 'Payment preference',
    ];

    public static function rules(): array
    {
        $rules = [
            'driver_vehicle_details' => ['nullable', 'array:'.implode(',', array_keys(self::LABELS))],
            'driver_vehicle_details.driver_age' => ['nullable', 'integer', 'between:1,125'],
            'driver_vehicle_details.vehicle_age' => ['nullable', 'integer', 'between:0,125'],
            'driver_vehicle_details.registration_number' => ['nullable', 'string', 'max:20', 'regex:/\A[A-Za-z0-9 -]+\z/'],
            'driver_vehicle_details.brand' => ['nullable', 'string', 'max:100'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'location_description' => ['nullable', 'string', 'max:255'],
        ];
        foreach (self::OPTIONS as $field => $options) {
            $rules['driver_vehicle_details.'.$field] = $field === 'driver_age_range'
                ? ['nullable', 'prohibits:driver_vehicle_details.driver_age', Rule::in(array_keys($options))]
                : ['nullable', Rule::in(array_keys($options))];
        }

        return $rules;
    }

    public static function location(array $input): array
    {
        $location = array_intersect_key($input, array_flip(['latitude', 'longitude', 'location_description']));
        if (array_key_exists('latitude', $location) || array_key_exists('longitude', $location)) {
            $location += ['latitude' => null, 'longitude' => null];
        }

        return $location;
    }

    /**
     * @return list<string>
     */
    public static function configuredBrands(): array
    {
        $configured = Schema::hasTable('app_settings')
            ? AppSetting::query()->value('vehicle_brands')
            : null;
        $raw = is_array($configured) && $configured !== []
            ? $configured
            : (array) config('udo.vehicle_brands', []);

        return array_values(array_unique(array_filter(
            array_map(static fn ($brand): string => is_string($brand) ? trim($brand) : '', $raw),
            static fn (string $brand): bool => $brand !== '',
        )));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalizeInput(array $input): array
    {
        if (! is_array($input['driver_vehicle_details'] ?? null)) {
            return $input;
        }

        $details = $input['driver_vehicle_details'];
        $selectedBrand = is_string($details['brand'] ?? null) ? trim($details['brand']) : null;
        $otherBrand = is_string($details['brand_other'] ?? null) ? trim($details['brand_other']) : null;

        if ($selectedBrand === '__other__') {
            $details['brand'] = $otherBrand !== null && $otherBrand !== '' ? $otherBrand : null;
        } elseif ($selectedBrand !== null) {
            $details['brand'] = $selectedBrand !== '' ? $selectedBrand : null;
        }

        unset($details['brand_other']);
        $input['driver_vehicle_details'] = $details;

        return $input;
    }

    public static function normalizeRegistrationNumber(?string $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $normalized = strtoupper(str_replace([' ', '-'], '', trim($raw)));

        return $normalized === '' ? null : $normalized;
    }

    public static function hasDuplicateRegistrationNumber(?string $raw, ?int $ignoreLeadId = null): bool
    {
        $normalized = self::normalizeRegistrationNumber($raw);
        if ($normalized === null) {
            return false;
        }

        return Lead::whereNull('anonymized_at')
            ->when($ignoreLeadId !== null, fn ($query) => $query->where('id', '!=', $ignoreLeadId))
            ->where('driver_vehicle_details->registration_number', $normalized)
            ->exists();
    }

    public static function attributes(array $input): array
    {
        $details = array_filter($input['driver_vehicle_details'] ?? [], fn ($value) => $value !== null);
        if (isset($details['brand']) && is_string($details['brand'])) {
            $trimmed = trim($details['brand']);
            if ($trimmed === '') {
                unset($details['brand']);
            } else {
                $details['brand'] = $trimmed;
            }
        }
        if (isset($details['registration_number'])) {
            $details['registration_number'] = self::normalizeRegistrationNumber($details['registration_number']);
        }

        return [
            ...self::location($input),
            'driver_vehicle_details' => $details ?: null,
            'exchange_follow_up' => ($details['purchase_preference'] ?? null) === 'exchange',
        ];
    }
}
