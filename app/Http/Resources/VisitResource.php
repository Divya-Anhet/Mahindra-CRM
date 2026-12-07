<?php

namespace App\Http\Resources;

use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VisitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $durationSeconds = $this->durationSeconds();

        return [
            'id' => $this->id,
            'salesperson_id' => $this->salesperson_id,
            'stand_id' => $this->stand_id,
            'stand' => $this->whenLoaded('stand', fn (): array => [
                'id' => $this->stand->id,
                'name' => $this->stand->name,
                'locality' => $this->stand->locality,
            ]),
            'started_at' => $this->started_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'started_at_ist' => DisplayTime::format($this->started_at),
            'ended_at_ist' => DisplayTime::format($this->ended_at),
            'duration_seconds' => $durationSeconds,
            'duration_minutes' => intdiv($durationSeconds, 60),
            'leads_count' => (int) ($this->leads_count ?? 0),
            'notes' => $this->notes,
            'observed_count' => $this->observed_count,
            'lat' => $this->lat,
            'lng' => $this->lng,
        ];
    }
}
