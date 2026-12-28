<?php

namespace App\Http\Resources;

use App\Models\WorkActivity;
use App\Services\FieldWork;
use App\Services\TravelClaims;
use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $claims = app(TravelClaims::class);
        $claimBlocker = $claims->blocker($this->resource);

        return [
            'id' => $this->id,
            'type' => $this->type,
            'type_label' => WorkActivity::TYPES[$this->type],
            'transport' => $this->transport,
            'customer' => $this->customer === null ? null : ['id' => $this->customer->id, 'name' => $this->customer->name],
            'happened_at' => $this->happened_at->toIso8601String(),
            'happened_at_ist' => DisplayTime::format($this->happened_at),
            'lat' => $this->lat,
            'lng' => $this->lng,
            'kilometres' => app(FieldWork::class)->kilometres($this->resource),
            'notes' => $this->notes,
            'can_claim' => $claimBlocker === null,
            'claim_blocker' => $claimBlocker,
            'claim_policy' => $claims->policyFor($this->resource),
            'claim' => $this->claim === null ? null : new TravelClaimResource($this->claim),
        ];
    }
}
