<?php

namespace App\Console\Commands;

use App\Enums\LeadStatus;
use App\Models\AuditLog;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Suppression;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use App\Support\MobileNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReenrollStagingLead extends Command
{
    protected $signature = 'udo:reenroll-staging-lead {lead-id} {--consent-reference=} {--confirm-staging}';

    protected $description = 'Record independently obtained staging WhatsApp consent and queue the returning driver welcome';

    public function handle(OutboundMessageService $outbound, TemplateRegistry $templates): int
    {
        $reference = trim((string) $this->option('consent-reference'));
        $isolatedDatabase = match (app()->environment()) {
            'local' => 'cai_mahindra_udo_dev',
            'testing' => 'cai_mahindra_udo_test',
            default => null,
        };
        if ($isolatedDatabase === null || DB::connection()->getDatabaseName() !== $isolatedDatabase
            || ! $this->option('confirm-staging')
            || $reference === '' || strlen($reference) > 150) {
            $this->error('Staging confirmation and a fresh consent reference are required.');

            return self::FAILURE;
        }

        try {
            $message = DB::transaction(function () use ($reference, $outbound, $templates): MessageLog {
                $lead = Lead::lockForUpdate()->findOrFail($this->argument('lead-id'));
                if ($lead->status !== LeadStatus::Lost || $lead->wa_number === null || $lead->qr_code_id === null
                    || $lead->referrer_lead_id !== null || $lead->purchase()->exists()
                    || $lead->consents()->whereNull('withdrawn_at')->exists()) {
                    throw ValidationException::withMessages(['lead' => 'This lead is not eligible for staging re-enrollment.']);
                }

                $suppression = Suppression::active()->where('number_hash', MobileNumber::hashForSuppression($lead->wa_number))
                    ->where('source_lead_id', $lead->id)->lockForUpdate()->first();
                $text = ConsentText::where('active', true)->latest('id')->first();
                $template = $templates->resolve(TemplateRegistry::FIRST_CONTACT, $lead->language);
                if ($suppression === null || $text === null || $template === null) {
                    throw ValidationException::withMessages(['lead' => 'The prior suppression, active consent text, and welcome mapping are required.']);
                }

                $now = now('UTC');
                $consent = $lead->consents()->create([
                    'consent_text_id' => $text->id,
                    'purpose' => 'CAI Mahindra UDO catalogue and test-drive WhatsApp messages for this staging test',
                    'text_version' => $text->version,
                    'channel' => 'staging_reenrollment',
                    'granted_at' => $now,
                ]);
                AuditLog::record(null, $consent, null, [
                    'lead_id' => $lead->id, 'purpose' => $consent->purpose, 'channel' => $consent->channel,
                    'consent_reference' => $reference, 'granted_at' => $now->toIso8601String(),
                ], action: 'consent.granted');
                $suppression->released_at = $now;
                $suppression->save();
                AuditLog::record(null, $suppression, ['released_at' => null], [
                    'released_at' => $now->toIso8601String(), 'consent_id' => $consent->id,
                ], action: 'suppression.released');

                $lead->messageLogs()->where('direction', 'out')->where('status', 'queued')->whereNull('provider_id')
                    ->withoutCatalogAuthorization()->update([
                        'status' => 'failed', 'error_code' => 'superseded_by_reenrollment', 'error' => null,
                    ]);
                $lead->update(['status' => LeadStatus::New, 'model_id' => null, 'last_activity_at' => $now]);
                AuditLog::record(null, $lead, ['status' => LeadStatus::Lost->value], [
                    'status' => LeadStatus::New->value, 'consent_id' => $consent->id, 'reason' => 'staging_reenrollment',
                ], action: 'lead.status');

                return $outbound->queueReturningWelcome($lead, $consent->id)
                    ?? throw ValidationException::withMessages(['lead' => 'Could not queue the returning driver welcome.']);
            }, 3);
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Returning welcome queued as message '.$message->id.'.');

        return self::SUCCESS;
    }
}
