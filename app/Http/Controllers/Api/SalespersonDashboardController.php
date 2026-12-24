<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AutoStand;
use App\Models\Lead;
use App\Services\FieldCoverage;
use App\Support\LeadIntakeFields;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalespersonDashboardController extends Controller
{
    public function __invoke(Request $request, FieldCoverage $coverage): JsonResponse
    {
        $validated = $request->validate([
            'stand_id' => ['nullable', 'integer', 'exists:auto_stands,id'],
        ]);

        $user = $request->user();
        $standId = isset($validated['stand_id']) ? (int) $validated['stand_id'] : null;

        $tz = (string) config('udo.display_timezone', 'Asia/Kolkata');
        $nowLocal = CarbonImmutable::now($tz);
        $todayStartUtc = $nowLocal->startOfDay()->setTimezone('UTC');

        $leadBase = Lead::query()
            ->where('salesperson_id', $user->id)
            ->when($standId, fn ($q) => $q->where('stand_id', $standId));

        $totalLeads = (clone $leadBase)->count();
        $todayLeads = (clone $leadBase)->where('created_at', '>=', $todayStartUtc)->count();

        $todayTestDrives = (clone $leadBase)->withDriveBookedOn($nowLocal)->count();
        $upcomingTestDrives = (clone $leadBase)->withUpcomingDrive($nowLocal)->count();

        $totalReferrals = Lead::acceptedReferrals($standId, $user->id)->count();

        $stands = AutoStand::query()
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'locality']);

        return response()->json([
            'data' => [
                'stand_id' => $standId,
                'total_leads' => $totalLeads,
                'today_leads' => $todayLeads,
                'today_test_drives' => $todayTestDrives,
                'upcoming_test_drives' => $upcomingTestDrives,
                'total_referrals' => $totalReferrals,
                'field_coverage' => $coverage->for(collect([$user]), $nowLocal->startOfDay())[$user->id],
                'today_label' => 'Today, '.$nowLocal->format('d M Y'),
                'updated_at_ist' => $nowLocal->format('h:i A'),
                'stands' => $stands,
                'vehicle_brands' => LeadIntakeFields::configuredBrands(),
            ],
        ]);
    }
}
