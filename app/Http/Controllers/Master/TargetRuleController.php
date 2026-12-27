<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Http\Controllers\Controller;
use App\Http\Requests\TargetRuleRequest;
use App\Models\AuditLog;
use App\Models\Showroom;
use App\Models\TargetRule;
use App\Models\User;
use App\Services\TargetRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TargetRuleController extends Controller
{
    public function show(Request $request, TargetRules $rules): View|JsonResponse
    {
        $request->validate(['salesperson_id' => ['nullable', 'integer', 'min:1']]);
        $actor = $request->user();
        $salespeople = User::where('role', StaffRole::Salesperson)
            ->when($actor->role === StaffRole::Manager, fn ($query) => $query->where('manager_id', $actor->id))
            ->orderBy('name');
        $salesperson = $request->filled('salesperson_id')
            ? (clone $salespeople)->findOrFail($request->integer('salesperson_id'))
            : null;
        $groups = $this->groups($rules, $salesperson);

        if ($request->routeIs('api.*')) {
            return response()->json(['data' => $this->payload($groups, $salesperson)]);
        }

        $teamSalespeople = User::where('role', StaffRole::Salesperson)
            ->where('active', true)
            ->when($actor->role === StaffRole::Manager, fn ($query) => $query->where('manager_id', $actor->id));

        $geofenceReadiness = $salesperson === null ? [
            'attendance_radius_metres' => $rules->value('attendance_radius_metres'),
            'active_showrooms' => Showroom::where('active', true)->count(),
            'showrooms_with_coords' => Showroom::where('active', true)->whereNotNull('lat')->whereNotNull('lng')->count(),
            'active_salespeople' => (clone $teamSalespeople)->count(),
            'salespeople_ready' => (clone $teamSalespeople)
                ->whereHas('showroom', fn ($query) => $query->where('active', true)->whereNotNull('lat')->whereNotNull('lng'))
                ->count(),
            'team_scoped' => $actor->role === StaffRole::Manager,
        ] : null;

        return view('master.settings.targets', [
            'groups' => $groups,
            'salesperson' => $salesperson,
            'salespeople' => $salespeople->where('active', true)->get(['id', 'name']),
            'geofenceReadiness' => $geofenceReadiness,
            'history' => AuditLog::with('actor:id,name')
                ->where('record_type', 'target_rules')
                ->whereIn('record_id', TargetRule::where('scope_id', $salesperson?->id ?? TargetRule::EVERYONE)->select('id'))
                ->latest('id')->paginate(15)->withQueryString(),
        ]);
    }

    public function update(TargetRuleRequest $request, TargetRuleGroup $group, TargetRules $rules): RedirectResponse|JsonResponse
    {
        $salesperson = $request->salesperson();
        $changed = $rules->save($group, $request->validated(), $request->startsOn(), $salesperson, $request->user());

        if ($request->routeIs('api.*')) {
            return response()->json(['data' => $this->payload($this->groups($rules, $salesperson), $salesperson)]);
        }

        return redirect()
            ->route('admin.settings.targets.show', array_filter(['salesperson_id' => $salesperson?->id]))
            ->with('success', $changed === 0 ? 'No values changed.' : $group->title().' saved.');
    }

    /**
     * @return array<int, array{group: TargetRuleGroup, earliest: CarbonImmutable, fields: array<string, array<string, mixed>>}>
     */
    private function groups(TargetRules $rules, ?User $salesperson): array
    {
        $scopeId = $salesperson?->id ?? TargetRule::EVERYONE;
        $groups = [];
        foreach (TargetRuleGroup::cases() as $group) {
            if ($salesperson !== null && ! $group->allowsOverrides()) {
                continue;
            }
            $earliest = $rules->earliestStart($group, $salesperson);
            $fields = [];
            foreach ($group->fields() as $key => $field) {
                $fields[$key] = [
                    ...$field,
                    'value' => $rules->value($key, $salesperson?->id),
                    'overridden' => $salesperson !== null && $rules->saved($key, $scopeId) !== null,
                    'form_value' => $rules->saved($key, $scopeId, $earliest),
                    'scheduled' => $rules->scheduled($key, $scopeId),
                ];
            }
            $groups[] = compact('group', 'earliest', 'fields');
        }

        return $groups;
    }

    private function payload(array $groups, ?User $salesperson): array
    {
        return [
            'salesperson_id' => $salesperson?->id,
            'groups' => collect($groups)->mapWithKeys(fn (array $entry): array => [$entry['group']->value => [
                'title' => $entry['group']->title(),
                'earliest_start' => $entry['earliest']->toDateString(),
                'values' => collect($entry['fields'])->map(fn (array $field): array => [
                    'value' => $field['value'],
                    'overridden' => $field['overridden'],
                    'scheduled' => $field['scheduled']->map(fn (TargetRule $rule): array => [
                        'starts_on' => $rule->effective_from->toDateString(),
                        'value' => $rule->value,
                    ])->all(),
                ])->all(),
            ]])->all(),
        ];
    }
}
