<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\StaffNotification;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LeadDataRights
{
    public function __construct(private readonly ConsentWithdrawalService $withdrawals) {}

    public function export(Lead $lead, User $actor): array
    {
        $lead->load(['consents', 'testDrives.showroom:id,name,address', 'followUpTasks', 'purchase', 'messageLogs']);
        AuditLog::record($actor, $lead, null, ['data_access' => 'export'], action: 'lead.data_exported');
        $feedback = app(TestDriveFeedback::class);
        $resolvedFeedback = $feedback->forDrives($lead->testDrives);

        return [
            'lead' => $lead->only([
                'name', 'wa_number', 'source', 'language', 'status', 'classification',
                'driver_vehicle_details', 'latitude', 'longitude', 'location_description',
                'purchase_interest', 'test_drive_response', 'finance_assistance', 'booking_response',
                'advance_payment_received_at', 'order_confirmed_at', 'created_at', 'last_activity_at', 'anonymized_at',
            ]),
            'consents' => $lead->consents->map->only(['purpose', 'text_version', 'channel', 'granted_at', 'withdrawn_at', 'whatsapp_journey_answers']),
            'test_drives' => $lead->testDrives->map(fn ($drive) => [
                ...$drive->only(['date', 'time_slot', 'attendance', 'booked_at', 'attended_at', 'feedback_rating', 'feedback_text', 'customer_rating', 'customer_feedback', 'feedback_at']),
                'resolved_feedback' => $feedback->exportAttributes($drive, $resolvedFeedback[$drive->id] ?? null),
                'showroom' => $drive->showroom?->name,
            ]),
            'follow_up_tasks' => $lead->followUpTasks->map->only(['subject', 'status', 'remarks', 'due_at', 'completed_at']),
            'customer' => $lead->customer?->only(['name', 'mobile', 'address', 'lat', 'lng', 'created_at']),
            'customer_visits' => $lead->customer?->visits()->orderBy('id')->get()->map->only(['visited_at', 'lat', 'lng', 'notes']) ?? [],
            'purchase' => $lead->purchase?->only(['verified_at']),
            'message_history' => $lead->messageLogs->map->only(['direction', 'message_type', 'template_name', 'status', 'sent_at']),
        ];
    }

    public function correctName(Lead $lead, User $actor, string $name): void
    {
        DB::transaction(function () use ($lead, $actor, $name): void {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            abort_if($locked->anonymized_at !== null, 409, 'The lead has already been anonymized.');
            $locked->name = $name;
            if ($locked->isDirty('name')) {
                $locked->save();
                AuditLog::record($actor, $locked, null, ['field' => 'name'], action: 'lead.data_corrected');
            }
        }, 3);
    }

    public function anonymize(Lead $lead, User $actor): void
    {
        DB::transaction(function () use ($lead, $actor): void {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            if ($locked->anonymized_at !== null) {
                return;
            }

            $this->withdrawals->withdraw($locked, 'data_erasure', $actor);
            $locked->name = 'Anonymized driver';
            $locked->wa_number = null;
            $locked->fill(['driver_vehicle_details' => null, 'latitude' => null, 'longitude' => null,
                'location_description' => null, 'exchange_follow_up' => false, 'purchase_interest' => null,
                'test_drive_response' => null, 'finance_assistance' => null, 'booking_response' => null]);
            $locked->anonymized_at = now('UTC');
            $locked->forceFill(['purchase_interest' => null, 'test_drive_response' => null, 'finance_assistance' => null]);
            $locked->save();
            $locked->consents()->update(['whatsapp_journey_answers' => null]);
            StaffNotification::where('lead_id', $locked->id)->whereNotNull('callback_phone')->update(['callback_phone' => null]);

            $locked->messageLogs()->where('status', 'queued')->where('payload_redacted->catalog_dispatch_authorized', true)->update([
                'status' => 'failed', 'error_code' => 'catalog_dispatch_outcome_unknown', 'error' => null,
            ]);
            $locked->messageLogs()->where('status', 'queued')->update([
                'status' => 'failed', 'error_code' => 'data_erasure', 'error' => null,
            ]);
            $locked->messageLogs()->update(['payload_redacted' => '{}', 'error' => null]);
            $locked->testDrives()->update([
                'notes' => null, 'feedback_rating' => null, 'feedback_text' => null,
                'customer_rating' => null, 'customer_feedback' => null, 'feedback_at' => null,
            ]);
            $locked->followUpTasks()->update(['remarks' => null, 'subject' => 'Anonymized follow-up']);
            $locked->purchase()->update(['notes' => null]);
            app(CustomerRecords::class)->anonymize($locked);

            AuditLog::record($actor, $locked, null, ['anonymized_at' => $locked->anonymized_at->toIso8601String()], action: 'lead.anonymized');
        }, 3);
    }
}
