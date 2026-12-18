<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\QrCode;
use App\Models\Showroom;
use App\Models\Suppression;
use App\Models\User;
use App\Models\Visit;
use App\Services\LeadStateMachine;
use App\Services\QrTokenService;
use App\Services\VisitService;
use App\Support\DisplayTime;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class VisitAndQrTest extends TestCase
{
    use RefreshDatabase;

    public function test_salesperson_starts_visit_is_idempotent_on_open_visit_and_updates_stand_last_visit(): void
    {
        $salesperson = $this->staff(StaffRole::Salesperson, '+919111111101');
        $otherSalesperson = $this->staff(StaffRole::Salesperson, '+919111111102');
        $stand = AutoStand::create(['name' => 'Town Hall Stand', 'locality' => 'Town Hall', 'auto_count' => 14, 'active' => true]);
        $inactiveStand = AutoStand::create(['name' => 'Closed Stand', 'locality' => 'Old', 'auto_count' => 5, 'active' => false]);

        $this->authenticate($salesperson);

        $this->postJson("/api/v1/stands/{$inactiveStand->id}/visits")->assertNotFound();

        $first = $this->postJson("/api/v1/stands/{$stand->id}/visits", ['notes' => 'Morning check-in'])
            ->assertCreated()
            ->assertJsonPath('data.stand_id', $stand->id)
            ->assertJsonPath('data.salesperson_id', $salesperson->id)
            ->assertJsonPath('data.leads_count', 0);

        $visitId = $first->json('data.id');
        $visit = Visit::findOrFail($visitId);
        $this->assertSame(DisplayTime::format($visit->started_at), $first->json('data.started_at_ist'));

        // Calling again while still open returns the same visit instead of creating a duplicate.
        $this->postJson("/api/v1/stands/{$stand->id}/visits", ['notes' => 'Second tap'])
            ->assertOk()
            ->assertJsonPath('data.id', $visitId);

        $this->assertSame(1, Visit::where('salesperson_id', $salesperson->id)->where('stand_id', $stand->id)->count());

        // Verify open_key unique constraint + VisitService race recovery when open visit already exists.
        $this->assertDatabaseHas('visits', ['id' => $visitId, 'open_key' => "{$salesperson->id}-{$stand->id}"]);
        $raceResult = app(VisitService::class)->startOrGetOpen($salesperson, $stand);
        $this->assertFalse($raceResult['created']);
        $this->assertSame($visitId, $raceResult['visit']->id);

        try {
            Visit::create([
                'salesperson_id' => $salesperson->id,
                'stand_id' => $stand->id,
                'started_at' => now('UTC'),
            ]);
            $this->fail('Expected MySQL open_key unique constraint violation.');
        } catch (UniqueConstraintViolationException) {
            $this->assertTrue(true);
        }

        // Another salesperson sees last_visit_at from any salesperson's visit on GET /stands.
        $this->authenticate($otherSalesperson);
        $this->getJson('/api/v1/stands')
            ->assertOk()
            ->assertJsonPath('data.0.last_visit_at', $visit->started_at->toIso8601String());
        $this->getJson("/api/v1/stands/{$stand->id}")
            ->assertOk()
            ->assertJsonPath('data.last_visit_at', $visit->started_at->toIso8601String());

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $salesperson->id,
            'action' => 'visit.started',
            'record_type' => 'visits',
            'record_id' => $visitId,
        ]);
    }

    public function test_qr_issuance_reissue_metadata_only_read_and_visit_end_revocation(): void
    {
        $logPath = storage_path('logs/qr-test.log');
        @unlink($logPath);
        config(['logging.channels.single.path' => $logPath, 'logging.default' => 'single']);
        Log::forgetChannel('single');

        $salesperson = $this->staff(StaffRole::Salesperson, '+919111111103');
        $stand = AutoStand::create(['name' => 'Gandhipuram', 'locality' => 'Central', 'auto_count' => 22, 'active' => true]);
        $this->authenticate($salesperson);

        $visitId = $this->postJson("/api/v1/stands/{$stand->id}/visits")
            ->assertCreated()
            ->json('data.id');

        $firstIssue = $this->postJson("/api/v1/visits/{$visitId}/qr")
            ->assertCreated()
            ->assertJsonStructure(['data' => ['qr_url', 'public_id', 'issued_at', 'expires_at', 'issued_at_ist', 'expires_at_ist']]);

        $firstUrl = $firstIssue->json('data.qr_url');
        $firstToken = Str::afterLast($firstUrl, '/');
        $firstPublicId = $firstIssue->json('data.public_id');

        // Default expiry mode is end_of_day_ist.
        $firstQr = QrCode::where('public_id', $firstPublicId)->firstOrFail();
        $expectedEndOfDayIst = CarbonImmutable::now('Asia/Kolkata')->endOfDay()->utc();
        $this->assertLessThanOrEqual(5, abs($expectedEndOfDayIst->getTimestamp() - $firstQr->expires_at->getTimestamp()));
        $this->assertSame(DisplayTime::format($firstQr->issued_at), $firstIssue->json('data.issued_at_ist'));
        $this->assertSame(DisplayTime::format($firstQr->expires_at), $firstIssue->json('data.expires_at_ist'));

        // Raw token must NEVER be stored in qr_codes or audit_logs or written to logs.
        $this->assertNotSame($firstToken, $firstQr->token_hash);
        $this->assertSame(hash('sha256', $firstToken), $firstQr->token_hash);

        // GET /visits/{id}/qr returns metadata only, NEVER qr_url.
        $this->getJson("/api/v1/visits/{$visitId}/qr")
            ->assertOk()
            ->assertJsonPath('data.public_id', $firstPublicId)
            ->assertJsonPath('data.revoked', false)
            ->assertJsonMissingPath('data.qr_url')
            ->assertJsonMissingPath('data.token_hash');

        // Reissuing revokes the old QR and activates only the new one.
        $secondIssue = $this->postJson("/api/v1/visits/{$visitId}/qr")->assertCreated();
        $secondUrl = $secondIssue->json('data.qr_url');
        $secondToken = Str::afterLast($secondUrl, '/');
        $secondPublicId = $secondIssue->json('data.public_id');

        $this->assertNotSame($firstToken, $secondToken);
        $this->assertNotNull($firstQr->fresh()->revoked_at);
        $this->assertSame('reissued', $firstQr->fresh()->revoked_reason);
        $this->assertNull(app(QrTokenService::class)->resolve($firstToken));
        $this->assertNotNull(app(QrTokenService::class)->resolve($secondToken));

        $this->getJson("/api/v1/visits/{$visitId}/qr")
            ->assertOk()
            ->assertJsonPath('data.public_id', $secondPublicId)
            ->assertJsonPath('data.revoked', false)
            ->assertJsonMissingPath('data.qr_url');

        // Ending the visit via PATCH auto-revokes active QRs and opens open_key for future visits.
        $visit = Visit::findOrFail($visitId);
        $this->patchJson("/api/v1/visits/{$visitId}", [
            'ended_at' => $visit->started_at->addMinutes(15)->toIso8601String(),
            'notes' => 'Completed shift',
        ])->assertOk()
            ->assertJsonPath('data.duration_seconds', 900)
            ->assertJsonPath('data.duration_minutes', 15)
            ->assertJsonPath('data.notes', 'Completed shift');

        $this->assertNull(app(QrTokenService::class)->resolve($secondToken));
        $this->getJson("/api/v1/visits/{$visitId}/qr")
            ->assertOk()
            ->assertJsonPath('data.revoked', true)
            ->assertJsonPath('data.revoked_reason', 'visit_ended');

        // Cannot issue QR on an ended visit.
        $this->postJson("/api/v1/visits/{$visitId}/qr")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('visit');

        // Verify raw tokens never appear in DB or operational logs.
        $auditDump = json_encode(AuditLog::all()->toArray());
        $this->assertStringNotContainsString($firstToken, (string) $auditDump);
        $this->assertStringNotContainsString($secondToken, (string) $auditDump);
        if (file_exists($logPath)) {
            $logContent = (string) file_get_contents($logPath);
            $this->assertStringNotContainsString($firstToken, $logContent);
            $this->assertStringNotContainsString($secondToken, $logContent);
        }
        @unlink($logPath);

        $this->assertDatabaseHas('audit_logs', ['action' => 'qr.issued', 'record_type' => 'qr_codes']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'qr.revoked', 'record_type' => 'qr_codes']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'visit.updated', 'record_type' => 'visits', 'record_id' => $visitId]);
    }

    public function test_hours_expiry_mode_and_manual_qr_revoke(): void
    {
        config(['udo.qr_expiry_mode' => 'hours', 'udo.qr_expiry_hours' => 6]);

        $salesperson = $this->staff(StaffRole::Salesperson, '+919111111104');
        $stand = AutoStand::create(['name' => 'Singanallur', 'locality' => 'East', 'auto_count' => 10, 'active' => true]);
        $this->authenticate($salesperson);

        $visitId = $this->postJson("/api/v1/stands/{$stand->id}/visits")->assertCreated()->json('data.id');
        $issued = $this->postJson("/api/v1/visits/{$visitId}/qr")->assertCreated();
        $token = Str::afterLast($issued->json('data.qr_url'), '/');

        $qr = QrCode::where('public_id', $issued->json('data.public_id'))->firstOrFail();
        $this->assertSame($qr->issued_at->addHours(6)->getTimestamp(), $qr->expires_at->getTimestamp());

        $this->postJson("/api/v1/visits/{$visitId}/qr/revoke", ['reason' => 'device_lost'])
            ->assertOk()
            ->assertJsonPath('data.revoked_count', 1);

        $this->assertNull(app(QrTokenService::class)->resolve($token));
        $this->getJson("/api/v1/visits/{$visitId}/qr")
            ->assertOk()
            ->assertJsonPath('data.revoked', true)
            ->assertJsonPath('data.revoked_reason', 'device_lost');
    }

    public function test_salesperson_scoping_admin_visibility_and_showroom_staff_denial(): void
    {
        config(['udo.showroom_staff_enabled' => true]);
        $showroom = Showroom::create(['name' => 'Peelamedu', 'address' => 'Avinashi Rd', 'active' => true]);

        $admin = $this->staff(StaffRole::Admin, '+919111111105');
        $salesA = $this->staff(StaffRole::Salesperson, '+919111111106');
        $salesB = $this->staff(StaffRole::Salesperson, '+919111111107');
        $showroomStaff = User::create([
            'name' => 'Showroom User',
            'mobile' => '+919111111108',
            'role' => StaffRole::ShowroomStaff,
            'showroom_id' => $showroom->id,
            'active' => true,
        ]);

        $stand = AutoStand::create(['name' => 'Peelamedu Stand', 'locality' => 'Peelamedu', 'auto_count' => 18, 'active' => true]);

        $visitA = Visit::create(['salesperson_id' => $salesA->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')->subMinutes(30)]);
        $visitB = Visit::create(['salesperson_id' => $salesB->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')->subMinutes(20)]);

        $leadA = Lead::create([
            'name' => 'Driver A',
            'wa_number' => '+919888888801',
            'source' => 'qr',
            'stand_id' => $stand->id,
            'salesperson_id' => $salesA->id,
            'visit_id' => $visitA->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $leadB = Lead::create([
            'name' => 'Driver B',
            'wa_number' => '+919888888802',
            'source' => 'qr',
            'stand_id' => $stand->id,
            'salesperson_id' => $salesB->id,
            'visit_id' => $visitB->id,
            'status' => LeadStatus::WhatsappSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);

        // Showroom staff is denied 403 on all Phase 2 endpoints.
        $this->authenticate($showroomStaff);
        $this->postJson("/api/v1/stands/{$stand->id}/visits")->assertForbidden();
        $this->getJson('/api/v1/visits')->assertForbidden();
        $this->getJson("/api/v1/visits/{$visitA->id}")->assertForbidden();
        $this->patchJson("/api/v1/visits/{$visitA->id}", [])->assertForbidden();
        $this->postJson("/api/v1/visits/{$visitA->id}/qr")->assertForbidden();
        $this->getJson("/api/v1/visits/{$visitA->id}/qr")->assertForbidden();
        $this->postJson("/api/v1/visits/{$visitA->id}/qr/revoke")->assertForbidden();
        $this->getJson('/api/v1/leads')->assertForbidden();
        $this->getJson("/api/v1/leads/{$leadA->id}")->assertForbidden();

        // Salesperson A cannot see or mutate Salesperson B's visits or leads (404).
        $this->authenticate($salesA);
        $this->getJson('/api/v1/visits')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visitA->id);
        $this->getJson("/api/v1/visits/{$visitB->id}")->assertNotFound();
        $this->patchJson("/api/v1/visits/{$visitB->id}", ['notes' => 'Tamper'])->assertNotFound();
        $this->postJson("/api/v1/visits/{$visitB->id}/qr")->assertNotFound();
        $this->getJson("/api/v1/visits/{$visitB->id}/qr")->assertNotFound();
        $this->postJson("/api/v1/visits/{$visitB->id}/qr/revoke")->assertNotFound();

        $this->getJson('/api/v1/leads')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $leadA->id)
            ->assertJsonPath('data.0.wa_number', '+91********01');
        $this->getJson("/api/v1/leads/{$leadA->id}")->assertOk()
            ->assertJsonPath('data.wa_number', '+91********01');
        config(['udo.lead_number_visibility' => 'full']);
        $this->getJson("/api/v1/leads/{$leadA->id}")->assertOk()->assertJsonPath('data.wa_number', '+91********01');
        $this->getJson("/api/v1/leads/{$leadB->id}")->assertNotFound();
        config(['udo.lead_number_visibility' => 'masked']);

        foreach (['visits' => $visitA->id, 'leads' => $leadA->id] as $endpoint => $id) {
            $this->getJson("/api/v1/{$endpoint}?stand_query=peelamedu")
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $id);
            $this->getJson("/api/v1/{$endpoint}?stand_query=Missing")
                ->assertOk()
                ->assertJsonCount(0, 'data');
            $this->getJson("/api/v1/{$endpoint}?stand_query=".str_repeat('x', 101))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('stand_query');
            $this->getJson("/api/v1/{$endpoint}?stand_id={$stand->id}")
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $id);
            $this->getJson("/api/v1/{$endpoint}?stand_id=999999")
                ->assertOk()
                ->assertJsonCount(0, 'data');
            $this->getJson("/api/v1/{$endpoint}?stand_id=0")
                ->assertUnprocessable()
                ->assertJsonValidationErrors('stand_id');
        }

        // Admin sees all visits and leads, and can toggle full number visibility via config.
        $this->authenticate($admin);
        $this->getJson('/api/v1/visits')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/leads')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/leads?status=whatsapp_sent')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $leadB->id);

        $this->getJson("/api/v1/leads/{$leadA->id}")->assertOk()
            ->assertJsonPath('data.wa_number', '+91********01');

        config(['udo.lead_number_visibility' => 'full']);
        $this->getJson("/api/v1/leads/{$leadA->id}")
            ->assertOk()
            ->assertJsonPath('data.wa_number', '+919888888801');

        DB::table('leads')->where('id', $leadA->id)->update(['updated_at' => now('UTC')->subDays(3)]);
        $since = urlencode(now('UTC')->subDay()->toIso8601String());
        $this->getJson("/api/v1/leads?updated_since={$since}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $leadB->id);
    }

    public function test_salesperson_lead_detail_unmasks_contactable_leads_only(): void
    {
        config(['udo.lead_number_visibility' => 'masked']);
        $salesperson = $this->staff(StaffRole::Salesperson, '+919111111121');
        $other = $this->staff(StaffRole::Salesperson, '+919111111122');
        $lead = Lead::create([
            'name' => 'Contactable driver',
            'wa_number' => '+919888888821',
            'source' => 'qr',
            'salesperson_id' => $salesperson->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $terms = ConsentText::create([
            'version' => 'mobile-contact', 'purpose' => 'Sales enquiry', 'controller_name' => 'CAI',
            'body' => 'Test consent.', 'active' => true,
        ]);
        $url = "/api/v1/leads/{$lead->id}";
        $this->authenticate($salesperson);
        $this->getJson($url)->assertOk()->assertJsonPath('data.wa_number', '+91********21');

        $consent = $lead->consents()->create([
            'consent_text_id' => $terms->id, 'purpose' => $terms->purpose,
            'text_version' => $terms->version, 'channel' => 'qr_form', 'granted_at' => now('UTC'),
        ]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.wa_number', $lead->wa_number);
        $this->getJson('/api/v1/leads')->assertOk()->assertJsonPath('data.0.wa_number', '+91********21');

        $this->authenticate($other);
        $this->getJson($url)->assertNotFound();
        $this->authenticate($salesperson);

        $lead->update(['status' => LeadStatus::Lost]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.wa_number', '+91********21');
        $lead->update(['status' => LeadStatus::New]);
        $consent->update(['withdrawn_at' => now('UTC')]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.wa_number', '+91********21');

        $manual = Lead::create([
            'name' => 'Phone follow-up driver',
            'wa_number' => '+919888888822',
            'source' => 'manual',
            'salesperson_id' => $salesperson->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $manualUrl = "/api/v1/leads/{$manual->id}";
        $this->getJson($manualUrl)->assertOk()->assertJsonPath('data.wa_number', $manual->wa_number);
        Suppression::create([
            'number_hash' => MobileNumber::hashForSuppression($manual->wa_number),
            'reason' => 'stop', 'created_at' => now('UTC'),
        ]);
        $this->getJson($manualUrl)->assertOk()->assertJsonPath('data.wa_number', '+91********22');
    }

    public function test_lead_state_machine_enforces_spec_transitions_and_writes_audit_log(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919111111109');
        $stand = AutoStand::create(['name' => 'RS Puram', 'locality' => 'West', 'auto_count' => 12, 'active' => true]);
        $lead = Lead::create([
            'name' => 'State Machine Driver',
            'wa_number' => '+919888888899',
            'source' => 'qr',
            'stand_id' => $stand->id,
            'salesperson_id' => $admin->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC')->subMinutes(10),
        ]);

        $machine = app(LeadStateMachine::class);
        $previousActivity = $lead->last_activity_at;

        // Allowed transition: new -> whatsapp_sent
        $updated = $machine->transition($lead, LeadStatus::WhatsappSent, $admin, ['provider_id' => 'wamid.test']);
        $this->assertSame(LeadStatus::WhatsappSent, $updated->status);
        $this->assertTrue($updated->last_activity_at->gte($previousActivity));

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $admin->id,
            'action' => 'lead.status',
            'record_type' => 'leads',
            'record_id' => $lead->id,
        ]);

        // Disallowed jump: whatsapp_sent -> purchased
        $this->expectException(DomainException::class);
        $machine->transition($updated, LeadStatus::Purchased, $admin);
    }

    private function staff(StaffRole $role, string $mobile): User
    {
        return User::create(['name' => 'Staff '.$role->value, 'mobile' => $mobile, 'role' => $role, 'active' => true]);
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('fixture')->plainTextToken);
    }
}
