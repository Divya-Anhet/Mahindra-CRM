<?php

namespace App\Services;

use App\Enums\LeadClassification;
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
    public function __construct(private readonly TargetRules $rules) {}

    /**
     * @param  Collection<int, User>  $people
     * @return array<int, array<int, array{key: string, label: string, value: int, target: int|null}>>
     */
    public function for(Collection $people, CarbonImmutable $date): array
    {
        $ids = $people->pluck('id')->all();
        $month = $date->startOfMonth();
        $dayStart = $date->startOfDay()->utc();
        $until = $date->startOfDay()->addDay()->utc();
        $shown = $this->rules->value('coverage_figures');
        $repeatRule = $this->rules->value('repeat_visit_rule', on: $month);
        $needsLocation = $this->rules->value('visit_requires_location', on: $month) === true;
        $saleEvent = $this->rules->value('sale_event', on: $month);

        $allocated = CustomerAllocation::whereIn('salesperson_id', $ids)->heldFor($month, $month->endOfMonth(), true)
            ->toBase()->select('salesperson_id', 'source')->selectRaw('COUNT(DISTINCT customer_id) as total')
            ->groupBy('salesperson_id', 'source')->get()->groupBy('salesperson_id');
        $dueToday = CustomerAllocation::whereIn('salesperson_id', $ids)->heldFor($date, $date, false)
            ->toBase()->get(['salesperson_id', 'customer_id'])->groupBy('salesperson_id');
        $visits = CustomerVisit::whereIn('salesperson_id', $ids)
            ->where('visited_at', '>=', $month->utc())->where('visited_at', '<', $until)
            ->get(['salesperson_id', 'customer_id', 'visited_at', 'lat'])->groupBy('salesperson_id');
        $bookings = $saleEvent === 'retail' ? collect() : $this->bookings($ids, $month->utc(), $until);
        $retails = $saleEvent === 'booking' ? collect() : $this->retails($ids, $month->utc(), $until);

        $result = [];
        foreach ($ids as $id) {
            $made = $visits->get($id, collect());
            $counted = $needsLocation ? $made->whereNotNull('lat') : $made;
            [$today, $earlier] = $counted->partition(fn (CustomerVisit $visit): bool => $visit->visited_at->gte($dayStart));
            $visitedToday = match ($repeatRule) {
                'daily' => $today->unique('customer_id')->count(),
                'monthly' => $today->unique('customer_id')->whereNotIn('customer_id', $earlier->pluck('customer_id'))->count(),
                default => $today->count(),
            };
            $countsEnquiries = $this->rules->value('allocation_counts_own_enquiries', $id, $month) === true;
            $seenToday = $made->filter(fn (CustomerVisit $visit): bool => $visit->visited_at->gte($dayStart))->pluck('customer_id');
            $salesTarget = $this->rules->value('monthly_sales_target', $id, $month);

            $figures = [
                'allocated' => [$this->figure('allocated', 'Allocated this month',
                    (int) $allocated->get($id, collect())->where(fn ($row): bool => $countsEnquiries || $row->source === CustomerAllocation::ALLOCATED)->sum('total'),
                    $this->rules->value('monthly_allocation_limit', $id, $month))],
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
            // The daily allocation target sits beside the monthly figure it feeds.
            $dailyAllocation = $this->rules->value('daily_allocation_target', $id, $month);
            if ($dailyAllocation !== null) {
                $figures['allocated'][] = $this->figure('allocated_today', 'Allocated for the day',
                    $dueToday->get($id, collect())->unique('customer_id')->count(), $dailyAllocation);
            }

            $result[$id] = array_merge(...array_values($shown === null ? $figures : array_intersect_key($figures, array_flip($shown))));
        }

        return $result;
    }

    /**
     * Counts each lead once, in the month it was first booked.
     *
     * @param  array<int, int>  $ids
     */
    private function bookings(array $ids, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        $first = DB::table('audit_logs')
            ->join('leads', 'leads.id', '=', 'audit_logs.record_id')
            ->where('audit_logs.record_type', 'leads')
            ->where('audit_logs.action', 'lead.classification')
            ->where('audit_logs.after_json->classification', LeadClassification::Booked->value)
            ->whereIn('leads.salesperson_id', $ids)
            ->groupBy('leads.id', 'leads.salesperson_id')
            ->select('leads.salesperson_id')->selectRaw('MIN(audit_logs.created_at) as booked_at');

        return DB::query()->fromSub($first, 'first_bookings')
            ->where('booked_at', '>=', $from)->where('booked_at', '<', $until)
            ->groupBy('salesperson_id')->selectRaw('salesperson_id, COUNT(*) as total')->pluck('total', 'salesperson_id');
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function retails(array $ids, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        return DB::table('purchases')->join('leads', 'leads.id', '=', 'purchases.lead_id')
            ->whereIn('leads.salesperson_id', $ids)
            ->where('purchases.verified_at', '>=', $from)->where('purchases.verified_at', '<', $until)
            ->groupBy('leads.salesperson_id')->selectRaw('leads.salesperson_id, COUNT(DISTINCT leads.id) as total')
            ->pluck('total', 'salesperson_id');
    }

    /**
     * @return array{key: string, label: string, value: int, target: int|null}
     */
    private function figure(string $key, string $label, int $value, ?int $target = null): array
    {
        return compact('key', 'label', 'value', 'target');
    }
}
