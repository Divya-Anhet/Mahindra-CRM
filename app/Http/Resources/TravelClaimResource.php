<?php

namespace App\Http\Resources;

use App\Models\TravelClaim;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TravelClaimResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'work_activity_id' => $this->work_activity_id,
            'trip_date' => $this->trip_date->toDateString(),
            'vehicle_type' => $this->vehicle_type,
            'km_method' => $this->km_method,
            'kilometres' => (float) $this->kilometres,
            'rate_per_km' => $this->rate_per_km,
            'calculated_amount' => $this->calculated_amount,
            'amount' => $this->amount,
            'status' => $this->status,
            'status_label' => TravelClaim::STATUSES[$this->status],
            'decision_reason' => $this->decision_reason,
        ];
    }
}
