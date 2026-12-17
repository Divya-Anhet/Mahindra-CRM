<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\User;
use App\Services\ConsentWithdrawalService;
use App\Services\TestDriveFeedback;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminLeadController extends Controller
{
    public function show(Request $request, Lead $lead, TestDriveFeedback $feedback): View
    {
        $user = $request->user();
        if ($user->role === StaffRole::ShowroomStaff) {
            $belongsToShowroom = $lead->testDrives()->where('showroom_id', $user->showroom_id)->exists();
            abort_if(! $belongsToShowroom, 404);
        } elseif ($user->role === StaffRole::Manager) {
            abort_unless($lead->salesperson?->manager_id === $user->id, 404);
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
            'followUpTasks' => fn ($query) => $query->orderBy('due_at')->orderBy('id'),
            'followUpTasks.salesperson:id,name',
            'followUpTasks.manager:id,name',
            'whatsappFollowUpTasks' => fn ($query) => $query->whereDoesntHave('followUpTask')->orderByDesc('id'),
            'whatsappFollowUpTasks.assignedStaff:id,name',
            'purchase.verifiedBy:id,name',
            'statusHistory.actor:id,name',
        ]);

        $taskManagers = $user->role === StaffRole::Manager
            ? User::whereKey($user->id)->get(['id', 'name'])
            : ($user->can('view-all-leads-reports')
                ? User::whereIn('role', [StaffRole::Admin, StaffRole::Manager])->where('active', true)->orderBy('name')->get(['id', 'name'])
                : collect());

        $plate = $lead->driver_vehicle_details['registration_number'] ?? null;
        $plateMatches = $user->can('view-team-leads-reports') && filled($plate)
            ? Lead::where('id', '!=', $lead->id)->whereNull('anonymized_at')
                ->where('driver_vehicle_details->registration_number', $plate)
                ->when($user->role === StaffRole::Manager, fn ($query) => $query->whereIn('salesperson_id', $user->teamMembers()->pluck('id')->all() ?: [-1]))
                ->orderByDesc('id')->limit(10)->get(['id', 'name'])
            : collect();

        $feedbackByDrive = $feedback->forDrives($lead->testDrives);

        return view('master.leads.show', compact('lead', 'taskManagers', 'plateMatches', 'feedbackByDrive'));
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
