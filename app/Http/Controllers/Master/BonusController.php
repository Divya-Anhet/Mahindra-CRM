<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\BonusDecisionRequest;
use App\Models\Bonus;
use App\Services\BonusService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BonusController extends Controller
{
    public function index(Request $request, BonusService $bonuses)
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(BonusService::STATUSES)]]);

        return response()->json($bonuses->paginate($filters['status'] ?? null));
    }

    public function update(BonusDecisionRequest $request, Bonus $bonus, BonusService $bonuses)
    {
        $data = $request->validated();
        $saved = $bonuses->decide($bonus, $data['status'], $request->user(), $data['notes'] ?? null, $data['payment_ref'] ?? null);

        return $request->routeIs('api.*')
            ? response()->json(['data' => $saved])
            : redirect()->to(route('admin.referrals.tree').'#bonus-approvals')->with('success', 'Bonus status updated.');
    }

    public function reverse(Request $request, Bonus $bonus, BonusService $bonuses)
    {
        $fields = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'payment_ref' => ['required', 'string', 'max:120'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $reversal = $bonuses->recordReversal($bonus, $request->user(), (string) $fields['amount'], $fields['payment_ref'], $fields['reason']);

        return $request->routeIs('api.*')
            ? response()->json(['data' => $reversal])
            : redirect()->to(route('admin.referrals.tree').'#bonus-approvals')->with('success', 'Payment reversal recorded.');
    }
}
