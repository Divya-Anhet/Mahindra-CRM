<?php

namespace App\Http\Resources;

use App\Support\DisplayTime;
use App\Support\MobileNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TestDriveResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $showFull = config('udo.lead_number_visibility') === 'full';

        return [
            'id' => $this->id,
            'lead_id' => $this->lead_id,
            'lead' => $this->whenLoaded('lead', fn (): ?array => $this->lead ? [
                'id' => $this->lead->id,
                'name' => $this->lead->name,
                'wa_number' => $showFull ? $this->lead->wa_number : MobileNumber::mask($this->lead->wa_number),
                'status' => $this->lead->status->value,
            ] : null),
            'showroom_id' => $this->showroom_id,
            'showroom' => $this->whenLoaded('showroom', fn (): ?array => $this->showroom ? [
                'id' => $this->showroom->id,
                'name' => $this->showroom->name,
                'address' => $this->showroom->address,
            ] : null),
            'date' => $this->date?->format('Y-m-d'),
            'time_slot' => $this->time_slot,
            'confirmation_status' => $this->whenLoaded('confirmationMessage', fn () => $this->confirmationMessage?->status, null),
            'booked_at' => $this->booked_at?->toIso8601String(),
            'booked_at_ist' => DisplayTime::format($this->booked_at),
            'attendance' => $this->attendance,
            'attended_at' => $this->attended_at?->toIso8601String(),
            'attended_at_ist' => DisplayTime::format($this->attended_at),
            'assigned_staff_id' => $this->assigned_staff_id,
            'assigned_staff' => $this->whenLoaded('assignedStaff', fn (): ?array => $this->assignedStaff ? [
                'id' => $this->assignedStaff->id,
                'name' => $this->assignedStaff->name,
            ] : null),
            'recorded_by' => $this->recorded_by,
            'recorder' => $this->whenLoaded('recordedBy', fn (): ?array => $this->recordedBy ? [
                'id' => $this->recordedBy->id,
                'name' => $this->recordedBy->name,
            ] : null),
            'notes' => $this->notes,
        ];
    }
}
