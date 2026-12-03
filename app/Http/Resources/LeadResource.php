<?php

namespace App\Http\Resources;

use App\Support\DisplayTime;
use App\Support\MobileNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $showFull = config('udo.lead_number_visibility') === 'full';
        $consent = $this->whenLoaded('latestConsent', fn () => $this->latestConsent);
        $consentGrantedAt = $consent?->granted_at;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'wa_number' => $showFull ? $this->wa_number : MobileNumber::mask($this->wa_number),
            'language' => $this->language,
            'source' => $this->source,
            'status' => $this->status->value,
            'stand_id' => $this->stand_id,
            'stand' => $this->whenLoaded('stand', fn (): ?array => $this->stand ? [
                'id' => $this->stand->id,
                'name' => $this->stand->name,
                'locality' => $this->stand->locality,
            ] : null),
            'salesperson_id' => $this->salesperson_id,
            'visit_id' => $this->visit_id,
            'consent_granted_at' => $consentGrantedAt?->toIso8601String(),
            'consent_granted_at_ist' => DisplayTime::format($consentGrantedAt),
            'last_activity_at' => $this->last_activity_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
