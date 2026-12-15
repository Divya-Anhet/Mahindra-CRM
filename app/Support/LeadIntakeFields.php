<?php

namespace App\Support;

use Illuminate\Validation\Rule;

class LeadIntakeFields
{
    public const OPTIONS = [
        'owner_or_driver' => ['owner' => 'Vehicle owner', 'driver' => 'Driver'],
        'fuel_type' => ['petrol_cng' => 'Petrol + CNG', 'lpg' => 'LPG', 'diesel' => 'Diesel', 'ev' => 'Electric Vehicle (EV)'],
        'usage' => ['passenger' => 'Passenger', 'cargo' => 'Cargo'],
        'condition' => ['stock' => 'As It Is (Stock)', 'modified' => 'Modified'],
        'purchase_preference' => ['exchange' => 'Exchange', 'buy_new' => 'Buy New'],
        'payment_preference' => ['finance' => 'Finance assistance', 'cash' => 'Cash in Hand'],
    ];

    public const LABELS = [
        'driver_age' => 'Driver age',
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
            $rules['driver_vehicle_details.'.$field] = ['nullable', Rule::in(array_keys($options))];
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

    public static function attributes(array $input): array
    {
        $details = array_filter($input['driver_vehicle_details'] ?? [], fn ($value) => $value !== null);
        if (isset($details['registration_number'])) {
            $details['registration_number'] = strtoupper(str_replace([' ', '-'], '', $details['registration_number']));
        }

        return [
            ...self::location($input),
            'driver_vehicle_details' => $details ?: null,
            'exchange_follow_up' => ($details['purchase_preference'] ?? null) === 'exchange',
        ];
    }
}
