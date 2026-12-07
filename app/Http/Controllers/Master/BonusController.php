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
    private const STATUSES = ['pending', 'approved', 'on_hold', 'rejected', 'paid'];

    public function index(Request $request)
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(self::STATUSES)]]);
        $bonuses = Bonus::with(['referrer:id,name', 'referral.referred:id,name', 'adjustments'])
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->latest('id')->paginate(25)->withQueryString();

        return $request->routeIs('api.*')
            ? response()->json($bonuses)
            : view('master.bonuses.index', [
                'bonuses' => $bonuses,
                'statuses' => self::STATUSES,
                'unconfigured' => Bonus::whereNull('amount')->whereIn('status', ['pending', 'on_hold'])->exists(),
            ]);
    }

    public function update(BonusDecisionRequest $request, Bonus $bonus, BonusService $bonuses)
    {
        $data = $request->validated();
        $saved = $bonuses->decide($bonus, $data['status'], $request->user(), $data['notes'] ?? null, $data['payment_ref'] ?? null);

        return $request->routeIs('api.*')
            ? response()->json(['data' => $saved])
            : redirect()->route('admin.bonuses.index')->with('success', 'Bonus status updated.');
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
            : redirect()->route('admin.bonuses.index')->with('success', 'Payment reversal recorded.');
    }
}
