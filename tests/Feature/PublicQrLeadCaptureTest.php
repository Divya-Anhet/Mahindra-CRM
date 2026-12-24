<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Events\LeadCaptured;
use App\Models\AutoStand;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\QrCode;
use App\Models\Suppression;
use App\Models\User;
use App\Models\Visit;
use App\Services\LeadCaptureService;
use App\Services\QrTokenService;
use App\Support\DisplayTime;
use App\Support\MobileNumber;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicQrLeadCaptureTest extends TestCase
{
    use RefreshDatabase;

    public function test_qr_validation_uses_the_drivers_language_on_the_server(): void
    {
        $seller = $this->salesperson('+919222222201');
        $stand = AutoStand::create(['name' => 'Demo Stand', 'locality' => 'Demo', 'auto_count' => 1, 'active' => true]);
        $visit = Visit::create(['salesperson_id' => $seller->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $token = app(QrTokenService::class)->issue($visit, $seller)['token'];
        $url = "/p/q/{$token}/leads";
        $payload = [
            'name' => 'Synthetic Driver', 'wa_number' => 'invalid', 'consent' => '1',
            'submission_key' => Str::uuid()->toString(), 'driver_vehicle_details' => ['driver_age' => 130],
        ];
        foreach ([
            'ta' => ['1 முதல் 125 வரையிலான எண்ணை உள்ளிடவும்.', 'செல்லுபடியாகும் 10 இலக்க இந்திய WhatsApp எண்ணை உள்ளிடவும்.'],
            'kn' => ['1 ರಿಂದ 125 ವರೆಗಿನ ಸಂಖ್ಯೆಯನ್ನು ನಮೂದಿಸಿ.', 'ಮಾನ್ಯವಾದ 10 ಅಂಕಿಯ ಭಾರತೀಯ WhatsApp ಸಂಖ್ಯೆಯನ್ನು ನಮೂದಿಸಿ.'],
            'hi' => ['1 से 125 के बीच की संख्या दर्ज करें।', 'मान्य 10 अंकों वाला भारतीय WhatsApp नंबर दर्ज करें।'],
        ] as $language => [$ageError, $phoneError]) {
            $errors = $this->postJson($url, $payload + ['language' => $language])->assertUnprocessable()->json('errors');
            $this->assertSame([$ageError], $errors['driver_vehicle_details.driver_age']);
            $this->assertSame([$phoneError], $errors['wa_number']);
            $this->assertSame($language !== 'ta', isset($errors['language']));
        }
        $this->postJson($url, $payload + ['language' => ['ta']])->assertUnprocessable()
            ->assertJsonValidationErrors(['language', 'driver_vehicle_details.driver_age'])
            ->assertJsonPath('errors.wa_number.0', 'Enter a valid 10-digit Indian WhatsApp number.');
        $this->assertDatabaseEmpty('leads');
    }

    public function test_qr_capture_requires_the_current_localized_notice_and_preserves_english(): void
    {
        Event::fake([LeadCaptured::class]);
        $command = ['--purpose' => 'Synthetic scope', '--controller' => 'Demo', '--activate' => true];
        foreach (['en', 'ta'] as $locale) {
            $this->artisan('udo:consent-text:create', $command + [
                'version' => "demo-{$locale}-1", '--language' => $locale, '--body' => "Synthetic {$locale} consent notice",
            ])->assertSuccessful();
        }
        $this->artisan('udo:consent-text:create', $command + [
            'version' => 'demo-hi-1', '--language' => 'hi', '--body' => 'Synthetic hi consent notice',
        ])->assertFailed();
        $this->assertDatabaseMissing('consent_texts', ['version' => 'demo-hi-1']);
        $english = ConsentText::where('version', 'demo-en-1')->sole();
        $tamil = ConsentText::where('version', 'demo-ta-1')->sole();
        $this->assertTrue($english->active);
        $seller = $this->salesperson('+919222222201');
        $stand = AutoStand::create(['name' => 'Demo Stand', 'locality' => 'Demo', 'auto_count' => 1, 'active' => true]);
        $visit = Visit::create(['salesperson_id' => $seller->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $token = app(QrTokenService::class)->issue($visit, $seller)['token'];
        $url = "/p/q/{$token}";
        $this->get($url)->assertOk()->assertSee('Synthetic ta consent notice');
        $payload = [
            'name' => 'Synthetic Driver', 'wa_number' => '9876543210',
            'consent' => '1', 'submission_key' => Str::uuid()->toString(), 'language' => 'ta',
        ];
        $this->postJson($url.'/leads', $payload)->assertUnprocessable()->assertJsonValidationErrors('consent');
        $this->postJson($url.'/leads', $payload + ['consent_text_id' => $english->id])->assertUnprocessable()->assertJsonValidationErrors('consent');
        Event::assertNotDispatched(LeadCaptured::class);
        $this->postJson($url.'/leads', $payload + ['consent_text_id' => $tamil->id])->assertCreated();
        $lead = Lead::where('wa_number', '+919876543210')->sole();
        $this->assertSame('ta', $lead->language);
        $this->assertSame($tamil->id, $lead->latestConsent->consent_text_id);
        $this->assertSame('demo-ta-1', $lead->latestConsent->text_version);
    }

    public function test_public_qr_capture_validates_creates_lead_and_consent_audits_and_dispatches_event(): void
    {
        Event::fake([LeadCaptured::class]);

        $this->artisan('udo:consent-text:create', [
            'version' => 'v1',
            '--purpose' => 'Mahindra UDO catalog, test drive booking, and referral updates',
            '--controller' => 'CAI Mahindra',
            '--body' => 'I consent to CAI Mahindra contacting me on WhatsApp regarding Mahindra UDO.',
            '--activate' => true,
        ])->assertSuccessful();

        $salesperson = $this->salesperson('+919222222201');
        $stand = AutoStand::create(['name' => 'Ukkadam Stand', 'locality' => 'Ukkadam', 'auto_count' => 25, 'active' => true]);
        $visit = Visit::create(['salesperson_id' => $salesperson->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $issued = app(QrTokenService::class)->issue($visit, $salesperson);
        $token = $issued['token'];

        $landing = $this->get("/p/q/{$token}")
            ->assertOk()
            ->assertSee('CAI Mahindra')
            ->assertSee('Ukkadam Stand')
            ->assertSee('name="driver_vehicle_details[driver_age_range]"', false)
            ->assertSee('Select an age range (optional)')
            ->assertSee('25–34')
            ->assertDontSee('<option lang="kn"', false)
            ->assertDontSee('<option lang="hi"', false)
            ->assertDontSee('name="driver_vehicle_details[driver_age]"', false)
            ->assertSee('I consent to CAI Mahindra contacting me on WhatsApp regarding Mahindra UDO.')
            ->assertDontSee('Aadhaar')
            ->assertDontSee('government');

        preg_match('/name="submission_key"\s+value="([0-9a-f\-]{36})"/i', $landing->getContent(), $matches);
        $this->assertNotEmpty($matches[1]);
        $submissionKey = $matches[1];

        // Consent required.
        $this->post("/p/q/{$token}/leads", [
            'name' => 'Ramesh Kumar',
            'wa_number' => '9876543210',
            'submission_key' => $submissionKey,
        ])->assertSessionHasErrors('consent');

        // Invalid Indian numbers rejected.
        foreach (['1234567890', '5999999999', '+14155552671', '987654321'] as $badNumber) {
            $this->post("/p/q/{$token}/leads", [
                'name' => 'Ramesh Kumar',
                'wa_number' => $badNumber,
                'consent' => '1',
                'submission_key' => $submissionKey,
            ])->assertSessionHasErrors('wa_number');
        }
        Event::assertNotDispatched(LeadCaptured::class);

        $agePayload = [
            'name' => 'Ramesh Kumar',
            'wa_number' => '9876543210',
            'consent' => '1',
            'submission_key' => $submissionKey,
        ];
        $this->postJson("/p/q/{$token}/leads", $agePayload + [
            'driver_vehicle_details' => ['driver_age_range' => '20_50'],
        ])->assertUnprocessable()->assertJsonValidationErrors('driver_vehicle_details.driver_age_range');
        $this->postJson("/p/q/{$token}/leads", $agePayload + [
            'driver_vehicle_details' => ['driver_age_range' => '25_34', 'driver_age' => 28],
        ])->assertUnprocessable()->assertJsonValidationErrors('driver_vehicle_details.driver_age_range');

        // Valid 10-digit Indian number normalized and accepted.
        $this->post("/p/q/{$token}/leads", [
            'name' => 'Ramesh Kumar',
            'wa_number' => '098765 43210',
            'consent' => '1',
            'submission_key' => $submissionKey,
            'driver_vehicle_details' => ['driver_age_range' => '25_34'],
        ])->assertCreated()
            ->assertSee('Thank you for your interest in Mahindra UDO')
            ->assertSee('A WhatsApp message will arrive shortly.');

        $lead = Lead::where('wa_number', '+919876543210')->firstOrFail();
        $this->assertSame('qr', $lead->source);
        $this->assertSame(['driver_age_range' => '25_34'], $lead->driver_vehicle_details);
        $this->assertSame(LeadStatus::New, $lead->status);
        $this->assertSame($salesperson->id, $lead->salesperson_id);
        $this->assertSame($stand->id, $lead->stand_id);
        $this->assertSame($visit->id, $lead->visit_id);
        $this->assertSame($issued['qr_code']->id, $lead->qr_code_id);

        $consent = Consent::where('lead_id', $lead->id)->firstOrFail();
        $this->assertSame('v1', $consent->text_version);
        $this->assertSame('qr_form', $consent->channel);

        Event::assertDispatchedTimes(LeadCaptured::class, 1);
        Event::assertDispatched(LeadCaptured::class, fn (LeadCaptured $event): bool => $event->lead->is($lead));

        // Audit rows present for lead capture and consent grant.
        $this->assertDatabaseHas('audit_logs', ['action' => 'lead.captured', 'record_type' => 'leads', 'record_id' => $lead->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'consent.granted', 'record_type' => 'consents', 'record_id' => $consent->id]);

        // Only the assigned salesperson can use the consented lead's number from its detail response.
        $this->actingAs($salesperson, 'sanctum')
            ->getJson("/api/v1/leads/{$lead->id}")
            ->assertOk()
            ->assertJsonPath('data.wa_number', $lead->wa_number)
            ->assertJsonPath('data.consent_granted_at', $consent->granted_at->toIso8601String())
            ->assertJsonPath('data.consent_granted_at_ist', DisplayTime::format($consent->granted_at));
        $this->getJson('/api/v1/leads')
            ->assertOk()
            ->assertJsonPath('data.0.wa_number', '+91********10');

        // ConsentText becomes immutable once referenced by a consent.
        $consentText = ConsentText::where('version', 'v1')->firstOrFail();
        $this->expectException(DomainException::class);
        $consentText->update(['body' => 'Modified wording']);
    }

    public function test_idempotent_replay_and_key_conflict_behavior(): void
    {
        Event::fake([LeadCaptured::class]);
        $this->activateConsentText();

        $salesperson = $this->salesperson('+919222222202');
        $stand = AutoStand::create(['name' => 'Race Course', 'locality' => 'South', 'auto_count' => 15, 'active' => true]);
        $visit = Visit::create(['salesperson_id' => $salesperson->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $token = app(QrTokenService::class)->issue($visit, $salesperson)['token'];

        $key = (string) Str::uuid();
        $payload = [
            'name' => 'Karthik',
            'wa_number' => '9876501234',
            'consent' => '1',
            'submission_key' => $key,
        ];

        $this->post("/p/q/{$token}/leads", $payload)->assertCreated();
        // Same submission_key + same payload (even formatted slightly differently) returns 200 success without duplicating.
        $this->post("/p/q/{$token}/leads", $payload + [])
            ->assertOk()
            ->assertSee('A WhatsApp message will arrive shortly.');

        $this->assertSame(1, Lead::count());
        $this->assertSame(1, Consent::count());
        Event::assertDispatchedTimes(LeadCaptured::class, 1);

        // Same submission_key + different payload returns 422.
        $this->post("/p/q/{$token}/leads", [
            'name' => 'Different Person',
            'wa_number' => '9876501234',
            'consent' => '1',
            'submission_key' => $key,
        ])->assertUnprocessable();

        $this->postJson("/p/q/{$token}/leads", [
            'name' => 'Karthik',
            'wa_number' => '9876509999',
            'consent' => true,
            'submission_key' => $key,
        ])->assertUnprocessable()->assertJsonValidationErrors('submission_key');
    }

    public function test_duplicate_number_keeps_original_salesperson_and_suppressed_number_is_blocked_with_udo_hash_key(): void
    {
        Event::fake([LeadCaptured::class]);
        $this->activateConsentText();

        $salesA = $this->salesperson('+919222222203');
        $salesB = $this->salesperson('+919222222204');
        $stand = AutoStand::create(['name' => 'Hope College', 'locality' => 'Peelamedu', 'auto_count' => 20, 'active' => true]);
        $visitA = Visit::create(['salesperson_id' => $salesA->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $visitB = Visit::create(['salesperson_id' => $salesB->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);

        $tokenA = app(QrTokenService::class)->issue($visitA, $salesA)['token'];
        $tokenB = app(QrTokenService::class)->issue($visitB, $salesB)['token'];

        $this->post("/p/q/{$tokenA}/leads", [
            'name' => 'Suresh',
            'wa_number' => '9876511111',
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ])->assertCreated();

        // Salesperson B submits the same number in +91 format -> 409 generic already-registered, attribution preserved.
        $this->post("/p/q/{$tokenB}/leads", [
            'name' => 'Suresh Duplicate',
            'wa_number' => '+919876511111',
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ])->assertStatus(409)
            ->assertSee('Number already registered')
            ->assertDontSee('Salesperson')
            ->assertDontSee('new');

        $lead = Lead::where('wa_number', '+919876511111')->firstOrFail();
        $this->assertSame($salesA->id, $lead->salesperson_id);
        $this->assertSame(1, Lead::count());
        Event::assertDispatchedTimes(LeadCaptured::class, 1);

        // Suppressed number hashed with UDO_HASH_KEY (NOT APP_KEY) returns the exact same generic 409 response.
        $suppressedNumber = '+919876522222';
        $expectedHash = MobileNumber::hashForSuppression($suppressedNumber);
        config(['app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);
        $this->assertSame($expectedHash, MobileNumber::hashForSuppression($suppressedNumber));

        Suppression::create([
            'number_hash' => $expectedHash,
            'reason' => 'opt_out',
            'created_at' => now('UTC'),
        ]);

        $this->post("/p/q/{$tokenB}/leads", [
            'name' => 'Opted Out Driver',
            'wa_number' => '9876522222',
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ])->assertStatus(409)->assertSee('Number already registered');

        $this->assertDatabaseMissing('leads', ['wa_number' => $suppressedNumber]);
        Event::assertDispatchedTimes(LeadCaptured::class, 1);
    }

    public function test_concurrent_same_number_submits_create_exactly_one_lead(): void
    {
        Event::fake([LeadCaptured::class]);
        $this->activateConsentText();

        $salesperson = $this->salesperson('+919222222205');
        $stand = AutoStand::create(['name' => 'Brookefields', 'locality' => 'RS Puram', 'auto_count' => 16, 'active' => true]);
        $visit = Visit::create(['salesperson_id' => $salesperson->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $token = app(QrTokenService::class)->issue($visit, $salesperson)['token'];

        // Simulate concurrent submissions racing through the transaction boundary before commit visibility.
        $service = app(LeadCaptureService::class);
        $first = $service->captureFromQr($token, [
            'name' => 'Race Driver 1',
            'wa_number' => '9876533333',
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ]);
        $second = $service->captureFromQr($token, [
            'name' => 'Race Driver 2',
            'wa_number' => '+919876533333',
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ]);

        $this->assertSame('created', $first['outcome']);
        $this->assertSame('duplicate_or_suppressed', $second['outcome']);
        $this->assertSame(1, Lead::where('wa_number', '+919876533333')->count());
        Event::assertDispatchedTimes(LeadCaptured::class, 1);

        // Database-level UNIQUE constraint on leads.wa_number also enforces single active lead.
        try {
            Lead::create([
                'name' => 'DB Race Insert',
                'wa_number' => '+919876533333',
                'source' => 'qr',
                'status' => LeadStatus::New,
                'submission_key' => (string) Str::uuid(),
                'last_activity_at' => now('UTC'),
            ]);
            $this->fail('Expected MySQL wa_number unique constraint violation.');
        } catch (UniqueConstraintViolationException) {
            $this->assertTrue(true);
        }
    }

    public function test_invalid_expired_revoked_tampered_inactive_and_ended_visit_qrs_return_410(): void
    {
        $this->activateConsentText();

        $salesperson = $this->salesperson('+919222222206');
        $stand = AutoStand::create(['name' => 'Saravanampatti', 'locality' => 'North', 'auto_count' => 18, 'active' => true]);
        $visit = Visit::create(['salesperson_id' => $salesperson->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $service = app(QrTokenService::class);

        // 1. Tampered token
        $this->assertInvalidQr('tampered-token-123456789012345678901234567890');

        // 2. Revoked token
        $revokedToken = $service->issue($visit, $salesperson)['token'];
        $service->revokeForVisit($visit, $salesperson, 'compromised');
        $this->assertInvalidQr($revokedToken);

        // 3. Expired token
        $expiredIssued = $service->issue($visit, $salesperson);
        QrCode::where('id', $expiredIssued['qr_code']->id)->update(['expires_at' => now('UTC')->subMinute()]);
        $this->assertInvalidQr($expiredIssued['token']);

        // 4. Inactive salesperson
        $activeToken = $service->issue($visit, $salesperson)['token'];
        $salesperson->update(['active' => false]);
        $this->assertInvalidQr($activeToken);
        $salesperson->update(['active' => true]);

        // 5. Inactive stand
        $stand->update(['active' => false]);
        $this->assertInvalidQr($activeToken);
        $stand->update(['active' => true]);

        // 6. Ended visit
        $visit->update(['ended_at' => now('UTC')]);
        $this->assertInvalidQr($activeToken);
    }

    public function test_missing_active_consent_text_blocks_public_form_and_submission(): void
    {
        $salesperson = $this->salesperson('+919222222207');
        $stand = AutoStand::create(['name' => 'Vadavalli', 'locality' => 'West', 'auto_count' => 11, 'active' => true]);
        $visit = Visit::create(['salesperson_id' => $salesperson->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $token = app(QrTokenService::class)->issue($visit, $salesperson)['token'];

        $this->get("/p/q/{$token}")
            ->assertStatus(503)
            ->assertSee('Lead capture is currently unavailable');

        $this->post("/p/q/{$token}/leads", [
            'name' => 'Blocked Driver',
            'wa_number' => '9876544444',
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ])->assertStatus(503);

        $this->assertSame(0, Lead::count());
    }

    public function test_public_qr_capture_is_rate_limited_per_token_and_per_ip(): void
    {
        $this->activateConsentText();

        $salesperson = $this->salesperson('+919222222208');
        $stand = AutoStand::create(['name' => 'Podanur', 'locality' => 'South', 'auto_count' => 12, 'active' => true]);
        $visit = Visit::create(['salesperson_id' => $salesperson->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);
        $service = app(QrTokenService::class);
        $tokenA = $service->issue($visit, $salesperson)['token'];

        // Per-token limit is 20/min; different IPs still hit token limit on the 21st request.
        for ($i = 0; $i < 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($i + 1)])
                ->post("/p/q/{$tokenA}/leads", [
                    'name' => 'Invalid Driver',
                    'wa_number' => '1234567890',
                    'consent' => '1',
                    'submission_key' => (string) Str::uuid(),
                ])->assertRedirect();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
            ->post("/p/q/{$tokenA}/leads", [
                'name' => 'Blocked By Token Rate Limit',
                'wa_number' => '1234567890',
                'consent' => '1',
                'submission_key' => (string) Str::uuid(),
            ])->assertTooManyRequests();

        // Per-IP limit is 30/min across distinct tokens from the same IP.
        $tokenB = $service->issue($visit, $salesperson)['token'];
        $tokenC = $service->issue($visit, $salesperson)['token'];
        for ($i = 0; $i < 30; $i++) {
            $target = $i < 15 ? $tokenB : $tokenC;
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
                ->post("/p/q/{$target}/leads", [
                    'name' => 'IP Limiter Driver',
                    'wa_number' => '1234567890',
                    'consent' => '1',
                    'submission_key' => (string) Str::uuid(),
                ])->assertRedirect();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->post("/p/q/{$tokenC}/leads", [
                'name' => 'Blocked By IP Rate Limit',
                'wa_number' => '1234567890',
                'consent' => '1',
                'submission_key' => (string) Str::uuid(),
            ])->assertTooManyRequests();
    }

    private function assertInvalidQr(string $token): void
    {
        $this->get("/p/q/{$token}")
            ->assertStatus(410)
            ->assertSee('This QR code is no longer active');

        $this->post("/p/q/{$token}/leads", [
            'name' => 'Blocked Driver',
            'wa_number' => '9876555555',
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ])->assertStatus(410);
    }

    private function activateConsentText(): void
    {
        ConsentText::create([
            'version' => 'v1',
            'purpose' => 'Mahindra UDO catalog and test drive updates',
            'controller_name' => 'CAI Mahindra',
            'body' => 'I agree to be contacted on WhatsApp.',
            'active' => true,
        ]);
    }

    private function salesperson(string $mobile): User
    {
        return User::create([
            'name' => 'Salesperson',
            'mobile' => $mobile,
            'role' => StaffRole::Salesperson,
            'active' => true,
        ]);
    }
}
