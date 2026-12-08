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
use App\Services\TestDriveService;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Support\DisplayTime;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppAndTestDriveTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_staging_reenrollment_preserves_withdrawal_and_sends_only_one_returning_welcome(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        app(ConsentWithdrawalService::class)->withdraw($lead, 'test withdrawal', $admin);
        $flags = ['lead-id' => $lead->id, '--consent-reference' => 'Explicit staging test consent'];
        $this->artisan('udo:reenroll-staging-lead', $flags)->assertFailed();
        $this->artisan('udo:reenroll-staging-lead', [...$flags, '--confirm-staging' => true])->assertSuccessful();
        $this->artisan('udo:reenroll-staging-lead', [...$flags, '--confirm-staging' => true])->assertFailed();
        $this->assertSame(LeadStatus::WhatsappSent, $lead->fresh()->status);
        $this->assertSame(1, $lead->consents()->whereNotNull('withdrawn_at')->count());
        $this->assertSame(1, $lead->messageLogs()->where('transition_key', 'like', 'lead_reenrolled:%')->count());
        $this->assertFalse(Suppression::active()->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'suppression.released', 'actor_id' => null]);
        app(ConsentWithdrawalService::class)->withdraw($lead, 'test withdrawal again', $admin);
        $this->assertTrue(Suppression::active()->exists());
    }

    public function test_staging_qr_reset_allows_same_number_to_capture_a_new_lead_and_welcome(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        config(['staging.qr_test_number' => '+919876543001']);
        Queue::fake();
        $old = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');

        $flags = ['number' => '9876543001', '--confirm-staging' => true];
        $this->artisan('udo:reset-staging-qr-lead', ['number' => '9876543001'])->assertFailed();
        $this->artisan('udo:reset-staging-qr-lead', [...$flags, 'number' => '9876543002'])->assertFailed();
        $this->artisan('udo:reset-staging-qr-lead', $flags)->assertSuccessful();
        $this->artisan('udo:reset-staging-qr-lead', $flags)->assertSuccessful();

        $this->assertNull($old->fresh()->wa_number);
        $this->assertSame(LeadStatus::Lost, $old->fresh()->status);
        $this->assertSame(1, $old->consents()->where('withdraw_reason', 'staging_qr_reset')->count());
        $this->assertSame(1, $old->messageLogs()->where('error_code', 'staging_qr_reset')->where('status', 'failed')->count());

        $new = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(1, $new->consents()->whereNull('withdrawn_at')->count());
        $this->assertSame(1, $new->messageLogs()->where('direction', 'out')->where('status', 'queued')->count());
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        app(FakeWhatsAppGateway::class)->reset();
    }

    public function test_cloud_welcome_waits_for_approval_and_resumes_without_another_scan(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $review = 'PENDING';
        $welcomeAttempts = 0;
        Http::fake([
            'https://graph.facebook.com/v24.0/10001/message_templates*' => function () use (&$review) {
                return Http::response(['data' => [['name' => 'udo_first_contact', 'language' => 'en', 'status' => $review]]]);
            },
            'https://graph.facebook.com/v24.0/10002/messages' => function ($request) use (&$review, &$welcomeAttempts) {
                if (data_get($request->data(), 'template.name') === 'udo_first_contact') {
                    if (++$welcomeAttempts === 1) {
                        $review = 'PENDING';

                        return Http::response(['error' => ['code' => 132001]], 400);
                    }

                    return Http::response(['messages' => [['id' => 'wamid.approved-welcome']]]);
                }

                return Http::response(['messages' => [['id' => 'wamid.after-template-menu']]]);
            },
        ]);

        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $outbound = app(OutboundMessageService::class);
        $outbound->resumeApprovedFirstContacts();
        $this->assertSame(LeadStatus::New, $lead->fresh()->status);
        $this->assertFalse($lead->messageLogs()->exists());

        $review = 'APPROVED';
        $outbound->resumeApprovedFirstContacts();
        $this->assertSame(LeadStatus::New, $lead->fresh()->status);
        $this->assertSame(TemplateRegistry::APPROVAL_PENDING, $lead->messageLogs()->sole()->error_code);
        $outbound->resumeApprovedMessages();
        $this->assertSame(1, $welcomeAttempts);

        $review = 'APPROVED';
        $outbound->resumeApprovedMessages();
        $outbound->resumeApprovedFirstContacts();
        $this->assertSame(2, $welcomeAttempts);
        $this->assertSame(LeadStatus::WhatsappSent, $lead->fresh()->status);
        $this->assertSame('wamid.approved-welcome', $lead->messageLogs()->sole()->provider_id);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'template.name') === 'udo_first_contact'
            && data_get($request->data(), 'template.components.1.parameters.0.payload') === 'open_udo_menu');

        $inbound = app(InboundMessageHandler::class);
        $receivedAt = CarbonImmutable::now('UTC');
        $inbound->handle('wamid.open-menu', $lead->wa_number, 'button', ['button_id' => 'open_udo_menu'], $receivedAt);
        $inbound->handle('wamid.open-again', $lead->wa_number, 'button', ['button_id' => 'open_udo_menu'], $receivedAt);
        $this->assertSame(2, $lead->messageLogs()->where('direction', 'out')->count());
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'interactive.action.sections.0.rows.0.id') === 'model_select:UDO');
    }

    public function test_cloud_inbound_text_queues_the_udo_menu_while_template_approval_is_pending(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);
        Http::fake(['https://graph.facebook.com/v24.0/10002/messages' => Http::response(['messages' => [['id' => 'wamid.session-welcome']]])]);
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $inbound = app(InboundMessageHandler::class);
        $receivedAt = CarbonImmutable::now('UTC');
        $this->assertSame('first_contact_queued', $inbound->handle('wamid.inbound-hello', $lead->wa_number, 'text', ['text' => 'Hi'], $receivedAt));
        $inbound->handle('wamid.inbound-again', $lead->wa_number, 'text', ['text' => 'Hi'], $receivedAt);

        $this->assertSame(LeadStatus::WhatsappSent, $lead->fresh()->status);
        $this->assertSame('session_list', $lead->messageLogs()->where('direction', 'out')->sole()->message_type);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'interactive.action.sections.0.rows.0.id') === 'model_select:UDO');
    }

    public function test_open_whatsapp_session_sends_the_catalog_and_question_without_fallback_templates(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token', 'udo.whatsapp_referral_number' => '15551599477',
        ]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->createModelWithApprovedAsset($admin);
        Http::fake([
            'https://graph.facebook.com/v24.0/10002/media' => Http::response(['id' => 'demo-catalog-media']),
            'https://graph.facebook.com/v24.0/10002/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.udo-menu']]])
                ->push(['messages' => [['id' => 'wamid.udo-catalog']]])
                ->push(['messages' => [['id' => 'wamid.udo-question']]])
                ->push(['messages' => [['id' => 'wamid.udo-thanks']]])
                ->push(['messages' => [['id' => 'wamid.referred-menu']]]),
        ]);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $inbound = app(InboundMessageHandler::class);
        $receivedAt = CarbonImmutable::now('UTC');
        $inbound->handle('wamid.hello', $lead->wa_number, 'text', ['text' => 'Hi'], $receivedAt);
        $inbound->handle('wamid.model', $lead->wa_number, 'interactive', ['list_reply_id' => 'model_select:UDO'], $receivedAt);

        $this->assertSame(LeadStatus::CatalogSent, $lead->fresh()->status);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'document.id') === 'demo-catalog-media');
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'interactive.action.buttons.1.reply.id') === 'test_drive_no');

        $inbound->handle('wamid.decline', $lead->wa_number, 'interactive', ['button_id' => 'test_drive_no'], $receivedAt);
        $this->assertSame(LeadStatus::TestDriveDeclined, $lead->fresh()->status);
        $this->assertSame('session_text', $lead->messageLogs()->where('direction', 'out')->latest('id')->firstOrFail()->message_type);

        $sent = Http::recorded(fn ($request) => data_get($request->data(), 'type') === 'text')->sole();
        $this->assertMatchesRegularExpression('~https://wa\.me/15551599477\?text=[^\s]+~', data_get($sent[0]->data(), 'text.body'));
        preg_match('~https://wa\.me/15551599477\?text=([^\s]+)~', data_get($sent[0]->data(), 'text.body'), $link);
        $optIn = str_replace('[type your full name]', 'Referred Driver', rawurldecode($link[1]));
        $this->assertSame('unknown_lead', $inbound->handle('wamid.tampered', '9876543002', 'text', ['text' => str_replace('I agree', 'I do not agree', $optIn)], $receivedAt));
        $this->assertSame('referral_captured', $inbound->handle('wamid.referred', '9876543002', 'text', ['text' => $optIn], $receivedAt));
        $inbound->handle('wamid.referred', '9876543002', 'text', ['text' => $optIn], $receivedAt);
        $referred = Lead::where('wa_number', '+919876543002')->sole();
        $this->assertSame($lead->id, $referred->referrer_lead_id);
        $this->assertSame($seller->id, $referred->salesperson_id);
        $this->assertSame('whatsapp_referral', $referred->consents()->sole()->channel);
        $this->assertSame('wamid.referred-menu', $referred->messageLogs()->where('direction', 'out')->sole()->provider_id);
    }

    public function test_booking_confirmation_waits_for_approval_and_resumes_once(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Demo showroom', 'address' => 'Demo Road', 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $lead->update(['status' => LeadStatus::TestDriveRequested]);
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now('UTC')]);

        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);
        app()->forgetInstance(WhatsAppGateway::class);
        $review = 'PENDING';
        Http::fake([
            'https://graph.facebook.com/v24.0/10001/message_templates*' => function () use (&$review) {
                return Http::response(['data' => [['name' => 'udo_test_drive_confirmation', 'language' => 'en', 'status' => $review]]]);
            },
            'https://graph.facebook.com/v24.0/10002/messages' => Http::response(['messages' => [['id' => 'wamid.confirmed-once']]]),
        ]);

        app(TestDriveService::class)->assignOrConfirm($drive, $showroom, '2026-12-08', '10:30 AM IST', $admin);
        $outbound = app(OutboundMessageService::class);
        $outbound->resumeApprovedMessages();
        $this->assertSame(LeadStatus::TestDriveRequested, $lead->fresh()->status);
        $this->assertSame(TemplateRegistry::APPROVAL_PENDING, $drive->fresh()->confirmationMessage->error_code);

        $withdrawnLead = $this->captureQrLead($seller, $stand, '9876543002', 'Second Driver');
        $withdrawnLead->update(['status' => LeadStatus::TestDriveRequested]);
        $withdrawnDrive = TestDrive::create(['lead_id' => $withdrawnLead->id, 'booked_at' => now('UTC')]);
        app(TestDriveService::class)->assignOrConfirm($withdrawnDrive, $showroom, '2026-12-08', '11:30 AM IST', $admin);
        app(ConsentWithdrawalService::class)->withdraw($withdrawnLead, 'Driver withdrew consent', $admin);
        $outbound->resumeApprovedMessages();
        $this->assertSame('failed', $withdrawnDrive->fresh()->confirmationMessage->status);
        $this->assertSame('lead_lost', $withdrawnDrive->fresh()->confirmationMessage->error_code);

        $review = 'APPROVED';
        $outbound->resumeApprovedMessages();
        $outbound->resumeApprovedMessages();
        $this->assertSame(LeadStatus::TestDriveScheduled, $lead->fresh()->status);
        $this->assertSame('wamid.confirmed-once', $drive->fresh()->confirmationMessage->provider_id);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->url() === 'https://graph.facebook.com/v24.0/10002/messages'));
    }

    public function test_booking_confirmation_checks_uncached_approval_and_sends_without_the_scheduler(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Demo showroom', 'address' => 'Demo Road', 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $lead->update(['status' => LeadStatus::TestDriveRequested]);
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now('UTC')]);

        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10003',
            'udo.whatsapp_phone_number_id' => '10004', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);
        app()->forgetInstance(WhatsAppGateway::class);
        Http::fake([
            'https://graph.facebook.com/v24.0/10003/message_templates*' => Http::response([
                'data' => [['name' => 'udo_test_drive_confirmation', 'language' => 'en', 'status' => 'APPROVED']],
            ]),
            'https://graph.facebook.com/v24.0/10004/messages' => Http::response(['messages' => [['id' => 'wamid.confirmed-immediately']]]),
        ]);

        app(TestDriveService::class)->assignOrConfirm($drive, $showroom, '2026-12-08', '10:30 AM IST', $admin);

        $this->assertSame(LeadStatus::TestDriveScheduled, $lead->fresh()->status);
        $this->assertSame('wamid.confirmed-immediately', $drive->fresh()->confirmationMessage->provider_id);
        $this->assertCount(1, Http::recorded(fn ($request) => str_contains($request->url(), '/10003/message_templates')));
        $this->assertCount(1, Http::recorded(fn ($request) => $request->url() === 'https://graph.facebook.com/v24.0/10004/messages'));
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
        $this->assertSame(['model_select:UDO'], $gateway->sent()[0]['payload']['quick_replies']);

        // 2. Inbound model selection -> model_selected -> catalog sent -> catalog_sent -> Yes/No question sent.
        $this->postSignedWebhook([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [[
                            'id' => 'wamid.in.model.1',
                            'from' => '919876543001',
                            'type' => 'button',
                            'button' => ['payload' => 'model_select:UDO', 'text' => 'Mahindra UDO'],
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

        $this->authenticate($salesperson);
        $this->getJson("/api/v1/leads/{$lead->id}")
            ->assertOk()
            ->assertJsonPath('data.message_purpose', 'test_drive_question')
            ->assertJsonPath('data.message_status', 'sent')
            ->assertJsonPath('data.test_drive.confirmation_status', null);

        // 4. Admin assigns showroom, date, time_slot -> sends confirmation -> test_drive_scheduled.
        $this->authenticate($admin);
        $this->patchJson("/api/v1/admin/test-drives/{$drive->id}", [
            'showroom_id' => $showroom->id,
            'date' => '2026-12-10',
            'time_slot' => '10:30 AM - 11:30 AM',
            'notes' => 'Assigned morning slot',
            'assigned_staff_id' => $admin->id,
        ])->assertOk()
            ->assertJsonPath('data.assigned_staff_id', $admin->id)
            ->assertJsonPath('data.assigned_staff.name', $admin->name)
            ->assertJsonPath('data.showroom_id', $showroom->id)
            ->assertJsonPath('data.date', '2026-12-10');

        $lead->refresh();
        $this->assertSame(LeadStatus::TestDriveScheduled, $lead->status);
        $this->assertCount(4, $gateway->sent());
        $this->assertSame('udo_test_drive_confirmation', $gateway->sent()[3]['payload']['template_name']);

        $this->authenticate($salesperson);
        $inbox = $this->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'test_drive_scheduled')
            ->assertJsonPath('data.0.lead_id', $lead->id)
            ->assertJsonPath('data.0.test_drive_id', $drive->id)
            ->assertJsonPath('data.1.type', 'lead_created')
            ->assertJsonPath('data.1.lead_id', $lead->id);
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 2);

        $other = $this->staff(StaffRole::Salesperson, '+919333333329');
        $this->authenticate($other);
        $notice = $inbox->json('data.0.id');
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/notifications/{$notice}/read")->assertNotFound();

        $this->authenticate($salesperson);
        $this->postJson("/api/v1/notifications/{$notice}/read")->assertNoContent();
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);

        // 5. Admin marks attended -> test_drive_completed.
        $this->authenticate($admin);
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
            ->assertJsonPath('data.message_status', 'sent')
            ->assertJsonPath('data.message_purpose', 'test_drive_confirmation')
            ->assertJsonPath('data.test_drive.confirmation_status', 'sent');
    }

    public function test_cloud_journey_from_qr_capture_through_delivery_and_slot_confirmation(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_phone_number_id' => '10001',
            'udo.whatsapp_access_token' => 'synthetic-cloud-token',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v24.0/10001/media' => Http::response(['id' => 'test-media']),
            'https://graph.facebook.com/v24.0/10001/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.test.welcome']]])
                ->push(['messages' => [['id' => 'wamid.test.catalog']]])
                ->push(['messages' => [['id' => 'wamid.test.question']]])
                ->push(['messages' => [['id' => 'wamid.test.confirmation']]]),
        ]);

        $admin = $this->staff(StaffRole::Admin, '+919333333324');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333325');
        $stand = AutoStand::create(['name' => 'Cloud QA Stand', 'locality' => 'West', 'auto_count' => 17, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Cloud QA Showroom', 'address' => 'QA address', 'active' => true]);
        $this->configureTemplates($admin);
        $model = $this->createModelWithApprovedAsset($admin);
        $asset = CatalogAsset::where('model_id', $model->id)->sole();
        Storage::disk('local')->put($asset->storage_key, "%PDF-1.4\n");

        $lead = $this->captureQrLead($salesperson, $stand, '9876543222', 'Cloud QA Driver');
        $this->assertSame(LeadStatus::WhatsappSent, $lead->fresh()->status);
        $sendWebhook = function (array $value): void {
            $value['metadata'] = ['phone_number_id' => '10001'];
            $this->postSignedWebhook(['entry' => [['changes' => [['value' => $value]]]]])->assertOk();
        };
        $inbound = ['from' => ltrim($lead->wa_number, '+'), 'timestamp' => (string) now('UTC')->timestamp];

        $sendWebhook(['messages' => [[...$inbound,
            'id' => 'wamid.test.udo',
            'type' => 'button',
            'button' => ['payload' => 'model_select:UDO', 'text' => 'Mahindra UDO'],
        ]]]);
        $this->assertSame(LeadStatus::CatalogSent, $lead->fresh()->status);
        $sendWebhook(['messages' => [[...$inbound,
            'id' => 'wamid.test.yes',
            'type' => 'interactive',
            'interactive' => ['button_reply' => ['id' => 'test_drive_yes', 'title' => 'Yes']],
        ]]]);

        $drive = TestDrive::where('lead_id', $lead->id)->sole();
        $this->authenticate($admin);
        $this->patchJson("/api/v1/admin/test-drives/{$drive->id}", [
            'showroom_id' => $showroom->id,
            'date' => '2026-12-10',
            'time_slot' => '10:00',
        ])->assertOk()->assertJsonPath('data.confirmation_status', 'sent');

        $sendWebhook(['statuses' => [
            ['id' => 'wamid.test.confirmation', 'status' => 'delivered'],
        ]]);
        $this->assertSame(LeadStatus::TestDriveScheduled, $lead->fresh()->status);
        $this->assertSame('delivered', $drive->fresh()->confirmationMessage->status);
        Http::assertSentCount(5);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'template.name') === 'udo_first_contact'
            && data_get($request->data(), 'template.components.0.parameters.0.text') === 'Cloud QA Driver'
            && data_get($request->data(), 'template.components.0.parameters.1.text') === 'Cloud QA Stand');
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'template.name') === 'udo_test_drive_confirmation'
            && data_get($request->data(), 'template.components.0.parameters.1.parameter_name') === 'date'
            && data_get($request->data(), 'template.components.0.parameters.1.text') === '2026-12-10');
    }

    public function test_only_the_current_slot_confirmation_schedules_a_test_drive(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333320');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333321');
        $showroom = Showroom::create(['name' => 'QA Showroom', 'address' => 'QA Address', 'active' => true]);
        $stand = AutoStand::create(['name' => 'QA Stand', 'locality' => 'QA Locality', 'auto_count' => 10, 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($salesperson, $stand, '9876543220', 'QA driver');
        $lead->update(['status' => LeadStatus::TestDriveRequested]);
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now()]);
        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->authenticate($admin);

        $slot = ['showroom_id' => $showroom->id, 'date' => '2026-12-10', 'time_slot' => '10:00'];
        $route = "/api/v1/admin/test-drives/{$drive->id}";
        $this->patchJson($route, $slot)->assertOk()
            ->assertJsonPath('data.confirmation_status', 'queued');
        $previous = $drive->fresh()->confirmationMessage;
        $this->assertSame(LeadStatus::TestDriveRequested, $lead->fresh()->status);
        $this->postJson($route.'/attendance', ['attendance' => 'attended'])->assertUnprocessable();

        $slot['time_slot'] = '11:00';
        $this->patchJson($route, $slot)->assertOk();
        $current = $drive->fresh()->confirmationMessage;
        $this->assertNotSame($previous->id, $current->id);
        $this->patchJson($route, $slot)->assertOk();
        $this->assertSame($current->id, $drive->fresh()->confirmation_message_id);

        app()->call([new SendWhatsAppMessageJob($previous->id), 'handle']);
        $this->assertSame('slot_superseded', $previous->fresh()->error_code);
        $this->assertSame(LeadStatus::TestDriveRequested, $lead->fresh()->status);

        app()->call([new SendWhatsAppMessageJob($current->id), 'handle']);
        $this->assertSame('sent', $current->fresh()->status);
        $this->assertSame(LeadStatus::TestDriveScheduled, $lead->fresh()->status);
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
        $this->assertArrayNotHasKey('referral_link', $lastSent['payload']['placeholders']);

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

        $this->authenticate($salesperson);
        $this->getJson("/api/v1/leads/{$leadPurchased->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'purchased')
            ->assertJsonPath('data.message_purpose', 'first_contact')
            ->assertJsonPath('data.consent_withdrawn_at_ist', DisplayTime::format(
                $leadPurchased->latestConsent()->firstOrFail()->withdrawn_at,
            ));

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
        $this->assertSame('queued', $transientLog->fresh()->status);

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
        $this->assertSame(['test_drive_yes', 'test_drive_no'], $lastQuestion['payload']['quick_replies']);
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
                            ['id' => $outLog->provider_id, 'status' => 'failed', 'errors' => [['code' => 131026]]],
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

    public function test_cloud_webhook_uses_meta_timestamps_and_ignores_other_senders(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333322');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333323');
        $stand = AutoStand::create(['name' => 'Webhook QA', 'locality' => 'West', 'auto_count' => 17, 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($salesperson, $stand, '9876543221', 'Webhook QA Driver');
        config(['udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_phone_number_id' => '10001']);

        $oldTimestamp = now('UTC')->subHours(25);
        $receive = function (string $phoneId, string $messageId, string $timestamp) use ($lead): void {
            $this->postSignedWebhook(['entry' => [['changes' => [['value' => [
                'metadata' => ['phone_number_id' => $phoneId],
                'messages' => [[
                    'id' => $messageId,
                    'from' => ltrim($lead->wa_number, '+'),
                    'type' => 'text',
                    'text' => ['body' => 'Hello'],
                    'timestamp' => $timestamp,
                ]],
            ]]]]]])->assertOk();
        };

        $receive('99999', 'wamid.other-sender', (string) now('UTC')->timestamp);
        $this->assertDatabaseMissing('message_logs', ['provider_id' => 'wamid.other-sender']);
        $receive('10001', 'wamid.delayed', (string) $oldTimestamp->timestamp);
        $logged = MessageLog::where('provider_id', 'wamid.delayed')->firstOrFail();
        $this->assertSame($oldTimestamp->timestamp, $logged->sent_at->timestamp);
        $this->assertFalse(app(OutboundMessageService::class)->hasOpenCustomerWindow($lead));

        $receive('10001', 'wamid.current', (string) now('UTC')->subMinute()->timestamp);
        $this->assertTrue(app(OutboundMessageService::class)->hasOpenCustomerWindow($lead));
    }

    public function test_role_matrix_invalid_transitions_and_cloud_configuration(): void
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
        $this->getJson('/api/v1/admin/leads')->assertForbidden();
        $this->getJson('/api/v1/admin/bonuses')->assertForbidden();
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

        TestDrive::create([
            'lead_id' => $leadB->id,
            'showroom_id' => $showroomA->id,
            'date' => '2026-12-14',
            'time_slot' => '09:00 AM',
            'booked_at' => now('UTC')->subDay(),
            'attendance' => 'no_show',
        ]);
        $this->postJson("/api/v1/admin/leads/{$leadB->id}/purchase", [])->assertNotFound();

        // Cannot record purchase before attendance is completed (422).
        $this->postJson("/api/v1/admin/leads/{$leadA->id}/purchase", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('purchase');

        // Showroom staff can mark attendance and then purchase for own showroom lead.
        $this->postJson("/api/v1/admin/test-drives/{$driveA->id}/attendance", ['attendance' => 'attended'])->assertOk();
        $this->postJson("/api/v1/admin/leads/{$leadA->id}/purchase", [])->assertCreated();
        $this->assertTrue(Purchase::where('lead_id', $leadA->id)->exists());

        $this->actingAs($staffA, 'web')->get("/admin/leads/{$leadB->id}")
            ->assertOk()
            ->assertSee('09:00 AM')
            ->assertDontSee('11:00 AM');

        // Invalid LeadStateMachine transition throws DomainException.
        try {
            app(LeadStateMachine::class)->transition($leadA->fresh(), LeadStatus::New, $admin);
            $this->fail('Expected DomainException for invalid state transition.');
        } catch (DomainException) {
            $this->assertTrue(true);
        }

        config(['udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_access_token' => null]);
        app()->forgetInstance(WhatsAppGateway::class);
        $result = app(WhatsAppGateway::class)->sendTemplate('+919876543014', 'x', 'en');
        $this->assertFalse($result->accepted);
        $this->assertSame('cloud_not_configured', $result->errorCode);
    }

    public function test_admin_web_pages_for_models_settings_test_drives_and_lead_history(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333317');
        $showroom = Showroom::create(['name' => 'Web Showroom', 'address' => 'Web Addr', 'active' => true]);
        $stand = AutoStand::create(['name' => 'Web Stand', 'locality' => 'West', 'auto_count' => 15, 'active' => true]);
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333326');
        $lead = $this->captureQrLead($salesperson, $stand, '9876543016', 'Web Lead');
        $lead->update(['status' => LeadStatus::TestDriveRequested]);
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now('UTC')]);

        $this->actingAs($admin, 'web');
        $this->get('/admin/models')->assertOk()->assertSee('Models');
        $this->get('/admin/roles-permissions')->assertNotFound();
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
            'assigned_staff_id' => (string) $admin->id,
        ])->assertRedirect('/admin/test-drives');
        $this->assertSame($admin->id, $drive->fresh()->assigned_staff_id);
        $this->assertNull($drive->fresh()->recorded_by);

        $this->patch("/admin/test-drives/{$drive->id}", [
            'showroom_id' => $showroom->id,
            'date' => '2026-12-20',
            'time_slot' => '03:00 PM',
            'assigned_staff_id' => $salesperson->id,
        ])->assertSessionHasErrors('assigned_staff_id');
        $this->assertSame($admin->id, $drive->fresh()->assigned_staff_id);

        $this->get('/admin/test-drives')->assertOk()->assertSee('WhatsApp confirmation: Sent');

        $this->get("/admin/leads/{$lead->id}")
            ->assertOk()
            ->assertSee('Status transition history')
            ->assertSee('Test-drive history')
            ->assertSee('Assigned staff')
            ->assertSee('03:00 PM')
            ->assertSee('test_drive_scheduled');
    }

    public function test_rag_faq_uses_approved_passages_without_exporting_the_question_or_changing_lead_state(): void
    {
        [$lead, $gateway] = $this->prepareFaqLead('9876543224');
        $inbound = app(InboundMessageHandler::class);

        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([
            'status' => 'completed',
            'output' => [['type' => 'reasoning'], ['type' => 'message', 'content' => [
                ['type' => 'output_text', 'text' => '{"indices":[1,0]}'],
            ]]],
        ])]);

        $question = 'Which paperwork should I bring for my test drive? My email is driver-private@example.test.';
        $this->assertSame('ignored', $inbound->handle('wamid.faq.before_catalog', $lead->wa_number, 'text', ['text' => $question]));
        Http::assertNothingSent();
        $this->assertSame('model_selected', $inbound->handle('wamid.faq.model', $lead->wa_number, 'interactive', ['list_reply_id' => 'UDO']));
        $this->assertSame(LeadStatus::CatalogSent, $lead->fresh()->status);

        $this->assertSame('faq_queued', $inbound->handle('wamid.faq.question', $lead->wa_number, 'text', ['text' => $question]));
        $this->assertSame('duplicate_provider_id', $inbound->handle('wamid.faq.question', $lead->wa_number, 'text', ['text' => $question]));
        $this->assertSame(LeadStatus::CatalogSent, $lead->fresh()->status);
        $sent = $gateway->sent();
        $this->assertSame('text', end($sent)['method']);
        $this->assertSame(
            "The test team can clarify the checklist.\n\nCheck the approved test-drive checklist with reception.\n\nReply STOP to opt out.",
            end($sent)['payload']['body'],
        );
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['store'] === false
            && str_contains($request['input'], 'What paperwork should I bring?')
            && ! str_contains($request->body(), 'driver-private@example.test')
            && ! str_contains($request->body(), $lead->wa_number));
        $log = MessageLog::where('template_name', 'faq_reply')->sole();
        $this->assertSame('sent', $log->status);
        $this->assertSame('test_drive_checklist', $log->payload_redacted['faq_match']['id']);
        $this->assertStringNotContainsString('driver-private@example.test', json_encode($log->payload_redacted));

        $this->assertSame('test_drive_requested', $inbound->handle('wamid.faq.yes', $lead->wa_number, 'text', ['text' => 'Yes']));
        $this->assertSame(1, TestDrive::where('lead_id', $lead->id)->count());
    }

    public function test_faq_falls_back_locally_when_there_is_no_evidence_or_generation_fails(): void
    {
        [$lead, $gateway] = $this->prepareFaqLead('9876543225');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        $inbound = app(InboundMessageHandler::class);
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(['error' => 'unavailable'], 503)]);

        $this->assertSame('faq_queued', $inbound->handle('wamid.faq.unknown', $lead->wa_number, 'text', ['text' => 'What are the available insurance schemes?']));
        Http::assertNothingSent();
        $sent = $gateway->sent();
        $this->assertStringContainsString('could not find this', end($sent)['payload']['body']);

        $this->assertSame('faq_queued', $inbound->handle('wamid.faq.unavailable', $lead->wa_number, 'text', ['text' => 'What paperwork should I bring?']));
        $sent = $gateway->sent();
        $this->assertStringStartsWith('Check the approved test-drive checklist', end($sent)['payload']['body']);
        Http::assertSentCount(1);
        $this->assertSame(LeadStatus::CatalogSent, $lead->fresh()->status);
    }

    public function test_queued_faq_rechecks_opt_out_and_the_twenty_four_hour_window_before_generation(): void
    {
        [$lead, $gateway] = $this->prepareFaqLead('9876543226');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        $inbound = app(InboundMessageHandler::class);
        Queue::fake([SendWhatsAppMessageJob::class]);
        Http::preventStrayRequests();
        Http::fake();

        $question = ['text' => 'What paperwork should I bring?'];
        $this->assertSame('faq_queued', $inbound->handle('wamid.faq.old_window', $lead->wa_number, 'text', $question));
        MessageLog::where('provider_id', 'wamid.faq.old_window')->update(['sent_at' => now('UTC')->subHours(25)]);
        $expired = MessageLog::where('template_name', 'faq_reply')->sole();
        app()->call([(new SendWhatsAppMessageJob($expired->id))->withFakeQueueInteractions(), 'handle']);
        $this->assertSame('faq_ineligible', $expired->fresh()->error_code);

        $this->assertSame('faq_queued', $inbound->handle('wamid.faq.before_stop', $lead->wa_number, 'text', $question));
        $pending = MessageLog::where('template_name', 'faq_reply')->latest('id')->firstOrFail();
        $this->assertSame('opted_out', $inbound->handle('wamid.faq.stop', $lead->wa_number, 'text', ['text' => 'STOP']));
        app()->call([(new SendWhatsAppMessageJob($pending->id))->withFakeQueueInteractions(), 'handle']);
        $this->assertSame('lead_lost', $pending->fresh()->error_code);
        Http::assertNothingSent();
        $this->assertCount(1, $gateway->sent());
    }

    /** @return array{Lead, FakeWhatsAppGateway} */
    private function prepareFaqLead(string $number): array
    {
        config([
            'udo.faq.enabled' => true,
            'udo.faq.openai_key' => 'synthetic-faq-test-key',
            'udo.faq.openai_model' => 'synthetic-faq-model',
        ]);
        Storage::disk('local')->put('udo-faq.json', json_encode([
            'version' => 'synthetic-v1',
            'entries' => [[
                'id' => 'test_drive_checklist',
                'source' => 'Synthetic test fixture',
                'questions' => ['What paperwork should I bring?', 'Which documents are required?'],
                'passages' => [
                    'Check the approved test-drive checklist with reception.',
                    'The test team can clarify the checklist.',
                ],
            ]],
        ], JSON_THROW_ON_ERROR));
        $admin = $this->staff(StaffRole::Admin, '+919333333327');
        $salesperson = $this->staff(StaffRole::Salesperson, '+919333333328');
        $stand = AutoStand::create(['name' => 'FAQ QA Stand', 'locality' => 'West', 'auto_count' => 10, 'active' => true]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);

        return [$this->captureQrLead($salesperson, $stand, $number, 'FAQ QA Driver'), app(WhatsAppGateway::class)];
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
