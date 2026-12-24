<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerAllocation;
use App\Models\Lead;
use App\Models\User;
use App\Models\WorkActivity;
use Illuminate\Support\Facades\DB;

/**
 * Keeps one customer record per mobile number, shared by enquiries and imported customers.
 */
class CustomerRecords
{
    public function linkLead(Lead $lead): void
    {
        if ($lead->wa_number === null || $lead->anonymized_at !== null) {
            return;
        }

        DB::transaction(function () use ($lead): void {
            Customer::firstOrCreate(['mobile' => $lead->wa_number], ['name' => $lead->name, 'source' => 'enquiry']);
            $customer = Customer::where('mobile', $lead->wa_number)->lockForUpdate()->firstOrFail();
            $needsSalesperson = $customer->salesperson_id === null && $lead->salesperson_id !== null;
            $customer->fill([
                'lead_id' => $lead->id,
                'stand_id' => $customer->stand_id ?? $lead->stand_id,
                'salesperson_id' => $customer->salesperson_id ?? $lead->salesperson_id,
                'address' => $customer->address ?? ($lead->location_description === null ? null : mb_substr($lead->location_description, 0, 500)),
                'lat' => $customer->lat ?? $lead->latitude,
                'lng' => $customer->lng ?? $lead->longitude,
            ])->save();

            // A new enquiry is never refused by the allocation limit.
            if ($needsSalesperson) {
                $customer->allocations()->create([
                    'salesperson_id' => $lead->salesperson_id,
                    'allocated_for' => now((string) config('udo.display_timezone', 'Asia/Kolkata'))->toDateString(),
                    'source' => CustomerAllocation::ENQUIRY,
                ]);
            }
        }, 3);
    }

    public function syncLeadChanges(Lead $lead): void
    {
        $changes = array_intersect_key($lead->getChanges(), array_flip(['name', 'stand_id']));
        if ($changes !== []) {
            Customer::where('lead_id', $lead->id)->update($changes);
        }
    }

    /**
     * @param  array{address?: string|null, stand_id?: int|null, lat?: float|null, lng?: float|null}  $input
     */
    public function updateDetails(Customer $customer, array $input, User $actor): void
    {
        DB::transaction(function () use ($customer, $input, $actor): void {
            $locked = Customer::lockForUpdate()->findOrFail($customer->id);
            abort_if($locked->anonymized_at !== null, 409);
            $before = $locked->only(['stand_id']);
            $locked->fill(array_intersect_key($input, array_flip(['address', 'stand_id', 'lat', 'lng'])));
            if ($locked->isDirty()) {
                $changed = array_keys($locked->getDirty());
                $locked->save();
                AuditLog::record($actor, $locked, $before, [...$locked->only(['stand_id']), 'changed_fields' => $changed], action: 'customer.updated');
            }
        }, 3);
    }

    public function anonymize(Lead $lead): void
    {
        $customer = Customer::where('lead_id', $lead->id)->lockForUpdate()->first();
        if ($customer === null) {
            return;
        }
        $customer->update([
            'name' => 'Anonymized driver', 'mobile' => null, 'address' => null,
            'lat' => null, 'lng' => null, 'anonymized_at' => now('UTC'),
        ]);
        $customer->visits()->update(['notes' => null, 'lat' => null, 'lng' => null]);
        WorkActivity::where('customer_id', $customer->id)->update(['notes' => null, 'lat' => null, 'lng' => null]);
    }
}
