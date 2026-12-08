<?php

namespace App\Http\Controllers\Api;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\LeadResource;
use App\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class LeadController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(LeadStatus::class)],
            'updated_since' => ['nullable', 'date'],
            'stand_query' => ['nullable', 'string', 'max:100'],
            'stand_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $request->user();

        $leads = Lead::query()
            ->with(['stand:id,name,locality', 'latestConsent', 'model:id,code,display_name', 'latestTestDrive.showroom:id,name,address', 'latestTestDrive.confirmationMessage:id,status', 'latestOutboundMessage'])
            ->when($user->role !== StaffRole::Admin, fn ($query) => $query->where('salesperson_id', $user->id))
            ->when(isset($filters['stand_id']), fn ($query) => $query->where('stand_id', $filters['stand_id']))
            ->when(isset($filters['stand_query']), fn ($query) => $query->whereHas(
                'stand',
                fn ($stand) => $stand->whereLike('name', '%'.$filters['stand_query'].'%'),
            ))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['updated_since']), function ($query) use ($filters): void {
                $since = CarbonImmutable::parse($filters['updated_since'])->utc();
                $query->where('updated_at', '>=', $since);
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(20);

        return LeadResource::collection($leads);
    }

    public function show(Request $request, Lead $lead): LeadResource
    {
        $user = $request->user();
        abort_if($user->role !== StaffRole::Admin && $lead->salesperson_id !== $user->id, 404);

        $lead->load(['stand:id,name,locality', 'referrer:id,name', 'latestConsent', 'model:id,code,display_name', 'latestTestDrive.showroom:id,name,address', 'latestTestDrive.confirmationMessage:id,status', 'latestOutboundMessage']);

        return new LeadResource($lead);
    }
}
