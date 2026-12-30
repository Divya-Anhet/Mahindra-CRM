<?php

namespace App\Services;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Events\LeadCaptured;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\QrCode;
use App\Models\Suppression;
use App\Models\User;
use App\Support\LeadIntakeFields;
use App\Support\MobileNumber;
use App\Support\UdoLanguage;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class LeadCaptureService
{
    public function __construct(private readonly QrTokenService $qrTokens) {}

    public function activeConsentText(string $language = 'en'): ?ConsentText
    {
        return ConsentText::activeFor($language);
    }

    /** @return array<string, array{id: int, version: string, language: string, controller_name: string, purpose: string, body: string}> */
    public function publicConsentNotices(): array
    {
        $active = ConsentText::where('active', true)->latest('id')->get()->toBase()->unique('language')->keyBy('language');

        return $active->only(array_keys(UdoLanguage::SELECTABLE))
            ->map(fn (ConsentText $notice) => $notice->only(['id', 'version', 'language', 'controller_name', 'purpose', 'body']))
            ->all();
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
            $result = DB::transaction(function () use ($rawToken, $name, $e164, $numberHash, $submissionKey, $payload): array {
                $qrCode = $this->qrTokens->resolve($rawToken, lockForUpdate: true);
                if ($qrCode === null) {
                    return ['outcome' => 'invalid_token'];
                }

                $existingByKey = Lead::where('submission_key', $submissionKey)->lockForUpdate()->first();
                if ($existingByKey !== null) {
                    return $this->resolveIdempotentReplay($existingByKey, $qrCode, $name, $e164);
                }

                $consentText = ConsentText::activeFor($payload['language'] ?? 'en', lockForUpdate: true);
                if ($consentText === null) {
                    return ['outcome' => 'consent_unavailable'];
                }
                $acceptedId = $payload['consent_text_id'] ?? null;
                if (($acceptedId === null && $consentText->language !== 'en')
                    || ($acceptedId !== null && (int) $acceptedId !== $consentText->id)) {
                    throw ValidationException::withMessages(['consent' => 'The consent wording changed. Reopen the form and review it again.']);
                }

                $suppressed = Suppression::active()->where('number_hash', $numberHash)->exists();
                $duplicateLead = Lead::where('wa_number', $e164)->lockForUpdate()->exists();

                if ($suppressed || $duplicateLead) {
                    return ['outcome' => 'duplicate_or_suppressed'];
                }

                $standId = $qrCode->stand_id;
                if ($standId === null && isset($payload['stand_id'])) {
                    $standId = AutoStand::where('active', true)->whereKey($payload['stand_id'])->sharedLock()->first(['id'])?->id;
                    if ($standId === null) {
                        throw ValidationException::withMessages(['stand_id' => 'Select an active auto stand.']);
                    }
                }

                $now = CarbonImmutable::now('UTC');

                $lead = Lead::create([
                    'name' => $name,
                    'wa_number' => $e164,
                    'language' => $payload['language'] ?? 'en',
                    ...LeadIntakeFields::attributes($payload),
                    'source' => $qrCode->stand_id === null ? 'general_qr' : 'qr',
                    'stand_id' => $standId,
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
                app(FollowUpTasks::class)->assignForEvent($lead, FollowUpTrigger::NewLead);
                if ($lead->exchange_follow_up) {
                    app(FollowUpTasks::class)->assignForEvent($lead, FollowUpTrigger::Exchange);
                }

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

    public function captureManually(User $actor, array $input): Lead
    {
        Gate::forUser($actor)->authorize('field-capture');

        return $this->capturePhoneEnquiry($actor, $input, 'manual', $actor);
    }

    public function captureWebsiteEnquiry(User $assignee, array $input): Lead
    {
        $resolved = $this->customerSalespersonForNumber($input['wa_number'] ?? null) ?? $assignee;

        return $this->capturePhoneEnquiry($resolved, $input, 'website');
    }

    private function customerSalespersonForNumber(?string $rawNumber): ?User
    {
        $number = MobileNumber::normalizeDriver($rawNumber);
        if ($number === null) {
            return null;
        }

        $customer = Customer::where('mobile', $number)->whereNull('anonymized_at')->first();
        if ($customer?->salesperson_id === null) {
            return null;
        }

        return User::where('active', true)->where('role', StaffRole::Salesperson)->find($customer->salesperson_id);
    }

    public function captureChatSalesEnquiry(User $assignee, array $input): Lead
    {
        $resolved = $this->customerSalespersonForNumber($input['wa_number'] ?? null) ?? $assignee;

        return $this->capturePhoneEnquiry($resolved, $input, 'whatsapp');
    }

    private function capturePhoneEnquiry(User $assignee, array $input, string $source, ?User $actor = null): Lead
    {
        $number = MobileNumber::normalizeDriver($input['wa_number']);
        $identity = ['name' => $input['name'], 'wa_number' => $number, 'stand_id' => $input['stand_id'] ?? null];

        $capture = function () use ($assignee, $actor, $input, $identity, $number, $source): Lead {
            $existing = Lead::where('submission_key', $input['submission_key'])->lockForUpdate()->first();
            if ($existing?->source === $source && $existing->salesperson_id === $assignee->id
                && $existing->name === $identity['name'] && $existing->wa_number === $number
                && $existing->stand_id === (isset($identity['stand_id']) ? (int) $identity['stand_id'] : null)) {
                return $existing;
            }

            if ($existing !== null || Suppression::active()->where('number_hash', MobileNumber::hashForSuppression($number))->exists()
                || Lead::where('wa_number', $number)->lockForUpdate()->exists()) {
                throw new ConflictHttpException('This number is already registered or unavailable.');
            }

            $lead = Lead::create([
                ...$identity,
                ...LeadIntakeFields::attributes($input),
                'source' => $source,
                'phone_follow_up_status' => 'pending',
                'language' => $input['language'] ?? 'en',
                'salesperson_id' => $assignee->id,
                'status' => LeadStatus::New,
                'submission_key' => $input['submission_key'],
                'last_activity_at' => now('UTC'),
            ]);
            AuditLog::record($actor, $lead, null, [
                ...$lead->only(['source', 'stand_id', 'salesperson_id', 'exchange_follow_up']),
                ...($source === 'website' ? ['phone_contact_requested' => true] : []),
            ], action: 'lead.captured');
            if (in_array($source, ['website', 'whatsapp'], true)) {
                $task = app(FollowUpTasks::class)->requestFromCustomer($lead);
                if ($task === null) {
                    throw new ConflictHttpException('A sales callback could not be arranged.');
                }
            } else {
                app(FollowUpTasks::class)->assignForEvent($lead, FollowUpTrigger::NewLead);
            }
            if ($lead->exchange_follow_up) {
                app(FollowUpTasks::class)->assignForEvent($lead, FollowUpTrigger::Exchange);
            }

            app(OperationsNotifications::class)->leadCaptured($lead);

            return $lead;
        };

        try {
            return DB::transaction($capture, 3);
        } catch (UniqueConstraintViolationException) {
            return DB::transaction($capture, 3);
        }
    }

    public function updateManual(Lead $lead, User $actor, array $input): Lead
    {
        Gate::forUser($actor)->authorize('field-capture');

        return DB::transaction(function () use ($lead, $actor, $input): Lead {
            $locked = Lead::lockForUpdate()->findOrFail($lead->id);
            abort_unless(in_array($locked->source, ['manual', 'website'], true)
                && ($locked->salesperson_id === $actor->id || $actor->can('view-all-leads-reports')), 404);
            abort_if($locked->anonymized_at !== null || $locked->status === LeadStatus::Lost, 409);
            $language = $input['language'] ?? $locked->language;
            // Installed app versions resend the saved language on every edit.
            if ($language !== $locked->language && ! isset(UdoLanguage::SELECTABLE[$language])) {
                throw ValidationException::withMessages(['language' => 'Select English or Tamil.']);
            }
            $audit = ['language', 'stand_id', 'phone_follow_up_status', 'exchange_follow_up'];
            $before = $locked->only($audit);
            if (is_array($input['driver_vehicle_details'] ?? null)) {
                $input['driver_vehicle_details'] = array_replace($locked->driver_vehicle_details ?? [], $input['driver_vehicle_details']);
            }
            $locked->fill([
                ...LeadIntakeFields::location($input),
                ...(array_key_exists('driver_vehicle_details', $input) ? LeadIntakeFields::attributes($input) : []),
                ...array_intersect_key($input, array_flip(['name', 'language', 'stand_id', 'phone_follow_up_status'])),
            ]);
            if ($locked->isDirty()) {
                $changed = array_keys($locked->getDirty());
                $locked->last_activity_at = now('UTC');
                $locked->save();
                AuditLog::record($actor, $locked, $before, [...$locked->only($audit), 'changed_fields' => $changed], action: 'lead.manual_updated');
                if (! $before['exchange_follow_up'] && $locked->exchange_follow_up) {
                    app(FollowUpTasks::class)->assignForEvent($locked, FollowUpTrigger::Exchange);
                }
            }

            return $locked;
        }, 3);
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
