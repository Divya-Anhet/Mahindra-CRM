<?php

namespace App\Services;

use App\Enums\LeadClassification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the salesperson responsible for a booking or retail at the time it occurred.
 * Uses explicit snapshots first, then reallocation audit logs and allocation history,
 * and flags ambiguous historical records instead of silently assigning them to the wrong person.
 */
class HistoricalSalesAttribution
{
    /**
     * Resolve salesperson ownership for a batch of sale events.
     *
     * @param  Collection<int, object{lead_id: int, current_salesperson_id: int|null, event_at: string, explicit_salesperson_id: int|null}>  $events
     * @return Collection<int, array{lead_id: int, event_at: string, salesperson_id: int|null, source: string, ambiguous: bool, reason: string|null}>
     */
    public function resolve(Collection $events): Collection
    {
        if ($events->isEmpty()) {
            return collect();
        }

        $needsReconstruction = $events->filter(fn (object $event): bool => $event->explicit_salesperson_id === null);
        $leadIds = $needsReconstruction->pluck('lead_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

        $reallocations = collect();
        $allocations = collect();

        if ($leadIds !== []) {
            $reallocations = DB::table('audit_logs')
                ->where('record_type', 'leads')
                ->where('action', 'lead.reallocated')
                ->whereIn('record_id', $leadIds)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get(['record_id', 'before_json', 'after_json', 'created_at'])
                ->groupBy('record_id');

            $allocations = DB::table('customer_allocations')
                ->join('customers', 'customers.id', '=', 'customer_allocations.customer_id')
                ->whereIn('customers.lead_id', $leadIds)
                ->orderBy('customer_allocations.created_at')
                ->orderBy('customer_allocations.id')
                ->get([
                    'customers.lead_id',
                    'customer_allocations.salesperson_id',
                    'customer_allocations.created_at',
                    'customer_allocations.ended_at',
                ])
                ->groupBy('lead_id');
        }

        return $events->map(function (object $event) use ($reallocations, $allocations): array {
            $leadId = (int) $event->lead_id;
            $eventAt = CarbonImmutable::parse($event->event_at, 'UTC');

            if ($event->explicit_salesperson_id !== null) {
                return [
                    'lead_id' => $leadId,
                    'event_at' => $eventAt->toIso8601String(),
                    'salesperson_id' => (int) $event->explicit_salesperson_id,
                    'source' => 'snapshot',
                    'ambiguous' => false,
                    'reason' => null,
                ];
            }

            $leadMoves = $reallocations->get($leadId, collect());
            if ($leadMoves->isNotEmpty()) {
                $firstAfter = $leadMoves->first(fn (object $move): bool => CarbonImmutable::parse($move->created_at, 'UTC')->gt($eventAt));
                if ($firstAfter !== null) {
                    $before = json_decode((string) $firstAfter->before_json, true);
                    $ownerId = isset($before['salesperson_id']) ? (int) $before['salesperson_id'] : null;

                    return [
                        'lead_id' => $leadId,
                        'event_at' => $eventAt->toIso8601String(),
                        'salesperson_id' => $ownerId,
                        'source' => 'reallocation_audit',
                        'ambiguous' => $ownerId === null,
                        'reason' => $ownerId === null ? 'Reallocation audit before_json is missing salesperson_id.' : null,
                    ];
                }

                $lastBefore = $leadMoves->last();
                $after = json_decode((string) $lastBefore->after_json, true);
                $ownerId = isset($after['salesperson_id']) ? (int) $after['salesperson_id'] : null;

                return [
                    'lead_id' => $leadId,
                    'event_at' => $eventAt->toIso8601String(),
                    'salesperson_id' => $ownerId,
                    'source' => 'reallocation_audit',
                    'ambiguous' => $ownerId === null,
                    'reason' => $ownerId === null ? 'Reallocation audit after_json is missing salesperson_id.' : null,
                ];
            }

            $leadAllocations = $allocations->get($leadId, collect());
            if ($leadAllocations->isNotEmpty()) {
                $covering = $leadAllocations->filter(function (object $allocation) use ($eventAt): bool {
                    $started = CarbonImmutable::parse($allocation->created_at, 'UTC');
                    $ended = $allocation->ended_at === null ? null : CarbonImmutable::parse($allocation->ended_at, 'UTC');

                    return $started->lte($eventAt) && ($ended === null || $ended->gt($eventAt));
                });

                $coveringOwners = $covering->pluck('salesperson_id')->map(fn ($id): int => (int) $id)->unique()->values();
                if ($coveringOwners->count() === 1) {
                    return [
                        'lead_id' => $leadId,
                        'event_at' => $eventAt->toIso8601String(),
                        'salesperson_id' => $coveringOwners->first(),
                        'source' => 'allocation_history',
                        'ambiguous' => false,
                        'reason' => null,
                    ];
                }

                if ($coveringOwners->count() > 1) {
                    return [
                        'lead_id' => $leadId,
                        'event_at' => $eventAt->toIso8601String(),
                        'salesperson_id' => null,
                        'source' => 'ambiguous',
                        'ambiguous' => true,
                        'reason' => 'Multiple customer allocations overlap at the sale timestamp.',
                    ];
                }

                $allOwners = $leadAllocations->pluck('salesperson_id')->map(fn ($id): int => (int) $id)->unique()->values();
                $currentId = $event->current_salesperson_id === null ? null : (int) $event->current_salesperson_id;
                if ($allOwners->count() > 1 || ($currentId !== null && ! $allOwners->contains($currentId))) {
                    return [
                        'lead_id' => $leadId,
                        'event_at' => $eventAt->toIso8601String(),
                        'salesperson_id' => null,
                        'source' => 'ambiguous',
                        'ambiguous' => true,
                        'reason' => 'Customer moved between salespeople without an allocation interval covering the sale timestamp.',
                    ];
                }
            }

            $currentId = $event->current_salesperson_id === null ? null : (int) $event->current_salesperson_id;

            return [
                'lead_id' => $leadId,
                'event_at' => $eventAt->toIso8601String(),
                'salesperson_id' => $currentId,
                'source' => 'unmoved_lead',
                'ambiguous' => $currentId === null,
                'reason' => $currentId === null ? 'Lead has no salesperson assigned.' : null,
            ];
        });
    }

    /**
     * Audit all historical bookings and retails and return any ambiguous records.
     *
     * @return array<int, array{record_type: string, record_id: int, lead_id: int, event_at: string, reason: string}>
     */
    public function ambiguousRecords(): array
    {
        $ambiguous = [];

        $purchases = DB::table('purchases')
            ->join('leads', 'leads.id', '=', 'purchases.lead_id')
            ->whereNull('purchases.salesperson_id')
            ->get([
                'purchases.id as record_id',
                'purchases.lead_id',
                'leads.salesperson_id as current_salesperson_id',
                'purchases.verified_at as event_at',
                'purchases.salesperson_id as explicit_salesperson_id',
            ]);

        foreach ($this->resolve($purchases) as $index => $resolved) {
            if ($resolved['ambiguous']) {
                $ambiguous[] = [
                    'record_type' => 'purchase',
                    'record_id' => (int) $purchases[$index]->record_id,
                    'lead_id' => $resolved['lead_id'],
                    'event_at' => $resolved['event_at'],
                    'reason' => $resolved['reason'] ?? 'Ambiguous salesperson ownership.',
                ];
            }
        }

        $firstBookingIds = DB::table('audit_logs')
            ->where('record_type', 'leads')
            ->where('action', 'lead.classification')
            ->where('after_json->classification', LeadClassification::Booked->value)
            ->groupBy('record_id')
            ->selectRaw('MIN(id) as first_id');

        $bookings = DB::table('audit_logs')
            ->joinSub($firstBookingIds, 'first_bookings', fn ($join) => $join->on('audit_logs.id', '=', 'first_bookings.first_id'))
            ->join('leads', 'leads.id', '=', 'audit_logs.record_id')
            ->get([
                'audit_logs.id as record_id',
                'leads.id as lead_id',
                'leads.salesperson_id as current_salesperson_id',
                'audit_logs.created_at as event_at',
                'audit_logs.after_json',
            ])
            ->map(function (object $row): object {
                $after = json_decode((string) $row->after_json, true);
                $row->explicit_salesperson_id = isset($after['salesperson_id']) ? (int) $after['salesperson_id'] : null;

                return $row;
            });

        foreach ($this->resolve($bookings) as $index => $resolved) {
            if ($resolved['ambiguous']) {
                $ambiguous[] = [
                    'record_type' => 'booking',
                    'record_id' => (int) $bookings[$index]->record_id,
                    'lead_id' => $resolved['lead_id'],
                    'event_at' => $resolved['event_at'],
                    'reason' => $resolved['reason'] ?? 'Ambiguous salesperson ownership.',
                ];
            }
        }

        return $ambiguous;
    }

    /**
     * Build the canonical query of qualifying active-booking audit rows as of $untilUtc.
     *
     * A lead qualifies in [$fromUtc, $untilUtc) iff:
     * 1. Its latest lead.classification audit before $untilUtc (or overall when $untilUtc is null)
     *    is Booked ('B') or Retail ('R'), excluding bookings reversed before the reporting cutoff.
     * 2. The start of that uninterrupted B/R run — the earliest 'B' audit row strictly after the most recent
     *    non-B/R classification row before the cutoff — falls inside [$fromUtc, $untilUtc).
     */
    public function qualifyingBookingQuery(?CarbonImmutable $fromUtc = null, ?CarbonImmutable $untilUtc = null): QueryBuilder
    {
        $latestIds = DB::table('audit_logs')
            ->where('record_type', 'leads')
            ->where('action', 'lead.classification')
            ->when($untilUtc !== null, fn (QueryBuilder $q) => $q->where('created_at', '<', $untilUtc->format('Y-m-d H:i:s')))
            ->groupBy('record_id')
            ->selectRaw('record_id, MAX(id) as latest_id');

        $query = DB::table('audit_logs as latest_cls')
            ->joinSub($latestIds, 'latest_cls_ids', fn ($join) => $join->on('latest_cls.id', '=', 'latest_cls_ids.latest_id'))
            ->join('audit_logs as booking_evt', function ($join): void {
                $join->on('booking_evt.record_id', '=', 'latest_cls.record_id')
                    ->whereRaw("booking_evt.id = (
                        SELECT MIN(b.id)
                        FROM audit_logs AS b
                        WHERE b.record_type = ?
                          AND b.action = ?
                          AND b.record_id = latest_cls.record_id
                          AND b.id <= latest_cls.id
                          AND b.id > COALESCE((
                              SELECT MAX(nb.id)
                              FROM audit_logs AS nb
                              WHERE nb.record_type = ?
                                AND nb.action = ?
                                AND nb.record_id = latest_cls.record_id
                                AND nb.id < latest_cls.id
                                AND JSON_UNQUOTE(JSON_EXTRACT(nb.after_json, '$.classification')) NOT IN (?, ?)
                          ), 0)
                          AND JSON_UNQUOTE(JSON_EXTRACT(b.after_json, '$.classification')) = ?
                    )", [
                        'leads',
                        'lead.classification',
                        'leads',
                        'lead.classification',
                        LeadClassification::Booked->value,
                        LeadClassification::Retail->value,
                        LeadClassification::Booked->value,
                    ]);
            })
            ->whereIn(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(latest_cls.after_json, '$.classification'))"), [
                LeadClassification::Booked->value,
                LeadClassification::Retail->value,
            ]);

        if ($fromUtc !== null) {
            $query->where('booking_evt.created_at', '>=', $fromUtc->format('Y-m-d H:i:s'));
        }
        if ($untilUtc !== null) {
            $query->where('booking_evt.created_at', '<', $untilUtc->format('Y-m-d H:i:s'));
        }

        return $query;
    }
}
