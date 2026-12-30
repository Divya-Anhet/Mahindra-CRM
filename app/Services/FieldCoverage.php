<?php

namespace App\Services;

use App\Models\CustomerAllocation;
use App\Models\CustomerVisit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Field Coverage Status for each salesperson on a date, using the targets and counting rules in force that month.
 */
class FieldCoverage
{
    public function __construct(
        private readonly TargetRules $rules,
        private readonly HistoricalSalesAttribution $attribution,
    ) {}

    /**
     * @param  Collection<int, User>  $people
     * @return array<int, array<int, array{key: string, label: string, value: int, target: int|null}>>
     */
    public function for(Collection $people, CarbonImmutable $date): array
    {
        $ids = $people->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $month = $date->startOfMonth();
        $dayStart = $date->startOfDay()->utc();
        $until = $date->startOfDay()->addDay()->utc();
        $shown = $this->rules->value('coverage_figures', on: $date);
        $repeatRule = $this->rules->value('repeat_visit_rule', on: $month);
        $needsLocation = $this->rules->value('visit_requires_location', on: $month) === true;
        $saleEvent = $this->rules->value('sale_event', on: $month);

        $allocatedOnly = CustomerAllocation::whereIn('salesperson_id', $ids)->heldFor($month, $date, false)
            ->toBase()->select('salesperson_id')->selectRaw('COUNT(DISTINCT customer_id) as total')
            ->groupBy('salesperson_id')->pluck('total', 'salesperson_id');
        $allocatedWithEnquiries = CustomerAllocation::whereIn('salesperson_id', $ids)->heldFor($month, $date, true)
            ->toBase()->select('salesperson_id')->selectRaw('COUNT(DISTINCT customer_id) as total')
            ->groupBy('salesperson_id')->pluck('total', 'salesperson_id');
        $dueToday = CustomerAllocation::whereIn('salesperson_id', $ids)->heldFor($date, $date, false)
            ->toBase()->get(['salesperson_id', 'customer_id'])->groupBy('salesperson_id');
        $visits = CustomerVisit::whereIn('salesperson_id', $ids)
            ->where('visited_at', '>=', $month->utc())->where('visited_at', '<', $until)
            ->get(['salesperson_id', 'customer_id', 'visited_at', 'lat', 'lng'])->groupBy('salesperson_id');
        $bookings = $saleEvent === 'retail' ? collect() : $this->bookings($ids, $month->utc(), $until);
        $retails = $saleEvent === 'booking' ? collect() : $this->retails($ids, $month->utc(), $until);

        $result = [];
        foreach ($ids as $id) {
            $made = $visits->get($id, collect());
            $counted = $needsLocation ? $made->whereNotNull('lat')->whereNotNull('lng') : $made;
            [$today, $earlier] = $counted->partition(fn (CustomerVisit $visit): bool => $visit->visited_at->gte($dayStart));
            $visitedToday = match ($repeatRule) {
                'daily' => $today->unique('customer_id')->count(),
                'monthly' => $today->unique('customer_id')->whereNotIn('customer_id', $earlier->pluck('customer_id'))->count(),
                default => $today->count(),
            };
            $countsEnquiries = $this->rules->value('allocation_counts_own_enquiries', $id, $month) === true;
            $seenToday = $today->pluck('customer_id');
            $salesTarget = $this->rules->value('monthly_sales_target', $id, $month);

            $figures = [
                'allocated' => [$this->figure('allocated', 'Allocated this month',
                    (int) ($countsEnquiries ? $allocatedWithEnquiries->get($id, 0) : $allocatedOnly->get($id, 0)),
                    $this->rules->value('monthly_allocation_limit', $id, $month))],
                'allocated_today' => [$this->figure('allocated_today', 'Allocated for the day',
                    $dueToday->get($id, collect())->unique('customer_id')->count(),
                    $this->rules->value('daily_allocation_target', $id, $month))],
                'visited_today' => [$this->figure('visited_today', 'Visited today', $visitedToday,
                    $repeatRule === null ? null : $this->rules->value('daily_visit_target', $id, $month))],
                'still_to_visit' => [$this->figure('still_to_visit', 'Still to visit',
                    $dueToday->get($id, collect())->pluck('customer_id')->unique()->diff($seenToday)->count())],
                'covered' => [$this->figure('covered', 'Customers covered this month', $counted->unique('customer_id')->count())],
                'sales' => match ($saleEvent) {
                    'booking' => [$this->figure('sales', 'Sales this month', (int) $bookings->get($id, 0), $salesTarget)],
                    'retail' => [$this->figure('sales', 'Sales this month', (int) $retails->get($id, 0), $salesTarget)],
                    default => [
                        $this->figure('bookings', 'Bookings this month', (int) $bookings->get($id, 0)),
                        $this->figure('retails', 'Retails this month', (int) $retails->get($id, 0)),
                    ],
                },
            ];

            $result[$id] = array_merge(...array_values($shown === null ? $figures : array_intersect_key($figures, array_flip($shown))));
        }

        return $result;
    }

    /**
     * Counts each lead's active booking run once, in the month it started, under the salesperson responsible at booking time.
     *
     * @param  array<int, int>  $ids
     */
    private function bookings(array $ids, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $rows = $this->attribution->qualifyingBookingQuery($from, $until)
            ->join('leads', 'leads.id', '=', 'booking_evt.record_id')
            ->get([
                'leads.id as lead_id',
                'leads.salesperson_id as current_salesperson_id',
                'booking_evt.created_at as event_at',
                'booking_evt.after_json',
            ])
            ->map(function (object $row): object {
                $after = json_decode((string) $row->after_json, true);
                $row->explicit_salesperson_id = isset($after['salesperson_id']) ? (int) $after['salesperson_id'] : null;

                return $row;
            });

        $idLookup = array_flip($ids);

        return $this->attribution->resolve($rows)
            ->filter(fn (array $item): bool => ! $item['ambiguous'] && $item['salesperson_id'] !== null && isset($idLookup[$item['salesperson_id']]))
            ->countBy('salesperson_id');
    }

    /**
     * Counts verified retails in the window under the salesperson responsible at verification time.
     *
     * @param  array<int, int>  $ids
     */
    private function retails(array $ids, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $rows = DB::table('purchases')
            ->join('leads', 'leads.id', '=', 'purchases.lead_id')
            ->where('purchases.verified_at', '>=', $from)
            ->where('purchases.verified_at', '<', $until)
            ->orderBy('purchases.verified_at')
            ->orderBy('purchases.id')
            ->get([
                'leads.id as lead_id',
                'leads.salesperson_id as current_salesperson_id',
                'purchases.verified_at as event_at',
                'purchases.salesperson_id as explicit_salesperson_id',
            ])
            ->unique('lead_id')
            ->values();

        $idLookup = array_flip($ids);

        return $this->attribution->resolve($rows)
            ->filter(fn (array $item): bool => ! $item['ambiguous'] && $item['salesperson_id'] !== null && isset($idLookup[$item['salesperson_id']]))
            ->countBy('salesperson_id');
    }

    /**
     * @return array{key: string, label: string, value: int, target: int|null}
     */
    private function figure(string $key, string $label, int $value, ?int $target = null): array
    {
        return compact('key', 'label', 'value', 'target');
    }
}
