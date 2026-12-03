<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AutoStandResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'locality' => $this->locality,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'auto_count' => $this->auto_count,
            'notes' => $this->notes,
            'active' => $this->active,
            'category' => $this->category($request->attributes->get('standThresholds')),
        ];
    }
}
