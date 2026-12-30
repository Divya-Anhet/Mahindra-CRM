<?php

namespace App\Enums;

use Illuminate\Validation\Rule;

enum TargetRuleGroup: string
{
    case Allocation = 'allocation';
    case MonthlySales = 'monthly-sales';
    case DailyTargets = 'daily-targets';
    case SaleEvent = 'sale-event';
    case Visits = 'visits';
    case StandClassification = 'stand-classification';
    case Reporting = 'reporting';
    case Travel = 'travel';
    case Distances = 'distances';
    case FollowUps = 'follow-ups';

    public function title(): string
    {
        return match ($this) {
            self::Allocation => 'Monthly allocation limit',
            self::MonthlySales => 'Monthly sales target',
            self::DailyTargets => 'Daily targets',
            self::SaleEvent => 'What counts as a sale',
            self::Visits => 'Repeat visits',
            self::StandClassification => 'Stand classification',
            self::Reporting => 'Dashboard and reports',
            self::Travel => 'Kilometres and travel claims',
            self::Distances => 'Distances',
            self::FollowUps => 'Customer follow-up requests',
        };
    }

    public function summary(): string
    {
        return match ($this) {
            self::Allocation => 'Applies when customers are allocated. New QR, referral and manual enquiries are never blocked.',
            self::MonthlySales => 'The minimum sales expected from each salesperson in a month.',
            self::DailyTargets => 'Allocation and visits have separate daily targets.',
            self::SaleEvent => 'A sale counts in the month the booking or retail happened.',
            self::Visits => 'Decides how repeat visits to the same customer count towards the daily target.',
            self::StandClassification => 'Review the Hot and Weak stand limits when you change the count basis. Starts on the first of a month.',
            self::Reporting => 'Choose which Field Coverage Status figures appear on dashboards and reports.',
            self::Travel => 'Travel claims open once a rate per kilometre is saved. A claim keeps the rate from the trip date.',
            self::Distances => 'Used by showroom attendance and the mobile "Near me" filter.',
            self::FollowUps => 'A customer who asks for a call gets one task with their salesperson.',
        };
    }

    /** Limits, targets and counting rules start on the first of a month. */
    public function startsMonthly(): bool
    {
        return ! in_array($this, [self::Reporting, self::Travel, self::Distances, self::FollowUps], true);
    }

    /** Travel rules can start immediately (today) or on any chosen future date. */
    public function startsOnDate(): bool
    {
        return $this === self::Travel;
    }

    public function allowsOverrides(): bool
    {
        return in_array($this, [self::Allocation, self::MonthlySales, self::DailyTargets], true);
    }

