<?php

namespace App\Http\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AutoStandResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $lastVisitAt = $this->last_visit_at !== null
            ? CarbonImmutable::parse($this->last_visit_at, 'UTC')->toIso8601String()
            : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'locality' => $this->locality,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'auto_count' => $this->auto_count,
            'customer_count' => $this->customerCount(),
            'notes' => $this->notes,
            'active' => $this->active,
            'category' => $this->category($request->attributes->get('standThresholds')),
            'last_visit_at' => $lastVisitAt,
        ];
    }
}
