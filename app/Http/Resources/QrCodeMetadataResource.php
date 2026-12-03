<?php

namespace App\Http\Resources;

use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QrCodeMetadataResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'public_id' => $this->public_id,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'issued_at_ist' => DisplayTime::format($this->issued_at),
            'expires_at_ist' => DisplayTime::format($this->expires_at),
            'revoked' => $this->isRevoked(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'revoked_reason' => $this->revoked_reason,
        ];
    }
}
