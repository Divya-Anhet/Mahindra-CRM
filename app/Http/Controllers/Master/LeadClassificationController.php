<?php

namespace App\Http\Controllers\Master;

use App\Enums\LeadClassification;
use App\Http\Controllers\Controller;
use App\Http\Requests\LeadClassificationRequest;
use App\Http\Resources\LeadResource;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Services\OutboundMessageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeadClassificationController extends Controller
{
    public function update(LeadClassificationRequest $request, Lead $lead)
    {
        $updated = DB::transaction(function () use ($request, $lead): Lead {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            abort_if($locked->anonymized_at !== null, 409);
            $previous = $locked->classification;
            $target = LeadClassification::from($request->validated('classification'));
            if (! $previous->canManuallyTransitionTo($target)) {
                throw ValidationException::withMessages(['classification' => 'This classification change is not permitted.']);
            }
            $locked->classification = $target;
            if ($locked->isDirty('classification')) {
                $locked->last_activity_at = now('UTC');
                $locked->save();
                AuditLog::record($request->user(), $locked, ['classification' => $previous->value],
                    ['classification' => $locked->classification->value, 'salesperson_id' => $locked->salesperson_id], action: 'lead.classification');
                if ($locked->classification === LeadClassification::Booked) {
                    app(OutboundMessageService::class)->queueCustomerTemplate($locked, 'vehicle_booking_question', 'booking:'.$locked->id);
                }
            }

            return $locked;
        }, 3);

        return $request->routeIs('api.*')
            ? new LeadResource($updated->load(['latestConsent', 'latestTestDrive', 'latestOutboundMessage']))
            : redirect()->route('admin.leads.show', $updated)->with('success', 'Lead classification updated.');
    }
}
