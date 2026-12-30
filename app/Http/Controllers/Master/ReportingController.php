<?php

namespace App\Http\Controllers\Master;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminReferralRequest;
use App\Http\Requests\OperationsReportRequest;
use App\Models\AutoStand;
use App\Models\Lead;
use App\Models\Referral;
use App\Models\User;
use App\Services\BonusService;
use App\Services\OperationsReport;
use App\Services\ReferralCaptureService;
use App\Services\TestDriveFeedback;
use App\Services\WhatsAppReferralService;
use App\Support\MobileNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

        $funnelLeads = $reports->leads(Arr::except($filters, ['status', 'reached_status', 'source', 'query', 'test_drive_stage']));

        return view('master.reports.analytics', [
            'counts' => collect($reports->funnelStages($funnelLeads)),
            'funnelLeadCount' => $funnelLeads->count(),
            'people' => $this->performancePage($reports, $filters),
            'standPerformance' => $this->standPerformancePage($reports, $filters),
            'geography' => $reports->geography($filters)->paginate(25, ['*'], 'geo_page')->withQueryString()->fragment('lead-geography'),
            ...$this->filterOptions($request->user()),
        ]);
    }

    public function funnel(OperationsReportRequest $request, OperationsReport $reports)
    {
        if (! $request->routeIs('api.*')) {
            return $this->analytics($request, $reports);
        }

        $filters = $this->scopedFilters($request, $request->validated());
        $funnelLeads = $reports->leads(Arr::except($filters, ['status', 'reached_status', 'source', 'query', 'test_drive_stage']));

        return response()->json([
            'data' => $this->funnelCounts($reports, $filters),
            'reached_stages' => $reports->funnelStages($funnelLeads),
            'meta' => [
                'total_leads' => (clone $funnelLeads)->count(),
                'data_semantics' => 'current_status',
                'reached_stages_semantics' => 'distinct_leads_reached',
            ],
        ]);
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

            $eligibleReferrers = Lead::query()
                ->where('status', '!=', LeadStatus::Lost)
                ->whereNull('anonymized_at')
                ->orderByDesc('last_activity_at')
                ->orderByDesc('id')
                ->limit(200)
                ->get(['id', 'name', 'wa_number']);
            if ($root !== null && $root->anonymized_at === null && $root->status !== LeadStatus::Lost
                && ! $eligibleReferrers->contains('id', $root->id)) {
                $eligibleReferrers->prepend($root);
            }

            $referrals = [
                'edges' => $edges,
                'root' => $root,
                'shareLink' => $root === null ? null : app(WhatsAppReferralService::class)->link($root),
                'eligibleReferrers' => $eligibleReferrers,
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

    public function storeReferral(AdminReferralRequest $request, ReferralCaptureService $referrals): RedirectResponse
    {
        $payload = $request->validated();
        $number = MobileNumber::normalizeDriver($payload['wa_number']);
        if ($number === null) {
            throw ValidationException::withMessages(['wa_number' => 'Enter a valid 10-digit Indian mobile number.']);
        }

        $referrer = Lead::findOrFail((int) $payload['referrer_lead_id']);
        $outcome = $referrals->captureFromPortal(
            referrer: $referrer,
            actor: $request->user(),
            number: $number,
            name: trim($payload['name']),
            submissionKey: $payload['submission_key'],
        );

        if (in_array($outcome, ['created', 'replay'], true)) {
            $message = $outcome === 'created'
                ? 'Referral lead added for phone follow-up. No WhatsApp consent was auto-granted.'
                : 'This referral submission was already recorded.';

            return redirect()->route('admin.referrals.tree', ['lead_id' => $referrer->id])->with('success', $message);
        }

        $error = $outcome === 'unavailable'
            ? 'The selected referrer is inactive, lost, suppressed, or anonymized.'
            : 'This mobile number could not be added as a referral (already registered, self-referral, or suppressed).';

        throw ValidationException::withMessages(['wa_number' => $error]);
    }

    private function funnelCounts(OperationsReport $reports, array $filters)
    {
        $counts = $reports->leads(Arr::except($filters, ['status', 'reached_status', 'source', 'query', 'test_drive_stage']))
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