    /**
     * @return array<string, array{label: string, type: string, blank: string, options?: array<string, string>, help?: string}>
     */
    public function fields(): array
    {
        return match ($this) {
            self::Allocation => [
                'monthly_allocation_limit' => ['label' => 'Maximum customers per salesperson per month', 'type' => 'integer', 'blank' => 'No limit'],
                'allocation_limit_action' => ['label' => 'When the limit is passed', 'type' => 'choice', 'blank' => 'Show a warning',
                    'options' => ['warn' => 'Show a warning', 'block' => 'Block the allocation']],
                'allocation_counts_own_enquiries' => ['label' => "Count the salesperson's own new enquiries", 'type' => 'boolean', 'blank' => 'No'],
            ],
            self::MonthlySales => [
                'monthly_sales_target' => ['label' => 'Minimum sales per salesperson per month', 'type' => 'integer', 'blank' => 'No target'],
            ],
            self::DailyTargets => [
                'daily_allocation_target' => ['label' => 'Customers to allocate per day', 'type' => 'integer', 'blank' => 'No target'],
                'daily_visit_target' => ['label' => 'Customers to visit per day', 'type' => 'integer', 'blank' => 'No target'],
            ],
            self::SaleEvent => [
                'sale_event' => ['label' => 'Count a sale at', 'type' => 'choice', 'blank' => 'Booking and retail shown separately',
                    'options' => ['booking' => 'Booking', 'retail' => 'Retail']],
            ],
            self::Visits => [
                'repeat_visit_rule' => ['label' => 'Count the same customer', 'type' => 'choice', 'blank' => 'Total visits only, without target progress',
                    'options' => ['monthly' => 'Once a month', 'daily' => 'Once a day', 'every' => 'Every visit']],
                'visit_requires_location' => ['label' => 'A visit needs a recorded location to count', 'type' => 'boolean', 'blank' => 'No'],
            ],
            self::StandClassification => [
                'stand_count_basis' => ['label' => 'Categorise stands by', 'type' => 'choice', 'blank' => 'Auto count',
                    'options' => ['autos' => 'Auto count', 'customers' => 'Customer count']],
            ],
            self::Reporting => [
                'coverage_figures' => ['label' => 'Field coverage figures to show', 'type' => 'choices', 'blank' => 'All figures',
                    'options' => ['allocated' => 'Allocated this month', 'allocated_today' => 'Allocated for the day',
                        'visited_today' => 'Visited today', 'still_to_visit' => 'Still to visit',
                        'covered' => 'Customers covered this month', 'sales' => 'Sales this month']],
            ],
            self::Travel => [
                'km_method' => ['label' => 'Kilometre method', 'type' => 'choice', 'blank' => 'Off',
                    'options' => ['entered' => 'Entered by salesperson', 'estimated' => 'Estimated from recorded locations']],
                'claim_rate_per_km' => ['label' => 'Rate per kilometre (₹)', 'type' => 'decimal', 'blank' => 'Travel claims off'],
                'claim_limit' => ['label' => 'Maximum claim amount (₹)', 'type' => 'decimal', 'blank' => 'No limit'],
                'claim_limit_period' => ['label' => 'The maximum applies to', 'type' => 'choice', 'blank' => 'Each claim',
                    'options' => ['claim' => 'Each claim', 'day' => 'Each day', 'month' => 'Each month']],
                'claim_work_types' => ['label' => 'Eligible work', 'type' => 'choices', 'blank' => 'None',
                    'options' => ['showroom' => 'Showroom', 'field_work' => 'Field work', 'test_drive' => 'Test drive', 'other' => 'Other']],
                'claim_vehicle_types' => ['label' => 'Eligible vehicle types', 'type' => 'list', 'blank' => 'None', 'help' => 'Separate vehicle types with commas.'],
                'claim_proof' => ['label' => 'Required proof', 'type' => 'choices', 'blank' => 'None',
                    'options' => ['odometer_photo' => 'Odometer photo', 'receipt' => 'Receipt or ticket']],
                'claim_approver' => ['label' => 'Claims approved by', 'type' => 'choice', 'blank' => 'Not chosen',
                    'options' => ['admin' => 'Admin', 'manager' => "Salesperson's manager"]],
            ],
            self::Distances => [
                'attendance_radius_metres' => [
                    'label' => 'Showroom attendance distance (metres)',
                    'type' => 'integer',
                    'blank' => 'Attendance off',
                    'help' => 'Entered in metres (e.g. 100–150 m; phone GPS normally has 15–30 m drift).',
                ],
                'near_me_radius_km' => ['label' => '"Near me" distance (km)', 'type' => 'decimal', 'blank' => 'Distance filter off'],
                'visit_gps_enabled' => ['label' => 'Record location on visits and test drives', 'type' => 'boolean', 'blank' => 'Off'],
            ],
            self::FollowUps => [
                'follow_up_due_minutes' => ['label' => 'Follow up within (minutes)', 'type' => 'integer', 'blank' => 'By the end of the day'],
            ],
        };
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = [];
        foreach ($this->fields() as $key => $field) {
            $rules[$key] = match ($field['type']) {
                'integer' => ['nullable', 'integer', 'min:1', 'max:100000'],
                'decimal' => ['nullable', 'decimal:0,2', 'min:0.01', 'max:9999999.99'],
                'boolean' => ['nullable', 'boolean'],
                'choice' => ['nullable', Rule::in(array_keys($field['options']))],
                'choices', 'list' => ['nullable', 'array', 'max:20'],
            };
            if ($field['type'] === 'choices') {
                $rules[$key.'.*'] = ['distinct', Rule::in(array_keys($field['options']))];
            } elseif ($field['type'] === 'list') {
                $rules[$key.'.*'] = ['string', 'max:40', 'distinct:ignore_case'];
            }
        }

        if ($this === self::Travel) {
            foreach (['km_method', 'claim_work_types', 'claim_vehicle_types', 'claim_approver'] as $key) {
                array_unshift($rules[$key], 'required_with:claim_rate_per_km');
            }
        }

        return $rules;
    }

    public function normalize(string $key, mixed $value): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        return match ($this->fields()[$key]['type']) {
            'integer' => (int) $value,
            'decimal' => number_format((float) $value, 2, '.', ''),
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'choices' => array_values(array_intersect(array_keys($this->fields()[$key]['options']), $value)),
            'list' => array_values($value),
            default => $value,
        };
    }

    public function display(string $key, mixed $value): string
    {
        $field = $this->fields()[$key];
        if ($value === null) {
            return $field['blank'];
        }

        return match ($field['type']) {
            'boolean' => $value ? 'Yes' : 'No',
            'choice' => $field['options'][$value] ?? (string) $value,
            'choices' => implode(', ', array_map(fn (string $item): string => $field['options'][$item] ?? $item, $value)),
            'list' => implode(', ', $value),
            'integer' => number_format($value),
            default => (string) $value,
        };
    }

    public static function forKey(string $key): self
    {
        foreach (self::cases() as $group) {
            if (array_key_exists($key, $group->fields())) {
                return $group;
            }
        }

        throw new \InvalidArgumentException("Unknown target rule [{$key}].");
    }
}
