<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\PurchaseRequest;
use App\Http\Resources\PurchaseResource;
use App\Models\Lead;
use App\Services\PurchaseService;
use DomainException;
use Illuminate\Validation\ValidationException;

class LeadPurchaseController extends Controller
{
    public function store(PurchaseRequest $request, Lead $lead, PurchaseService $purchases)
    {
        $user = $request->user();
        if ($user->role === StaffRole::ShowroomStaff) {
            $belongsToShowroom = $lead->testDrives()->where('showroom_id', $user->showroom_id)->exists();
            abort_if(! $belongsToShowroom, 404);
        }

        try {
            $purchase = $purchases->recordVerifiedPurchase($lead, $user, $request->validated('notes'));
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['purchase' => $exception->getMessage()]);
        }

        return $request->routeIs('api.*')
            ? (new PurchaseResource($purchase))->response()->setStatusCode(201)
            : redirect()->route('admin.leads.show', $lead)->with('success', 'Verified purchase recorded.');
    }
}
