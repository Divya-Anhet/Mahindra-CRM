<?php

namespace App\Http\Resources;

use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerVisitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'customer' => $this->whenLoaded('customer', fn (): array => ['id' => $this->customer->id, 'name' => $this->customer->name]),
            'salesperson' => $this->whenLoaded('salesperson', fn (): array => ['id' => $this->salesperson->id, 'name' => $this->salesperson->name]),
            'visited_at' => $this->visited_at->toIso8601String(),
            'visited_at_ist' => DisplayTime::format($this->visited_at),
            'lat' => $this->lat,
            'lng' => $this->lng,
            'notes' => $this->notes,
        ];
    }
}
