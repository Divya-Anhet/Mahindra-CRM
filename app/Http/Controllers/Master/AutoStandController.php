<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\AutoStandRequest;
use App\Http\Resources\AutoStandResource;
use App\Models\AutoStand;
use App\Models\StandThreshold;
use App\Services\MasterData;
use App\Services\TargetRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AutoStandController extends Controller
{
    public function index(Request $request)
    {
        $allowedCategories = config('udo.warm_category_enabled')
            ? ['weak', 'warm', 'hot']
            : ['weak', 'hot'];

        $filters = $request->validate([
            'query' => ['nullable', 'string', 'max:150'],
            'search' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', Rule::in($allowedCategories)],
        ]);

        $thresholds = $this->thresholds();
        $search = $filters['query'] ?? $filters['search'] ?? null;
        $category = $filters['category'] ?? null;

        $stands = AutoStand::query()
            ->when($request->routeIs('api.v1.stands.*'), fn (Builder $query) => $query->where('active', true))
            ->withMax('visits as last_visit_at', 'started_at')
            ->withCount('customers')
            ->when(! $request->routeIs('api.v1.stands.*'), fn (Builder $query) => $query->withCount('leads'))
            ->when($search !== null && $search !== '', function (Builder $query) use ($search) {
                $query->where(fn (Builder $bySearch) => $bySearch->whereLike('name', '%'.$search.'%')
                    ->orWhereLike('locality', '%'.$search.'%'));
            })
            ->when($category !== null, fn (Builder $query) => $query->inCategory($category, $thresholds))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(20)
            ->appends(array_filter(
                ['query' => $search, 'category' => $category],
                fn (?string $value): bool => $value !== null && $value !== '',
            ));

        return $request->routeIs('api.*')
            ? AutoStandResource::collection($stands)
            : view('master.stands.index', compact('stands', 'thresholds', 'search', 'category'));
    }

    public function show(Request $request, AutoStand $stand): AutoStandResource
    {
        abort_if($request->routeIs('api.v1.stands.*') && ! $stand->active, 404);

        $this->thresholds();
        $stand->loadMax('visits as last_visit_at', 'started_at');

        return new AutoStandResource($stand);
    }

    public function create(TargetRules $rules): View
    {
        return $this->edit(new AutoStand(['active' => true]), $rules);
    }

    public function edit(AutoStand $stand, TargetRules $rules): View
    {
        $nearMeRadiusKm = $rules->value('near_me_radius_km');

        return view('master.stands.form', compact('stand', 'nearMeRadiusKm'));
    }

    public function store(AutoStandRequest $request, MasterData $masterData)
    {
        $stand = $masterData->save(new AutoStand, $request->validated(), $request->user());
        $this->thresholds();

        return $request->routeIs('api.*')
            ? (new AutoStandResource($stand))->response()->setStatusCode(201)
            : redirect()->route('admin.stands.index')->with('success', 'Auto stand created.');
    }

    public function update(AutoStandRequest $request, AutoStand $stand, MasterData $masterData)
    {
        $stand = $masterData->save($stand, $request->validated(), $request->user());
        $this->thresholds();

        return $request->routeIs('api.*')
            ? new AutoStandResource($stand)
            : redirect()->route('admin.stands.index')->with('success', 'Auto stand updated.');
    }

    private function thresholds(): ?StandThreshold
    {
        $thresholds = StandThreshold::find(StandThreshold::ID);
        request()->attributes->set('standThresholds', $thresholds);

        return $thresholds;
    }
}
