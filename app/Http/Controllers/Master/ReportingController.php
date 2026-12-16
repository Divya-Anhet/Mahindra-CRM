<?php

namespace App\Http\Controllers\Master;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\OperationsReportRequest;
use App\Models\AutoStand;
use App\Models\Lead;
use App\Models\Referral;
use App\Models\User;
use App\Services\BonusService;
use App\Services\OperationsReport;
use App\Services\TestDriveFeedback;
use App\Services\WhatsAppReferralService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportingController extends Controller
{
    public function leads(OperationsReportRequest $request, OperationsReport $reports)
    {
        $filters = $this->scopedFilters($request, $request->validated());
        $leads = $reports->leads($filters)->with(['stand:id,name', 'salesperson:id,name', 'referrer:id,name', 'model:id,display_name'])
            ->latest('id')->paginate(25)->withQueryString();

        return $request->routeIs('api.*') ? response()->json($leads) : view('master.reports.leads', [
            'leads' => $leads, ...$this->filterOptions($request->user()),
        ]);
    }

    public function lead(Lead $lead, TestDriveFeedback $feedback)
    {
        $lead->load([
            'stand:id,name', 'salesperson:id,name', 'referrer:id,name', 'model:id,display_name',
            'consents', 'latestOutboundMessage', 'testDrives', 'referrals.referred:id,name,status',
        ]);
        $resolved = $feedback->forDrives($lead->testDrives);
        $lead->testDrives->each(fn ($drive) => $drive->setAttribute('resolved_feedback', $feedback->exportAttributes($drive, $resolved[$drive->id] ?? null)));

        return response()->json(['data' => $lead]);
    }

    public function analytics(OperationsReportRequest $request, OperationsReport $reports)
    {
        $filters = $this->scopedFilters($request, $request->validated());

        return view('master.reports.analytics', [
            'counts' => $this->funnelCounts($reports, $filters),
            'people' => $this->performancePage($reports, $filters),
            'standPerformance' => $this->standPerformancePage($reports, $filters),
            ...$this->filterOptions($request->user()),
        ]);
    }

    public function funnel(OperationsReportRequest $request, OperationsReport $reports)
    {
        return $request->routeIs('api.*')
            ? response()->json(['data' => $this->funnelCounts($reports, $this->scopedFilters($request, $request->validated()))])
            : $this->analytics($request, $reports);
    }

    public function performance(OperationsReportRequest $request, OperationsReport $reports)
    {
        return $request->routeIs('api.*')
            ? response()->json($this->performancePage($reports, $this->scopedFilters($request, $request->validated())))
            : $this->analytics($request, $reports);
    }

    public function referrals(Request $request, BonusService $bonuses)
    {
        $api = $request->routeIs('api.*');
        $canViewReferrals = $request->user()->can('view-all-leads-reports');
        $canManageBonuses = ! $api && $request->user()->can('manage-bonuses');

        $referrals = [];
        if ($canViewReferrals) {
            $filters = $request->validate(['lead_id' => ['nullable', 'integer', 'exists:leads,id']]);
            $root = isset($filters['lead_id']) ? Lead::findOrFail($filters['lead_id']) : null;
            $edges = Referral::with(['referrer:id,name', 'referred:id,name,status', 'bonuses:id,referral_id,type,status'])
                ->where('status', 'accepted')
                ->when($root, fn ($query) => $query->where('referrer_lead_id', $root->id))
                ->latest('id')->paginate(25)->withQueryString();

            if ($api) {
                return response()->json($edges);
            }

            $referrals = [
                'edges' => $edges,
                'root' => $root,
                'shareLink' => $root === null ? null : app(WhatsAppReferralService::class)->link($root),
            ];
        }

        $bonusData = [];
        if ($canManageBonuses) {
            $filters = $request->validate(['status' => ['nullable', Rule::in(BonusService::STATUSES)]]);
            $bonusData = [
                'bonuses' => $bonuses->paginate($filters['status'] ?? null, 'bonus_page')->fragment('bonus-approvals'),
                'statuses' => BonusService::STATUSES,
                'unconfigured' => $bonuses->hasUnconfiguredAmounts(),
            ];
        }

        return view('master.reports.referrals', [...$referrals, ...$bonusData]);
    }

    private function funnelCounts(OperationsReport $reports, array $filters)
    {
        $counts = $reports->leads(Arr::except($filters, ['status', 'source', 'query', 'test_drive_stage']))
            ->select('status', DB::raw('COUNT(*) AS total'))->groupBy('status')->toBase()->pluck('total', 'status');

        return collect(LeadStatus::cases())->mapWithKeys(fn (LeadStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)]);
    }

    private function performancePage(OperationsReport $reports, array $filters)
    {
        return $reports->performance($filters)->orderBy('name')->paginate(25)->withQueryString();
    }

    private function standPerformancePage(OperationsReport $reports, array $filters)
    {
        return $reports->standPerformance($filters)->orderBy('name')->paginate(25, ['*'], 'stand_page')->withQueryString()->fragment('stand-performance');
    }

    private function filterOptions(?User $viewer = null): array
    {
        $salespeopleQuery = $viewer?->role === StaffRole::Manager
            ? User::where('manager_id', $viewer->id)
            : User::whereIn('role', [StaffRole::Salesperson, StaffRole::Admin]);

        return [
            'salespeople' => $salespeopleQuery->orderBy('name')->get(['id', 'name']),
            'stands' => AutoStand::orderBy('name')->get(['id', 'name']),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function scopedFilters(Request $request, array $filters): array
    {
        $user = $request->user();
        if ($user?->role === StaffRole::Manager) {
            $filters['team_salesperson_ids'] = $user->teamMembers()->pluck('id')->all();
        }

        return $filters;
    }
}
