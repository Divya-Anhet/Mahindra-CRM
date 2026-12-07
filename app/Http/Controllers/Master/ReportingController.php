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
use App\Services\OperationsReport;
use App\Services\WhatsAppReferralService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportingController extends Controller
{
    public function leads(OperationsReportRequest $request, OperationsReport $reports)
    {
        $leads = $reports->leads($request->validated())->with(['stand:id,name', 'salesperson:id,name', 'referrer:id,name', 'model:id,display_name'])
            ->latest('id')->paginate(25)->withQueryString();

        return $request->routeIs('api.*') ? response()->json($leads) : view('master.reports.leads', [
            'leads' => $leads, ...$this->filterOptions(),
        ]);
    }

    public function lead(Lead $lead)
    {
        return response()->json(['data' => $lead->load([
            'stand:id,name', 'salesperson:id,name', 'referrer:id,name', 'model:id,display_name',
            'consents', 'latestOutboundMessage', 'testDrives', 'referrals.referred:id,name,status',
        ])]);
    }

    public function funnel(OperationsReportRequest $request, OperationsReport $reports)
    {
        $counts = $reports->leads($request->safe()->except(['status', 'source', 'query']))
            ->select('status', DB::raw('COUNT(*) AS total'))->groupBy('status')->toBase()->pluck('total', 'status');
        $data = collect(LeadStatus::cases())->mapWithKeys(fn (LeadStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)]);

        return $request->routeIs('api.*') ? response()->json(['data' => $data]) : view('master.reports.funnel', [
            'counts' => $data, ...$this->filterOptions(),
        ]);
    }

    public function performance(OperationsReportRequest $request, OperationsReport $reports)
    {
        $people = $reports->performance($request->validated())->orderBy('name')->paginate(25)->withQueryString();

        return $request->routeIs('api.*') ? response()->json($people) : view('master.reports.performance', [
            'people' => $people, ...$this->filterOptions(),
        ]);
    }

    public function referrals(Request $request)
    {
        $filters = $request->validate(['lead_id' => ['nullable', 'integer', 'exists:leads,id']]);
        $root = isset($filters['lead_id']) ? Lead::findOrFail($filters['lead_id']) : null;
        $edges = Referral::with(['referrer:id,name', 'referred:id,name,status', 'bonuses:id,referral_id,type,status'])
            ->where('status', 'accepted')
            ->when($root, fn ($query) => $query->where('referrer_lead_id', $root->id))
            ->latest('id')->paginate(25)->withQueryString();

        return $request->routeIs('api.*') ? response()->json($edges) : view('master.reports.referrals', [
            'edges' => $edges, 'root' => $root,
            'shareLink' => $root === null ? null : app(WhatsAppReferralService::class)->link($root),
        ]);
    }

    private function filterOptions(): array
    {
        return [
            'salespeople' => User::whereIn('role', [StaffRole::Salesperson, StaffRole::Admin])->orderBy('name')->get(['id', 'name']),
            'stands' => AutoStand::orderBy('name')->get(['id', 'name']),
        ];
    }
}
