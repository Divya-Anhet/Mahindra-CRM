<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\TravelClaim;
use App\Services\TravelClaims;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TravelClaimController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(array_keys(TravelClaim::STATUSES))]]);
        $status = $filters['status'] ?? null;

        return view('master.field-work.claims', [
            'status' => $status,
            'claims' => TravelClaim::visibleTo($request->user())
                ->with(['salesperson:id,name,manager_id', 'salesperson.manager:id,name,active', 'decidedBy:id,name', 'activity.customer:id,name'])
                ->when($status !== null, fn ($query) => $query->where('status', $status))
                ->latest('trip_date')->latest('id')->paginate(25)->withQueryString(),
        ]);
    }

    public function update(Request $request, int $claim, TravelClaims $claims): RedirectResponse
    {
        $record = TravelClaim::visibleTo($request->user())->findOrFail($claim);
        $input = $request->validate([
            'decision' => ['required', Rule::in(['accept', 'reject'])],
            'reason' => ['required', 'string', 'max:500', 'regex:/\S/'],
        ], [
            'reason.required' => 'Give a reason for your decision.',
            'reason.regex' => 'Give a reason for your decision.',
        ]);
        $decided = $claims->decide($record, $request->user(), $input['decision'] === 'accept', $input['reason']);

        return back()->with('success', 'Travel claim '.$decided->status.'.');
    }

    public function proof(Request $request, int $claim, string $proof): StreamedResponse
    {
        $path = TravelClaim::visibleTo($request->user())->findOrFail($claim)->proofs[$proof] ?? null;
        abort_if($path === null || ! Storage::disk(TravelClaims::DISK)->exists($path), 404);

        return Storage::disk(TravelClaims::DISK)->response($path, basename($path), ['X-Content-Type-Options' => 'nosniff']);
    }
}
