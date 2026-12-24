<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FieldCoverage;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FieldCoverageController extends Controller
{
    public function __invoke(Request $request, FieldCoverage $coverage): View|JsonResponse
    {
        $timezone = (string) config('udo.display_timezone', 'Asia/Kolkata');
        $today = CarbonImmutable::today($timezone);
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'salesperson_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $date = isset($filters['date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $filters['date'], $timezone) : $today;
        $salespeople = User::where('role', StaffRole::Salesperson)->where('active', true)
            ->when($request->user()->role === StaffRole::Manager, fn ($query) => $query->where('manager_id', $request->user()->id))
            ->orderBy('name')->get(['id', 'name']);
        $people = isset($filters['salesperson_id']) ? $salespeople->where('id', (int) $filters['salesperson_id'])->values() : $salespeople;
        $figures = $coverage->for($people, $date);

        if ($request->routeIs('api.*')) {
            return response()->json(['data' => $people->map(fn (User $person): array => [
                'salesperson' => ['id' => $person->id, 'name' => $person->name],
                'figures' => $figures[$person->id],
            ])->all(), 'date' => $date->toDateString()]);
        }

        // Overrides can add a figure for one person, so headings come from everyone in the list.
        $headings = collect($figures)->flatten(1)->pluck('label', 'key')->all();

        return view('master.reports.field_coverage', compact('people', 'salespeople', 'figures', 'headings', 'date', 'today', 'filters'));
    }
}
