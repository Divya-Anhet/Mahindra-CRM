<?php

namespace App\Http\Controllers\Api;

use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\LeadLocationRequest;
use App\Http\Requests\ManualLeadRequest;
use App\Http\Resources\LeadResource;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Services\LeadCaptureService;
use App\Services\OperationsNotifications;
use App\Services\TestDriveFeedback;
use App\Support\LeadIntakeFields;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LeadController extends Controller
{
    public function index(Request $request, TestDriveFeedback $feedback): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(LeadStatus::class)],
            'classification' => ['nullable', Rule::enum(LeadClassification::class)],
            'updated_since' => ['nullable', 'date'],
            'stand_query' => ['nullable', 'string', 'max:100'],
            'stand_id' => ['nullable', 'integer', 'min:1'],
            'dashboard_filter' => ['nullable', 'string', Rule::in(['today', 'today_drives', 'upcoming_drives', 'referrals'])],
        ]);

        $user = $request->user();
        $tz = (string) config('udo.display_timezone', 'Asia/Kolkata');
        $nowLocal = CarbonImmutable::now($tz);
        $todayStartUtc = $nowLocal->startOfDay()->setTimezone('UTC');
        $todayDate = $nowLocal->format('Y-m-d');

        $leads = Lead::query()
            ->with(['stand:id,name,locality', 'latestConsent', 'model:id,code,display_name', 'latestTestDrive.showroom:id,name,address', 'latestTestDrive.confirmationMessage:id,status', 'latestOutboundMessage'])
            ->when($user->role !== StaffRole::Admin, fn ($query) => $query->where('salesperson_id', $user->id))
            ->when(isset($filters['stand_id']), fn ($query) => $query->where('stand_id', $filters['stand_id']))
            ->when(isset($filters['stand_query']), fn ($query) => $query->whereHas(
                'stand',
                fn ($stand) => $stand->whereLike('name', '%'.$filters['stand_query'].'%'),
            ))
            ->when(isset($filters['classification']), fn ($query) => $query->where('classification', $filters['classification']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(($filters['dashboard_filter'] ?? null) === 'today', fn ($query) => $query->where('created_at', '>=', $todayStartUtc))
            ->when(($filters['dashboard_filter'] ?? null) === 'today_drives', fn ($query) => $query->whereHas(
                'testDrives',
                fn ($drive) => $drive->where('created_at', '>=', $todayStartUtc),
            ))
            ->when(($filters['dashboard_filter'] ?? null) === 'upcoming_drives', fn ($query) => $query
                ->whereIn('status', [LeadStatus::TestDriveRequested->value, LeadStatus::TestDriveScheduled->value])
                ->whereHas('testDrives', fn ($drive) => $drive
                    ->whereNull('attendance')
                    ->where(fn ($dateQuery) => $dateQuery->whereNull('date')->orWhere('date', '>=', $todayDate))))
            ->when(($filters['dashboard_filter'] ?? null) === 'referrals', fn ($query) => $query->whereHas(
                'receivedReferral',
                fn ($referral) => $referral->where('status', 'accepted'),
            ))
            ->when(isset($filters['updated_since']), function ($query) use ($filters): void {
                $since = CarbonImmutable::parse($filters['updated_since'])->utc();
                $query->where('updated_at', '>=', $since);
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(20);

        $feedback->preloadForDrives($leads->getCollection()->pluck('latestTestDrive')->filter());

        return LeadResource::collection($leads);
    }

    public function store(ManualLeadRequest $request, LeadCaptureService $capture): LeadResource
    {
        $lead = $capture->captureManually($request->user(), $request->validated());
        $lead->load(['stand:id,name,locality', 'latestConsent', 'latestTestDrive', 'latestOutboundMessage']);

        return new LeadResource($lead);
    }

    public function updateManual(ManualLeadRequest $request, Lead $lead, LeadCaptureService $capture): LeadResource
    {
        $updated = $capture->updateManual($lead, $request->user(), $request->validated());
        $updated->load(['stand:id,name,locality', 'latestConsent', 'latestTestDrive', 'latestOutboundMessage']);

        return new LeadResource($updated);
    }

    public function updateLocation(LeadLocationRequest $request, Lead $lead): LeadResource
    {
        $updated = DB::transaction(function () use ($request, $lead): Lead {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            $actor = $request->user();
            abort_unless($actor->role === StaffRole::Admin || $locked->salesperson_id === $actor->id, 404);
            abort_if($locked->anonymized_at !== null || $locked->status === LeadStatus::Lost, 409);
            $locked->fill(LeadIntakeFields::location($request->validated()));
            if ($locked->isDirty()) {
                $changed = array_keys($locked->getDirty());
                $locked->last_activity_at = now('UTC');
                $locked->save();
                AuditLog::record($actor, $locked, null, ['changed_fields' => $changed], action: 'lead.location_updated');
            }

            return $locked;
        }, 3);
        $updated->load(['stand:id,name,locality', 'latestConsent', 'latestTestDrive', 'latestOutboundMessage']);

        return new LeadResource($updated);
    }

    public function show(Request $request, Lead $lead, OperationsNotifications $notifications): LeadResource
    {
        $user = $request->user();
        $isFinanceAssignee = $notifications->financeRecipient()?->id === $user->id
            && ($lead->followUpTasks()->where('salesperson_id', $user->id)->exists()
                || $lead->whatsappFollowUpTasks()->where('assigned_staff_id', $user->id)->where('purpose', 'finance_assistance')->exists());
        abort_if($user->role !== StaffRole::Admin && $lead->salesperson_id !== $user->id && ! $isFinanceAssignee, 404);

        $lead->load(['stand:id,name,locality', 'referrer:id,name', 'latestConsent', 'model:id,code,display_name', 'latestTestDrive.showroom:id,name,address', 'latestTestDrive.confirmationMessage:id,status', 'latestOutboundMessage']);

        return new LeadResource($lead);
    }

    public function checkPlate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'registration_number' => ['nullable', 'string', 'max:20', 'regex:/\A[A-Za-z0-9 -]+\z/'],
            'ignore_lead_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json([
            'data' => [
                'duplicate' => LeadIntakeFields::hasDuplicateRegistrationNumber(
                    $validated['registration_number'] ?? null,
                    isset($validated['ignore_lead_id']) ? (int) $validated['ignore_lead_id'] : null,
                ),
            ],
        ]);
    }
}
