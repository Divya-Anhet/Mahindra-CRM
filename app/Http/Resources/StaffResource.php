<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'mobile' => $this->mobile,
            'role' => $this->role->value,
            'showroom_id' => $this->showroom_id,
            'manager_id' => $this->manager_id,
            'active' => $this->active,
        ];
    }
}
