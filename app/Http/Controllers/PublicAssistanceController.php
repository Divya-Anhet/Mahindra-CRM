<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Http\Requests\PublicSalesEnquiryRequest;
use App\Models\User;
use App\Services\LeadCaptureService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PublicAssistanceController extends Controller
{
    public function show(): View
    {
        $canRequestSales = $this->salesAssignee() !== null;
        abort_unless($canRequestSales || config('udo.sales_contact') || config('udo.service_contact'), 404);

        return view('public.assistance', [
            'canRequestSales' => $canRequestSales,
            'submissionKey' => (string) Str::uuid(),
        ]);
    }

    public function store(PublicSalesEnquiryRequest $request, LeadCaptureService $capture): RedirectResponse
    {
        $assignee = $this->salesAssignee();
        abort_if($assignee === null, 503, 'Sales enquiries are temporarily unavailable.');

        try {
            $capture->captureWebsiteEnquiry($assignee, $request->validated());
        } catch (ConflictHttpException) {
            // Use the same confirmation for an existing or suppressed number.
        }

        return redirect()->route('public.assistance')->with('sales_enquiry_received', true);
    }

    private function salesAssignee(): ?User
    {
        $id = filter_var(config('udo.website_sales_assignee_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || blank(config('udo.website_sales_notice'))) {
            return null;
        }

        return User::where('role', StaffRole::Salesperson)->where('active', true)->find($id);
    }
}
