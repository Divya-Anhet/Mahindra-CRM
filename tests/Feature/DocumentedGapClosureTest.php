<?php

namespace Tests\Feature;

use App\Contracts\VahanLookupGateway;
use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\CatalogAsset;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Referral;
use App\Models\Showroom;
use App\Models\StaffNotification;
use App\Models\Suppression;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\VehicleModel;
use App\Models\WhatsAppFollowUpTask;
use App\Services\ConsentWithdrawalService;
use App\Services\InboundMessageHandler;
use App\Services\OutboundMessageService;
use App\Services\QrTokenService;
use App\Services\TemplateRegistry;
use App\Services\Vahan\VahanLookupResult;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Tests\TestCase;

class DocumentedGapClosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_portal_referral_intake_is_consent_safe_audited_and_integrates_with_tree_and_bonuses(): void
    {
        Queue::fake();
        config(['udo.referral_intake' => 'web']);

        $admin = $this->staff(StaffRole::Admin, '+919870001001');
        $seller = $this->staff(StaffRole::Salesperson, '+919870001002');
        $manager = User::create([
            'name' => 'Portal Manager',
            'mobile' => '+919870001003',
            'role' => StaffRole::Manager,
            'active' => true,
        ]);

        $referrer = Lead::create([
            'name' => 'Referrer Customer',
            'wa_number' => '+919870001010',
            'source' => 'manual',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $suppressedPhone = '+919870001099';
        Suppression::create([
            'number_hash' => MobileNumber::hashForSuppression($suppressedPhone),
            'reason' => 'whatsapp_stop',
            'created_at' => now('UTC'),
        ]);

        // Authorization boundaries (Salesperson blocked from web portal; Manager & ShowroomStaff get 403)
        $this->actingAs($seller, 'web')->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $referrer->id,
            'name' => 'Unauthorized',
            'wa_number' => '9870001020',
            'submission_key' => (string) Str::uuid(),
        ])->assertRedirect('/login');
        $this->actingAs($manager, 'web')->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $referrer->id,
            'name' => 'Unauthorized Mgr',
            'wa_number' => '9870001020',
            'submission_key' => (string) Str::uuid(),
        ])->assertForbidden();

        // Admin portal renders form with masked mobile numbers
        $this->actingAs($admin, 'web')
            ->get(route('admin.referrals.tree', ['lead_id' => $referrer->id]))
            ->assertOk()
            ->assertSee('Add referral lead')
            ->assertSee(MobileNumber::mask($referrer->wa_number))
            ->assertDontSee($referrer->wa_number);

        // Self-referral, suppressed number, and invalid number fail cleanly
        $this->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $referrer->id,
            'name' => 'Self Referral',
            'wa_number' => '9870001010',
            'submission_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors('wa_number');
        $this->assertDatabaseHas('referrals', ['referrer_lead_id' => $referrer->id, 'reason' => 'self_referral', 'status' => 'rejected']);

        $this->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $referrer->id,
            'name' => 'Opted Out Friend',
            'wa_number' => '9870001099',
            'submission_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors('wa_number');
        $this->assertDatabaseHas('referrals', ['referrer_lead_id' => $referrer->id, 'reason' => 'suppressed', 'status' => 'rejected']);

        // Valid consent-safe portal referral intake
        $submissionKey = (string) Str::uuid();
        $this->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $referrer->id,
            'name' => 'Portal Referred Friend',
            'wa_number' => '9870001021',
            'submission_key' => $submissionKey,
        ])->assertRedirect(route('admin.referrals.tree', ['lead_id' => $referrer->id]))
            ->assertSessionHas('success');

        // Idempotent replay with same submission key does not duplicate
        $this->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $referrer->id,
            'name' => 'Portal Referred Friend',
            'wa_number' => '9870001021',
            'submission_key' => $submissionKey,
        ])->assertRedirect(route('admin.referrals.tree', ['lead_id' => $referrer->id]));

        // Duplicate mobile with new submission key is rejected without modifying lead
        $this->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $referrer->id,
            'name' => 'Duplicate Friend',
            'wa_number' => '9870001021',
            'submission_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors('wa_number');

        $referred = Lead::where('wa_number', '+919870001021')->sole();
        $this->assertSame('referral', $referred->source);
        $this->assertSame($referrer->id, $referred->referrer_lead_id);
        $this->assertSame($seller->id, $referred->salesperson_id);
        $this->assertSame('pending', $referred->phone_follow_up_status);
        $this->assertSame(0, $referred->consents()->count());
        $this->assertSame(0, $referred->messageLogs()->count());
        $this->assertSame(0, $referrer->messageLogs()->count());
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);

        $audit = AuditLog::where('record_type', 'leads')->where('record_id', $referred->id)->where('action', 'lead.captured')->sole();
        $this->assertTrue((bool) ($audit->after_json['portal_capture'] ?? false));
        $this->assertSame($admin->id, $audit->actor_id);

        // Integrates cleanly with Referral Tree and Bonus workflow
        $this->get(route('admin.referrals.tree'))
            ->assertOk()
            ->assertSee('Referrer Customer')
            ->assertSee('Portal Referred Friend');

        $showroom = Showroom::create(['name' => 'Portal Ref Showroom', 'address' => 'Test Address', 'active' => true]);
        $referred->update(['status' => LeadStatus::TestDriveScheduled]);
        $drive = TestDrive::create([
            'lead_id' => $referred->id,
            'showroom_id' => $showroom->id,
            'date' => now('Asia/Kolkata')->toDateString(),
            'time_slot' => '10:30',
            'booked_at' => now('UTC'),
        ]);
        $this->post(route('admin.test-drives.attendance', $drive), ['attendance' => 'attended'])->assertRedirect();
        $referral = Referral::where('referred_lead_id', $referred->id)->where('status', 'accepted')->sole();
        $this->assertDatabaseHas('bonuses', ['referral_id' => $referral->id, 'type' => 'test_drive', 'status' => 'pending']);

        // Lost referrer is rejected cleanly
        $referrer->update(['status' => LeadStatus::Lost]);
        $this->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $referrer->id,
            'name' => 'Lost Referrer Friend',
            'wa_number' => '9870001022',
            'submission_key' => (string) Str::uuid(),
        ])->assertSessionHasErrors('wa_number');
        $this->assertDatabaseMissing('leads', ['wa_number' => '+919870001022']);
    }

    public function test_ocr_plate_scan_falls_back_to_psm6_and_rejects_ambiguous_or_unreadable_plates(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII=');
        config(['udo.plate_ocr_executable' => 'test-tesseract']);
        $seller = $this->staff(StaffRole::Salesperson, '+919870001101');
        $issued = app(QrTokenService::class)->issueGeneral($seller);
        $url = route('public.qr.plate', $issued['token']);

        // 1. Primary --psm 11 returns empty, fallback --psm 6 extracts commercial/two-line HSRP plate with IND prefix
        Process::fake(fn ($process) => in_array('6', $process->command, true)
            ? Process::result(output: "IND\nKA 01\nAB 1234\n")
            : Process::result(output: ''));
        $this->post($url, ['photo' => UploadedFile::fake()->createWithContent('plate.png', $png)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.registration_number', 'KA01AB1234');
        Process::assertRanTimes(fn ($process): bool => in_array('6', $process->command, true), 1);

        // 2. BH-series plate extracted cleanly
        Process::fake(fn () => Process::result(output: "24BH1234AB\n"));
        $this->post($url, ['photo' => UploadedFile::fake()->createWithContent('bh.jpg', $png)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.registration_number', '24BH1234AB');

        // 3. Ambiguous multi-plate primary result rejects cleanly with 422 without invoking --psm 6 fallback
        Process::fake(fn ($process) => in_array('11', $process->command, true)
            ? Process::result(output: "KA01AB1234\nTN09CD5678\n")
            : Process::result(output: "KA01AB1234\n"));
        $this->post($url, ['photo' => UploadedFile::fake()->createWithContent('ambig.png', $png)], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        Process::assertRanTimes(fn ($process): bool => in_array('6', $process->command, true), 1);

        // 4. Both passes empty -> 422
        Process::fake(fn () => Process::result(output: "HELLO WORLD\n"));
        $this->post($url, ['photo' => UploadedFile::fake()->createWithContent('empty.png', $png)], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        // 5. Executable exception -> 503
        Process::fake(function (): never {
            throw new ProcessRuntimeException('OCR failed');
        });
        $this->post($url, ['photo' => UploadedFile::fake()->createWithContent('timeout.png', $png)], ['Accept' => 'application/json'])
            ->assertServiceUnavailable();
    }

    public function test_hsrp_ind_prefix_preprocessing_and_gps_coordinate_persistence(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII=');
        config(['udo.plate_ocr_executable' => 'test-tesseract']);
        $admin = $this->staff(StaffRole::Admin, '+919870001102');
        $seller = $this->staff(StaffRole::Salesperson, '+919870001103');
        ConsentText::create(['version' => 'gps-v1', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Terms.', 'active' => true]);
        $issued = app(QrTokenService::class)->issueGeneral($seller);

        // Single-line HSRP IND prefix normalization ("INDKA01AB1234" -> "KA01AB1234").
        Process::fake(fn () => Process::result(output: "INDKA01AB1234\n"));
        $this->post(route('public.qr.plate', $issued['token']), [
            'photo' => UploadedFile::fake()->createWithContent('hsrp.png', $png),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.registration_number', 'KA01AB1234');

        // GPS coordinates persist on Public QR submission and appear on Admin Lead Details; invalid latitude rejects.
        $this->postJson($issued['qr_url'].'/leads', [
            'name' => 'GPS Outbound Test',
            'wa_number' => '9870001104',
            'consent' => true,
            'submission_key' => (string) Str::uuid(),
            'latitude' => '95.000000',
            'longitude' => '76.955832',
        ])->assertUnprocessable()->assertJsonValidationErrors('latitude');

        $this->postJson($issued['qr_url'].'/leads', [
            'name' => 'GPS Valid Lead',
            'wa_number' => '9870001105',
            'consent' => true,
            'submission_key' => (string) Str::uuid(),
            'latitude' => '11.016845',
            'longitude' => '76.955832',
            'location_description' => 'Coimbatore Auto Stand',
        ])->assertCreated();

        $gpsLead = Lead::where('name', 'GPS Valid Lead')->sole();
        $this->assertEqualsWithDelta(11.016845, $gpsLead->latitude, 0.00001);
        $this->assertEqualsWithDelta(76.955832, $gpsLead->longitude, 0.00001);

        $this->actingAs($admin, 'web')
            ->get(route('admin.leads.show', $gpsLead))
            ->assertOk()
            ->assertSee('11.016845, 76.955832')
            ->assertSee('Coimbatore Auto Stand');
    }

    public function test_plate_scan_dimension_cap_temp_cleanup_and_rate_limit(): void
    {
        config(['udo.plate_ocr_executable' => 'test-tesseract']);
        $seller = $this->staff(StaffRole::Salesperson, '+919870001106');
        $issued = app(QrTokenService::class)->issueGeneral($seller);
        $url = route('public.qr.plate', $issued['token']);

        // Dimensions above 6000px must be rejected cleanly before GD pixel decoding.
        $this->post($url, [
            'photo' => UploadedFile::fake()->image('oversized.png', 6001, 1),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('photo');

        // Valid oversized camera dimensions (2400x1600) downscale cleanly without leaving temp files behind.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII=');
        Process::fake(fn () => Process::result(output: "TN 09 CD 5678\n"));
        $this->post($url, [
            'photo' => UploadedFile::fake()->image('camera.jpg', 2400, 1600),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.registration_number', 'TN09CD5678');

        $this->assertSame([], glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'udo_ocr_*') ?: []);

        // Dedicated OCR route throttle allows 12 scans/min per QR token and rejects the 13th.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->post($url, [
                'photo' => UploadedFile::fake()->createWithContent("scan-{$attempt}.png", $png),
            ], ['Accept' => 'application/json'])->assertOk();
        }

        $this->post($url, [
            'photo' => UploadedFile::fake()->createWithContent('scan-limit.png', $png),
        ], ['Accept' => 'application/json'])->assertTooManyRequests();
    }

    public function test_non_blocking_duplicate_plate_warning_and_all_plan_lead_filters(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919870001201');
        $sellerA = $this->staff(StaffRole::Salesperson, '+919870001202');
        $sellerB = $this->staff(StaffRole::Salesperson, '+919870001203');
        $stand = AutoStand::create(['name' => 'Filter Stand', 'locality' => 'West', 'auto_count' => 15, 'active' => true]);
        ConsentText::create(['version' => 'gap-v1', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Terms.', 'active' => true]);

        $issued = app(QrTokenService::class)->issueGeneral($sellerA);

        $this->postJson(route('public.qr.plate-check', $issued['token']), ['registration_number' => 'KA 01 AB 1234'])
            ->assertOk()
            ->assertExactJson(['data' => ['duplicate' => false]]);

        $qrLead = Lead::create([
            'name' => 'Alpha Shared Driver',
            'wa_number' => '+919870001210',
            'source' => 'qr',
            'stand_id' => $stand->id,
            'salesperson_id' => $sellerA->id,
            'status' => LeadStatus::TestDriveScheduled,
            'purchase_interest' => true,
            'test_drive_response' => true,
            'driver_vehicle_details' => ['registration_number' => 'KA01AB1234'],
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $showroom = Showroom::create(['name' => 'Filter Showroom', 'address' => 'Main Rd', 'active' => true]);
        TestDrive::create([
            'lead_id' => $qrLead->id,
            'showroom_id' => $showroom->id,
            'date' => now('Asia/Kolkata')->toDateString(),
            'time_slot' => '10:00',
            'booked_at' => now('UTC'),
        ]);

        // Public QR check detects normalized match without leaking PII, and still permits second driver registration
        $checkResp = $this->postJson(route('public.qr.plate-check', $issued['token']), ['registration_number' => 'ka-01 ab 1234'])
            ->assertOk()
            ->assertExactJson(['data' => ['duplicate' => true]]);
        $this->assertStringNotContainsString('Alpha Shared Driver', $checkResp->getContent());
        $this->assertStringNotContainsString($qrLead->wa_number, $checkResp->getContent());

        // Mobile API duplicate plate check supports ignore_lead_id and allows saving shared plate
        Sanctum::actingAs($sellerB);
        $this->postJson('/api/v1/leads/plate-check', ['registration_number' => 'KA 01-AB 1234'])
            ->assertOk()
            ->assertExactJson(['data' => ['duplicate' => true]]);
        $this->postJson('/api/v1/leads/plate-check', ['registration_number' => 'KA01AB1234', 'ignore_lead_id' => $qrLead->id])
            ->assertOk()
            ->assertExactJson(['data' => ['duplicate' => false]]);
        $this->postJson('/api/v1/leads', [
            'name' => 'Beta CoDriver',
            'wa_number' => '9870001211',
            'submission_key' => (string) Str::uuid(),
            'driver_vehicle_details' => ['registration_number' => 'ka 01 ab 1234'],
        ])->assertCreated();

        // Capture a portal referral linked to $qrLead
        $this->actingAs($admin, 'web')->post(route('admin.referrals.store'), [
            'referrer_lead_id' => $qrLead->id,
            'name' => 'Gamma Referred',
            'wa_number' => '9870001212',
            'submission_key' => (string) Str::uuid(),
        ])->assertRedirect();

        // Plan §4.1 Lead Filters: date, stand, salesperson, classification, source, referral, interest, test-drive stage
        $today = now('Asia/Kolkata')->toDateString();
        $this->actingAs($admin, 'web')
            ->get(route('admin.leads.index', ['referral' => 'yes']))
            ->assertOk()
            ->assertSee('Gamma Referred')
            ->assertDontSee(route('admin.leads.show', $qrLead))
            ->assertDontSee('Beta CoDriver');

        $this->get(route('admin.leads.index', ['referral' => 'no']))
            ->assertOk()
            ->assertSee('Alpha Shared Driver')
            ->assertSee('Beta CoDriver')
            ->assertDontSee('Gamma Referred');

        $this->get(route('admin.leads.index', [
            'from' => $today,
            'to' => $today,
            'stand_id' => $stand->id,
            'salesperson_id' => $sellerA->id,
            'classification' => 'E',
            'source' => 'qr',
            'referral' => 'no',
            'purchase_interest' => 'yes',
            'test_drive_stage' => 'scheduled',
        ]))
            ->assertOk()
            ->assertSee('Alpha Shared Driver')
            ->assertDontSee('Beta CoDriver')
            ->assertDontSee('Gamma Referred');
    }

    public function test_finance_assistance_routes_consistently_across_both_journeys_and_safely_handles_invalid_recipient(): void
    {
        Queue::fake();
        $seller = $this->staff(StaffRole::Salesperson, '+919870001301');
        $financeUser = $this->staff(StaffRole::Salesperson, '+919870001302');
        $otherSeller = $this->staff(StaffRole::Salesperson, '+919870001303');
        $showroomUser = User::create([
            'name' => 'Ineligible Showroom',
            'mobile' => '+919870001304',
            'role' => StaffRole::ShowroomStaff,
            'active' => true,
        ]);
        $consent = ConsentText::create(['version' => 'fin-v1', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Terms.', 'active' => true]);

        // 1. Documented journey with valid configured finance recipient
        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => false,
            'udo.finance_recipient_id' => $financeUser->id,
            'udo.follow_up_automation.minutes.finance' => 60,
        ]);
        $leadDoc = Lead::create([
            'name' => 'Doc Fin Driver',
            'wa_number' => '+919870001310',
            'source' => 'qr',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::CatalogSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        Consent::create([
            'lead_id' => $leadDoc->id,
            'consent_text_id' => $consent->id,
            'purpose' => $consent->purpose,
            'text_version' => $consent->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subMinutes(5),
        ]);
        $tdPrompt = MessageLog::create([
            'lead_id' => $leadDoc->id,
            'direction' => 'out',
            'message_type' => 'session_buttons',
            'provider_id' => 'wamid.fin.td',
            'status' => 'sent',
            'sent_at' => now('UTC')->subMinutes(2),
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_QUESTION],
        ]);

        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('test_drive_requested', $inbound->handle('fin-td-1', $leadDoc->wa_number, 'button', [
            'button_id' => 'test_drive_yes',
            'reply_to' => $tdPrompt->provider_id,
        ], CarbonImmutable::now('UTC')->subSecond()));

        $finPrompt = $leadDoc->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::FINANCE_ASSISTANCE)->latest('id')->firstOrFail();
        $finPrompt->update(['provider_id' => 'wamid.fin.doc', 'status' => 'sent', 'sent_at' => now('UTC')->subSecond()]);

        $this->assertSame('finance_assistance_recorded', $inbound->handle('fin-doc-1', $leadDoc->wa_number, 'button', [
            'button_id' => 'finance_assistance:yes',
            'reply_to' => $finPrompt->provider_id,
        ], CarbonImmutable::now('UTC')));
        $this->assertSame('ignored', $inbound->handle('fin-doc-dup', $leadDoc->wa_number, 'button', [
            'button_id' => 'finance_assistance:yes',
            'reply_to' => $finPrompt->provider_id,
        ], CarbonImmutable::now('UTC')));

        $this->assertTrue($leadDoc->fresh()->finance_assistance);
        $this->assertSame($seller->id, $leadDoc->fresh()->salesperson_id);
        $this->assertSame(1, WhatsAppFollowUpTask::where('lead_id', $leadDoc->id)->where('purpose', 'test_drive_response')->where('assigned_staff_id', $seller->id)->count());
        $waFinTask = WhatsAppFollowUpTask::where('lead_id', $leadDoc->id)->where('purpose', 'finance_assistance')->sole();
        $this->assertSame($financeUser->id, $waFinTask->assigned_staff_id);
        $this->assertSame(1, StaffNotification::where('user_id', $financeUser->id)->where('lead_id', $leadDoc->id)->where('type', 'whatsapp_follow_up')->count());
        $this->assertSame(0, StaffNotification::where('user_id', $seller->id)->where('lead_id', $leadDoc->id)->where('subject', 'Finance follow-up requested')->count());

        // Finance user sees assigned task and masked lead via Mobile API; unauthorized seller gets 404
        Sanctum::actingAs($financeUser);
        $this->getJson('/api/v1/whatsapp-follow-ups')->assertOk()->assertJsonPath('data.0.id', $waFinTask->id);
        $this->getJson("/api/v1/leads/{$leadDoc->id}")->assertOk()->assertDontSee($leadDoc->wa_number);
        Sanctum::actingAs($otherSeller);
        $this->postJson("/api/v1/whatsapp-follow-ups/{$waFinTask->id}/complete")->assertNotFound();
        $this->getJson("/api/v1/leads/{$leadDoc->id}")->assertNotFound();
        Sanctum::actingAs($financeUser);
        $this->postJson("/api/v1/whatsapp-follow-ups/{$waFinTask->id}/complete")->assertNoContent();
        $this->assertSame('completed', $waFinTask->fresh()->status);

        // 2. Client journey with invalid/ineligible recipient falls back safely to salesperson and deduplicates per consent
        config([
            'udo.whatsapp_documented_journey' => false,
            'udo.client_whatsapp_journey' => true,
            'udo.finance_recipient_id' => $showroomUser->id,
        ]);
        $leadCli = Lead::create([
            'name' => 'Cli Fin Driver',
            'wa_number' => '+919870001311',
            'source' => 'qr',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::WhatsappSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        Consent::create([
            'lead_id' => $leadCli->id,
            'consent_text_id' => $consent->id,
            'purpose' => $consent->purpose,
            'text_version' => $consent->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subMinutes(5),
        ]);
        MessageLog::create([
            'lead_id' => $leadCli->id,
            'direction' => 'out',
            'message_type' => 'template',
            'provider_id' => 'wamid.fin.cli',
            'status' => 'sent',
            'sent_at' => now('UTC')->subMinute(),
            'payload_redacted' => ['logical_template' => 'finance_question'],
        ]);
        $this->assertSame('finance_assistance_recorded', $inbound->handle('fin-cli-1', $leadCli->wa_number, 'button', [
            'button_id' => 'finance_assistance:yes',
            'reply_to' => 'wamid.fin.cli',
        ], CarbonImmutable::now('UTC')));
        $this->assertSame(1, StaffNotification::where('user_id', $seller->id)->where('lead_id', $leadCli->id)->where('type', 'finance_assistance')->count());
        $this->assertSame(0, FollowUpTask::where('lead_id', $leadCli->id)->count());
        $this->assertSame(0, StaffNotification::where('user_id', $showroomUser->id)->count());

        // 3. Client journey with valid configured finance recipient assigns Finance task and routes notification once per consent
        config(['udo.finance_recipient_id' => $financeUser->id]);
        $leadCliValid = Lead::create([
            'name' => 'Cli Fin Valid Driver',
            'wa_number' => '+919870001312',
            'source' => 'qr',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::WhatsappSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        Consent::create([
            'lead_id' => $leadCliValid->id,
            'consent_text_id' => $consent->id,
            'purpose' => $consent->purpose,
            'text_version' => $consent->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subMinutes(5),
        ]);
        MessageLog::create([
            'lead_id' => $leadCliValid->id,
            'direction' => 'out',
            'message_type' => 'template',
            'provider_id' => 'wamid.fin.cli.valid',
            'status' => 'sent',
            'sent_at' => now('UTC')->subMinute(),
            'payload_redacted' => ['logical_template' => 'finance_question'],
        ]);
        $this->assertSame('finance_assistance_recorded', $inbound->handle('fin-cli-v1', $leadCliValid->wa_number, 'button', [
            'button_id' => 'finance_assistance:yes',
            'reply_to' => 'wamid.fin.cli.valid',
        ], CarbonImmutable::now('UTC')));
        $this->assertSame('finance_assistance_recorded', $inbound->handle('fin-cli-v2', $leadCliValid->wa_number, 'button', [
            'button_id' => 'finance_assistance:yes',
            'reply_to' => 'wamid.fin.cli.valid',
        ], CarbonImmutable::now('UTC')));
        $this->assertSame(1, StaffNotification::where('user_id', $financeUser->id)->where('lead_id', $leadCliValid->id)->where('type', 'finance_assistance')->count());
        $this->assertSame(1, FollowUpTask::where('lead_id', $leadCliValid->id)->where('salesperson_id', $financeUser->id)->count());
    }

    public function test_all_fifteen_meta_templates_validate_approval_dispatch_out_of_window_and_respect_stop(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_waba_id' => '2526638381145363',
            'udo.whatsapp_phone_number_id' => '10002',
            'udo.whatsapp_graph_version' => 'v22.0',
            'udo.whatsapp_access_token' => 'test-token',
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => true,
            'udo.referral_intake' => 'web',
            'udo.public_url' => 'https://udo.test',
        ]);

        $map = [
            TemplateRegistry::FIRST_CONTACT => ['name' => 'mahindra_udo_staging_first_contact', 'language' => 'en_US'],
            TemplateRegistry::FIRST_CONTACT_REFERRAL => ['name' => 'mahindra_udo_staging_referral_welcome', 'language' => 'en_US'],
            TemplateRegistry::CATALOG_PDF => ['name' => 'mahindra_udo_staging_catalog_pdf', 'language' => 'en_US'],
            TemplateRegistry::TEST_DRIVE_QUESTION => ['name' => 'mahindra_udo_staging_test_drive_question', 'language' => 'en_US'],
            TemplateRegistry::TEST_DRIVE_CONFIRMATION => ['name' => 'mahindra_udo_staging_booking_confirmation', 'language' => 'en_US'],
            TemplateRegistry::PURCHASE_INTEREST => ['name' => 'mahindra_udo_staging_purchase_interest', 'language' => 'en_US'],
            TemplateRegistry::FINANCE_ASSISTANCE => ['name' => 'mahindra_udo_staging_finance_assistance', 'language' => 'en_US'],
            TemplateRegistry::TEST_DRIVE_FEEDBACK => ['name' => 'mahindra_udo_staging_test_drive_feedback', 'language' => 'en_US'],
            TemplateRegistry::DECLINE_THANKS => ['name' => 'mahindra_udo_staging_decline_thanks', 'language' => 'en_US'],
            TemplateRegistry::PURCHASE_UPDATE => ['name' => 'mahindra_udo_staging_purchase_update', 'language' => 'en_US'],
            'vehicle_purchased' => ['name' => 'mahindra_udo_staging_purchase_update', 'language' => 'en_US'],
            'purchase_interest_question' => ['name' => 'mahindra_udo_staging_purchase_interest', 'language' => 'en_US'],
            'purchase_interest_thanks' => ['name' => 'mahindra_udo_staging_purchase_thanks', 'language' => 'en_US'],
            'finance_question' => ['name' => 'mahindra_udo_staging_finance_assistance', 'language' => 'en_US'],
            'test_drive_feedback_question' => ['name' => 'mahindra_udo_staging_client_feedback', 'language' => 'en_US'],
            'vehicle_booking_question' => ['name' => 'mahindra_udo_staging_booking_question', 'language' => 'en_US'],
            'advance_payment_received' => ['name' => 'mahindra_udo_staging_advance_received', 'language' => 'en_US'],
            'order_confirmed' => ['name' => 'mahindra_udo_staging_order_confirmed', 'language' => 'en_US'],
        ];
        AppSetting::singleton()->update(['template_map' => $map]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/message_templates')) {
                $name = $request['name'] ?? '';
                if ($name === 'mahindra_udo_staging_order_confirmed') {
                    return Http::response(['data' => [['name' => $name, 'language' => 'en_US', 'status' => 'PENDING']]]);
                }

                return Http::response(['data' => [['name' => $name, 'language' => 'en_US', 'status' => 'APPROVED']]]);
            }

            return Http::response(['messages' => [['id' => 'wamid.tpl.'.Str::random(8)]]]);
        });

        $admin = $this->staff(StaffRole::Admin, '+919870001401');
        $seller = $this->staff(StaffRole::Salesperson, '+919870001402');
        $stand = AutoStand::create(['name' => 'Tpl Stand', 'locality' => 'Central', 'auto_count' => 10, 'active' => true]);
        $model = VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true]);
        CatalogAsset::create([
            'model_id' => $model->id,
            'language' => 'en',
            'file_type' => 'pdf',
            'original_name' => 'udo.pdf',
            'mime' => 'application/pdf',
            'size' => 12,
            'storage_key' => 'catalog/udo-test.pdf',
            'version' => 'v1',
            'approved' => true,
            'approved_by' => $admin->id,
            'approved_at' => now('UTC'),
        ]);
        Storage::disk('local')->put('catalog/udo-test.pdf', '%PDF-1.4');
        $consent = ConsentText::create(['version' => 'tpl-v1', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Terms.', 'active' => true]);

        $lead = Lead::create([
            'name' => 'Template OutOfWindow Driver',
            'wa_number' => '+919870001410',
            'source' => 'qr',
            'stand_id' => $stand->id,
            'salesperson_id' => $seller->id,
            'model_id' => $model->id,
            'status' => LeadStatus::CatalogSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC')->subDays(2),
        ]);
        Consent::create([
            'lead_id' => $lead->id,
            'consent_text_id' => $consent->id,
            'purpose' => $consent->purpose,
            'text_version' => $consent->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subDays(2),
        ]);
        $showroom = Showroom::create(['name' => 'Tpl Showroom', 'address' => '100 Main Rd', 'active' => true]);
        $drive = TestDrive::create([
            'lead_id' => $lead->id,
            'showroom_id' => $showroom->id,
            'date' => now('Asia/Kolkata')->toDateString(),
            'time_slot' => '11:00',
            'booked_at' => now('UTC')->subHour(),
            'attendance' => 'attended',
            'attended_at' => now('UTC')->subMinutes(30),
        ]);

        $outbound = app(OutboundMessageService::class);
        $outbound->queueJourneyMessage($lead, TemplateRegistry::PURCHASE_INTEREST);
        $outbound->queueJourneyMessage($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        $outbound->queueJourneyMessage($lead, TemplateRegistry::TEST_DRIVE_FEEDBACK, $drive);
        $outbound->queueDeclineThanks($lead, 'tpl:decline:1');
        $outbound->queueCustomerTemplate($lead, 'purchase_interest_thanks', 'tpl:pthanks:1');
        $outbound->queueCustomerTemplate($lead, 'vehicle_booking_question', 'tpl:booking:1');
        $outbound->queueCustomerTemplate($lead, 'advance_payment_received', 'tpl:adv:1');
        $outbound->queueCustomerTemplate($lead, 'test_drive_feedback_question', 'tpl:cfb:1');
        $outbound->queueJourneyMessage($lead, TemplateRegistry::PURCHASE_UPDATE);
        $pendingOrder = $outbound->queueCustomerTemplate($lead, 'order_confirmed', 'tpl:order:1');

        $this->assertNotNull($pendingOrder);
        $this->assertSame('queued', $pendingOrder->fresh()->status);
        $this->assertSame(TemplateRegistry::APPROVAL_PENDING, $pendingOrder->fresh()->error_code);

        $dupDecline = $outbound->queueDeclineThanks($lead, 'tpl:decline:2');
        $this->assertSame(1, $lead->messageLogs()->where('template_name', 'mahindra_udo_staging_decline_thanks')->count());
        $this->assertNotNull($dupDecline);

        Http::assertSent(fn ($req) => data_get($req->data(), 'template.name') === 'mahindra_udo_staging_decline_thanks'
            && count((array) data_get($req->data(), 'template.components.0.parameters', [])) === 2
            && data_get($req->data(), 'template.components.0.parameters.0.text') === 'Template OutOfWindow Driver'
            && str_starts_with((string) data_get($req->data(), 'template.components.0.parameters.1.text'), 'https://udo.test/p/r/'));
        Http::assertSent(fn ($req) => data_get($req->data(), 'template.name') === 'mahindra_udo_staging_purchase_interest'
            && data_get($req->data(), 'template.components.0.parameters.0.payload') === 'purchase_interest:yes'
            && data_get($req->data(), 'template.components.1.parameters.0.payload') === 'purchase_interest:no');
        Http::assertSent(fn ($req) => data_get($req->data(), 'template.name') === 'mahindra_udo_staging_finance_assistance'
            && data_get($req->data(), 'template.components.0.parameters.0.payload') === 'finance_assistance:yes');
        Http::assertSent(fn ($req) => data_get($req->data(), 'template.name') === 'mahindra_udo_staging_booking_question'
            && data_get($req->data(), 'template.components.0.parameters.0.payload') === 'booking_response:yes');
        Http::assertSent(fn ($req) => data_get($req->data(), 'template.name') === 'mahindra_udo_staging_purchase_thanks'
            && data_get($req->data(), 'template.components') === null);
        Http::assertSent(fn ($req) => data_get($req->data(), 'template.name') === 'mahindra_udo_staging_advance_received'
            && data_get($req->data(), 'template.components') === null);
        Http::assertSent(fn ($req) => data_get($req->data(), 'template.name') === 'mahindra_udo_staging_client_feedback'
            && data_get($req->data(), 'template.components') === null);
        Http::assertNotSent(fn ($req) => data_get($req->data(), 'template.name') === 'mahindra_udo_staging_order_confirmed');

        app(ConsentWithdrawalService::class)->withdraw($lead->fresh(), 'whatsapp_stop');
        Http::fake([
            '*message_templates*' => Http::response(['data' => [['name' => 'mahindra_udo_staging_order_confirmed', 'language' => 'en_US', 'status' => 'APPROVED']]]),
            '*/messages' => Http::response(['messages' => [['id' => 'wamid.should.not.send']]]),
        ]);
        $outbound->resumeApprovedMessages();
        $this->assertSame('failed', $pendingOrder->fresh()->status);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '/messages'));
    }

    public function test_website_chatbot_duplicate_and_unconfigured_routing_edge_cases(): void
    {
        config([
            'udo.website_sales_assignee_id' => null,
            'udo.website_sales_notice' => null,
            'udo.sales_contact' => null,
            'udo.chatbot.service_assignee_id' => null,
            'udo.chatbot.service_notice' => null,
            'udo.service_contact' => null,
        ]);

        // Unconfigured portal/chatbot endpoint stays hidden cleanly (404).
        $this->postJson(route('public.assistance.chat'), ['action' => 'welcome'])->assertNotFound();

        // With sales contact configured but no assignee/notice, invalid actions validate (422) and callbacks fail safely (503).
        config(['udo.sales_contact' => '+919870001599']);
        $this->postJson(route('public.assistance.chat'), ['action' => 'unknown_option'])
            ->assertStatus(422);

        $this->postJson(route('public.assistance.chat'), [
            'action' => 'submit_sales_enquiry',
            'name' => 'No Route Driver',
            'wa_number' => '9870001501',
            'submission_key' => (string) Str::uuid(),
            'phone_contact_requested' => 1,
        ])->assertStatus(503);
        $this->assertSame(0, Lead::where('wa_number', '+919870001501')->count());

        $this->postJson(route('public.assistance.chat'), [
            'action' => 'submit_service_callback',
            'name' => 'No Service Driver',
            'wa_number' => '9870001502',
            'submission_key' => (string) Str::uuid(),
            'phone_contact_requested' => 1,
        ])->assertStatus(503);

        $seller = $this->staff(StaffRole::Salesperson, '+919870001503');
        config([
            'udo.website_sales_assignee_id' => $seller->id,
            'udo.website_sales_notice' => 'Our CAI Mahindra sales team will contact you shortly.',
        ]);
        Lead::create([
            'name' => 'Initial Chatbot Lead',
            'wa_number' => '+919870001504',
            'source' => 'website',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);

        $this->postJson(route('public.assistance.chat'), [
            'action' => 'submit_sales_enquiry',
            'name' => 'Duplicate Chatbot Lead',
            'wa_number' => '9870001504',
            'submission_key' => (string) Str::uuid(),
            'phone_contact_requested' => 1,
        ])->assertOk();

        $leads = Lead::where('wa_number', '+919870001504')->get();
        $this->assertCount(1, $leads);
    }

    public function test_provider_independent_vahan_lookup_prepares_sanitized_fields_audits_and_falls_back_safely(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '+919870001601');
        $stand = AutoStand::create(['name' => 'Vahan Stand', 'locality' => 'Central', 'auto_count' => 10, 'active' => true]);
        ConsentText::create(['version' => 'vahan-v1', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Terms.', 'active' => true]);

        Sanctum::actingAs($seller);
        $visitId = $this->postJson("/api/v1/stands/{$stand->id}/visits")->assertCreated()->json('data.id');
        $qrUrl = $this->postJson("/api/v1/visits/{$visitId}/qr")->assertCreated()->json('data.qr_url');

        config([
            'udo.plate_ocr_executable' => 'test-tesseract',
            'udo.vahan.enabled' => false,
            'udo.vahan.driver' => 'disabled',
        ]);
        Process::fake(fn () => Process::result(output: "TN 09 CD 5678\n"));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII=');

        // 1. Default unconfigured VAHAN returns disabled cleanly with manual fallback intact.
        $this->post($qrUrl.'/plate', [
            'photo' => UploadedFile::fake()->createWithContent('plate.png', $png),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'registration_number' => 'TN09CD5678',
                    'vahan_status' => 'disabled',
                    'vehicle' => [],
                ],
            ]);
        $this->assertSame(0, AuditLog::where('action', 'vahan.lookup')->count());

        // 2. Enabled with an authorized gateway populates sanitized documented fields only and audits without raw plate/PII.
        app()->instance(VahanLookupGateway::class, new class implements VahanLookupGateway
        {
            public function lookup(string $registrationNumber, int $timeoutSeconds): VahanLookupResult
            {
                return VahanLookupResult::found([
                    'brand' => 'Bajaj',
                    'fuel_type' => 'petrol_cng',
                    'vehicle_age' => 4,
                    'usage' => 'passenger',
                    'owner_name' => 'SECRET PII SHOULD STRIP',
                    'chassis_no' => 'SECRET CHASSIS',
                ]);
            }
        });
        config([
            'udo.vahan.enabled' => true,
            'udo.vahan.driver' => 'authorized_test_stub',
            'udo.vahan.rate_per_minute' => 2,
        ]);

        $this->post($qrUrl.'/plate', [
            'photo' => UploadedFile::fake()->createWithContent('plate.png', $png),
            'vehicle_lookup_consent' => '1',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'registration_number' => 'TN09CD5678',
                    'vahan_status' => 'found',
                    'vehicle' => [
                        'brand' => 'Bajaj',
                        'fuel_type' => 'petrol_cng',
                        'vehicle_age' => 4,
                        'usage' => 'passenger',
                    ],
                ],
            ]);

        $audit = AuditLog::where('action', 'vahan.lookup')->sole();
        $this->assertSame('found', $audit->after_json['status']);
        $this->assertSame(['brand', 'fuel_type', 'usage', 'vehicle_age'], collect($audit->after_json['populated_fields'])->sort()->values()->all());
        $this->assertStringNotContainsString('TN09CD5678', json_encode($audit->after_json));

        // 3. Gateway failure degrades safely without blocking QR registration.
        app()->instance(VahanLookupGateway::class, new class implements VahanLookupGateway
        {
            public function lookup(string $registrationNumber, int $timeoutSeconds): VahanLookupResult
            {
                throw new RuntimeException('Provider timed out');
            }
        });

        $this->post($qrUrl.'/plate', [
            'photo' => UploadedFile::fake()->createWithContent('plate.png', $png),
            'vehicle_lookup_consent' => '1',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.vahan_status', 'unavailable')
            ->assertJsonPath('data.vehicle', []);

        // 4. Rate limit protects provider quota and keeps registration unblocked.
        $this->post($qrUrl.'/plate', [
            'photo' => UploadedFile::fake()->createWithContent('plate.png', $png),
            'vehicle_lookup_consent' => '1',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.vahan_status', 'rate_limited');

        RateLimiter::clear('vahan-lookup:'.hash_hmac('sha256', '127.0.0.1', (string) config('app.key')));
    }

    public function test_end_to_end_whatsapp_booking_advance_order_purchase_and_chatbot_workflows(): void
    {
        Queue::fake();
        config([
            'udo.whatsapp_driver' => 'fake',
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => true,
            'udo.order_status_source' => 'staff',
            'udo.whatsapp_feedback_alert_below' => 3,
            'udo.chatbot.enabled' => true,
            'udo.website_sales_assignee_id' => null,
            'udo.service_contact' => '+919870001799',
        ]);

        AppSetting::singleton()->update([
            'template_map' => [
                'first_contact' => ['name' => 'mahindra_udo_staging_first_contact', 'language' => 'en_US'],
                'first_contact_referral' => ['name' => 'mahindra_udo_staging_referral_welcome', 'language' => 'en_US'],
                'catalog_pdf' => ['name' => 'mahindra_udo_staging_catalog_pdf', 'language' => 'en_US'],
                'purchase_interest' => ['name' => 'mahindra_udo_staging_purchase_interest', 'language' => 'en_US'],
                'test_drive_question' => ['name' => 'mahindra_udo_staging_test_drive_question', 'language' => 'en_US'],
                'finance_assistance' => ['name' => 'mahindra_udo_staging_finance_assistance', 'language' => 'en_US'],
                'test_drive_confirmation' => ['name' => 'mahindra_udo_staging_booking_confirmation', 'language' => 'en_US'],
                'test_drive_feedback' => ['name' => 'mahindra_udo_staging_test_drive_feedback', 'language' => 'en_US'],
                'decline_thanks' => ['name' => 'mahindra_udo_staging_decline_thanks', 'language' => 'en_US'],
                'purchase_update' => ['name' => 'mahindra_udo_staging_purchase_update', 'language' => 'en_US'],
                'vehicle_purchased' => ['name' => 'mahindra_udo_staging_purchase_update', 'language' => 'en_US'],
                'vehicle_booking_question' => ['name' => 'mahindra_udo_staging_booking_question', 'language' => 'en_US'],
                'advance_payment_received' => ['name' => 'mahindra_udo_staging_advance_received', 'language' => 'en_US'],
                'order_confirmed' => ['name' => 'mahindra_udo_staging_order_confirmed', 'language' => 'en_US'],
            ],
        ]);

        $admin = $this->staff(StaffRole::Admin, '+919870001701');
        $seller = $this->staff(StaffRole::Salesperson, '+919870001702');
        config(['udo.website_sales_assignee_id' => $seller->id, 'udo.website_sales_notice' => 'Sales callback scheduled.']);
        $consent = ConsentText::create(['version' => 'e2e-v1', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Terms.', 'active' => true]);

        $lead = Lead::create([
            'name' => 'Workflow E2E Driver',
            'wa_number' => '+919870001710',
            'source' => 'qr',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::TestDriveCompleted,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        Consent::create([
            'lead_id' => $lead->id,
            'consent_text_id' => $consent->id,
            'purpose' => $consent->purpose,
            'text_version' => $consent->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subMinutes(30),
        ]);
        $showroom = Showroom::create(['name' => 'E2E Showroom', 'address' => '100 Main Rd', 'active' => true]);
        $drive = TestDrive::create([
            'lead_id' => $lead->id,
            'showroom_id' => $showroom->id,
            'date' => now('Asia/Kolkata')->toDateString(),
            'time_slot' => '11:00',
            'booked_at' => now('UTC')->subMinutes(20),
            'attendance' => 'attended',
            'attended_at' => now('UTC')->subMinutes(5),
        ]);

        // Booking question -> Advance -> Order Confirmed -> Verified Purchase (deduplicated purchase update).
        $this->actingAs($admin, 'web')
            ->patch(route('admin.leads.classification', $lead), ['classification' => LeadClassification::Booked->value])
            ->assertRedirect();
        $bookingPrompt = MessageLog::where('lead_id', $lead->id)
            ->where('template_name', 'mahindra_udo_staging_booking_question')
            ->firstOrFail();
        $bookingPrompt->update(['provider_id' => 'wamid.booking.prompt.1', 'status' => 'sent', 'sent_at' => now('UTC')->subSeconds(10)]);

        $inbound = app(InboundMessageHandler::class);
        $inbound->handle(
            'wamid.in.booking.yes',
            '+919870001710',
            'button',
            [
                'button_id' => 'booking_response:yes',
                'reply_to' => 'wamid.booking.prompt.1',
                'provider_event' => false,
            ],
            CarbonImmutable::now('UTC'),
        );
        $this->assertTrue((bool) $lead->fresh()->booking_response);

        $this->post(route('admin.leads.order-status', $lead), ['event' => 'advance_payment_received'])->assertRedirect();
        $this->post(route('admin.leads.order-status', $lead), ['event' => 'order_confirmed'])->assertRedirect();
        $this->post(route('admin.leads.purchase', $lead), ['invoice_number' => 'INV-E2E-1'])->assertRedirect();

        $this->assertDatabaseHas('message_logs', ['lead_id' => $lead->id, 'template_name' => 'mahindra_udo_staging_advance_received']);
        $this->assertDatabaseHas('message_logs', ['lead_id' => $lead->id, 'template_name' => 'mahindra_udo_staging_order_confirmed']);
        $this->assertSame(1, MessageLog::where('lead_id', $lead->id)->where('template_name', 'mahindra_udo_staging_purchase_update')->count());

        // Feedback below threshold triggers admin alert & persists rating + text.
        $feedbackPrompt = app(OutboundMessageService::class)->queueJourneyMessage($lead->fresh(), TemplateRegistry::TEST_DRIVE_FEEDBACK, $drive);
        $this->assertNotNull($feedbackPrompt);
        $feedbackPrompt->update(['provider_id' => 'wamid.fb.prompt.1', 'status' => 'sent', 'sent_at' => now('UTC')->subSeconds(5)]);

        $inbound->handle(
            'wamid.in.feedback.1',
            '+919870001710',
            'text',
            [
                'text' => 'FEEDBACK 2 Delayed handover',
                'reply_to' => 'wamid.fb.prompt.1',
                'provider_event' => false,
            ],
            CarbonImmutable::now('UTC'),
        );
        $this->assertSame(2, $drive->fresh()->feedback_rating);
        $this->assertSame('Delayed handover', $drive->fresh()->feedback_text);
        $this->assertDatabaseHas('staff_notifications', ['user_id' => $admin->id, 'lead_id' => $lead->id, 'type' => 'low_test_drive_rating']);

        // WhatsApp chatbot Sales & Service welcome/isolation for unknown caller, followed by STOP suppression.
        $this->assertSame('chat_welcome_sent', $inbound->handle('wamid.bot.hi', '+919870001788', 'text', ['text' => 'Hi'], CarbonImmutable::now('UTC')));
        $this->assertSame('chat_service_sent', $inbound->handle('wamid.bot.srv', '+919870001788', 'button', ['button_id' => 'chat:service'], CarbonImmutable::now('UTC')));
        $this->assertSame('opted_out', $inbound->handle('wamid.bot.stop', '+919870001788', 'text', ['text' => 'STOP'], CarbonImmutable::now('UTC')));
        $this->assertDatabaseHas('suppressions', ['number_hash' => MobileNumber::hashForSuppression('+919870001788')]);
    }

    private function staff(StaffRole $role, string $mobile): User
    {
        return User::create([
            'name' => 'Test '.$role->value,
            'mobile' => $mobile,
            'role' => $role,
            'active' => true,
        ]);
    }
}
