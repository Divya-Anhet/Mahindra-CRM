<?php

namespace App\Http\Resources;

use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'whatsapp_waba_ids' => $this->whatsapp_waba_ids ?? [],
            'template_map' => $this->template_map ?? [],
            'bonus_test_drive_amount' => $this->bonus_test_drive_amount,
            'bonus_purchase_amount' => $this->bonus_purchase_amount,
            'retention_days' => $this->retention_days,
            'vehicle_brands' => $this->vehicle_brands ?? [],
            'closing_message_ta' => $this->closing_message_ta,
            'updated_at' => $this->updated_at?->toIso8601String(),
            'updated_at_ist' => DisplayTime::format($this->updated_at),
        ];
    }
}
