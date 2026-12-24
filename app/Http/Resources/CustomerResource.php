<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'mobile' => $this->visibleMobile($request->user()),
            'address' => $this->address,
            'lat' => $this->lat ?? $this->stand?->lat,
            'lng' => $this->lng ?? $this->stand?->lng,
            'stand' => $this->stand === null ? null : ['id' => $this->stand->id, 'name' => $this->stand->name],
            'lead_id' => $this->lead_id,
            'salesperson_id' => $this->salesperson_id,
            'allocated_for' => $this->whenLoaded('currentAllocation', fn (): ?string => $this->currentAllocation?->allocated_for->toDateString()),
            'last_visit_at' => $this->last_visit_at?->toIso8601String(),
            'distance_km' => $this->distance_metres === null ? null : round($this->distance_metres / 1000, 2),
            'visits' => CustomerVisitResource::collection($this->whenLoaded('visits')),
        ];
    }
}
