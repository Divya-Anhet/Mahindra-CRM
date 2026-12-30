<?php

namespace App\Http\Controllers\Master;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerAllocationRequest;
use App\Models\AutoStand;
use App\Models\Customer;
use App\Models\CustomerVisit;
use App\Models\User;
use App\Services\CustomerAllocations;
use App\Services\CustomerRecords;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $this->filters($request);

        return view('master.customers.index', [
            'customers' => $this->filtered($request->user(), $filters)
                ->with(['stand:id,name', 'salesperson:id,name', 'currentAllocation'])
                ->withMax(['visits as last_visit_at' => fn (Builder $query) => $query->visibleTo($request->user())], 'visited_at')
                ->orderBy('name')->orderBy('id')->paginate(50)->withQueryString(),
            'filters' => $filters,
            'salespeople' => $this->salespeople($request->user()),
            'stands' => AutoStand::where('active', true)->orderBy('name')->get(['id', 'name']),
            'today' => CarbonImmutable::today((string) config('udo.display_timezone', 'Asia/Kolkata')),
        ]);
    }

    public function allocate(CustomerAllocationRequest $request, CustomerAllocations $allocations): RedirectResponse
    {
        $ids = array_map('intval', $request->validated('customer_ids') ?? []);
        if ($ids === []) {
            $ids = $this->filtered($request->user(), $this->filters($request))->whereNull('salesperson_id')
                ->orderBy('name')->orderBy('id')->limit((int) $request->validated('next_count'))->pluck('id')->all();
        }
        if ($ids === []) {
            throw ValidationException::withMessages(['next_count' => 'No unallocated customers match these filters.']);
        }

        $salesperson = User::findOrFail($request->validated('to_salesperson_id'));
        $result = $allocations->allocate($ids, $salesperson, $request->allocatedFor(), $request->user());
        $message = "{$result['allocated']} ".str('customer')->plural($result['allocated'])." allocated to {$salesperson->name}.";

        return back()->with('success', trim($message.' '.$result['warning']));
    }

    public function show(Request $request, int $customer): View
    {
        $record = Customer::visibleTo($request->user())->findOrFail($customer);
        $record->load([
            'stand:id,name',
            'salesperson:id,name',
            'lead:id,name',
            'allocations' => fn ($query) => $query->visibleTo($request->user())->with('salesperson:id,name')->latest('id'),
        ]);

        return view('master.customers.show', [
            'customer' => $record,
            'visits' => $record->visits()->visibleTo($request->user())->with('salesperson:id,name')->latest('visited_at')->latest('id')->paginate(20),
            'stands' => AutoStand::where('active', true)->orWhere('id', $record->stand_id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request, Customer $customer, CustomerRecords $records): RedirectResponse
    {
        $records->updateDetails($customer, $request->validate([
            'address' => ['nullable', 'string', 'max:500'],
            'stand_id' => ['nullable', 'integer', 'exists:auto_stands,id'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
        ]), $request->user());

        return redirect()->route('admin.customers.show', $customer)->with('success', 'Customer details updated.');
    }

    public function visits(Request $request): View
    {
        $filters = $request->validate([
            'salesperson_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $day = fn (string $date): CarbonImmutable => CarbonImmutable::createFromFormat('!Y-m-d', $date, (string) config('udo.display_timezone', 'Asia/Kolkata'));

        return view('master.customers.visits', [
            'visits' => CustomerVisit::visibleTo($request->user())->with(['customer:id,name', 'salesperson:id,name'])
                ->when(isset($filters['salesperson_id']), fn ($query) => $query->where('salesperson_id', $filters['salesperson_id']))
                ->when(isset($filters['from']), fn ($query) => $query->where('visited_at', '>=', $day($filters['from'])->utc()))
                ->when(isset($filters['to']), fn ($query) => $query->where('visited_at', '<', $day($filters['to'])->addDay()->utc()))
                ->latest('visited_at')->latest('id')->paginate(50)->withQueryString(),
            'filters' => $filters,
            'salespeople' => $this->salespeople($request->user()),
        ]);
    }

    /**
     * @return array{search: string|null, stand_id: int|null, holder: string|null}
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'stand_id' => ['nullable', 'integer', 'min:1'],
            'holder' => ['nullable', 'regex:/\A(?:none|[1-9][0-9]{0,17})\z/'],
        ]);

        return [
            'search' => $validated['search'] ?? null,
            'stand_id' => isset($validated['stand_id']) ? (int) $validated['stand_id'] : null,
            'holder' => $validated['holder'] ?? null,
        ];
    }

    private function filtered(User $user, array $filters): Builder
    {
        return Customer::query()->visibleTo($user)->whereNull('anonymized_at')
            ->search($filters['search'])
            ->when($filters['stand_id'] !== null, fn (Builder $query) => $query->where('stand_id', $filters['stand_id']))
            ->when($filters['holder'] === 'none', fn (Builder $query) => $query->whereNull('salesperson_id'))
            ->when($filters['holder'] !== null && $filters['holder'] !== 'none', fn (Builder $query) => $query->where('salesperson_id', (int) $filters['holder']));
    }

    private function salespeople(User $user)
    {
        return User::where('role', StaffRole::Salesperson)->where('active', true)
            ->when($user->role === StaffRole::Manager, fn ($query) => $query->where('manager_id', $user->id))
            ->orderBy('name')->get(['id', 'name']);
    }
}
