<?php

namespace App\Http\Controllers;

use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AutoStand;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\WhatsAppFollowUpTask;
use App\Services\OperationsReport;
use App\Services\TestDriveFeedback;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        if ($user->can('manage-master-data') || $user->can('view-team-leads-reports')) {
            return view('dashboard', $this->adminMetrics($request, $user));
        }

        if ($user->can('manage-test-drives')) {
            return view('dashboard', $this->showroomMetrics($user));
        }

        return view('dashboard', ['mode' => 'basic']);
    }

    /**
     * @return array<string, mixed>
     */
    private function adminMetrics(Request $request, User $actor): array
    {
        $tz = (string) config('udo.display_timezone', 'Asia/Kolkata');
        $nowLocal = CarbonImmutable::now($tz);
        $isManager = $actor->role === StaffRole::Manager;
        $teamIds = $isManager ? $actor->teamMembers()->pluck('id')->all() : null;

        $range = $request->string('range')->toString();
        if (! in_array($range, ['today', '7d', '30d', 'all'], true)) {
            $range = '7d';
        }

        $standId = $request->integer('stand_id') ?: null;
        $salespersonId = $request->integer('salesperson_id') ?: null;
        $classification = LeadClassification::tryFrom($request->string('classification')->toString())?->value;

        $rangeStartUtc = match ($range) {
            'today' => $nowLocal->startOfDay()->setTimezone('UTC'),
            '7d' => $nowLocal->subDays(6)->startOfDay()->setTimezone('UTC'),
            '30d' => $nowLocal->subDays(29)->startOfDay()->setTimezone('UTC'),
            'all' => null,
        };
        $rangeEndUtc = $range === 'today' ? $nowLocal->addDay()->startOfDay()->utc() : null;

        $scopeLeads = fn ($query) => $query
            ->when($teamIds !== null, fn ($q) => $q->whereIn('salesperson_id', $teamIds ?: [-1]))
            ->when($standId, fn ($q) => $q->where('stand_id', $standId))
            ->when($salespersonId, fn ($q) => $q->where('salesperson_id', $salespersonId))
            ->when($classification, fn ($q) => $q->where('classification', $classification));

        $leadBase = $scopeLeads(Lead::query());

        $filteredLeads = (clone $leadBase)
            ->when($rangeStartUtc, fn ($q) => $q->where('created_at', '>=', $rangeStartUtc))
            ->when($rangeEndUtc, fn ($q) => $q->where('created_at', '<', $rangeEndUtc));

        $todayStartUtc = $nowLocal->startOfDay()->setTimezone('UTC');
        $yesterdayStartUtc = $nowLocal->subDay()->startOfDay()->setTimezone('UTC');

        $totalLeads = (clone $filteredLeads)->count();
        $todayLeads = (clone $leadBase)
            ->where('created_at', '>=', $todayStartUtc)
            ->where('created_at', '<', $nowLocal->addDay()->startOfDay()->utc())
            ->count();
        $yesterdayLeads = (clone $leadBase)
            ->where('created_at', '>=', $yesterdayStartUtc)
            ->where('created_at', '<', $todayStartUtc)
            ->count();

        $driveBase = TestDrive::query()->whereHas('lead', $scopeLeads);

        $reports = app(OperationsReport::class);
        $leadDrilldownFilters = array_filter([
            'from' => $rangeStartUtc?->setTimezone($tz)->toDateString(),
            'to' => $rangeEndUtc ? $nowLocal->toDateString() : null,
            'stand_id' => $standId,
            'salesperson_id' => $salespersonId,
            'classification' => $classification,
        ], fn ($value) => $value !== null);
        $driveRequests = $reports->testDriveEvents(clone $driveBase, 'requested', $leadDrilldownFilters);
        $testDrivesBooked = (clone $driveRequests)->count();
        $todayTestDrives = (clone $driveBase)
            ->where('created_at', '>=', $todayStartUtc)
            ->where('created_at', '<', $nowLocal->addDay()->startOfDay()->utc())
            ->count();
        $reportFilters = $leadDrilldownFilters + ($teamIds === null ? [] : ['team_salesperson_ids' => $teamIds]);
        $countMetric = fn (string $metric) => $reports->leads($reportFilters + ['dashboard_metric' => $metric])->count();
        $purchasedCount = $countMetric('retail_conversions');
        $totalReferrals = $countMetric('referral_leads');

        $taskLeadScope = fn ($query) => $query->whereNull('anonymized_at')
            ->when($standId, fn ($lead) => $lead->where('stand_id', $standId))
            ->when($classification, fn ($lead) => $lead->where('classification', $classification));
        $pendingTasks = FollowUpTask::open()
            ->whereHas('lead', $taskLeadScope)
            ->visibleTo($actor)
            ->when($salespersonId, fn ($query) => $query->where('salesperson_id', $salespersonId))
            ->fromTaskDate($rangeStartUtc);

        $pendingWhatsAppTasks = WhatsAppFollowUpTask::query()->where('status', 'pending')
            ->whereDoesntHave('followUpTask')
            ->whereHas('lead', $taskLeadScope)
            ->when($isManager, fn ($query) => $query->whereIn('assigned_staff_id', $teamIds ?: [-1]))
            ->when($salespersonId, fn ($query) => $query->where('assigned_staff_id', $salespersonId))
            ->when($rangeStartUtc, fn ($query) => $query->where('created_at', '>=', $rangeStartUtc))
            ->count();

        $ratings = app(TestDriveFeedback::class)->dashboardRatings($driveBase, $rangeStartUtc);

        $bookingCount = $countMetric('vehicle_bookings');
        $confirmedDriveCount = $reports->testDriveEvents(
            (clone $driveBase)->whereHas('lead', fn ($query) => $query->withConfirmedTestDriveInterest()),
            'confirmed', $leadDrilldownFilters,
        )->count();
        $scheduledDriveCount = $reports->testDriveEvents(clone $driveBase, 'scheduled', $leadDrilldownFilters)->count();
        $referralConversions = $countMetric('referral_conversions');

        $trendSeries = $this->trendSeries(clone $filteredLeads, $driveRequests, $nowLocal, $rangeStartUtc);
        $salespersonBookings = $reports->testDriveEvents(
            (clone $driveBase)->withBookedSlot()->whereHas('lead', fn ($query) => $query->whereColumn('salesperson_id', 'users.id')),
            'booked',
            $leadDrilldownFilters,
        )->selectRaw('COUNT(*)');

        // Top 5 Salesperson Performance
        $topSalespeople = User::select(['id', 'name'])
            ->when($teamIds !== null, fn ($q) => $q->whereIn('id', $teamIds ?: [-1]),
                fn ($q) => $q->whereIn('role', [StaffRole::Salesperson, StaffRole::Admin]))
            ->where('active', true)
            ->when($salespersonId, fn ($q) => $q->where('id', $salespersonId))
            ->withCount([
                'leads as leads_count' => function ($q) use ($rangeStartUtc, $rangeEndUtc, $standId, $classification): void {
                    $q->when($classification, fn ($r) => $r->where('classification', $classification));
                    $q->when($rangeStartUtc, fn ($sq) => $sq->where('created_at', '>=', $rangeStartUtc))
                        ->when($rangeEndUtc, fn ($sq) => $sq->where('created_at', '<', $rangeEndUtc))
                        ->when($standId, fn ($sq) => $sq->where('stand_id', $standId));
                },
                'leads as referrals_count' => function ($q) use ($rangeStartUtc, $rangeEndUtc, $standId, $classification): void {
                    $q->when($classification, fn ($r) => $r->where('classification', $classification));
                    $q->where('source', 'referral')
                        ->when($rangeStartUtc, fn ($sq) => $sq->where('created_at', '>=', $rangeStartUtc))
                        ->when($rangeEndUtc, fn ($sq) => $sq->where('created_at', '<', $rangeEndUtc))
                        ->when($standId, fn ($sq) => $sq->where('stand_id', $standId));
                },
            ])
            ->addSelect(['test_drives_count' => $salespersonBookings])
            ->orderByDesc('leads_count')
            ->orderBy('name')
            ->limit(5)
            ->get();

        // Top 5 Leads by Auto Stand
        $topStands = AutoStand::query()
            ->where('active', true)
            ->when($standId, fn ($q) => $q->where('id', $standId))
            ->withCount([
                'leads as leads_count' => function ($q) use ($rangeStartUtc, $rangeEndUtc, $salespersonId, $classification, $teamIds): void {
                    $q->when($teamIds !== null, fn ($r) => $r->whereIn('salesperson_id', $teamIds ?: [-1]));
                    $q->when($classification, fn ($r) => $r->where('classification', $classification));
                    $q->when($rangeStartUtc, fn ($sq) => $sq->where('created_at', '>=', $rangeStartUtc))
                        ->when($rangeEndUtc, fn ($sq) => $sq->where('created_at', '<', $rangeEndUtc))
                        ->when($salespersonId, fn ($sq) => $sq->where('salesperson_id', $salespersonId));
                },
            ])
            ->orderByDesc('leads_count')
            ->orderBy('name')
            ->limit(5)
            ->get(['id', 'name', 'locality']);

        // Lead Status Overview (Donut)
        $statusRaw = (clone $filteredLeads)
            ->select('status', DB::raw('COUNT(*) AS total'))
            ->groupBy('status')
            ->toBase()
            ->pluck('total', 'status');

        $newCount = (int) ($statusRaw[LeadStatus::New->value] ?? 0)
            + (int) ($statusRaw[LeadStatus::WhatsappSent->value] ?? 0)
            + (int) ($statusRaw[LeadStatus::ModelSelected->value] ?? 0)
            + (int) ($statusRaw[LeadStatus::CatalogSent->value] ?? 0);

        $requestedCount = (int) ($statusRaw[LeadStatus::TestDriveRequested->value] ?? 0);
        $bookedCount = (int) ($statusRaw[LeadStatus::TestDriveScheduled->value] ?? 0);

        $completedOrPurchased = (int) ($statusRaw[LeadStatus::TestDriveCompleted->value] ?? 0)
            + (int) ($statusRaw[LeadStatus::Purchased->value] ?? 0);

        $otherCount = max(0, $totalLeads - ($newCount + $requestedCount + $bookedCount + $completedOrPurchased));

        $statusSlices = [
            ['label' => 'New & Engaging', 'count' => $newCount, 'color' => '#1d72f3'],
            ['label' => 'Test Drive Requested', 'count' => $requestedCount, 'color' => '#0891b2'],
            ['label' => 'Test Drive Booked', 'count' => $bookedCount, 'color' => '#16a34a'],
            ['label' => 'Attended / Purchased', 'count' => $completedOrPurchased, 'color' => '#f59e0b'],
            ['label' => 'Declined / Lost / Other', 'count' => $otherCount, 'color' => '#8b5cf6'],
        ];

        return [
            'mode' => 'admin',
            'filters' => [
                'range' => $range,
                'stand_id' => $standId,
                'salesperson_id' => $salespersonId,
                'classification' => $classification,
            ],
            'leadDrilldownFilters' => $leadDrilldownFilters,
            'todayLeadDrilldownFilters' => [
                ...$leadDrilldownFilters,
                'from' => $nowLocal->toDateString(),
                'to' => $nowLocal->toDateString(),
            ],
            'filterOptions' => [
                'stands' => AutoStand::where('active', true)->orderBy('name')->get(['id', 'name']),
                'salespeople' => User::when($teamIds !== null, fn ($q) => $q->whereIn('id', $teamIds ?: [-1]),
                    fn ($q) => $q->whereIn('role', [StaffRole::Salesperson, StaffRole::Admin]))
                    ->where('active', true)
                    ->orderBy('name')
                    ->get(['id', 'name']),
            ],
            'stats' => [
                'total_leads' => $totalLeads,
                'today_leads' => $todayLeads,
                'today_delta' => $todayLeads - $yesterdayLeads,
                'test_drives_booked' => $testDrivesBooked,
                'today_test_drives' => $todayTestDrives,
                'purchased_count' => $purchasedCount,
                'total_referrals' => $totalReferrals,
                'test_drives_confirmed' => $confirmedDriveCount,
                'test_drives_scheduled' => $scheduledDriveCount,
                'vehicle_bookings' => $bookingCount,
                'pending_tasks' => (clone $pendingTasks)->count() + $pendingWhatsAppTasks,
                'd1_tasks' => (clone $pendingTasks)->whereNotNull('reminded_at')->count(),
                'd2_tasks' => (clone $pendingTasks)->where('escalation_trigger', 'd2')->count(),
                'referral_conversions' => $referralConversions,
            ],
            'ratings' => $ratings,
            'trendSeries' => $trendSeries,
            'topSalespeople' => $topSalespeople,
            'topStands' => $topStands,
            'statusSlices' => $statusSlices,
            'todayLabel' => $nowLocal->format('d M Y'),
        ];
    }

    private function trendSeries(Builder $leads, Builder $drives, CarbonImmutable $today, ?CarbonImmutable $rangeStartUtc): array
    {
        $monthly = $rangeStartUtc === null;
        $dateFormat = $monthly ? '%Y-%m-01' : '%Y-%m-%d';
        $counts = fn (Builder $query) => $query->toBase()
            ->selectRaw('DATE_FORMAT(CONVERT_TZ(created_at, ?, ?), ?) AS period, COUNT(*) AS total', [
                '+00:00', $today->format('P'), $dateFormat,
            ])
            ->groupBy('period')->orderBy('period')->pluck('total', 'period')->all();
        $leadCounts = $counts($leads);
        $driveCounts = $counts($drives);

        $start = $rangeStartUtc?->setTimezone($today->getTimezone()) ?? CarbonImmutable::parse(min(
            array_key_first($leadCounts) ?? $today->startOfMonth()->toDateString(),
            array_key_first($driveCounts) ?? $today->startOfMonth()->toDateString(),
        ), $today->getTimezone());
        $series = [];
        for ($period = $start; $period->lte($today); $period = $monthly ? $period->addMonth() : $period->addDay()) {
            $key = $period->toDateString();
            $series[] = [
                'label' => $period->format($monthly ? 'M Y' : 'd M'),
                'leads' => (int) ($leadCounts[$key] ?? 0),
                'drives' => (int) ($driveCounts[$key] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * @return array<string, mixed>
     */
    private function showroomMetrics(User $user): array
    {
        $baseQuery = TestDrive::query()->where('showroom_id', $user->showroom_id);

        $total = (clone $baseQuery)->count();
        $pending = (clone $baseQuery)->whereNull('attendance')->count();
        $attended = (clone $baseQuery)->where('attendance', 'attended')->count();
        $noShow = (clone $baseQuery)->where('attendance', 'no_show')->count();

        $recentDrives = (clone $baseQuery)
            ->with('lead:id,name,status')
            ->latest('id')
            ->limit(5)
            ->get();

        return [
            'mode' => 'showroom',
            'showroomStats' => [
                'total' => $total,
                'pending' => $pending,
                'attended' => $attended,
                'no_show' => $noShow,
            ],
            'recentDrives' => $recentDrives,
        ];
    }
}
