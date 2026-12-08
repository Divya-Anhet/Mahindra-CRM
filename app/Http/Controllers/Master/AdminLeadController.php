<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Services\ConsentWithdrawalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminLeadController extends Controller
{
    public function show(Request $request, Lead $lead): View
    {
        $user = $request->user();
        if ($user->role === StaffRole::ShowroomStaff) {
            $belongsToShowroom = $lead->testDrives()->where('showroom_id', $user->showroom_id)->exists();
            abort_if(! $belongsToShowroom, 404);
        }

        $lead->load([
            'stand:id,name,locality',
            'salesperson:id,name',
            'referrer:id,name',
            'model:id,code,display_name',
            'consents',
            'testDrives' => fn ($query) => $query
                ->when($user->role === StaffRole::ShowroomStaff, fn ($drives) => $drives->where('showroom_id', $user->showroom_id))
                ->latest('booked_at')->orderByDesc('id'),
            'testDrives.showroom:id,name,address',
            'testDrives.assignedStaff:id,name',
            'testDrives.recordedBy:id,name',
            'messageLogs' => fn ($query) => $query->orderByDesc('id'),
            'purchase.verifiedBy:id,name',
            'statusHistory.actor:id,name',
        ]);

        return view('master.leads.show', compact('lead'));
    }

    public function withdrawConsent(Request $request, Lead $lead, ConsentWithdrawalService $withdrawals): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:150'],
        ]);

        $withdrawals->withdraw($lead, $validated['reason'], $request->user());

        return redirect()->route('admin.leads.show', $lead)->with('success', 'Consent withdrawn and number suppressed.');
    }
}
