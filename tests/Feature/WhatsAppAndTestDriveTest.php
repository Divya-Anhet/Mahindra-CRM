<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\AutoStand;
use App\Models\CatalogAsset;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Purchase;
use App\Models\Showroom;
use App\Models\Suppression;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\VehicleModel;
use App\Models\Visit;
use App\Services\ConsentWithdrawalService;
use App\Services\InboundMessageHandler;
use App\Services\LeadStateMachine;
use App\Services\OutboundMessageService;
use App\Services\QrTokenService;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Support\MobileNumber;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class WhatsAppAndTestDriveTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        app(FakeWhatsAppGateway::class)->reset();
    }

    public function test_full_happy_path_from_qr_capture_through_whatsapp_test_drive_attendance_and_purchase(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333302');
        $showroom = Showroom::create(['name' => 'Avinashi Road Hub', 'address' => '100 Avinashi Rd', 'active' => true]);
        $stand = AutoStand::create(['name' => 'Lakshmi Mills', 'locality' => 'Pappanaickenpalayam', 'auto_count' => 20, 'active' => true]);

        $this->configureTemplates($admin);
        $model = $this->createModelWithApprovedAsset($admin);

        // 1. Capture lead via public QR -> LeadCaptured queues & sends first_contact -> whatsapp_sent.
        $lead = $this->captureQrLead($salesperson, $stand, '9876543001', 'Arjun Driver');
        $lead->refresh();
        $this->assertSame(LeadStatus::WhatsappSent, $lead->status);

        /** @var FakeWhatsAppGateway $gateway */
        $gateway = app(WhatsAppGateway::class);
        $this->assertCount(1, $gateway->sent());
        $this->assertSame('template', $gateway->sent()[0]['method']);
        $this->assertSame('udo_first_contact', $gateway->sent()[0]['payload']['template_name']);

        // 2. Inbound model selection -> model_selected -> catalog sent -> catalog_sent -> Yes/No question sent.
        $this->postSignedWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [[
                            'id' => 'wamid.in.model.1',
                            'from' => '919876543001',
                            'type' => 'interactive',
                            'interactive' => [
                                'list_reply' => ['id' => 'model_select:UDO', 'title' => 'Mahindra UDO'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $lead->refresh();
        $this->assertSame(LeadStatus::CatalogSent, $lead->status);
        $this->assertSame($model->id, $lead->model_id);
        $this->assertCount(3, $gateway->sent()); // first_contact + catalog (session document) + test_drive_question (session reply buttons)
        $this->assertSame('document', $gateway->sent()[1]['method']);
        $this->assertSame('reply_buttons', $gateway->sent()[2]['method']);

        // 3. Inbound Yes -> test_drive_requested + single TestDrive created.
        $this->postSignedWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [[
                            'id' => 'wamid.in.yes.1',
                            'from' => '919876543001',
                            'type' => 'interactive',
                            'interactive' => [
                                'button_reply' => ['id' => 'test_drive_yes', 'title' => 'Yes'],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $lead->refresh();
        $this->assertSame(LeadStatus::TestDriveRequested, $lead->status);
        $drive = TestDrive::where('lead_id', $lead->id)->firstOrFail();
        $this->assertNull($drive->attendance);

        // 4. Admin assigns showroom, date, time_slot -> sends confirmation -> test_drive_scheduled.
        $this->authenticate($admin);
        $this->patchJson("/api/v1/admin/test-drives/{$drive->id}", [
            'showroom_id' => $showroom->id,
            'date' => '2026-12-10',
            'time_slot' => '10:30 AM - 11:30 AM',
            'notes' => 'Assigned morning slot',
        ])->assertOk()
            ->assertJsonPath('data.showroom_id', $showroom->id)
            ->assertJsonPath('data.date', '2026-12-10');

        $lead->refresh();
        $this->assertSame(LeadStatus::TestDriveScheduled, $lead->status);
        $this->assertCount(4, $gateway->sent());
        $this->assertSame('udo_test_drive_confirmation', $gateway->sent()[3]['payload']['template_name']);

        // 5. Admin marks attended -> test_drive_completed.
        $this->postJson("/api/v1/admin/test-drives/{$drive->id}/attendance", [
            'attendance' => 'attended',
            'notes' => 'Driver completed road test',
        ])->assertOk()
            ->assertJsonPath('data.attendance', 'attended')
            ->assertJsonPath('data.recorded_by', $admin->id);

        $lead->refresh();
        $this->assertSame(LeadStatus::TestDriveCompleted, $lead->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance', 'record_type' => 'test_drives', 'record_id' => $drive->id]);

        // 6. Admin records verified purchase -> purchased.
        $this->postJson("/api/v1/admin/leads/{$lead->id}/purchase", [
            'notes' => 'Booking receipt #CAI-901',
        ])->assertCreated()
            ->assertJsonPath('data.lead_id', $lead->id)
            ->assertJsonPath('data.verified_by', $admin->id);

        $lead->refresh();
        $this->assertSame(LeadStatus::Purchased, $lead->status);
        $this->assertDatabaseHas('purchases', ['lead_id' => $lead->id, 'verified_by' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'lead.purchased', 'record_type' => 'purchases']);

        // Duplicate purchase returns 409.
        $this->postJson("/api/v1/admin/leads/{$lead->id}/purchase", [])->assertStatus(409);

        // 7. Salesperson lead API includes model, test_drive slot, and message_status.
        $this->authenticate($salesperson);
        $this->getJson("/api/v1/leads/{$lead->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'purchased')
            ->assertJsonPath('data.model.code', 'UDO')
            ->assertJsonPath('data.test_drive.date', '2026-12-10')
            ->assertJsonPath('data.test_drive.time_slot', '10:30 AM - 11:30 AM')
            ->assertJsonPath('data.test_drive.attendance', 'attended')
            ->assertJsonPath('data.message_status', 'sent');
    }

    public function test_decline_no_path_and_no_show_reschedule_flow(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333303');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333304');
        $showroom = Showroom::create(['name' => 'Peelamedu', 'address' => 'Peelamedu Main Rd', 'active' => true]);
        $stand = AutoStand::create(['name' => 'Singanallur', 'locality' => 'East', 'auto_count' => 15, 'active' => true]);

        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);

        /** @var FakeWhatsAppGateway $gateway */
        $gateway = app(WhatsAppGateway::class);
        $inbound = app(InboundMessageHandler::class);

        // Lead 1 declines test drive -> test_drive_declined + decline_thanks sent.
        $leadNo = $this->captureQrLead($salesperson, $stand, '9876543002', 'Decline Driver');
        $inbound->handle('wamid.in.m1', $leadNo->wa_number, 'interactive', ['list_reply_id' => 'UDO']);
        $inbound->handle('wamid.in.no1', $leadNo->wa_number, 'interactive', ['button_reply' => null, 'button_id' => 'test_drive_no']);

        $leadNo->refresh();
        $this->assertSame(LeadStatus::TestDriveDeclined, $leadNo->status);
        $this->assertDatabaseMissing('test_drives', ['lead_id' => $leadNo->id]);
        $lastSent = $gateway->sent()[count($gateway->sent()) - 1];
        $this->assertSame('udo_decline_thanks', $lastSent['payload']['template_name']);
        $this->assertSame('', $lastSent['payload']['placeholders']['referral_link']);

        // Lead 2 requests drive -> scheduled -> no_show -> rescheduled -> scheduled.
        $leadResched = $this->captureQrLead($salesperson, $stand, '9876543003', 'Resched Driver');
        $inbound->handle('wamid.in.m2', $leadResched->wa_number, 'interactive', ['list_reply_id' => 'UDO']);
        $inbound->handle('wamid.in.yes2', $leadResched->wa_number, 'interactive', ['button_id' => 'yes']);

        $drive = TestDrive::where('lead_id', $leadResched->id)->firstOrFail();

        // Only one active drive per lead enforced at DB level.
        try {
            TestDrive::create(['lead_id' => $leadResched->id, 'booked_at' => now('UTC')]);
            $this->fail('Expected active_lead_id unique constraint violation.');
        } catch (UniqueConstraintViolationException) {
            $this->assertTrue(true);
        }

        $this->authenticate($admin);
        $this->patchJson("/api/v1/admin/test-drives/{$drive->id}", [
            'showroom_id' => $showroom->id,
            'date' => '2026-12-11',
            'time_slot' => '02:00 PM - 03:00 PM',
        ])->assertOk();

        $this->postJson("/api/v1/admin/test-drives/{$drive->id}/attendance", [
            'attendance' => 'no_show',
        ])->assertOk()->assertJsonPath('data.attendance', 'no_show');
        $this->assertSame(LeadStatus::NoShow, $leadResched->fresh()->status);

        // Reschedule preserves the no_show record and creates a new active TestDrive.
        $rescheduledId = $this->patchJson("/api/v1/admin/test-drives/{$drive->id}", [
            'showroom_id' => $showroom->id,
            'date' => '2026-12-12',
            'time_slot' => '11:00 AM - 12:00 PM',
        ])->assertOk()->json('data.id');

        $this->assertNotSame($drive->id, $rescheduledId);
        $this->assertSame(2, TestDrive::where('lead_id', $leadResched->id)->count());
        $this->assertSame(LeadStatus::TestDriveScheduled, $leadResched->fresh()->status);
    }

    public function test_stop_keyword_in_various_states_including_purchased_withdraws_suppresses_and_audits(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333305');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333306');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $inbound = app(InboundMessageHandler::class);

        // STOP from whatsapp_sent -> moves to lost, withdraws consent, adds suppression.
        $leadMid = $this->captureQrLead($salesperson, $stand, '9876543004', 'Stop Mid');
        $inbound->handle('wamid.stop.1', $leadMid->wa_number, 'text', ['text' => 'STOP']);

        $leadMid->refresh();
        $this->assertSame(LeadStatus::Lost, $leadMid->status);
        $this->assertNotNull(Consent::where('lead_id', $leadMid->id)->firstOrFail()->withdrawn_at);
        $this->assertDatabaseHas('suppressions', ['number_hash' => MobileNumber::hashForSuppression($leadMid->wa_number)]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'consent.withdrawn', 'record_type' => 'consents']);

        // unsubscribe from purchased -> keeps purchased, still withdraws, suppresses, and audits.
        $leadPurchased = $this->captureQrLead($salesperson, $stand, '9876543005', 'Stop Purchased');
        $leadPurchased->update(['status' => LeadStatus::Purchased]);
        $inbound->handle('wamid.stop.2', $leadPurchased->wa_number, 'text', ['text' => 'unsubscribe']);

        $leadPurchased->refresh();
        $this->assertSame(LeadStatus::Purchased, $leadPurchased->status);
        $this->assertNotNull(Consent::where('lead_id', $leadPurchased->id)->firstOrFail()->withdrawn_at);
        $this->assertDatabaseHas('suppressions', ['number_hash' => MobileNumber::hashForSuppression($leadPurchased->wa_number)]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'lead.consent_withdrawn', 'record_type' => 'leads', 'record_id' => $leadPurchased->id]);

        // Further outbound attempts to either lead are blocked.
        $this->assertNull(app(OutboundMessageService::class)->queueDeclineThanks($leadPurchased, 'after_stop'));
    }

    public function test_no_send_before_consent_after_withdrawal_even_with_queued_job_or_when_suppressed(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333307');
        $this->configureTemplates($admin);
        /** @var FakeWhatsAppGateway $gateway */
        $gateway = app(WhatsAppGateway::class);
        $outbound = app(OutboundMessageService::class);

        // 1. Lead without consent row -> blocked.
        $noConsentLead = Lead::create([
            'name' => 'No Consent',
            'wa_number' => '+919876543006',
            'source' => 'qr',
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $this->assertNull($outbound->queueFirstContact($noConsentLead));
        $this->assertCount(0, $gateway->sent());

        // 2. Job queued while consent active, then consent withdrawn BEFORE job executes -> job blocks at runtime.
        $consentText = ConsentText::create([
            'version' => 'v1',
            'purpose' => 'UDO updates',
            'controller_name' => 'CAI Mahindra',
            'body' => 'Agree',
            'active' => true,
        ]);
        $lead = Lead::create([
            'name' => 'Withdrawn Before Run',
            'wa_number' => '+919876543007',
            'source' => 'qr',
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        Consent::create([
            'lead_id' => $lead->id,
            'consent_text_id' => $consentText->id,
            'purpose' => 'UDO updates',
            'text_version' => 'v1',
            'channel' => 'qr_form',
            'granted_at' => now('UTC'),
        ]);

        $queuedLog = MessageLog::create([
            'lead_id' => $lead->id,
            'direction' => 'out',
            'template_name' => 'udo_first_contact',
            'message_type' => 'template',
            'status' => 'queued',
            'payload_redacted' => ['logical_template' => TemplateRegistry::FIRST_CONTACT, 'language' => 'en', 'placeholders' => []],
            'transition_key' => "lead_captured:{$lead->id}",
        ]);

        app(ConsentWithdrawalService::class)->withdraw($lead, 'admin_withdraw', $admin);

        app()->call([new SendWhatsAppMessageJob($queuedLog->id), 'handle']);

        $this->assertCount(0, $gateway->sent());
        $this->assertSame('failed', $queuedLog->fresh()->status);
        $this->assertSame('lead_lost', $queuedLog->fresh()->error_code);

        // 3. Even if status were non-lost, suppression blocks runtime send.
        $suppressedLead = Lead::create([
            'name' => 'Suppressed',
            'wa_number' => '+919876543008',
            'source' => 'qr',
            'status' => LeadStatus::WhatsappSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        Consent::create([
            'lead_id' => $suppressedLead->id,
            'consent_text_id' => $consentText->id,
            'purpose' => 'UDO updates',
            'text_version' => 'v1',
            'channel' => 'qr_form',
            'granted_at' => now('UTC'),
        ]);
        Suppression::create([
            'number_hash' => MobileNumber::hashForSuppression($suppressedLead->wa_number),
            'reason' => 'prior_opt_out',
            'created_at' => now('UTC'),
        ]);
        $this->assertNull($outbound->queueDeclineThanks($suppressedLead, 'suppressed_check'));
        $this->assertCount(0, $gateway->sent());
    }

    public function test_no_double_send_transient_retry_vs_permanent_failure_and_unmapped_template(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333308');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333309');
        $stand = AutoStand::create(['name' => 'Ukkadam', 'locality' => 'South', 'auto_count' => 14, 'active' => true]);

        // Unmapped template blocks send and logs failed.
        $leadUnmapped = $this->captureQrLead($salesperson, $stand, '9876543009', 'Unmapped');
        $this->assertSame(LeadStatus::New, $leadUnmapped->fresh()->status);
        $this->assertDatabaseHas('message_logs', ['lead_id' => $leadUnmapped->id, 'status' => 'failed', 'error_code' => 'template_unmapped']);

        $this->configureTemplates($admin);
        /** @var FakeWhatsAppGateway $gateway */
        $gateway = app(WhatsAppGateway::class);
        $outbound = app(OutboundMessageService::class);

        // No double-send on repeated transition_key.
        $lead = $this->captureQrLead($salesperson, $stand, '9876543010', 'Dedupe Driver');
        $this->assertCount(1, $gateway->sent());
        $outbound->queueFirstContact($lead);
        $this->assertCount(1, $gateway->sent());

        // Transient failure releases job for retry; permanent failure fails permanently without release.
        $gateway->failNextTransient('rate_limit', '429 Slow down');
        $transientLog = MessageLog::create([
            'lead_id' => $lead->id,
            'direction' => 'out',
            'template_name' => 'udo_decline_thanks',
            'message_type' => 'template',
            'status' => 'queued',
            'payload_redacted' => ['logical_template' => TemplateRegistry::DECLINE_THANKS, 'language' => 'en', 'placeholders' => []],
            'transition_key' => 'retry_test_transient',
        ]);
        $transientJob = (new SendWhatsAppMessageJob($transientLog->id))->withFakeQueueInteractions();
        app()->call([$transientJob, 'handle']);
        $transientJob->assertReleased(30);
        $this->assertSame('failed', $transientLog->fresh()->status);

        // Retry succeeds on second attempt.
        app()->call([$transientJob, 'handle']);
        $this->assertSame('sent', $transientLog->fresh()->status);

        $gateway->failNextPermanent('blocked', 'Invalid WhatsApp user');
        $permanentLog = MessageLog::create([
            'lead_id' => $lead->id,
            'direction' => 'out',
            'template_name' => 'udo_decline_thanks',
            'message_type' => 'template',
            'status' => 'queued',
            'payload_redacted' => ['logical_template' => TemplateRegistry::DECLINE_THANKS, 'language' => 'en', 'placeholders' => []],
            'transition_key' => 'retry_test_permanent',
        ]);
        $permanentJob = (new SendWhatsAppMessageJob($permanentLog->id))->withFakeQueueInteractions();
        app()->call([$permanentJob, 'handle']);
        $permanentJob->assertNotReleased();
        $permanentJob->assertFailed();
        $this->assertSame('failed', $permanentLog->fresh()->status);
    }

    public function test_unapproved_asset_never_sent_private_disk_isolated_and_24h_window_rule(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333310');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333311');
        $stand = AutoStand::create(['name' => 'Gandhipuram', 'locality' => 'Central', 'auto_count' => 21, 'active' => true]);

        $this->configureTemplates($admin);
        $this->authenticate($admin);

        $modelId = $this->postJson('/api/v1/admin/models', [
            'code' => 'UDO',
            'display_name' => 'Mahindra UDO',
            'active' => true,
            'sort_order' => 1,
        ])->assertCreated()->json('data.id');

        $pdf = UploadedFile::fake()->create('udo-brochure.pdf', 120, 'application/pdf');
        $assetId = $this->post("/api/v1/admin/models/{$modelId}/assets", [
            'file_type' => 'pdf',
            'language' => 'en',
            'version' => 'v1',
            'file' => $pdf,
        ])->assertCreated()->assertJsonPath('data.approved', false)->json('data.id');

        $asset = CatalogAsset::findOrFail($assetId);
        Storage::disk('local')->assertExists($asset->storage_key);
        Storage::disk('public')->assertMissing($asset->storage_key);
        Auth::forgetGuards();
        $this->flushHeaders();
        $this->get('/storage/'.$asset->storage_key)->assertForbidden();
        $this->authenticate($admin);

        /** @var FakeWhatsAppGateway $gateway */
        $gateway = app(WhatsAppGateway::class);
        $inbound = app(InboundMessageHandler::class);

        // Unapproved asset -> model_selected, catalog blocked & logged, NOT sent.
        $lead1 = $this->captureQrLead($salesperson, $stand, '9876543011', 'Unapproved Test');
        $inbound->handle('wamid.in.unapp', $lead1->wa_number, 'interactive', ['list_reply_id' => 'UDO']);
        $this->assertSame(LeadStatus::ModelSelected, $lead1->fresh()->status);
        $this->assertDatabaseHas('message_logs', ['lead_id' => $lead1->id, 'status' => 'failed', 'error_code' => 'no_approved_catalog_asset']);
        $this->assertCount(1, $gateway->sent()); // only first_contact

        // Approve asset (audited).
        $this->patchJson("/api/v1/admin/assets/{$assetId}", ['approved' => true])
            ->assertOk()
            ->assertJsonPath('data.approved', true);
        $this->assertDatabaseHas('audit_logs', ['action' => 'catalog_asset.approval', 'record_type' => 'catalog_assets', 'record_id' => $assetId]);

        // Outside 24h window -> approved template used instead of session media/reply buttons.
        $lead2 = $this->captureQrLead($salesperson, $stand, '9876543012', 'Window Closed');
        $lead2->update(['model_id' => $modelId, 'status' => LeadStatus::ModelSelected]);
        MessageLog::create([
            'lead_id' => $lead2->id,
            'direction' => 'in',
            'message_type' => 'text',
            'provider_id' => 'wamid.in.stale',
            'status' => 'delivered',
            'payload_redacted' => [],
            'sent_at' => now('UTC')->subHours(25),
        ]);

        app(OutboundMessageService::class)->queueCatalog($lead2, VehicleModel::findOrFail($modelId), "outside_window:{$lead2->id}");
        $lastCatalog = $gateway->sent()[count($gateway->sent()) - 2];
        $lastQuestion = $gateway->sent()[count($gateway->sent()) - 1];
        $this->assertSame('template', $lastCatalog['method']);
        $this->assertSame('udo_catalog', $lastCatalog['payload']['template_name']);
        $this->assertSame('template', $lastQuestion['method']);
        $this->assertSame('udo_test_drive_question', $lastQuestion['payload']['template_name']);
    }

    public function test_webhook_verification_signature_rejection_status_updates_and_idempotent_old_replies(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333312');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333313');
        $stand = AutoStand::create(['name' => 'RS Puram', 'locality' => 'West', 'auto_count' => 17, 'active' => true]);

        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);

        // GET verification challenge.
        $this->get('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=abc')
            ->assertForbidden();
        $this->get('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=test-whatsapp-verify-token&hub.challenge=challenge-123')
            ->assertOk()
            ->assertSeeText('challenge-123');

        // Forged POST signature rejected 403.
        $this->postJson('/api/v1/webhooks/whatsapp', ['entry' => []], [
            'X-Hub-Signature-256' => 'sha256=forged',
        ])->assertForbidden();

        $lead = $this->captureQrLead($salesperson, $stand, '9876543013', 'Webhook Driver');
        $outLog = MessageLog::where('lead_id', $lead->id)->where('direction', 'out')->firstOrFail();

        // Status updates via signed webhook (sent -> delivered -> read, and ignore backwards delivered).
        $this->postSignedWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'statuses' => [
                            ['id' => $outLog->provider_id, 'status' => 'delivered'],
                            ['id' => $outLog->provider_id, 'status' => 'read'],
                            ['id' => $outLog->provider_id, 'status' => 'delivered'],
                        ],
                    ],
                ]],
            ]],
        ])->assertOk();
        $this->assertSame('read', $outLog->fresh()->status);

        // Duplicate inbound provider_id is idempotent; old/duplicate Yes creates only one TestDrive.
        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('model_selected', $inbound->handle('wamid.dup.1', $lead->wa_number, 'interactive', ['list_reply_id' => 'UDO']));
        $this->assertSame('duplicate_provider_id', $inbound->handle('wamid.dup.1', $lead->wa_number, 'interactive', ['list_reply_id' => 'UDO']));

        $this->assertSame('test_drive_requested', $inbound->handle('wamid.yes.1', $lead->wa_number, 'interactive', ['button_id' => 'yes']));
        $this->assertSame('ignored', $inbound->handle('wamid.yes.2', $lead->wa_number, 'interactive', ['button_id' => 'yes']));
        $this->assertSame(1, TestDrive::where('lead_id', $lead->id)->count());

        // Old model reply in test_drive_requested state is ignored and logged.
        $this->assertSame('ignored', $inbound->handle('wamid.old.model', $lead->wa_number, 'interactive', ['list_reply_id' => 'UDO']));
    }

    public function test_role_matrix_invalid_transitions_and_cloud_stub(): void
    {
        config(['udo.showroom_staff_enabled' => true]);
        $admin = $this->staff(StaffRole::Admin, '+919333333314');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333315');
        $showroomA = Showroom::create(['name' => 'Showroom A', 'address' => 'Addr A', 'active' => true]);
        $showroomB = Showroom::create(['name' => 'Showroom B', 'address' => 'Addr B', 'active' => true]);
        $staffA = User::create([
            'name' => 'Staff A',
            'mobile' => '+919333333316',
            'role' => StaffRole::ShowroomStaff,
            'showroom_id' => $showroomA->id,
            'active' => true,
        ]);

        $leadA = Lead::create([
            'name' => 'Lead A',
            'wa_number' => '+919876543014',
            'source' => 'qr',
            'status' => LeadStatus::TestDriveScheduled,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $driveA = TestDrive::create([
            'lead_id' => $leadA->id,
            'showroom_id' => $showroomA->id,
            'date' => '2026-12-15',
            'time_slot' => '10:00 AM',
            'booked_at' => now('UTC'),
        ]);

        $leadB = Lead::create([
            'name' => 'Lead B',
            'wa_number' => '+919876543015',
            'source' => 'qr',
            'status' => LeadStatus::TestDriveCompleted,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $driveB = TestDrive::create([
            'lead_id' => $leadB->id,
            'showroom_id' => $showroomB->id,
            'date' => '2026-12-15',
            'time_slot' => '11:00 AM',
            'booked_at' => now('UTC'),
            'attendance' => 'attended',
            'attended_at' => now('UTC'),
            'recorded_by' => $admin->id,
        ]);

        // Salesperson denied 403 on admin models, settings, test drives, attendance, and purchase.
        $this->authenticate($salesperson);
        $this->getJson('/api/v1/admin/models')->assertForbidden();
        $this->getJson('/api/v1/admin/settings')->assertForbidden();
        $this->getJson('/api/v1/admin/test-drives')->assertForbidden();
        $this->postJson("/api/v1/admin/test-drives/{$driveA->id}/attendance", ['attendance' => 'attended'])->assertForbidden();
        $this->postJson("/api/v1/admin/leads/{$leadB->id}/purchase", [])->assertForbidden();

        // Showroom staff sees only own showroom, denied 404 on showroom B, denied 403 on models/settings.
        $this->authenticate($staffA);
        $this->getJson('/api/v1/admin/models')->assertForbidden();
        $this->getJson('/api/v1/admin/settings')->assertForbidden();
        $this->getJson('/api/v1/admin/test-drives')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $driveA->id);
        $this->postJson("/api/v1/admin/test-drives/{$driveB->id}/attendance", ['attendance' => 'attended'])->assertNotFound();
        $this->postJson("/api/v1/admin/leads/{$leadB->id}/purchase", [])->assertNotFound();

        // Cannot record purchase before attendance is completed (422).
        $this->postJson("/api/v1/admin/leads/{$leadA->id}/purchase", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('purchase');

        // Showroom staff can mark attendance and then purchase for own showroom lead.
        $this->postJson("/api/v1/admin/test-drives/{$driveA->id}/attendance", ['attendance' => 'attended'])->assertOk();
        $this->postJson("/api/v1/admin/leads/{$leadA->id}/purchase", [])->assertCreated();
        $this->assertTrue(Purchase::where('lead_id', $leadA->id)->exists());

        // Invalid LeadStateMachine transition throws DomainException.
        try {
            app(LeadStateMachine::class)->transition($leadA->fresh(), LeadStatus::New, $admin);
            $this->fail('Expected DomainException for invalid state transition.');
        } catch (DomainException) {
            $this->assertTrue(true);
        }

        // Cloud driver binds stub that throws NotImplemented LogicException.
        config(['udo.whatsapp_driver' => 'cloud']);
        app()->forgetInstance(WhatsAppGateway::class);
        $this->expectException(LogicException::class);
        app(WhatsAppGateway::class)->sendTemplate('+919876543014', 'x', 'en');
    }

    public function test_admin_web_pages_for_models_settings_test_drives_and_lead_history(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333317');
        $showroom = Showroom::create(['name' => 'Web Showroom', 'address' => 'Web Addr', 'active' => true]);
        $lead = Lead::create([
            'name' => 'Web Lead',
            'wa_number' => '+919876543016',
            'source' => 'qr',
            'status' => LeadStatus::TestDriveRequested,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now('UTC')]);

        $this->actingAs($admin, 'web');
        $this->get('/admin/models')->assertOk()->assertSee('Models');
        $this->get('/admin/models/create')->assertOk()->assertSee('Add vehicle model');
        $this->post('/admin/models', ['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => '1', 'sort_order' => '1'])
            ->assertRedirect('/admin/models');

        $this->get('/admin/settings')->assertOk()->assertSee('Template name mapping');
        $this->patch('/admin/settings', [
            'whatsapp_waba_ids' => '123456, 789012',
            'templates' => [
                'first_contact' => ['name' => 'udo_first_contact', 'language' => 'en'],
                'test_drive_confirmation' => ['name' => 'udo_confirm', 'language' => 'en'],
            ],
        ])->assertRedirect('/admin/settings');

        $this->assertSame(['123456', '789012'], AppSetting::singleton()->whatsapp_waba_ids);

        $this->get('/admin/test-drives')->assertOk()->assertSee('Web Lead');
        $this->patch("/admin/test-drives/{$drive->id}", [
            'showroom_id' => $showroom->id,
            'date' => '2026-12-20',
            'time_slot' => '03:00 PM',
        ])->assertRedirect('/admin/test-drives');

        $this->get("/admin/leads/{$lead->id}")
            ->assertOk()
            ->assertSee('Status transition history')
            ->assertSee('test_drive_scheduled');
    }

    private function captureQrLead(User $salesperson, AutoStand $stand, string $tenDigitMobile, string $name): Lead
    {
        if (! ConsentText::where('active', true)->exists()) {
            ConsentText::create([
                'version' => 'v1',
                'purpose' => 'Mahindra UDO catalog and test drive updates',
                'controller_name' => 'CAI Mahindra',
                'body' => 'I agree to WhatsApp updates.',
                'active' => true,
            ]);
        }

        $visit = Visit::where('salesperson_id', $salesperson->id)
            ->where('stand_id', $stand->id)
            ->whereNull('ended_at')
            ->first()
            ?? Visit::create(['salesperson_id' => $salesperson->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);

        $token = app(QrTokenService::class)->issue($visit, $salesperson)['token'];

        $this->post("/p/q/{$token}/leads", [
            'name' => $name,
            'wa_number' => $tenDigitMobile,
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ])->assertCreated();

        return Lead::where('wa_number', '+91'.$tenDigitMobile)->firstOrFail();
    }

    private function configureTemplates(User $admin): void
    {
        $settings = AppSetting::singleton();
        $settings->update([
            'whatsapp_waba_ids' => ['10001'],
            'template_map' => [
                TemplateRegistry::FIRST_CONTACT => ['name' => 'udo_first_contact', 'language' => 'en'],
                TemplateRegistry::CATALOG => ['name' => 'udo_catalog', 'language' => 'en'],
                TemplateRegistry::TEST_DRIVE_QUESTION => ['name' => 'udo_test_drive_question', 'language' => 'en'],
                TemplateRegistry::TEST_DRIVE_CONFIRMATION => ['name' => 'udo_test_drive_confirmation', 'language' => 'en'],
                TemplateRegistry::DECLINE_THANKS => ['name' => 'udo_decline_thanks', 'language' => 'en'],
            ],
            'updated_by' => $admin->id,
        ]);
    }

    private function createModelWithApprovedAsset(User $admin): VehicleModel
    {
        $model = VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true, 'sort_order' => 1]);
        Storage::disk('local')->put('catalog-assets/udo-v1.pdf', '%PDF-1.4 fake');
        CatalogAsset::create([
            'model_id' => $model->id,
            'file_type' => 'pdf',
            'storage_key' => 'catalog-assets/udo-v1.pdf',
            'language' => 'en',
            'version' => 'v1',
            'approved' => true,
            'approved_by' => $admin->id,
            'approved_at' => now('UTC'),
            'original_name' => 'udo-v1.pdf',
            'mime' => 'application/pdf',
            'size' => 12,
        ]);

        return $model;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postSignedWebhook(array $payload)
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = 'sha256='.hash_hmac('sha256', $json, (string) config('udo.whatsapp_app_secret'));

        return $this->call(
            'POST',
            '/api/v1/webhooks/whatsapp',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => $sig,
            ],
            $json,
        );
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
