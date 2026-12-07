<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Services\LeadDataRights;
use Illuminate\Http\Request;

class LeadDataRightsController extends Controller
{
    public function export(Request $request, Lead $lead, LeadDataRights $rights)
    {
        $details = $rights->export($lead, $request->user());

        return response()->json(['data' => $details], headers: [
            'Cache-Control' => 'no-store',
            'Content-Disposition' => 'attachment; filename="lead-data-'.$lead->id.'.json"',
        ]);
    }

    public function correct(Request $request, Lead $lead, LeadDataRights $rights)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150']]);
        $rights->correctName($lead, $request->user(), $data['name']);

        return redirect()->route('admin.leads.show', $lead)->with('success', 'Lead name corrected.');
    }

    public function anonymize(Request $request, Lead $lead, LeadDataRights $rights)
    {
        $request->validate(['confirmed' => ['required', 'accepted']]);
        $rights->anonymize($lead, $request->user());

        return redirect()->route('admin.leads.show', $lead)->with('success', 'Lead anonymized and further WhatsApp contact suppressed.');
    }
}
