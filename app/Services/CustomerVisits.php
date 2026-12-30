<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerVisit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerVisits
{
    public function __construct(private readonly FieldWork $fieldWork) {}

    /**
     * Record a visit once per submission key. The location belongs to the visit, not the customer.
     *
     * @param  array{submission_key: string, notes?: string|null, lat?: float|null, lng?: float|null, transport?: string|null, km_entered?: float|null}  $input
     */
    public function record(Customer $customer, User $actor, array $input): CustomerVisit
    {
        return DB::transaction(function () use ($customer, $actor, $input): CustomerVisit {
            $locked = Customer::lockForUpdate()->findOrFail($customer->id);
            $existing = CustomerVisit::where('submission_key', $input['submission_key'])->first();
            if ($existing !== null) {
                if ($existing->customer_id !== $locked->id || $existing->salesperson_id !== $actor->id) {
                    throw ValidationException::withMessages(['submission_key' => 'This submission key has already been used.']);
                }

                return $existing;
            }
            abort_if($locked->salesperson_id !== $actor->id || $locked->anonymized_at !== null, 404);

            $locationAllowed = app(TargetRules::class)->visitLocationEnabled();
            $visit = $locked->visits()->create([
                'salesperson_id' => $actor->id,
                'visited_at' => now('UTC'),
                'lat' => $locationAllowed ? ($input['lat'] ?? null) : null,
                'lng' => $locationAllowed ? ($input['lng'] ?? null) : null,
                'notes' => $input['notes'] ?? null,
                'submission_key' => $input['submission_key'],
            ]);
            $this->fieldWork->recordVisit($actor, $visit, $input);
            AuditLog::record($actor, $visit, null, [
                'customer_id' => $locked->id,
                'has_location' => $visit->lat !== null,
            ], action: 'customer.visited');

            return $visit;
        }, 3);
    }
}
