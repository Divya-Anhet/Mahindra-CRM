<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerVisitRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\CustomerVisitResource;
use App\Models\Customer;
use App\Models\CustomerVisit;
use App\Services\CustomerVisits;
use App\Services\TargetRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    public function index(Request $request, TargetRules $rules): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
        ]);
        $radius = $rules->value('near_me_radius_km');
        $near = isset($filters['lat']);
        if ($near && $radius === null) {
            throw ValidationException::withMessages(['lat' => 'The "Near me" distance has not been set yet.']);
        }

        $customers = Customer::query()
            ->select('customers.*')
            ->with(['stand:id,name,lat,lng', 'currentAllocation'])
            ->withMax(['visits as last_visit_at' => fn ($query) => $query->visibleTo($request->user())], 'visited_at')
            ->whereNull('customers.anonymized_at')
            ->visibleTo($request->user())
            ->search($filters['search'] ?? null)
            ->when(isset($filters['from']) || isset($filters['to']), fn ($query) => $query->whereHas('allocations', fn ($allocation) => $allocation
                ->whereNull('ended_at')
                ->when(isset($filters['from']), fn ($q) => $q->where('allocated_for', '>=', $filters['from']))
                ->when(isset($filters['to']), fn ($q) => $q->where('allocated_for', '<=', $filters['to']))))
            ->when($near, function ($query) use ($filters, $radius): void {
                // A customer without coordinates uses the position of their auto stand.
                $distance = 'ST_Distance_Sphere(POINT(COALESCE(customers.lng, nearby_stands.lng), COALESCE(customers.lat, nearby_stands.lat)), POINT(?, ?))';
                $point = [(float) $filters['lng'], (float) $filters['lat']];
                $query->leftJoin('auto_stands as nearby_stands', 'nearby_stands.id', '=', 'customers.stand_id')
                    ->selectRaw("{$distance} as distance_metres", $point)
                    ->whereRaw("{$distance} <= ?", [...$point, (float) $radius * 1000])
                    ->orderBy('distance_metres');
            })
            ->orderBy('customers.name')->orderBy('customers.id')
            ->paginate(20)->withQueryString();

        return CustomerResource::collection($customers)->additional(['near_me_radius_km' => $radius === null ? null : (float) $radius]);
    }

    public function show(Request $request, int $customer): CustomerResource
    {
        $record = $this->find($request, $customer)
            ->load(['stand:id,name,lat,lng', 'currentAllocation'])
            ->loadMax(['visits as last_visit_at' => fn ($query) => $query->visibleTo($request->user())], 'visited_at');
        $record->setRelation('visits', $record->visits()->visibleTo($request->user())->with('salesperson:id,name')
            ->latest('visited_at')->latest('id')->limit(20)->get());

        return new CustomerResource($record);
    }

    public function storeVisit(CustomerVisitRequest $request, int $customer, CustomerVisits $visits): JsonResponse
    {
        $visit = $visits->record($this->find($request, $customer), $request->user(), $request->validated());

        return (new CustomerVisitResource($visit->load(['customer:id,name', 'salesperson:id,name'])))
            ->response()->setStatusCode($visit->wasRecentlyCreated ? 201 : 200);
    }

    public function visits(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $day = fn (string $date): CarbonImmutable => CarbonImmutable::createFromFormat('!Y-m-d', $date, (string) config('udo.display_timezone', 'Asia/Kolkata'));

        return CustomerVisitResource::collection(CustomerVisit::with(['customer:id,name', 'salesperson:id,name'])
            ->visibleTo($request->user())
            ->when(isset($filters['from']), fn ($query) => $query->where('visited_at', '>=', $day($filters['from'])->utc()))
            ->when(isset($filters['to']), fn ($query) => $query->where('visited_at', '<', $day($filters['to'])->addDay()->utc()))
            ->latest('visited_at')->latest('id')->paginate(20)->withQueryString());
    }

    private function find(Request $request, int $id): Customer
    {
        return Customer::visibleTo($request->user())->whereNull('anonymized_at')->findOrFail($id);
    }
}
