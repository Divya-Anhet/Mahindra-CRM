<?php

namespace App\Http\Resources;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\Suppression;
use App\Services\TestDriveFeedback;
use App\Support\DisplayTime;
use App\Support\MobileNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $consent = $this->whenLoaded('latestConsent', fn () => $this->latestConsent);
        $consentGrantedAt = $consent?->granted_at;
        $latestDrive = $this->whenLoaded('latestTestDrive', fn () => $this->latestTestDrive);
        $latestOutbound = $this->whenLoaded('latestOutboundMessage', fn () => $this->latestOutboundMessage);
        $checkContactPermission = $user?->role === StaffRole::Salesperson
            && $this->salesperson_id === $user->id
            && ($request->routeIs('api.v1.leads.show') || config('udo.lead_number_visibility') === 'full');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'wa_number' => $checkContactPermission
                ? $this->salespersonContactNumber($consent)
                : $this->resource->visibleWhatsAppNumber($user),
            'language' => $this->language,
            'source' => $this->source,
            'referrer_name' => $this->whenLoaded('referrer', fn () => $this->referrer?->name),
            'status' => $this->status->value,
            'classification' => $this->classification->value,
            'classification_label' => $this->classification->label(),
            'driver_vehicle_details' => $this->driver_vehicle_details,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'location_description' => $this->location_description,
            'exchange_follow_up' => $this->exchange_follow_up,
            'purchase_interest' => $this->purchase_interest,
            'test_drive_response' => $this->test_drive_response,
            'finance_assistance' => $this->finance_assistance,
            'booking_response' => $this->booking_response,
            'phone_follow_up_status' => $this->phone_follow_up_status,
            'stand_id' => $this->stand_id,
            'stand' => $this->whenLoaded('stand', fn (): ?array => $this->stand ? [
                'id' => $this->stand->id,
                'name' => $this->stand->name,
                'locality' => $this->stand->locality,
            ] : null),
            'salesperson_id' => $this->salesperson_id,
            'visit_id' => $this->visit_id,
            'model_id' => $this->model_id,
            'model' => $this->whenLoaded('model', fn (): ?array => $this->model ? [
                'id' => $this->model->id,
                'code' => $this->model->code,
                'display_name' => $this->model->display_name,
            ] : null),
            'test_drive' => $latestDrive ? [
                'id' => $latestDrive->id,
                'showroom_id' => $latestDrive->showroom_id,
                'showroom' => $latestDrive->relationLoaded('showroom') && $latestDrive->showroom ? [
                    'id' => $latestDrive->showroom->id,
                    'name' => $latestDrive->showroom->name,
                    'address' => $latestDrive->showroom->address,
                ] : null,
                'date' => $latestDrive->date?->format('Y-m-d'),
                'time_slot' => $latestDrive->time_slot,
                'confirmation_status' => $latestDrive->relationLoaded('confirmationMessage') ? $latestDrive->confirmationMessage?->status : null,
                'attendance' => $latestDrive->attendance,
                'booked_at' => $latestDrive->booked_at?->toIso8601String(),
                'attended_at' => $latestDrive->attended_at?->toIso8601String(),
                ...app(TestDriveFeedback::class)->apiAttributes($latestDrive),
            ] : null,
            'message_status' => $latestOutbound?->status,
            'message_purpose' => data_get($latestOutbound?->payload_redacted, 'logical_template')
                ?? ($latestOutbound?->message_type === 'session_faq' ? 'faq_reply' : null),
            'consent_granted_at' => $consentGrantedAt?->toIso8601String(),
            'consent_granted_at_ist' => DisplayTime::format($consentGrantedAt),
            'consent_withdrawn_at_ist' => DisplayTime::format($consent?->withdrawn_at),
            'last_activity_at' => $this->last_activity_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function salespersonContactNumber(?Consent $consent): ?string
    {
        $number = $this->wa_number;
        if ($number === null || $this->anonymized_at !== null || $this->status === LeadStatus::Lost
            || $consent?->withdrawn_at !== null
            || Suppression::active()->where('number_hash', MobileNumber::hashForSuppression($number))->exists()) {
            return MobileNumber::mask($number);
        }

        if ($consent?->granted_at !== null || in_array($this->source, ['manual', 'website'], true)) {
            return $number;
        }

        $phoneFollowUp = $this->phone_follow_up_status !== null && match ($this->source) {
            'whatsapp' => $this->followUpTasks()->customerRequests()->where('salesperson_id', $this->salesperson_id)->exists(),
            'referral' => AuditLog::where('record_type', 'leads')->where('record_id', $this->id)
                ->where('action', 'lead.captured')->where('after_json->portal_capture', true)->exists(),
            default => false,
        };

        return $phoneFollowUp ? $number : MobileNumber::mask($number);
    }
}
