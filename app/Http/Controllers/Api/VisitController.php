<?php

namespace App\Http\Controllers\Api;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreVisitRequest;
use App\Http\Requests\UpdateVisitRequest;
use App\Http\Resources\VisitResource;
use App\Models\AutoStand;
use App\Models\Visit;
use App\Services\VisitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class VisitController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $visits = Visit::query()
            ->with('stand:id,name,locality')
            ->withCount('leads')
            ->when($user->role !== StaffRole::Admin, fn ($query) => $query->where('salesperson_id', $user->id))
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->paginate(20);

        return VisitResource::collection($visits);
    }

    public function store(StoreVisitRequest $request, AutoStand $stand, VisitService $visits): JsonResponse
    {
        abort_if(! $stand->active, 404);

        $result = $visits->startOrGetOpen(
            $request->user(),
            $stand,
            $request->validated('notes'),
            $request->safe()->only(['observed_count', 'lat', 'lng']),
        );

        $visit = $result['visit']->load('stand:id,name,locality')->loadCount('leads');

        return (new VisitResource($visit))
            ->response()
            ->setStatusCode($result['created'] ? 201 : 200);
    }

    public function show(Request $request, Visit $visit): VisitResource
    {
        $this->authorizeVisitScope($request, $visit);

        $visit->load('stand:id,name,locality')->loadCount('leads');

        return new VisitResource($visit);
    }

    public function update(UpdateVisitRequest $request, Visit $visit, VisitService $visits): VisitResource
    {
        $this->authorizeVisitScope($request, $visit);

        $updated = $visits->update($visit, $request->validated(), $request->user());
        $updated->load('stand:id,name,locality')->loadCount('leads');

        return new VisitResource($updated);
    }

    private function authorizeVisitScope(Request $request, Visit $visit): void
    {
        $user = $request->user();

        abort_if($user->role !== StaffRole::Admin && $visit->salesperson_id !== $user->id, 404);
    }
}
