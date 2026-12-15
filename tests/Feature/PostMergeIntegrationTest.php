<?php

namespace Tests\Feature;

use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\AutoStand;
use App\Models\CatalogAsset;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\Showroom;
use App\Models\User;
use App\Models\VehicleModel;
use App\Services\InboundMessageHandler;
use App\Services\LeadStateMachine;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use App\Services\TestDriveService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function staff(StaffRole $role, string $mobile): User
    {
        return User::create(['name' => 'Staff '.$role->value, 'mobile' => '+91'.$mobile, 'role' => $role, 'active' => true]);
    }
}
