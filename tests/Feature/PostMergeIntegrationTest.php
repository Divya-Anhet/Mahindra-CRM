<?php

namespace Tests\Feature;

use App\Enums\FollowUpTrigger;
use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\AutoStand;
use App\Models\CatalogAsset;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\Showroom;
use App\Models\StaffNotification;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\VehicleModel;
use App\Models\WhatsAppFollowUpTask;
use App\Services\FollowUpTasks;
use App\Services\InboundMessageHandler;
use App\Services\LeadDataRights;
use App\Services\LeadStateMachine;
use App\Services\OperationsNotifications;
use App\Services\OutboundMessageService;
use App\Services\PurchaseService;
use App\Services\TemplateRegistry;
use App\Services\TestDriveService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PostMergeIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_lead_casts_and_state_machine_classification_work_together(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876543210');
        $lead = Lead::create([
            'name' => 'Cast Verification',
            'wa_number' => '+919876543211',
            'source' => 'manual',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::CatalogSent,
            'classification' => LeadClassification::Enquiry,
            'driver_vehicle_details' => ['registration_number' => 'TN01CD5678'],
            'latitude' => 13.082700,
            'longitude' => 80.270700,
            'exchange_follow_up' => true,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);

        $fresh = $lead->fresh();
        $this->assertSame(LeadClassification::Enquiry, $fresh->classification);
        $this->assertSame(['registration_number' => 'TN01CD5678'], $fresh->driver_vehicle_details);
        $this->assertIsFloat($fresh->latitude);
        $this->assertTrue($fresh->exchange_follow_up);

        $transitioned = app(LeadStateMachine::class)->transition($fresh, LeadStatus::TestDriveRequested);
        $this->assertSame(LeadClassification::TestDrive, $transitioned->classification);
        $scheduled = app(LeadStateMachine::class)->transition($transitioned, LeadStatus::TestDriveScheduled);
        $completed = app(LeadStateMachine::class)->transition($scheduled, LeadStatus::TestDriveCompleted);
        $purchased = app(LeadStateMachine::class)->transition($completed, LeadStatus::Purchased);
        $this->assertSame(LeadClassification::Retail, $purchased->classification);
    }

    public function test_both_journey_flags_keep_consent_scoping_and_prevent_duplicate_prompts(): void
    {
        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => true,
            'udo.slot_strategy' => 'staff_assigned',
            'udo.follow_up_automation.minutes.finance' => 120,
            'udo.service_contact' => '+919800000001',
        ]);

        $admin = $this->staff(StaffRole::Admin, '9876543220');
        $seller = $this->staff(StaffRole::Salesperson, '9876543221');
        $showroom = Showroom::create(['name' => 'Combined Showroom', 'address' => 'Chennai', 'active' => true]);
        $stand = AutoStand::create(['name' => 'Combined Stand', 'locality' => 'Town', 'auto_count' => 10, 'active' => true]);
        $model = VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true]);
        $asset = CatalogAsset::create([
            'model_id' => $model->id,
            'language' => 'en',
            'file_type' => 'pdf',
            'storage_key' => 'catalogs/udo-en.pdf',
            'original_name' => 'udo.pdf',
            'mime' => 'application/pdf',
            'size' => 1024,
            'version' => '1',
            'approved' => true,
        ]);

        AppSetting::singleton()->update([
            'template_map' => [
                'welcome' => ['name' => 'welcome_tpl', 'language' => 'en'],
                'catalog_pdf' => ['name' => 'catalog_pdf_tpl', 'language' => 'en'],
                'purchase_interest' => ['name' => 'purchase_interest_tpl', 'language' => 'en'],
                'purchase_interest_question' => ['name' => 'purchase_interest_q_tpl', 'language' => 'en'],
                'test_drive_question' => ['name' => 'test_drive_q_tpl', 'language' => 'en'],
                'finance_assistance' => ['name' => 'finance_assistance_tpl', 'language' => 'en'],
                'finance_question' => ['name' => 'finance_q_tpl', 'language' => 'en'],
                'test_drive_feedback' => ['name' => 'feedback_tpl', 'language' => 'en'],
                'test_drive_feedback_question' => ['name' => 'feedback_q_tpl', 'language' => 'en'],
                'test_drive_confirmation' => ['name' => 'td_confirm_tpl', 'language' => 'en'],
                'decline_thanks' => ['name' => 'decline_tpl', 'language' => 'en'],
            ],
        ]);

        $lead = Lead::create([
            'name' => 'Renewed Dual Journey',
            'wa_number' => '+919876543222',
            'language' => 'en',
            'source' => 'qr',
            'stand_id' => $stand->id,
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::CatalogSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $lead->forceFill([
            'purchase_interest' => false,
            'test_drive_response' => false,
            'finance_assistance' => false,
        ])->save();

        $text = ConsentText::create([
            'version' => 'post-merge-v1',
            'purpose' => 'Approved synthetic messages',
            'controller_name' => 'Test CAI',
            'body' => 'Synthetic consent',
            'active' => true,
        ]);
        $lead->consents()->create([
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subDays(2),
        ]);
        $renewal = $lead->consents()->create([
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'staging_reenrollment',
            'granted_at' => now('UTC')->subMinutes(5),
        ]);

        // Simulate welcome -> WhatsappSent: documented journey must NOT send duplicate purchase_interest_question.
        $outbound = app(OutboundMessageService::class);
        $welcomeLog = $outbound->queueReturningWelcome($lead, $renewal->id);
        $this->assertSame(0, $lead->messageLogs()->where('template_name', 'purchase_interest_q_tpl')->count());

        $question = $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'test_drive_q_tpl',
            'provider_id' => 'wamid.dual-td-q',
            'status' => 'delivered',
            'sent_at' => now('UTC')->subMinute(),
            'transition_key' => "renewed:{$renewal->id}:".hash('sha256', "catalog_sent:{$lead->id}"),
            'payload_redacted' => [
                'logical_template' => TemplateRegistry::TEST_DRIVE_QUESTION,
                'booking_consent_id' => $renewal->id,
                'staging_consent_id' => $renewal->id,
            ],
        ]);
        $lead->messageLogs()->create([
            'direction' => 'in',
            'message_type' => 'text',
            'provider_id' => 'inbound-window',
            'status' => 'delivered',
            'sent_at' => now('UTC')->subMinute(),
            'payload_redacted' => [],
        ]);

        $handler = app(InboundMessageHandler::class);
        $this->assertSame('test_drive_requested', $handler->handle(
            'dual-td-yes',
            $lead->wa_number,
            'button',
            ['button_id' => 'test_drive_yes', 'reply_to' => $question->provider_id],
            CarbonImmutable::now('UTC'),
        ));

        // Original lead columns remain preserved (false), renewed consent holds true, no duplicate finance prompt.
        $lead->refresh();
        $renewal->refresh();
        $this->assertFalse($lead->test_drive_response);
        $this->assertTrue($renewal->whatsapp_journey_answers['test_drive_response']);
        $this->assertSame(1, $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::FINANCE_ASSISTANCE)->count());
        $this->assertSame(0, $lead->messageLogs()->where('payload_redacted->logical_template', 'finance_question')->count());

        // Non-overlapping WhatsAppCustomerJourney actions remain active even when both flags are true.
        $this->assertSame('chat_service_requested', $handler->handle('dual-service', $lead->wa_number, 'interactive', ['list_reply_id' => 'chat:service']));

        // Attendance sends only TEST_DRIVE_FEEDBACK (no duplicate client test_drive_feedback_question).
        $drive = $lead->testDrives()->sole();
        $drive = app(TestDriveService::class)->assignOrConfirm($drive, $showroom, today()->addDays(2)->toDateString(), '10:00', $admin);
        app(TestDriveService::class)->recordAttendance($drive, 'attended', $admin);
        $this->assertSame(1, $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_FEEDBACK)->count());
        $this->assertSame(0, $lead->messageLogs()->where('payload_redacted->logical_template', 'test_drive_feedback_question')->count());

        // Tasks & WhatsApp follow-ups API routes are both accessible.
        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/tasks')->assertOk();
        $this->getJson('/api/v1/whatsapp-follow-ups')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_client_journey_only_respects_renewal_consent_and_fresh_decline_thanks(): void
    {
        config([
            'udo.whatsapp_documented_journey' => false,
            'udo.client_whatsapp_journey' => true,
        ]);
        Queue::fake();

        $seller = $this->staff(StaffRole::Salesperson, '9876543230');
        $lead = Lead::create([
            'name' => 'Client Reenrolled',
            'wa_number' => '+919876543231',
            'language' => 'en',
            'source' => 'manual',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::CatalogSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $lead->forceFill(['purchase_interest' => false, 'test_drive_response' => false])->save();

        AppSetting::singleton()->update(['template_map' => ['decline_thanks' => ['name' => 'test_decline_thanks', 'language' => 'en']]]);
        $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'test_decline_thanks',
            'status' => 'sent',
            'sent_at' => now('UTC')->subDay(),
            'transition_key' => 'old_consent_decline',
            'payload_redacted' => ['logical_template' => TemplateRegistry::DECLINE_THANKS],
        ]);

        $text = ConsentText::create([
            'version' => 'client-renew-v1',
            'purpose' => 'Approved synthetic messages',
            'controller_name' => 'Test CAI',
            'body' => 'Synthetic consent',
            'active' => true,
        ]);
        $renewal = $lead->consents()->create([
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'staging_reenrollment',
            'granted_at' => now('UTC')->subMinutes(5),
        ]);
        $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'purchase_interest_question',
            'status' => 'sent',
            'sent_at' => now('UTC')->subMinute(),
            'transition_key' => "renewed:{$renewal->id}:pi",
            'payload_redacted' => ['logical_template' => 'purchase_interest_question', 'staging_consent_id' => $renewal->id],
        ]);

        $handler = app(InboundMessageHandler::class);
        $this->assertSame('purchase_interest_recorded', $handler->handle(
            'client-renew-pi-no',
            $lead->wa_number,
            'button',
            ['button_id' => 'purchase_interest:no'],
        ));

        // Original lead decision preserved while renewed consent records the new response, and a fresh renewal decline_thanks queues.
        $this->assertFalse($lead->fresh()->purchase_interest);
        $this->assertFalse($renewal->fresh()->whatsapp_journey_answers['purchase_interest']);
        $this->assertSame(2, $lead->messageLogs()->where('template_name', 'test_decline_thanks')->count());
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
    }

    public function test_purchase_notifications_coordinate_without_duplicates_across_flags_and_mappings(): void
    {
        Queue::fake();
        $admin = $this->staff(StaffRole::Admin, '9876543240');
        $seller = $this->staff(StaffRole::Salesperson, '9876543241');
        $text = ConsentText::create([
            'version' => 'purchase-coord-v1',
            'purpose' => 'Approved synthetic messages',
            'controller_name' => 'Test CAI',
            'body' => 'Synthetic consent',
            'active' => true,
        ]);

        $completedLead = function (string $mobile) use ($seller, $text): Lead {
            $lead = Lead::create([
                'name' => 'Buyer '.$mobile,
                'wa_number' => '+91'.$mobile,
                'language' => 'en',
                'source' => 'qr',
                'salesperson_id' => $seller->id,
                'status' => LeadStatus::TestDriveCompleted,
                'submission_key' => (string) Str::uuid(),
                'last_activity_at' => now('UTC'),
            ]);
            $lead->consents()->create([
                'consent_text_id' => $text->id,
                'purpose' => $text->purpose,
                'text_version' => $text->version,
                'channel' => 'qr_form',
                'granted_at' => now('UTC')->subMinutes(10),
            ]);

            return $lead;
        };

        $purchases = app(PurchaseService::class);
        $settings = AppSetting::singleton();

        // 1. Both flags enabled + both mapped => queues PURCHASE_UPDATE once (no duplicate vehicle_purchased).
        config(['udo.whatsapp_documented_journey' => true, 'udo.client_whatsapp_journey' => true]);
        $settings->update(['template_map' => [
            TemplateRegistry::PURCHASE_UPDATE => ['name' => 'doc_purchase_tpl', 'language' => 'en'],
            'vehicle_purchased' => ['name' => 'client_purchase_tpl', 'language' => 'en'],
        ]]);
        $leadBoth = $completedLead('9876543242');
        $purchases->recordVerifiedPurchase($leadBoth, $admin, 'Both mapped');
        $this->assertSame(1, $leadBoth->messageLogs()->whereIn('payload_redacted->logical_template', [TemplateRegistry::PURCHASE_UPDATE, 'vehicle_purchased'])->count());
        $this->assertSame(1, $leadBoth->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::PURCHASE_UPDATE)->count());
        $this->assertSame(0, $leadBoth->messageLogs()->where('payload_redacted->logical_template', 'vehicle_purchased')->count());

        // 2. Both flags enabled + only vehicle_purchased mapped => queues vehicle_purchased cleanly without template_unmapped failure.
        $settings->update(['template_map' => ['vehicle_purchased' => ['name' => 'client_purchase_tpl', 'language' => 'en']]]);
        $leadFallback = $completedLead('9876543243');
        $purchases->recordVerifiedPurchase($leadFallback, $admin, 'Client template only');
        $this->assertSame(1, $leadFallback->messageLogs()->where('payload_redacted->logical_template', 'vehicle_purchased')->where('status', 'queued')->count());
        $this->assertSame(0, $leadFallback->messageLogs()->where('error_code', 'template_unmapped')->count());

        // 3. The original purchase notification waits for a mapping, then resumes in place.
        $settings->update(['template_map' => []]);
        $leadUnmapped = $completedLead('9876543244');
        $purchases->recordVerifiedPurchase($leadUnmapped, $admin, 'Unmapped');
        $pending = $leadUnmapped->messageLogs()->where('error_code', OutboundMessageService::COMMERCIAL_MAPPING_PENDING)->sole();
        $settings->update(['template_map' => [TemplateRegistry::PURCHASE_UPDATE => ['name' => 'doc_purchase_tpl', 'language' => 'en']]]);
        app(OutboundMessageService::class)->resumeCommercialMessages();
        $this->assertSame('doc_purchase_tpl', $pending->fresh()->template_name);
        $this->assertNull($pending->fresh()->error_code);
        $this->assertSame(1, $leadUnmapped->messageLogs()->count());

        // 4. Client-only purchases wait for a mapping or queue the mapped template.
        config(['udo.whatsapp_documented_journey' => false, 'udo.client_whatsapp_journey' => true]);
        $settings->update(['template_map' => []]);
        $leadClientSilent = $completedLead('9876543245');
        $purchases->recordVerifiedPurchase($leadClientSilent, $admin);
        $this->assertSame(1, $leadClientSilent->messageLogs()->where('error_code', OutboundMessageService::COMMERCIAL_MAPPING_PENDING)->count());

        $settings->update(['template_map' => ['vehicle_purchased' => ['name' => 'client_purchase_tpl', 'language' => 'en']]]);
        $leadClientSent = $completedLead('9876543246');
        $purchases->recordVerifiedPurchase($leadClientSent, $admin);
        $this->assertSame(1, $leadClientSent->messageLogs()->where('payload_redacted->logical_template', 'vehicle_purchased')->where('status', 'queued')->count());
    }

    public function test_option_a_prevents_overlapping_tasks_preserves_scopes_and_supports_web_completion(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876543250');
        $seller = $this->staff(StaffRole::Salesperson, '9876543251');
        $otherSeller = $this->staff(StaffRole::Salesperson, '9876543252');
        $financeSpecialist = $this->staff(StaffRole::Salesperson, '9876543253');

        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.whatsapp_driver' => 'fake',
            'udo.slot_strategy' => 'staff_assigned',
            'udo.follow_up_automation.minutes.test_drive_requested' => 60,
            'udo.follow_up_automation.minutes.purchase_interest' => 60,
            'udo.follow_up_automation.minutes.finance' => 60,
            'udo.finance_recipient_id' => null,
        ]);

        AppSetting::singleton()->update(['template_map' => [
            TemplateRegistry::TEST_DRIVE_QUESTION => ['name' => 'td_q_tpl', 'language' => 'en'],
            TemplateRegistry::FINANCE_ASSISTANCE => ['name' => 'fin_q_tpl', 'language' => 'en'],
        ]]);

        $text = ConsentText::create([
            'version' => 'opt-a-v1',
            'purpose' => 'Approved synthetic messages',
            'controller_name' => 'Test CAI',
            'body' => 'Synthetic consent',
            'active' => true,
        ]);
        $lead = Lead::create([
            'name' => 'Option A Driver',
            'wa_number' => '+919876543254',
            'language' => 'en',
            'source' => 'qr',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::CatalogSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $lead->consents()->create([
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subMinutes(10),
        ]);
        $tdPrompt = $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'td_q_tpl',
            'provider_id' => 'wamid.opt-a-td',
            'status' => 'delivered',
            'sent_at' => now('UTC')->subMinute(),
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_QUESTION],
        ]);

        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('test_drive_requested', $inbound->handle('opt-a-td-yes', $lead->wa_number, 'button', [
            'button_id' => 'test_drive_yes',
            'reply_to' => $tdPrompt->provider_id,
        ], CarbonImmutable::now('UTC')));
        $this->assertSame('finance_assistance_recorded', $inbound->handle('opt-a-fin-yes', $lead->wa_number, 'button', [
            'button_id' => 'finance_assistance:yes',
        ], CarbonImmutable::now('UTC')));

        // Each compatibility record maps to one operational task, with no duplicate automation task.
        $this->assertSame(1, WhatsAppFollowUpTask::where('lead_id', $lead->id)->where('purpose', 'test_drive_response')->count());
        $this->assertSame(1, WhatsAppFollowUpTask::where('lead_id', $lead->id)->where('purpose', 'finance_assistance')->where('assigned_staff_id', $seller->id)->count());
        $this->assertSame(2, FollowUpTask::where('lead_id', $lead->id)->whereNotNull('whatsapp_follow_up_task_id')->count());
        $this->assertSame(0, FollowUpTask::where('lead_id', $lead->id)->whereNull('whatsapp_follow_up_task_id')->count());
        $operational = FollowUpTask::where('lead_id', $lead->id)->where('subject', 'Test drive response')->sole();
        $this->assertNotNull($operational->test_drive_id);
        $this->actingAs($admin, 'web')->get(route('dashboard', ['range' => 'all']))
            ->assertOk()->assertViewHas('stats', fn (array $stats): bool => $stats['pending_tasks'] === 2);
        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/tasks?status=pending')->assertOk()->assertJsonFragment(['id' => $operational->id]);
        $this->patchJson("/api/v1/tasks/{$operational->id}", ['status' => 'delayed'])->assertUnprocessable();
        $this->patchJson("/api/v1/tasks/{$operational->id}", [
            'status' => 'delayed', 'remarks' => 'Customer asked for a callback later', 'due_at' => '2026-12-16T10:00',
        ])->assertOk()->assertJsonPath('data.status', 'delayed');
        $this->assertSame('2026-12-16 04:30:00', $operational->fresh()->due_at->format('Y-m-d H:i:s'));
        Sanctum::actingAs($otherSeller);
        $this->patchJson("/api/v1/tasks/{$operational->id}", ['status' => 'completed'])->assertNotFound();

        // A distinct finance specialist still receives their automation task if explicitly configured.
        config(['udo.finance_recipient_id' => $financeSpecialist->id]);
        app(FollowUpTasks::class)->assignForEvent($lead->fresh(), FollowUpTrigger::Finance);
        $this->assertSame(1, FollowUpTask::where('lead_id', $lead->id)->where('salesperson_id', $financeSpecialist->id)->count());

        // Rollback preflight still protects whatsapp_follow_up_tasks history.
        $this->assertSame(1, Artisan::call('udo:preflight-whatsapp-rollback'));

        // Re-enrollment retains scope=0 history and opens a fresh renewal-scoped task.
        $renewal = $lead->consents()->create([
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'staging_reenrollment',
            'granted_at' => now('UTC'),
        ]);
        $lead->refresh();
        $lead->update(['status' => LeadStatus::CatalogSent]);
        $renewedPrompt = $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'td_q_tpl',
            'provider_id' => 'wamid.opt-a-td-r2',
            'status' => 'delivered',
            'sent_at' => now('UTC'),
            'transition_key' => "renewed:{$renewal->id}:".hash('sha256', "catalog_sent:{$lead->id}"),
            'payload_redacted' => [
                'logical_template' => TemplateRegistry::TEST_DRIVE_QUESTION,
                'booking_consent_id' => $renewal->id,
                'staging_consent_id' => $renewal->id,
            ],
        ]);
        $this->assertSame('test_drive_requested', $inbound->handle('opt-a-td-yes-r2', $lead->wa_number, 'button', [
            'button_id' => 'test_drive_yes',
            'reply_to' => $renewedPrompt->provider_id,
        ], CarbonImmutable::now('UTC')));
        $this->assertDatabaseHas('whatsapp_follow_up_tasks', ['lead_id' => $lead->id, 'purpose' => 'test_drive_response', 'journey_scope' => 0]);
        $this->assertDatabaseHas('whatsapp_follow_up_tasks', ['lead_id' => $lead->id, 'purpose' => 'test_drive_response', 'journey_scope' => $renewal->id]);

        // Web /admin/tasks and /admin/leads/{lead} display WhatsApp tasks and support audited Web completion synced with APK API.
        $waTask = WhatsAppFollowUpTask::where('lead_id', $lead->id)->where('purpose', 'finance_assistance')->sole();
        $this->actingAs($otherSeller, 'web')->post(route('admin.whatsapp-follow-ups.complete', $waTask->id))->assertRedirect();
        config(['udo.showroom_staff_enabled' => true]);
        $showroom = Showroom::create(['name' => 'Showroom Gate', 'address' => 'Test', 'active' => true]);
        $showroomUser = User::create([
            'name' => 'Showroom Gate User',
            'mobile' => '+919876543259',
            'role' => StaffRole::ShowroomStaff,
            'showroom_id' => $showroom->id,
            'active' => true,
        ]);
        $this->actingAs($showroomUser, 'web')->post(route('admin.whatsapp-follow-ups.complete', $waTask->id))->assertForbidden();
        $this->actingAs($admin, 'web')->get(route('admin.tasks.index', ['salesperson_id' => $seller->id, 'status' => 'pending']))
            ->assertOk()->assertSee('WhatsApp journey follow-ups')->assertSee('Finance assistance')->assertSee('Option A Driver');
        $this->actingAs($admin, 'web')->get(route('admin.leads.show', $lead))
            ->assertOk()->assertSee('Follow-up tasks')->assertSee('Finance assistance');
        $this->actingAs($admin, 'web')->post(route('admin.whatsapp-follow-ups.complete', $waTask->id))->assertRedirect();
        $this->assertSame('completed', $waTask->fresh()->status);
        $this->assertSame('completed', $waTask->followUpTask()->sole()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'follow_up.completed', 'actor_id' => $admin->id, 'record_id' => $waTask->id]);

        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/whatsapp-follow-ups')->assertOk()->assertJsonMissing(['id' => $waTask->id]);

        // Anonymized leads cannot have tasks completed via Web.
        app(LeadDataRights::class)->anonymize($lead->fresh(), $admin);
        $remaining = WhatsAppFollowUpTask::where('lead_id', $lead->id)->where('status', 'pending')->firstOrFail();
        $this->actingAs($admin, 'web')->post(route('admin.whatsapp-follow-ups.complete', $remaining->id))->assertConflict();
    }

    public function test_client_journey_provider_validation_finance_referral_dedupe_and_alert_deduplication(): void
    {
        Queue::fake();
        config([
            'udo.whatsapp_documented_journey' => false,
            'udo.client_whatsapp_journey' => true,
            'udo.whatsapp_feedback_alert_below' => 3,
            'udo.low_rating_threshold' => 2,
        ]);

        $admin = $this->staff(StaffRole::Admin, '9876543260');
        $seller = $this->staff(StaffRole::Salesperson, '9876543261');
        $text = ConsentText::create([
            'version' => 'client-val-v1',
            'purpose' => 'Approved synthetic messages',
            'controller_name' => 'Test CAI',
            'body' => 'Synthetic consent',
            'active' => true,
        ]);
        AppSetting::singleton()->update(['template_map' => [
            TemplateRegistry::DECLINE_THANKS => ['name' => 'client_decline_tpl', 'language' => 'en'],
        ]]);

        $lead = Lead::create([
            'name' => 'Validation Lead',
            'wa_number' => '+919876543262',
            'language' => 'en',
            'source' => 'qr',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::CatalogSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $grantedAt = CarbonImmutable::now('UTC')->subMinutes(10);
        $lead->consents()->create([
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'qr_form',
            'granted_at' => $grantedAt,
        ]);
        $promptSentAt = CarbonImmutable::now('UTC')->subMinutes(5);
        $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'finance_q_tpl',
            'provider_id' => 'wamid.fin-prompt-1',
            'status' => 'delivered',
            'sent_at' => $promptSentAt,
            'payload_redacted' => ['logical_template' => 'finance_question'],
        ]);
        $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'pi_q_tpl',
            'provider_id' => null,
            'status' => 'delivered',
            'sent_at' => $promptSentAt,
            'payload_redacted' => ['logical_template' => 'purchase_interest_question'],
        ]);

        $handler = app(InboundMessageHandler::class);
        // Provider events reject missing, future, pre-consent, pre-prompt, mismatched reply_to, and providerless prompt.
        $this->assertSame('ignored', $handler->handle('p-missing', $lead->wa_number, 'button', ['button_id' => 'finance_assistance:no', 'provider_event' => true], null));
        $this->assertSame('ignored', $handler->handle('p-future', $lead->wa_number, 'button', ['button_id' => 'finance_assistance:no', 'provider_event' => true], CarbonImmutable::now('UTC')->addMinute()));
        $this->assertSame('ignored', $handler->handle('p-preconsent', $lead->wa_number, 'button', ['button_id' => 'finance_assistance:no', 'provider_event' => true], $grantedAt->subSecond()));
        $this->assertSame('ignored', $handler->handle('p-preprompt', $lead->wa_number, 'button', ['button_id' => 'finance_assistance:no', 'provider_event' => true], $promptSentAt->subSecond()));
        $this->assertSame('ignored', $handler->handle('p-wrong-reply', $lead->wa_number, 'button', ['button_id' => 'finance_assistance:no', 'provider_event' => true, 'reply_to' => 'wamid.other'], CarbonImmutable::now('UTC')->subSecond()));
        $this->assertSame('ignored', $handler->handle('p-noprovider', $lead->wa_number, 'button', ['button_id' => 'purchase_interest:no', 'provider_event' => true], CarbonImmutable::now('UTC')->subSecond()));
        $this->assertNull($lead->fresh()->finance_assistance);

        // Valid delayed provider reply passes and queues one decline_thanks referral prompt.
        $this->assertSame('finance_assistance_recorded', $handler->handle('p-valid-fin', $lead->wa_number, 'button', [
            'button_id' => 'finance_assistance:no',
            'provider_event' => true,
            'reply_to' => 'wamid.fin-prompt-1',
        ], $promptSentAt->addMinute()));
        $this->assertFalse($lead->fresh()->finance_assistance);
        $this->assertSame(1, $lead->messageLogs()->where('template_name', 'client_decline_tpl')->count());

        // Low-rating alert deduplicates per (drive_id, user_id) across both paths.
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now('UTC'), 'attendance' => 'attended']);
        $notifications = app(OperationsNotifications::class);
        $notifications->lowTestDriveRating($lead, $drive);
        $notifications->customerResponse($lead, $admin->id, 'test_drive_feedback_alert', 'Test-drive feedback needs review', 'drive:'.$drive->id, $drive->id);
        $this->assertSame(1, StaffNotification::where('user_id', $admin->id)->where('test_drive_id', $drive->id)->count());
    }

    private function staff(StaffRole $role, string $mobile): User
    {
        return User::create(['name' => 'Staff '.$role->value, 'mobile' => '+91'.$mobile, 'role' => $role, 'active' => true]);
    }
}
