<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\LeadOrderStatusRequest;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Services\OutboundMessageService;
use Illuminate\Support\Facades\DB;

class LeadOrderStatusController extends Controller
{
    public function store(LeadOrderStatusRequest $request, Lead $lead, OutboundMessageService $outbound)
    {
        $event = $request->validated('event');
        $field = $event.'_at';
        $updated = DB::transaction(function () use ($request, $lead, $event, $field, $outbound): Lead {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            abort_if($locked->anonymized_at !== null, 409);
            if ($locked->$field === null) {
                $locked->update([$field => now('UTC'), 'last_activity_at' => now('UTC')]);
                AuditLog::record($request->user(), $locked, [$field => null], $locked->only([$field]), action: 'lead.'.$event);
                $outbound->queueCustomerTemplate($locked, $event, "{$event}:{$locked->id}");
            }

            return $locked;
        }, 3);

        return $request->routeIs('api.*')
            ? response()->json(['data' => $updated->only(['id', 'advance_payment_received_at', 'order_confirmed_at'])])
            : redirect()->route('admin.leads.show', $lead)->with('success', 'Order status updated.');
    }
}
