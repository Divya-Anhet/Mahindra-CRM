<?php

namespace App\Http\Controllers;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AutoStand;
use App\Models\Lead;
use App\Models\Referral;
use App\Models\TestDrive;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        if ($user->can('manage-master-data') || $user->can('view-all-leads-reports')) {
            return view('dashboard', $this->adminMetrics($request));
        }

        if ($user->can('manage-test-drives')) {
            return view('dashboard', $this->showroomMetrics($user));
        }

        return view('dashboard', ['mode' => 'basic']);
    }

    /**
     * @return array<string, mixed>
     */
    private function adminMetrics(Request $request): array
    {
        $tz = (string) config('udo.display_timezone', 'Asia/Kolkata');
        $nowLocal = CarbonImmutable::now($tz);

        $range = $request->string('range')->toString();
        if (! in_array($range, ['today', '7d', '30d', 'all'], true)) {
            $range = '7d';
        }

        $standId = $request->integer('stand_id') ?: null;
        $salespersonId = $request->integer('salesperson_id') ?: null;

        $rangeStartUtc = match ($range) {
            'today' => $nowLocal->startOfDay()->setTimezone('UTC'),
            '7d' => $nowLocal->subDays(6)->startOfDay()->setTimezone('UTC'),
            '30d' => $nowLocal->subDays(29)->startOfDay()->setTimezone('UTC'),
            'all' => null,
        };

        $leadBase = Lead::query()
            ->when($standId, fn ($q) => $q->where('stand_id', $standId))
            ->when($salespersonId, fn ($q) => $q->where('salesperson_id', $salespersonId));

        $filteredLeads = (clone $leadBase)
            ->when($rangeStartUtc, fn ($q) => $q->where('created_at', '>=', $rangeStartUtc));

        $todayStartUtc = $nowLocal->startOfDay()->setTimezone('UTC');
        $yesterdayStartUtc = $nowLocal->subDay()->startOfDay()->setTimezone('UTC');

        $totalLeads = (clone $filteredLeads)->count();
        $todayLeads = (clone $leadBase)->where('created_at', '>=', $todayStartUtc)->count();
        $yesterdayLeads = (clone $leadBase)
            ->where('created_at', '>=', $yesterdayStartUtc)
            ->where('created_at', '<', $todayStartUtc)
            ->count();

        $driveBase = TestDrive::query()
            ->whereHas('lead', function ($q) use ($standId, $salespersonId): void {
                $q->when($standId, fn ($lq) => $lq->where('stand_id', $standId))
                    ->when($salespersonId, fn ($lq) => $lq->where('salesperson_id', $salespersonId));
            });

        $testDrivesBooked = (clone $driveBase)
            ->when($rangeStartUtc, fn ($q) => $q->where('created_at', '>=', $rangeStartUtc))
            ->count();
        $todayTestDrives = (clone $driveBase)
            ->where('created_at', '>=', $todayStartUtc)
            ->count();

        $purchasedCount = (clone $filteredLeads)
            ->where('status', LeadStatus::Purchased)
            ->count();

        $totalReferrals = Referral::query()
            ->where('status', 'accepted')
            ->when($rangeStartUtc, fn ($q) => $q->where('created_at', '>=', $rangeStartUtc))
            ->when($standId || $salespersonId, function ($q) use ($standId, $salespersonId): void {
                $q->whereHas('referred', function ($lq) use ($standId, $salespersonId): void {
                    $lq->when($standId, fn ($sq) => $sq->where('stand_id', $standId))
                        ->when($salespersonId, fn ($sq) => $sq->where('salesperson_id', $salespersonId));
                });
            })
            ->count();

        // Trend chart series (last 7 days or 30 days)
        $trendDays = $range === '30d' ? 30 : 7;
        $trendStartLocal = $nowLocal->subDays($trendDays - 1)->startOfDay();
        $trendStartUtc = $trendStartLocal->setTimezone('UTC');

        $leadDates = (clone $leadBase)
            ->where('created_at', '>=', $trendStartUtc)
            ->get(['created_at'])
            ->groupBy(fn ($row) => $row->created_at->setTimezone($tz)->format('Y-m-d'))
            ->map->count();

        $driveDates = (clone $driveBase)
            ->where('created_at', '>=', $trendStartUtc)
            ->get(['created_at'])
            ->groupBy(fn ($row) => $row->created_at->setTimezone($tz)->format('Y-m-d'))
            ->map->count();

        $trendSeries = [];
        for ($i = 0; $i < $trendDays; $i++) {
            $day = $trendStartLocal->addDays($i);
            $key = $day->format('Y-m-d');
            $trendSeries[] = [
                'label' => $day->format('d M'),
                'leads' => (int) ($leadDates[$key] ?? 0),
                'drives' => (int) ($driveDates[$key] ?? 0),
            ];
        }

        // Top 5 Salesperson Performance
        $topSalespeople = User::query()
            ->whereIn('role', [StaffRole::Salesperson, StaffRole::Admin])
            ->where('active', true)
            ->when($salespersonId, fn ($q) => $q->where('id', $salespersonId))
            ->withCount([
                'leads as leads_count' => function ($q) use ($rangeStartUtc, $standId): void {
                    $q->when($rangeStartUtc, fn ($sq) => $sq->where('created_at', '>=', $rangeStartUtc))
                        ->when($standId, fn ($sq) => $sq->where('stand_id', $standId));
                },
                'leads as test_drives_count' => function ($q) use ($rangeStartUtc, $standId): void {
                    $q->whereIn('status', [
                        LeadStatus::TestDriveRequested->value,
                        LeadStatus::TestDriveScheduled->value,
                        LeadStatus::TestDriveCompleted->value,
                        LeadStatus::Purchased->value,
                    ])
                        ->when($rangeStartUtc, fn ($sq) => $sq->where('created_at', '>=', $rangeStartUtc))
                        ->when($standId, fn ($sq) => $sq->where('stand_id', $standId));
                },
                'leads as referrals_count' => function ($q) use ($rangeStartUtc, $standId): void {
                    $q->where('source', 'referral')
                        ->when($rangeStartUtc, fn ($sq) => $sq->where('created_at', '>=', $rangeStartUtc))
                        ->when($standId, fn ($sq) => $sq->where('stand_id', $standId));
                },
            ])
            ->orderByDesc('leads_count')
            ->orderBy('name')
            ->limit(5)
            ->get(['id', 'name']);

        // Top 5 Leads by Auto Stand
        $topStands = AutoStand::query()
            ->where('active', true)
            ->when($standId, fn ($q) => $q->where('id', $standId))
            ->withCount([
                'leads as leads_count' => function ($q) use ($rangeStartUtc, $salespersonId): void {
                    $q->when($rangeStartUtc, fn ($sq) => $sq->where('created_at', '>=', $rangeStartUtc))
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

        $bookedCount = (int) ($statusRaw[LeadStatus::TestDriveRequested->value] ?? 0)
            + (int) ($statusRaw[LeadStatus::TestDriveScheduled->value] ?? 0);

        $completedOrPurchased = (int) ($statusRaw[LeadStatus::TestDriveCompleted->value] ?? 0)
            + (int) ($statusRaw[LeadStatus::Purchased->value] ?? 0);

        $otherCount = max(0, $totalLeads - ($newCount + $bookedCount + $completedOrPurchased));

        $statusSlices = [
            ['label' => 'New & Engaging', 'count' => $newCount, 'color' => '#1d72f3'],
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
            ],
            'filterOptions' => [
                'stands' => AutoStand::where('active', true)->orderBy('name')->get(['id', 'name']),
                'salespeople' => User::whereIn('role', [StaffRole::Salesperson, StaffRole::Admin])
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
            ],
            'trendSeries' => $trendSeries,
            'topSalespeople' => $topSalespeople,
            'topStands' => $topStands,
            'statusSlices' => $statusSlices,
            'todayLabel' => $nowLocal->format('d M Y'),
        ];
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
