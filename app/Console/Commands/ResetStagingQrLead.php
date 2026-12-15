<?php

namespace App\Console\Commands;

use App\Enums\LeadStatus;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\Suppression;
use App\Models\TestDriveSlot;
use App\Services\LeadStateMachine;
use App\Support\MobileNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ResetStagingQrLead extends Command
{
    protected $signature = 'udo:reset-staging-qr-lead {number} {--confirm-staging}';

    protected $description = 'Archive the previous QR run for the designated staging test number';

    public function handle(LeadStateMachine $stateMachine): int
    {
        $number = MobileNumber::normalizeDriver((string) $this->argument('number'));
        $testNumber = MobileNumber::normalizeDriver((string) config('staging.qr_test_number'));

        if (! app()->environment(['local', 'testing']) || ! $this->option('confirm-staging')
            || $number === null || $number !== $testNumber) {
            $this->error('Only the designated test number can be reset with staging confirmation.');

            return self::FAILURE;
        }

        try {
            $leadId = DB::transaction(function () use ($number, $stateMachine): ?int {
                $lead = Lead::where('wa_number', $number)->lockForUpdate()->first();
                $suppressed = Suppression::active()
                    ->where('number_hash', MobileNumber::hashForSuppression($number))
                    ->exists();

                if ($suppressed || ($lead !== null && ($lead->source !== 'qr'
                    || $lead->status === LeadStatus::Purchased || $lead->purchase()->exists()))) {
                    throw ValidationException::withMessages(['number' => 'Reset requires an unsuppressed QR test number with no purchase record.']);
                }

                if ($lead === null) {
                    return null;
                }

                $now = now('UTC');
                foreach ($lead->consents()->whereNull('withdrawn_at')->lockForUpdate()->get() as $consent) {
                    $consent->forceFill(['withdrawn_at' => $now, 'withdraw_reason' => 'staging_qr_reset'])->save();
                    AuditLog::record(null, $consent, ['withdrawn_at' => null], [
                        'withdrawn_at' => $now->toIso8601String(),
                        'withdraw_reason' => 'staging_qr_reset',
                    ], action: 'consent.withdrawn');
                }

                $cancelled = $lead->messageLogs()->where('direction', 'out')->where('status', 'queued')
                    ->withoutCatalogAuthorization()
                    ->whereNull('provider_id')->update([
                        'status' => 'failed',
                        'error_code' => 'staging_qr_reset',
                        'error' => null,
                    ]);
                $releasedSlots = TestDriveSlot::whereIn('test_drive_id', $lead->testDrives()->select('id'))
                    ->update(['test_drive_id' => null]);
                if ($lead->status !== LeadStatus::Lost) {
                    $lead = $stateMachine->transition($lead, LeadStatus::Lost, context: ['reason' => 'staging_qr_reset']);
                }
                $lead->update(['wa_number' => null]);

                AuditLog::record(null, $lead, ['number_attached' => true], [
                    'number_attached' => false,
                    'cancelled_messages' => $cancelled,
                    'released_test_drive_slots' => $releasedSlots,
                ], action: 'lead.staging_qr_reset');

                return $lead->id;
            }, 3);
        } catch (ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info($leadId === null
            ? 'The staging number is already ready for a fresh QR submission.'
            : "Archived test lead {$leadId}. Submit a fresh QR form with new consent.");

        return self::SUCCESS;
    }
}
