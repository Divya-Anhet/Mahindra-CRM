<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Events\LeadCaptured;
use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\QrCode;
use App\Models\Suppression;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeadCaptureService
{
    public function __construct(private readonly QrTokenService $qrTokens) {}

    public function activeConsentText(): ?ConsentText
    {
        return ConsentText::where('active', true)->orderByDesc('id')->first();
    }

    /**
     * Capture a public QR lead submission inside a single transaction and dispatch LeadCaptured after commit.
     *
     * @return array{outcome: 'created'|'replay'|'invalid_token'|'consent_unavailable'|'duplicate_or_suppressed', lead?: Lead}
     */
    public function captureFromQr(string $rawToken, array $payload): array
    {
        $name = trim((string) $payload['name']);
        $e164 = MobileNumber::normalizeDriver((string) $payload['wa_number']);
        $submissionKey = trim((string) $payload['submission_key']);

        if ($e164 === null) {
            throw ValidationException::withMessages(['wa_number' => 'Enter a valid 10-digit Indian WhatsApp number.']);
        }

        $numberHash = MobileNumber::hashForSuppression($e164);

        try {
            $result = DB::transaction(function () use ($rawToken, $name, $e164, $numberHash, $submissionKey): array {
                $qrCode = $this->qrTokens->resolve($rawToken, lockForUpdate: true);
                if ($qrCode === null) {
                    return ['outcome' => 'invalid_token'];
                }

                $consentText = ConsentText::where('active', true)->orderByDesc('id')->lockForUpdate()->first();
                if ($consentText === null) {
                    return ['outcome' => 'consent_unavailable'];
                }

                $existingByKey = Lead::where('submission_key', $submissionKey)->lockForUpdate()->first();
                if ($existingByKey !== null) {
                    return $this->resolveIdempotentReplay($existingByKey, $qrCode, $name, $e164);
                }

                $suppressed = Suppression::active()->where('number_hash', $numberHash)->exists();
                $duplicateLead = Lead::where('wa_number', $e164)->lockForUpdate()->exists();

                if ($suppressed || $duplicateLead) {
                    return ['outcome' => 'duplicate_or_suppressed'];
                }

                $now = CarbonImmutable::now('UTC');

                $lead = Lead::create([
                    'name' => $name,
                    'wa_number' => $e164,
                    'language' => 'en',
                    'source' => 'qr',
                    'stand_id' => $qrCode->stand_id,
                    'salesperson_id' => $qrCode->salesperson_id,
                    'visit_id' => $qrCode->visit_id,
                    'qr_code_id' => $qrCode->id,
                    'status' => LeadStatus::New,
                    'submission_key' => $submissionKey,
                    'last_activity_at' => $now,
                ]);

                $consent = Consent::create([
                    'lead_id' => $lead->id,
                    'consent_text_id' => $consentText->id,
                    'purpose' => $consentText->purpose,
                    'text_version' => $consentText->version,
                    'channel' => 'qr_form',
                    'granted_at' => $now,
                ]);

                AuditLog::record(
                    actor: null,
                    record: $lead,
                    before: null,
                    after: [
                        'source' => $lead->source,
                        'status' => $lead->status->value,
                        'stand_id' => $lead->stand_id,
                        'salesperson_id' => $lead->salesperson_id,
                        'visit_id' => $lead->visit_id,
                        'qr_code_id' => $lead->qr_code_id,
                        'wa_number_masked' => MobileNumber::mask($e164),
                    ],
                    action: 'lead.captured',
                );

                AuditLog::record(
                    actor: null,
                    record: $consent,
                    before: null,
                    after: [
                        'lead_id' => $lead->id,
                        'consent_text_id' => $consentText->id,
                        'text_version' => $consentText->version,
                        'channel' => 'qr_form',
                        'granted_at' => $now->toIso8601String(),
                    ],
                    action: 'consent.granted',
                );

                app(OperationsNotifications::class)->leadCaptured($lead);

                return ['outcome' => 'created', 'lead' => $lead];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $qrCode = $this->qrTokens->resolve($rawToken);
            $existingByKey = Lead::where('submission_key', $submissionKey)->first();

            if ($existingByKey !== null && $qrCode !== null) {
                return $this->resolveIdempotentReplay($existingByKey, $qrCode, $name, $e164);
            }

            if ($existingByKey !== null) {
                throw ValidationException::withMessages([
                    'submission_key' => 'This submission key has already been used.',
                ]);
            }

            return ['outcome' => 'duplicate_or_suppressed'];
        }

        if ($result['outcome'] === 'created') {
            LeadCaptured::dispatch($result['lead']);
        }

        return $result;
    }

    /**
     * @return array{outcome: 'replay', lead: Lead}
     */
    private function resolveIdempotentReplay(Lead $existing, QrCode $qrCode, string $name, string $e164): array
    {
        if ($existing->qr_code_id !== $qrCode->id
            || $existing->name !== $name
            || $existing->wa_number !== $e164) {
            throw ValidationException::withMessages([
                'submission_key' => 'This submission key has already been used with different details.',
            ]);
        }

        return ['outcome' => 'replay', 'lead' => $existing];
    }
}
