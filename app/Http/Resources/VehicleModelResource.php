<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VehicleModelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'display_name' => $this->display_name,
            'active' => $this->active,
            'sort_order' => $this->sort_order,
            'assets' => CatalogAssetResource::collection($this->whenLoaded('catalogAssets')),
        ];
    }
}
