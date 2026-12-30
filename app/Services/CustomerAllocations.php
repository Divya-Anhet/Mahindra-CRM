<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerAllocation;
use App\Models\Lead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerAllocations
{
    public function __construct(
        private readonly TargetRules $rules,
        private readonly FollowUpTasks $followUpTasks,
    ) {}

    /**
     * Atomically claim and allocate the next N unallocated customers matching a filtered query,
     * preserving the leads -> customers lock order and preventing concurrent admins from stealing
     * rows already allocated by another request.
     *
     * @return array{allocated: int, unchanged: int, total: int, limit: int|null, warning: string|null}
     */
    public function allocateNextUnallocated(Builder $baseQuery, int $count, User $salesperson, CarbonImmutable $date, User $actor): array
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $result = DB::transaction(function () use ($baseQuery, $count, $salesperson, $date, $actor): ?array {
                $locked = User::lockForUpdate()->findOrFail($salesperson->id);
                if (! $locked->active || $locked->role !== StaffRole::Salesperson) {
                    throw ValidationException::withMessages(['salesperson_id' => 'Select an active salesperson.']);
                }

                $candidates = (clone $baseQuery)->whereNull('salesperson_id')
                    ->orderBy('name')->orderBy('id')->limit($count)->get(['id', 'lead_id']);
                if ($candidates->isEmpty()) {
                    throw ValidationException::withMessages(['next_count' => 'No unallocated customers match these filters.']);
                }

                $candidateIds = $candidates->pluck('id')->all();
                $linkedLeadIds = $candidates->pluck('lead_id', 'id');

                // Match the callback lock order: lead, then customer, then task.
                $leads = Lead::whereIn('id', $linkedLeadIds->filter()->unique()->values())
                    ->whereNull('anonymized_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $customers = Customer::whereIn('id', $candidateIds)
                    ->whereNull('anonymized_at')
                    ->whereNull('salesperson_id')
                    ->orderBy('id')->lockForUpdate()->get();

                if ($customers->count() !== count($candidateIds)
                    || $customers->contains(fn (Customer $customer): bool => $customer->lead_id !== $linkedLeadIds->get($customer->id))) {
                    return null;
                }

                return $this->commitAllocation($customers, $leads, $locked, $date, $actor);
            }, 3);

            if ($result !== null) {
                return $result;
            }
        }

        throw ValidationException::withMessages(['next_count' => 'Customer allocations changed concurrently. Refresh the list and try again.']);
    }

    /**
     * Allocate customers to a salesperson for a business date, or move them from someone else.
     *
     * @param  array<int, int>  $customerIds
     * @return array{allocated: int, unchanged: int, total: int, limit: int|null, warning: string|null}
     */
    public function allocate(array $customerIds, User $salesperson, CarbonImmutable $date, User $actor): array
    {
        return DB::transaction(function () use ($customerIds, $salesperson, $date, $actor): array {
            // One allocation at a time per salesperson, so two admins cannot pass a blocking limit together.
            $locked = User::lockForUpdate()->findOrFail($salesperson->id);
            if (! $locked->active || $locked->role !== StaffRole::Salesperson) {
                throw ValidationException::withMessages(['salesperson_id' => 'Select an active salesperson.']);
            }

            // Match the callback lock order: lead, then customer, then task.
            $customerQuery = Customer::whereIn('id', $customerIds)->whereNull('anonymized_at');
            $linkedLeadIds = (clone $customerQuery)->pluck('lead_id', 'id');
            $leads = Lead::whereIn('id', $linkedLeadIds->filter()->unique()->values())
                ->whereNull('anonymized_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $customers = $customerQuery->orderBy('id')->lockForUpdate()->get();
            if ($customers->count() !== count(array_unique($customerIds))) {
                throw ValidationException::withMessages(['customer_ids' => 'One or more customers are no longer available. Refresh the list and try again.']);
            }
            if ($customers->contains(fn (Customer $customer): bool => $customer->lead_id !== $linkedLeadIds->get($customer->id))) {
                throw ValidationException::withMessages(['customer_ids' => 'Customer records changed. Refresh the list and try again.']);
            }

            return $this->commitAllocation($customers, $leads, $locked, $date, $actor);
        }, 3);
    }

    /**
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<int, Lead>  $leads
     * @return array{allocated: int, unchanged: int, total: int, limit: int|null, warning: string|null}
     */
    private function commitAllocation($customers, $leads, User $locked, CarbonImmutable $date, User $actor): array
    {

        $current = CustomerAllocation::whereIn('customer_id', $customers->modelKeys())->whereNull('ended_at')->lockForUpdate()->get()->keyBy('customer_id');
        $changing = $customers->reject(fn (Customer $customer): bool => $customer->salesperson_id === $locked->id
            && $current->get($customer->id)?->allocated_for->toDateString() === $date->toDateString()
            && $current->get($customer->id)?->source === CustomerAllocation::ALLOCATED);

        $limit = $this->rules->value('monthly_allocation_limit', $locked->id, $date->startOfMonth());
        $total = $this->monthTotal($locked->id, $date, $changing->modelKeys()) + $changing->count();
        $warning = null;
        if ($limit !== null && $total > $limit && $changing->isNotEmpty()) {
            $message = "{$locked->name} would have {$total} customers for {$date->format('F Y')}. The limit is {$limit}.";
            if ($this->rules->value('allocation_limit_action', $locked->id, $date->startOfMonth()) === 'block') {
                throw ValidationException::withMessages(['customer_ids' => $message.' Nothing was allocated.']);
            }
            $warning = "{$locked->name} now has {$total} customers for {$date->format('F Y')}. The limit is {$limit}.";
        }

        foreach ($changing as $customer) {
            $previous = $current->get($customer->id);
            // A repeat allocation to the same person leaves the earlier month's count intact.
            $previous?->update(['ended_at' => $previous->salesperson_id === $locked->id && $date->isFuture() ? $date->startOfDay()->utc() : now('UTC')]);
            $customer->allocations()->create([
                'salesperson_id' => $locked->id,
                'allocated_for' => $date->toDateString(),
                'source' => CustomerAllocation::ALLOCATED,
                'allocated_by' => $actor->id,
            ]);
            $before = ['salesperson_id' => $customer->salesperson_id, 'allocated_for' => $previous?->allocated_for->toDateString()];
            $customer->update(['salesperson_id' => $locked->id]);
            AuditLog::record($actor, $customer, $before, ['salesperson_id' => $locked->id, 'allocated_for' => $date->toDateString()], action: 'customer.allocated');

            if ($customer->lead_id !== null) {
                $lead = $leads->get($customer->lead_id);
                if ($lead !== null) {
                    if ($lead->salesperson_id !== $locked->id) {
                        $leadBefore = ['salesperson_id' => $lead->salesperson_id];
                        $lead->update(['salesperson_id' => $locked->id]);
                        AuditLog::record($actor, $lead, $leadBefore, [
                            'salesperson_id' => $locked->id,
                            'customer_id' => $customer->id,
                        ], action: 'lead.reallocated');
                    }
                    $this->followUpTasks->reassignOpenCustomerRequests($lead, $locked, $actor);
                }
            }
        }

        return [
            'allocated' => $changing->count(),
            'unchanged' => $customers->count() - $changing->count(),
            'total' => $total,
            'limit' => $limit,
            'warning' => $warning,
        ];
    }

    /**
     * @param  array<int, int>  $exceptCustomerIds
     */
    public function monthTotal(int $salespersonId, CarbonImmutable $date, array $exceptCustomerIds = []): int
    {
        $month = $date->startOfMonth();

        return CustomerAllocation::where('salesperson_id', $salespersonId)
            ->heldFor($month, $month->endOfMonth(), $this->rules->value('allocation_counts_own_enquiries', $salespersonId, $month) === true)
            ->whereNotIn('customer_id', $exceptCustomerIds)
            ->distinct()->count('customer_id');
    }
}
