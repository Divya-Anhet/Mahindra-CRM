<?php

namespace App\Services;

use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AutoStand;
use App\Models\Lead;
use App\Models\TestDrive;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class OperationsReport
{
    public function leads(array $filters): Builder
    {
        $leads = Lead::query();
        foreach (['salesperson_id', 'stand_id', 'status', 'source', 'classification'] as $field) {
            if (isset($filters[$field])) {
                $leads->where($field, $filters[$field]);
            }
        }
        if (isset($filters['reached_status'])) {
            $status = $filters['reached_status'];
            $leads->where(fn (Builder $query) => $query->where('status', $status)
                ->orWhereHas('statusHistory', fn (Builder $history) => $history->where('action', 'lead.status')
                    ->where(fn (Builder $event) => $event->where('before_json->status', $status)
                        ->orWhere('after_json->status', $status))));
        }
        if (isset($filters['referral'])) {
            if ($filters['referral'] === 'yes') {
                $leads->where(fn (Builder $query) => $query->whereNotNull('referrer_lead_id')->orWhere('source', 'referral'));
            } else {
                $leads->whereNull('referrer_lead_id')->where('source', '!=', 'referral');
            }
        }
        if (isset($filters['purchase_interest'])) {
            $leads->where('purchase_interest', $filters['purchase_interest'] === 'yes');
        }
        $stage = $filters['test_drive_stage'] ?? null;
        $drivePeriod = ! empty($filters['drive_period']) && in_array($stage, ['requested', 'confirmed', 'scheduled'], true);
        if ($drivePeriod) {
            if ($stage === 'confirmed') {
                $leads->withConfirmedTestDriveInterest();
            }
            $events = fn (Builder $drive) => $this->testDriveEvents($drive, $stage, $filters);
            $leads->whereHas('testDrives', $events)->withCount(['testDrives as matching_drive_events_count' => $events]);
        } elseif ($stage !== null) {
            match ($filters['test_drive_stage']) {
                'confirmed' => $leads->withConfirmedTestDriveInterest()->whereHas('testDrives'),
                'requested' => $leads->whereHas('testDrives'),
                'scheduled' => $leads->whereHas('latestTestDrive', fn (Builder $drive) => $drive->scheduled()),
                'pending' => $leads->whereHas('latestTestDrive', fn (Builder $drive) => $drive->whereNull('attendance')),
                'attended' => $leads->whereHas('latestTestDrive', fn (Builder $drive) => $drive->where('attendance', 'attended')),
            };
        }
        if (isset($filters['query'])) {
            $term = '%'.strtr($filters['query'], ['%' => '\\%', '_' => '\\_', '\\' => '\\\\']).'%';
            $leads->where(fn (Builder $query) => $query->whereLike('name', $term)->orWhereLike('wa_number', $term));
        }

        if (isset($filters['team_salesperson_ids'])) {
            $leads->whereIn('salesperson_id', $filters['team_salesperson_ids'] ?: [-1]);
        }

        $metric = $filters['dashboard_metric'] ?? null;

        return $drivePeriod && $metric === null ? $leads : $this->applyDashboardMetric($leads, $metric, $filters);
    }

    public function testDriveEvents(Builder $drives, ?string $stage, array $filters): Builder
    {
        $drives->when($stage === 'scheduled', fn (Builder $query) => $query->scheduled());

        return $this->within($drives, $stage === 'requested' ? 'created_at' : 'booked_at', $filters);
    }

    private function applyDashboardMetric(Builder $leads, ?string $metric, array $filters): Builder
    {
        return match ($metric) {
            'vehicle_bookings' => $leads->where(function (Builder $query) use ($filters): void {
                $query->whereHas('statusHistory', fn (Builder $history) => $this->within($history->where('action', 'lead.classification')
                    ->where('after_json->classification', LeadClassification::Booked->value), 'created_at', $filters));

                // A legacy Booked classification without history has no known booking date.
                if (! isset($filters['from']) && ! isset($filters['to'])) {
                    $query->orWhere('classification', LeadClassification::Booked);
                }
            }),
            'referral_leads' => $leads->whereHas('receivedReferral', fn (Builder $referral) => $this->within(
                $referral->where('status', 'accepted'), 'created_at', $filters)),
            'referral_conversions' => $leads->where('source', 'referral')->whereHas('purchase',
                fn (Builder $purchase) => $this->within($purchase, 'verified_at', $filters)),
            'retail_conversions' => $leads->whereHas('purchase',
                fn (Builder $purchase) => $this->within($purchase, 'verified_at', $filters)),
            default => $this->within($leads, 'created_at', $filters),
        };
    }

    public function funnelStages(Builder $leads): array
    {
        $current = (clone $leads)->select('leads.id as lead_id', 'leads.status as stage')->toBase();
        $history = DB::table('audit_logs')
            ->where('record_type', 'leads')
            ->where('action', 'lead.status')
            ->whereIn('record_id', (clone $leads)->select('leads.id'));

        // UNION keeps each lead and stage pair once, even when a lead returns to a stage.
        $stages = $current
            ->union((clone $history)->selectRaw("record_id, JSON_UNQUOTE(JSON_EXTRACT(before_json, '$.status')) AS stage"))
            ->union((clone $history)->selectRaw("record_id, JSON_UNQUOTE(JSON_EXTRACT(after_json, '$.status')) AS stage"));
        $counts = DB::query()->fromSub($stages, 'lead_stages')
            ->selectRaw('stage, COUNT(*) AS total')
            ->groupBy('stage')
            ->pluck('total', 'stage');

        return collect(LeadStatus::cases())
            ->mapWithKeys(fn (LeadStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)])
            ->all();
    }

    public function performance(array $filters): Builder
    {
        $bookings = $this->bookedAppointmentCount($filters)
            ->whereHas('lead', fn (Builder $lead) => $this->forStand($lead, $filters)->whereColumn('salesperson_id', 'users.id'));

        return User::select(['id', 'name', 'active'])->where('role', StaffRole::Salesperson)
            ->when(isset($filters['team_salesperson_ids']), fn (Builder $query) => $query->whereIn('id', $filters['team_salesperson_ids'] ?: [-1]))
            ->when($filters['salesperson_id'] ?? null, fn (Builder $query, $id) => $query->whereKey($id))
            ->withCount([
                'visits' => fn (Builder $query) => $this->within($this->forStand($query, $filters), 'started_at', $filters),
                'leads' => fn (Builder $query) => $this->within($this->forStand($query, $filters), 'created_at', $filters),
                'leads as referred_count' => fn (Builder $query) => $this->within($this->forStand($query, $filters)->where('source', 'referral'), 'created_at', $filters),
                'leads as attended_count' => fn (Builder $query) => $this->forStand($query, $filters)->whereHas('testDrives',
                    fn (Builder $drive) => $this->within($drive->where('attendance', 'attended'), 'attended_at', $filters)),
                'leads as purchased_count' => fn (Builder $query) => $this->forStand($query, $filters)->whereHas('purchase',
                    fn (Builder $purchase) => $this->within($purchase, 'verified_at', $filters)),
            ])->addSelect(['booked_count' => $bookings]);
    }

    public function standPerformance(array $filters): Builder
    {
        $bookings = $this->bookedAppointmentCount($filters)
            ->whereHas('lead', fn (Builder $lead) => $this->forStaff($lead, $filters)->whereColumn('stand_id', 'auto_stands.id'));

        return AutoStand::select(['id', 'name', 'locality', 'active'])
            ->when($filters['stand_id'] ?? null, fn (Builder $query, $id) => $query->whereKey($id))
            ->withCount([
                'visits' => fn (Builder $query) => $this->within($this->forStaff($query, $filters), 'started_at', $filters),
                'leads' => fn (Builder $query) => $this->within($this->forStaff($query, $filters), 'created_at', $filters),
                'leads as referred_count' => fn (Builder $query) => $this->within($this->forStaff($query, $filters)->where('source', 'referral'), 'created_at', $filters),
                'leads as attended_count' => fn (Builder $query) => $this->forStaff($query, $filters)->whereHas('testDrives',
                    fn (Builder $drive) => $this->within($drive->where('attendance', 'attended'), 'attended_at', $filters)),
                'leads as purchased_count' => fn (Builder $query) => $this->forStaff($query, $filters)->whereHas('purchase',
                    fn (Builder $purchase) => $this->within($purchase, 'verified_at', $filters)),
            ])->addSelect(['booked_count' => $bookings]);
    }

    private function bookedAppointmentCount(array $filters): Builder
    {
        return $this->testDriveEvents(TestDrive::query()->withBookedSlot(), 'booked', $filters)->selectRaw('COUNT(*)');
    }

    public function geography(array $filters): Builder
    {
        return $this->leads($filters)->whereNull('anonymized_at')->select('source')
            ->selectRaw("CASE
                WHEN latitude IS NOT NULL AND longitude IS NOT NULL THEN 'gps'
                WHEN NULLIF(TRIM(location_description), '') IS NOT NULL THEN 'manual'
                ELSE 'missing'
            END AS location_kind")
            ->selectRaw("CASE
                WHEN latitude IS NOT NULL AND longitude IS NOT NULL THEN CONCAT(ROUND(latitude, 2), ', ', ROUND(longitude, 2))
                ELSE NULLIF(TRIM(location_description), '')
            END AS area")
            ->selectRaw('COUNT(*) AS lead_count, SUM(stand_id IS NULL) AS unassigned_count')
            ->groupBy('source', 'location_kind', 'area')
            ->orderByDesc('lead_count')->orderBy('source')->orderBy('location_kind')->orderBy('area');
    }

    private function forStand(Builder $query, array $filters): Builder
    {
        return $query->when(isset($filters['stand_id']), fn (Builder $records) => $records->where('stand_id', $filters['stand_id']))
            ->when(isset($filters['classification']) && $query->getModel() instanceof Lead,
                fn (Builder $records) => $records->where('classification', $filters['classification']));
    }

    private function forStaff(Builder $query, array $filters): Builder
    {
        return $query->when(isset($filters['team_salesperson_ids']), fn (Builder $records) => $records->whereIn('salesperson_id', $filters['team_salesperson_ids'] ?: [-1]))
            ->when(isset($filters['salesperson_id']), fn (Builder $records) => $records->where('salesperson_id', $filters['salesperson_id']))
            ->when(isset($filters['classification']) && $query->getModel() instanceof Lead,
                fn (Builder $records) => $records->where('classification', $filters['classification']));
    }

    private function within(Builder $query, string $column, array $filters): Builder
    {
        if (isset($filters['from'])) {
            $query->where($query->qualifyColumn($column), '>=', CarbonImmutable::parse($filters['from'], 'Asia/Kolkata')->startOfDay()->utc());
        }
        if (isset($filters['to'])) {
            $query->where($query->qualifyColumn($column), '<', CarbonImmutable::parse($filters['to'], 'Asia/Kolkata')->addDay()->startOfDay()->utc());
        }

        return $query;
    }
}
