<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LeadDataRights
{
    public function __construct(private readonly ConsentWithdrawalService $withdrawals) {}

    public function export(Lead $lead, User $actor): array
    {
        $lead->load(['consents', 'testDrives.showroom:id,name,address', 'purchase', 'messageLogs']);
        AuditLog::record($actor, $lead, null, ['data_access' => 'export'], action: 'lead.data_exported');

        return [
            'lead' => $lead->only(['name', 'wa_number', 'source', 'language', 'status', 'created_at', 'last_activity_at', 'anonymized_at']),
            'consents' => $lead->consents->map->only(['purpose', 'text_version', 'channel', 'granted_at', 'withdrawn_at']),
            'test_drives' => $lead->testDrives->map(fn ($drive) => [
                ...$drive->only(['date', 'time_slot', 'attendance', 'booked_at', 'attended_at']),
                'showroom' => $drive->showroom?->name,
            ]),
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
            $locked->anonymized_at = now('UTC');
            $locked->save();

            $locked->messageLogs()->where('status', 'queued')->update([
                'status' => 'failed', 'error_code' => 'data_erasure', 'error' => null,
            ]);
            $locked->messageLogs()->update(['payload_redacted' => '{}', 'error' => null]);
            $locked->testDrives()->update(['notes' => null]);
            $locked->purchase()->update(['notes' => null]);

            AuditLog::record($actor, $locked, null, ['anonymized_at' => $locked->anonymized_at->toIso8601String()], action: 'lead.anonymized');
        }, 3);
    }
}
