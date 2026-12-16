<?php

namespace App\Http\Controllers\Api;

use App\Enums\LeadStatus;
use App\Http\Controllers\Controller;
use App\Models\AutoStand;
use App\Models\Lead;
use App\Models\Referral;
use App\Models\TestDrive;
use App\Support\LeadIntakeFields;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalespersonDashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stand_id' => ['nullable', 'integer', 'exists:auto_stands,id'],
        ]);

        $user = $request->user();
        $standId = isset($validated['stand_id']) ? (int) $validated['stand_id'] : null;

        $tz = (string) config('udo.display_timezone', 'Asia/Kolkata');
        $nowLocal = CarbonImmutable::now($tz);
        $todayStartUtc = $nowLocal->startOfDay()->setTimezone('UTC');
        $todayDate = $nowLocal->format('Y-m-d');

        $leadBase = Lead::query()
            ->where('salesperson_id', $user->id)
            ->when($standId, fn ($q) => $q->where('stand_id', $standId));

        $totalLeads = (clone $leadBase)->count();
        $todayLeads = (clone $leadBase)->where('created_at', '>=', $todayStartUtc)->count();

        $driveBase = TestDrive::query()
            ->whereHas('lead', function ($q) use ($user, $standId): void {
                $q->where('salesperson_id', $user->id)
                    ->when($standId, fn ($sq) => $sq->where('stand_id', $standId));
            });

        $todayTestDrives = (clone $driveBase)
            ->where('created_at', '>=', $todayStartUtc)
            ->count();

        $upcomingTestDrives = (clone $driveBase)
            ->whereNull('attendance')
            ->where(function ($q) use ($todayDate): void {
                $q->whereNull('date')->orWhere('date', '>=', $todayDate);
            })
            ->whereHas('lead', fn ($lq) => $lq->whereIn('status', [
                LeadStatus::TestDriveRequested->value,
                LeadStatus::TestDriveScheduled->value,
            ]))
            ->count();

        $totalReferrals = Referral::query()
            ->where('status', 'accepted')
            ->whereHas('referrer', function ($q) use ($user, $standId): void {
                $q->where('salesperson_id', $user->id)
                    ->when($standId, fn ($sq) => $sq->where('stand_id', $standId));
            })
            ->count();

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
                'today_label' => 'Today, '.$nowLocal->format('d M Y'),
                'updated_at_ist' => $nowLocal->format('h:i A'),
                'stands' => $stands,
                'vehicle_brands' => LeadIntakeFields::configuredBrands(),
            ],
        ]);
    }
}
