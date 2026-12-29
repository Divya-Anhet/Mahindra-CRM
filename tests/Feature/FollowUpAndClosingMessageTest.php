<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\ConsentText;
use App\Models\Customer;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Showroom;
use App\Models\TestDrive;
use App\Models\User;
use App\Services\ChatbotFlowService;
use App\Services\CustomerAllocations;
use App\Services\FollowUpTasks;
use App\Services\InboundMessageHandler;
use App\Services\LeadCaptureService;
use App\Services\OutboundMessageService;
use App\Services\TargetRules;
use App\Services\TemplateRegistry;
use App\Services\TestDriveService;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Services\WhatsAppJourney;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FollowUpAndClosingMessageTest extends TestCase
{
    use RefreshDatabase;

    private const CLOSING = 'Thank you for contacting Mahindra. Please type Hi in the text box.';

    protected $seed = true;

    private User $seller;

    private FakeWhatsAppGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'Asia/Kolkata'));
        config(['udo.chatbot.enabled' => true, 'udo.whatsapp_documented_journey' => true]);
        $this->gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $this->gateway);
        $this->seller = $this->staff(StaffRole::Salesperson, '+919000000002');
    }

    public function test_one_request_creates_one_task_for_the_correct_salesperson(): void
    {
        $lead = $this->lead();
        $this->assertSame('chat_sales_requested', $this->send($lead, 'chat:sales', 'sales-1'));
        $this->assertSame('duplicate_provider_id', $this->send($lead, 'chat:sales', 'sales-1'));
        $this->send($lead, 'chat:sales', 'sales-2');
        $task = FollowUpTask::sole();
        $this->assertSame([$this->seller->id, $lead->id, 'pending'], [$task->salesperson_id, $task->lead_id, $task->status]);
        $this->assertSame('2026-12-24 23:59', $task->due_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'));

        // Customer follow-up requests require a recorded outcome before they can be closed.
        $this->withToken($this->seller->createToken('task-test')->plainTextToken)
            ->getJson('/api/v1/tasks')
            ->assertOk()
            ->assertJsonPath('data.0.requires_outcome', true);
        $this->withToken($this->seller->createToken('task-test-2')->plainTextToken)
            ->patchJson("/api/v1/tasks/{$task->id}", ['status' => 'completed', 'remarks' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('remarks');
        $this->actingAs($this->staff(), 'web')
            ->patch("/admin/tasks/{$task->id}", ['status' => 'completed'])
            ->assertSessionHasErrors('remarks');

        app(FollowUpTasks::class)->update($task, $this->seller, ['status' => 'completed', 'remarks' => 'Called the customer']);
        app(TargetRules::class)->save(TargetRuleGroup::FollowUps, ['follow_up_due_minutes' => 30], CarbonImmutable::today('Asia/Kolkata'), null, $this->staff());
        $this->send($lead, 'chat:sales', 'sales-3');
        $this->assertSame(2, FollowUpTask::count());
        $this->assertSame('10:30', FollowUpTask::latest('id')->first()->due_at->setTimezone('Asia/Kolkata')->format('H:i'));
    }

    public function test_a_website_call_request_creates_one_task(): void
    {
        $input = ['name' => 'Web Customer', 'wa_number' => '9876500011', 'submission_key' => (string) Str::uuid()];
        app(LeadCaptureService::class)->captureWebsiteEnquiry($this->seller, $input);
        app(LeadCaptureService::class)->captureWebsiteEnquiry($this->seller, $input);
        $this->assertSame($this->seller->id, FollowUpTask::sole()->salesperson_id);
    }

    public function test_website_request_routes_to_existing_customer_salesperson_and_creates_task_for_existing_lead(): void
    {
        $admin = $this->staff();
        $owner = $this->staff(StaffRole::Salesperson, '+919000000010');
        $fallback = $this->staff(StaffRole::Salesperson, '+919000000011');
        config(['udo.website_sales_assignee_id' => $fallback->id, 'udo.website_sales_notice' => 'Sales will call.']);

        // Existing imported customer with no lead yet routes to the customer's salesperson.
        $customer = Customer::create([
            'name' => 'Imported Customer', 'mobile' => '+919876500055', 'source' => 'import', 'salesperson_id' => $owner->id,
        ]);
        $result = app(ChatbotFlowService::class)->captureWebsiteSalesEnquiry([
            'name' => 'Imported Customer', 'wa_number' => '9876500055', 'submission_key' => (string) Str::uuid(),
        ]);
        $this->assertSame('captured', $result['outcome']);
        $lead = Lead::findOrFail($result['lead_id']);
        $this->assertSame($owner->id, $lead->salesperson_id);
        $this->assertSame($owner->id, FollowUpTask::where('lead_id', $lead->id)->sole()->salesperson_id);

        // Moving the customer moves the linked lead; a subsequent website request creates a task for the new owner.
        app(FollowUpTasks::class)->update(FollowUpTask::where('lead_id', $lead->id)->sole(), $owner, ['status' => 'completed', 'remarks' => 'Spoke with customer']);
        $newOwner = $this->staff(StaffRole::Salesperson, '+919000000012');
        app(CustomerAllocations::class)->allocate([$customer->id], $newOwner, CarbonImmutable::today('Asia/Kolkata'), $admin);

        $second = app(ChatbotFlowService::class)->captureWebsiteSalesEnquiry([
            'name' => 'Imported Customer', 'wa_number' => '9876500055', 'submission_key' => (string) Str::uuid(),
        ]);
        $this->assertSame('acknowledged', $second['outcome']);
        $this->assertSame($newOwner->id, FollowUpTask::where('lead_id', $lead->id)->latest('id')->firstOrFail()->salesperson_id);

        // A WhatsApp sales enquiry for an imported customer (no lead yet) also routes to that customer's salesperson.
        Customer::create([
            'name' => 'WhatsApp Imported Customer', 'mobile' => '+919876500056', 'source' => 'import', 'salesperson_id' => $owner->id,
        ]);
        $waLead = app(LeadCaptureService::class)->captureChatSalesEnquiry($fallback, [
            'name' => 'WhatsApp Imported Customer', 'wa_number' => '9876500056', 'submission_key' => (string) Str::uuid(),
        ]);
        $this->assertSame($owner->id, $waLead->salesperson_id);
        $this->assertSame($owner->id, FollowUpTask::where('lead_id', $waLead->id)->sole()->salesperson_id);
    }

    public function test_follow_up_request_uses_fallback_when_lead_has_no_active_salesperson(): void
    {
        $backup = $this->staff(StaffRole::Salesperson, '+919000000015');
        config(['udo.website_sales_assignee_id' => $backup->id, 'udo.website_sales_notice' => 'Sales will call.']);
        $lead = $this->lead('+919876500066');
        $this->seller->update(['active' => false]);

        $this->assertSame('chat_sales_requested', $this->send($lead, 'chat:sales', 'sales-inactive-owner'));
        $task = FollowUpTask::where('lead_id', $lead->id)->sole();
        $this->assertSame($backup->id, $task->salesperson_id);
    }

    #[TestWith(['en', 'yes'])]
    #[TestWith(['en', 'no'])]
    #[TestWith(['ta', 'yes'])]
    #[TestWith(['ta', 'no'])]
    public function test_accepted_drive_closes_once_after_valid_feedback_in_the_lead_language(string $language, string $answer): void
    {
        $lead = $this->lead(language: $language);
        $this->startFinance($lead);
        $prompt = app(WhatsAppJourney::class)->latestAttempt($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        $this->assertSame('sent', $prompt->status);
        $closing = $language === 'ta' ? WhatsAppJourney::DEFAULT_CLOSING_TEXT_TA : self::CLOSING;
        $this->assertFalse($this->bodies()->contains($closing));
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
        $this->assertFalse($this->bodies()->contains($closing));

        $inbound = app(InboundMessageHandler::class);
        $button = ['button_id' => "finance_assistance:{$answer}", 'reply_to' => $prompt->provider_id];
        $this->assertSame('ignored', $inbound->handle('invalid-finance', $lead->wa_number, 'interactive', [
            ...$button, 'reply_to' => 'stale-prompt',
        ]));
        $this->assertNull($lead->fresh()->finance_assistance);
        $this->assertFalse($this->bodies()->contains($closing));
        $this->assertSame('finance_assistance_recorded', $inbound->handle('finance-answer', $lead->wa_number, 'interactive', $button));
        $this->assertSame($answer === 'yes', $lead->fresh()->finance_assistance);
        $this->assertFalse($this->bodies()->contains($closing));
        $this->assertSame('duplicate_provider_id', $inbound->handle('finance-answer', $lead->wa_number, 'interactive', $button));
        $this->assertSame('ignored', $inbound->handle('duplicate-tap', $lead->wa_number, 'interactive', $button));
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
        $this->assertFalse($this->bodies()->contains($closing));
        $this->assertSame($answer === 'yes' ? 1 : 0, $lead->whatsappFollowUpTasks()->where('purpose', TemplateRegistry::FINANCE_ASSISTANCE)->count());
        $this->assertSame($answer === 'no' ? 1 : 0, $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::DECLINE_THANKS)->count());

        $drive = $this->recordAttendedDrive($lead);
        $this->assertFalse($this->bodies()->contains($closing));
        $this->assertSame('ignored', $this->send($lead, 'FEEDBACK 9', 'invalid-rating'));
        $this->assertSame('ignored', $this->send($lead, 'FEEDBACK', 'incomplete-rating'));
        $this->assertNull($drive->fresh()->feedback_rating);
        $this->assertFalse($this->bodies()->contains($closing));

        $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'FEEDBACK 5', 'valid-rating'));
        $this->assertSame(5, $drive->fresh()->feedback_rating);
        $this->assertSame($closing, $this->bodies()->last());
        $this->assertSame('duplicate_provider_id', $this->send($lead, 'FEEDBACK 5', 'valid-rating'));
        $this->assertSame('ignored', $this->send($lead, 'FEEDBACK 4', 'repeated-rating'));
        $this->assertCount(1, $this->bodies()->filter(fn (string $body): bool => $body === $closing));
        $this->assertSame('chat_menu_queued', $this->send($lead, 'Hi', 'after-feedback'));
    }

    public function test_reenrolled_lead_waits_for_a_new_finance_answer_and_closes_once_per_enquiry(): void
    {
        $lead = $this->lead('+919876500077');
        $this->startFinance($lead, acceptsDrive: false);

        $journey = app(WhatsAppJourney::class);
        $inbound = app(InboundMessageHandler::class);
        $prompt = $journey->latestAttempt($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        $this->assertFalse($journey->closingMessageSent($lead));
        $this->assertSame('finance_assistance_recorded', $inbound->handle('original-finance', $lead->wa_number, 'interactive', [
            'button_id' => 'finance_assistance:no', 'reply_to' => $prompt->provider_id,
        ]));
        $this->assertCount(1, $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING));

        $text = ConsentText::firstOrFail();
        $renewal = $lead->consents()->create([
            'consent_text_id' => $text->id, 'purpose' => 'Updates', 'text_version' => 'fixture',
            'channel' => 'staging_reenrollment', 'granted_at' => now('UTC'),
        ]);
        $journey->storeConsentScopedDecision($lead, 'purchase_interest', true);
        $journey->storeConsentScopedDecision($lead, 'test_drive_response', false);
        $this->assertFalse($journey->closingMessageSent($lead));
        app(OutboundMessageService::class)->queueJourneyMessage($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        $newPrompt = $journey->latestAttempt($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        $this->assertNotSame($prompt->provider_id, $newPrompt->provider_id);
        $this->assertSame('ignored', $inbound->handle('stale-finance', $lead->wa_number, 'interactive', [
            'button_id' => 'finance_assistance:no', 'reply_to' => $prompt->provider_id,
        ]));
        $this->assertFalse($journey->closingMessageSent($lead));
        $this->assertCount(1, $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING));
        $this->assertSame('finance_assistance_recorded', $inbound->handle('renewed-finance', $lead->wa_number, 'interactive', [
            'button_id' => 'finance_assistance:no', 'reply_to' => $newPrompt->provider_id,
        ]));
        $this->assertFalse($renewal->fresh()->whatsapp_journey_answers['finance_assistance']);
        $this->assertSame(2, $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::DECLINE_THANKS)->where('status', 'sent')->count());
        $this->assertCount(2, $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING));
        $this->assertTrue($journey->closingMessageSent($lead));
    }

    public function test_documented_test_drive_decline_waits_for_finance_and_a_referral_retry(): void
    {
        $lead = $this->lead();
        $this->openConversation($lead);
        $lead->update(['purchase_interest' => true]);
        $outbound = app(OutboundMessageService::class);
        $drivePrompt = $outbound->queueTestDriveQuestion($lead, 'test-drive-fixture');
        Queue::fake([SendWhatsAppMessageJob::class]);
        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('test_drive_declined', $inbound->handle('drive-decline', $lead->wa_number, 'interactive', [
            'button_id' => 'test_drive_no', 'reply_to' => $drivePrompt->fresh()->provider_id,
        ]));
        $this->assertFalse($lead->fresh()->test_drive_response);
        $this->assertFalse($lead->testDrives()->exists());

        $journey = app(WhatsAppJourney::class);
        $finance = $journey->latestAttempt($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        $referral = $journey->latestAttempt($lead, TemplateRegistry::DECLINE_THANKS);
        $this->assertSame('queued', $referral->status);
        $this->runSendJob($finance->id);
        $this->assertFalse($lead->messageLogs()->where('template_name', 'journey_closing')->exists());

        $this->assertSame('finance_assistance_recorded', $inbound->handle('after-drive-decline', $lead->wa_number, 'interactive', [
            'button_id' => 'finance_assistance:yes', 'reply_to' => $finance->fresh()->provider_id,
        ]));
        $this->assertFalse($lead->messageLogs()->where('template_name', 'journey_closing')->exists());
        $this->gateway->failNextTransient();
        $this->runSendJob($referral->id)->assertReleased(30);
        $this->assertSame('queued', $referral->fresh()->status);
        $this->assertFalse($lead->messageLogs()->where('template_name', 'journey_closing')->exists());
        $this->runSendJob($referral->id);
        $this->assertSame('sent', $referral->fresh()->status);
        $closing = $lead->messageLogs()->where('template_name', 'journey_closing')->sole();
        $this->gateway->failNextTransient();
        $this->runSendJob($closing->id)->assertReleased(30);
        $this->assertFalse($this->bodies()->contains(self::CLOSING));
        $this->runSendJob($closing->id);
        $this->runSendJob($closing->id);
        $journey->sendClosingMessage($lead);
        $this->assertCount(1, Queue::pushed(SendWhatsAppMessageJob::class, fn ($job): bool => $job->messageLogId === $closing->id));
        $this->assertSame('sent', $closing->fresh()->status);
        $this->assertCount(1, $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING));
    }

    public function test_legacy_finance_decline_can_close_when_a_pending_booking_referral_sends(): void
    {
        config(['udo.whatsapp_documented_journey' => false, 'udo.client_whatsapp_journey' => true, 'udo.referral_after_booking' => true]);
        $settings = AppSetting::singleton();
        $settings->update(['template_map' => [
            ...($settings->template_map ?? []), 'finance_question' => ['name' => 'fixture_finance', 'language' => 'en'],
        ]]);
        $lead = $this->lead();
        $this->openConversation($lead);
        $outbound = app(OutboundMessageService::class);
        $finance = $outbound->queueCustomerTemplate($lead, 'finance_question', 'fixture-finance');
        $this->assertSame('sent', $finance->fresh()->status);
        $this->assertFalse($this->bodies()->contains(self::CLOSING));

        Queue::fake([SendWhatsAppMessageJob::class]);
        $outbound->queueBookingReferral($lead, 1);
        $this->assertSame('finance_assistance_recorded', app(InboundMessageHandler::class)->handle('legacy-finance', $lead->wa_number, 'interactive', [
            'button_id' => 'finance_assistance:no', 'reply_to' => $finance->fresh()->provider_id,
        ]));
        $this->assertFalse($lead->messageLogs()->where('template_name', 'journey_closing')->exists());
        $referral = app(WhatsAppJourney::class)->latestAttempt($lead, TemplateRegistry::BOOKING_REFERRAL);
        $this->assertSame('queued', $referral->status);
        $this->runSendJob($referral->id);
        $closing = $lead->messageLogs()->where('template_name', 'journey_closing')->sole();
        Queue::assertPushed(SendWhatsAppMessageJob::class, fn ($job): bool => $job->messageLogId === $closing->id);
        $this->runSendJob($closing->id);
        $this->assertSame(self::CLOSING, $this->bodies()->last());
        $this->assertFalse($lead->fresh()->finance_assistance);
        $this->assertFalse($lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::DECLINE_THANKS)->exists());
    }

    public function test_feedback_rollback_cancels_closing_and_definite_dispatch_failure_can_retry(): void
    {
        $lead = $this->lead();
        $this->openConversation($lead);
        $drive = $this->recordAttendedDrive($lead);

        $previousQueue = config('queue.default');
        config(['queue.default' => 'database']);
        try {
            DB::beginTransaction();
            try {
                $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'FEEDBACK 5', 'feedback-rollback'));
                $this->assertFalse($this->bodies()->contains(self::CLOSING));
            } finally {
                DB::rollBack();
            }
            $this->assertDatabaseCount('jobs', 0);
        } finally {
            config(['queue.default' => $previousQueue]);
        }
        $this->assertNull($drive->fresh()->feedback_rating);
        $this->assertFalse($lead->messageLogs()->where('template_name', 'journey_closing')->exists());
        $this->assertFalse($this->bodies()->contains(self::CLOSING));

        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'FEEDBACK 4', 'feedback-retry'));
        $closing = $lead->messageLogs()->where('template_name', 'journey_closing')->sole();
        Queue::assertPushed(SendWhatsAppMessageJob::class, fn ($job): bool => $job->messageLogId === $closing->id);
        $this->gateway->failNextTransient();
        $this->runSendJob($closing->id)->assertReleased(30);
        $this->assertSame(4, $drive->fresh()->feedback_rating);
        $this->assertSame('queued', $closing->fresh()->status);
        $this->assertFalse($this->bodies()->contains(self::CLOSING));
        $this->runSendJob($closing->id);
        $this->runSendJob($closing->id);
        $this->assertSame('sent', $closing->fresh()->status);
        $this->assertCount(1, $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING));
    }

    public function test_definitively_failed_closing_can_recover_while_unknown_outcome_and_manual_leads_stay_guarded(): void
    {
        $lead = $this->lead('+919876500081');
        $this->openConversation($lead);
        $drive = $this->recordAttendedDrive($lead);

        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'FEEDBACK 5', 'feedback-definite-fail'));
        $closing = $lead->messageLogs()->where('template_name', 'journey_closing')->sole();

        // Simulate an exhausted/failed worker dispatch (definite failure, no provider receipt).
        $closing->update(['status' => 'failed', 'error_code' => 'queue_failed', 'error' => 'Worker terminated.']);
        $this->assertTrue($closing->fresh()->failedDefinitively());

        // Re-invoking feedback closing must re-queue the failed closing rather than permanently suppressing it.
        app(WhatsAppJourney::class)->queueFeedbackClosing($lead->fresh(), $drive->fresh());
        $this->assertSame('queued', $closing->fresh()->status);
        $this->assertNull($closing->fresh()->error_code);
        $this->assertCount(2, Queue::pushed(SendWhatsAppMessageJob::class, fn ($job): bool => $job->messageLogId === $closing->id));

        // Uncertain provider outcome must NEVER be automatically re-queued to avoid duplicate delivery.
        $closing->refresh()->update(['status' => 'failed', 'error_code' => MessageLog::OUTCOME_UNKNOWN]);
        app(WhatsAppJourney::class)->queueFeedbackClosing($lead->fresh(), $drive->fresh());
        $this->assertSame('failed', $closing->fresh()->status);
        $this->assertSame(MessageLog::OUTCOME_UNKNOWN, $closing->fresh()->error_code);
        $this->assertCount(2, Queue::pushed(SendWhatsAppMessageJob::class, fn ($job): bool => $job->messageLogId === $closing->id));

        // Manual (non-QR) leads must not receive the QR closing message after test-drive feedback.
        $manualLead = $this->lead('+919876500082', 'en', 'manual');
        $this->openConversation($manualLead);
        $manualDrive = $this->recordAttendedDrive($manualLead);
        $manualPrompt = app(WhatsAppJourney::class)->latestAttempt($manualLead, TemplateRegistry::TEST_DRIVE_FEEDBACK);
        $this->runSendJob($manualPrompt->id);
        $this->assertSame('test_drive_feedback_recorded', $this->send($manualLead, 'FEEDBACK 5', 'manual-feedback'));
        $this->assertSame(5, $manualDrive->fresh()->feedback_rating);
        $this->assertDatabaseMissing('message_logs', ['lead_id' => $manualLead->id, 'template_name' => 'journey_closing']);
    }

    public function test_feedback_closing_leaves_the_lead_open_for_advance_order_and_verified_purchase(): void
    {
        config(['udo.client_whatsapp_journey' => true, 'udo.order_status_source' => 'staff']);
        AppSetting::singleton()->update(['template_map' => [
            'advance_payment_received' => ['name' => 'fixture_advance', 'language' => 'en'],
            'order_confirmed' => ['name' => 'fixture_order', 'language' => 'en'],
            TemplateRegistry::PURCHASE_UPDATE => ['name' => 'fixture_purchase', 'language' => 'en'],
        ]]);
        $lead = $this->lead();
        $lead->update(['classification' => LeadClassification::TestDrive]);
        $this->openConversation($lead);
        $this->recordAttendedDrive($lead);
        $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'FEEDBACK 5', 'feedback-before-order'));
        $this->assertSame(self::CLOSING, $this->bodies()->last());
        $this->assertSame(LeadClassification::TestDrive, $lead->fresh()->classification);
        $this->assertSame(LeadStatus::TestDriveCompleted, $lead->fresh()->status);
        $this->assertNull($lead->fresh()->advance_payment_received_at);
        $this->assertNull($lead->fresh()->order_confirmed_at);
        $this->assertFalse($lead->purchase()->exists());

        $this->actingAs($this->staff(), 'web')
            ->post(route('admin.leads.order-status', $lead), ['event' => 'advance_payment_received'])->assertRedirect();
        $this->post(route('admin.leads.order-status', $lead), ['event' => 'order_confirmed'])->assertRedirect();
        $this->post(route('admin.leads.purchase', $lead), ['invoice_number' => 'INV-FEEDBACK'])->assertRedirect();
        $this->assertNotNull($lead->fresh()->advance_payment_received_at);
        $this->assertNotNull($lead->fresh()->order_confirmed_at);
        $this->assertSame(LeadStatus::Purchased, $lead->fresh()->status);
        $this->assertNotNull($lead->purchase()->sole()->verified_at);
        foreach (['fixture_advance', 'fixture_order', 'fixture_purchase'] as $template) {
            $this->assertSame('sent', $lead->messageLogs()->where('template_name', $template)->sole()->status);
        }
    }

    public function test_legacy_review_is_optional_and_only_the_first_valid_rating_closes_feedback(): void
    {
        config(['udo.whatsapp_documented_journey' => false, 'udo.client_whatsapp_journey' => true]);
        AppSetting::singleton()->update(['template_map' => [
            'test_drive_feedback_question' => ['name' => 'fixture_feedback', 'language' => 'en'],
        ]]);
        $lead = $this->lead();
        $this->openConversation($lead);
        $drive = $this->recordAttendedDrive($lead);

        $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'REVIEW Comfortable', 'legacy-review'));
        $this->assertSame('Comfortable', $drive->fresh()->customer_feedback);
        $this->assertFalse($this->bodies()->contains(self::CLOSING));
        $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'RATING 5', 'legacy-rating'));
        $this->assertSame(5, $drive->fresh()->customer_rating);
        $this->assertSame(self::CLOSING, $this->bodies()->last());
        $this->assertSame('ignored', $this->send($lead, 'RATING 4', 'legacy-rating-repeat'));
        $this->assertSame('sent', $lead->messageLogs()->where('template_name', 'journey_closing')->sole()->status);
    }

    public function test_feedback_closing_is_scoped_to_the_drive_and_current_consent(): void
    {
        $lead = $this->lead();
        $this->openConversation($lead);
        $firstDrive = $this->recordAttendedDrive($lead);
        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'FEEDBACK 5', 'before-renewed-feedback'));
        $oldClosing = $lead->messageLogs()->where('template_name', 'journey_closing')->sole();

        $consent = $lead->consents()->sole();
        $consent->update(['withdrawn_at' => now('UTC')]);
        $renewal = $lead->consents()->create([
            'consent_text_id' => $consent->consent_text_id, 'purpose' => $consent->purpose,
            'text_version' => $consent->text_version, 'channel' => 'staging_reenrollment', 'granted_at' => now('UTC'),
        ]);
        $this->runSendJob($oldClosing->id);
        $this->assertSame('consent_withdrawn', $oldClosing->fresh()->error_code);
        $this->assertFalse($this->bodies()->contains(self::CLOSING));
        $this->assertFalse(app(WhatsAppJourney::class)->closingMessageSent($lead));

        $secondDrive = $this->recordAttendedDrive($lead->fresh());
        $prompt = app(WhatsAppJourney::class)->latestAttempt($lead, TemplateRegistry::TEST_DRIVE_FEEDBACK);
        $this->runSendJob($prompt->id);
        $this->assertSame('test_drive_feedback_recorded', $this->send($lead, 'FEEDBACK 3', 'renewed-feedback'));
        $newClosing = $lead->messageLogs()->where('template_name', 'journey_closing')->latest('id')->firstOrFail();
        $this->assertSame("feedback_closing:{$renewal->id}:{$secondDrive->id}", $newClosing->transition_key);
        $this->runSendJob($newClosing->id);
        $this->assertSame(5, $firstDrive->fresh()->feedback_rating);
        $this->assertSame(3, $secondDrive->fresh()->feedback_rating);
        $this->assertTrue(app(WhatsAppJourney::class)->closingMessageSent($lead));
        $this->assertCount(1, $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING));
    }

    public function test_closing_message_is_sent_once_and_hi_opens_the_menu_without_a_second_welcome(): void
    {
        $lead = $this->lead();
        $this->decline($lead);
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
        $journey = app(WhatsAppJourney::class);
        $this->assertSame('sent', $journey->latestAttempt($lead, TemplateRegistry::DECLINE_THANKS)->status);
        $this->assertNull($journey->latestAttempt($lead, TemplateRegistry::FINANCE_ASSISTANCE));
        $this->assertSame([self::CLOSING], $this->bodies()->filter(fn (string $body) => $body === self::CLOSING)->values()->all());
        $this->assertSame(self::CLOSING, $this->bodies()->last());

        $this->assertSame('chat_menu_queued', $this->send($lead, 'Hi', 'hi-1'));
        $this->assertSame('chat_menu_queued', $this->send($lead, 'hi', 'hi-2'));
        $menus = collect($this->gateway->sent())->slice(-2);
        $this->assertSame(['How can we assist you today?', 'How can we assist you today?'], $menus->pluck('payload.body')->values()->all());
        $this->assertSame(['chat:sales', 'chat:service'], array_column($menus->last()['payload']['buttons'], 'id'));
        $this->assertFalse($this->bodies()->contains('Welcome to Mahindra! How can we assist you today?'));
        $this->assertSame(1, Lead::count());
    }

    public function test_closing_message_waits_for_the_thank_you_and_an_unfinished_journey(): void
    {
        $lead = $this->lead();
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
        $this->assertSame([], $this->gateway->sent());
        $lead->forceFill(['purchase_interest' => false])->save();
        $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'status' => 'delivered', 'sent_at' => now('UTC'), 'payload_redacted' => []]);
        $thanks = $lead->messageLogs()->create(['direction' => 'out', 'message_type' => 'template', 'status' => 'queued',
            'payload_redacted' => ['logical_template' => TemplateRegistry::DECLINE_THANKS]]);
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
        $this->assertSame([], $this->gateway->sent());

        // A failed preceding decline/referral thank-you must never trigger the closing message (even via job failure callback).
        $thanks->update(['status' => 'failed', 'error_code' => 'provider_failed']);
        (new SendWhatsAppMessageJob($thanks->id))->failed();
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
        $this->assertSame([], $this->gateway->sent());

        // Once the thank-you succeeds, closing message sends cleanly once.
        $thanks->update(['status' => 'sent']);
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
        $this->assertSame([self::CLOSING], $this->bodies()->all());
    }

    public function test_tamil_customers_get_default_tamil_or_custom_wording_and_opted_out_or_manual_leads_get_none(): void
    {
        $tamilDefault = $this->lead('+919876500002', 'ta');
        $this->decline($tamilDefault);
        $this->assertSame(WhatsAppJourney::DEFAULT_CLOSING_TEXT_TA, $this->bodies()->last());

        $this->actingAs($this->staff(), 'web')->patch('/admin/settings', ['closing_message_ta' => 'சோதனை செய்தி'])->assertSessionHasNoErrors();
        $this->assertSame('சோதனை செய்தி', AppSetting::singleton()->closing_message_ta);
        $tamilCustom = $this->lead('+919876500005', 'ta');
        $this->decline($tamilCustom);
        $this->assertSame('சோதனை செய்தி', $this->bodies()->last());

        $stopped = $this->lead('+919876500003');
        $stopped->forceFill(['purchase_interest' => false])->save();
        $this->send($stopped, 'STOP', 'stop');
        app(WhatsAppJourney::class)->sendClosingMessage($stopped);
        $manual = $this->lead('+919876500004', 'en', 'manual');
        $this->decline($manual);
        $this->assertDatabaseMissing('message_logs', ['lead_id' => $stopped->id, 'template_name' => 'journey_closing']);
        $this->assertDatabaseMissing('message_logs', ['lead_id' => $manual->id, 'template_name' => 'journey_closing']);
    }

    private function decline(Lead $lead): void
    {
        $this->openConversation($lead);
        app(OutboundMessageService::class)->queueJourneyMessage($lead, TemplateRegistry::PURCHASE_INTEREST);
        $prompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::PURCHASE_INTEREST)->sole();
        $this->assertSame('purchase_interest_recorded', app(InboundMessageHandler::class)->handle('decline-'.$lead->id, $lead->wa_number, 'interactive', [
            'button_id' => 'purchase_interest:no', 'reply_to' => $prompt->provider_id,
        ]));
    }

    private function openConversation(Lead $lead): void
    {
        $lead->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'status' => 'delivered',
            'sent_at' => now('UTC'), 'payload_redacted' => [],
        ]);
    }

    private function startFinance(Lead $lead, bool $acceptsDrive = true): void
    {
        $this->openConversation($lead);
        $lead->forceFill(['purchase_interest' => true, 'test_drive_response' => $acceptsDrive])->save();
        app(OutboundMessageService::class)->queueJourneyMessage($lead, TemplateRegistry::FINANCE_ASSISTANCE);
    }

    private function recordAttendedDrive(Lead $lead): TestDrive
    {
        $lead->update(['status' => LeadStatus::TestDriveScheduled]);
        $showroom = Showroom::create(['name' => 'Fixture showroom', 'address' => 'Fixture road', 'active' => true]);
        $drive = $lead->testDrives()->create([
            'showroom_id' => $showroom->id, 'date' => today()->toDateString(),
            'time_slot' => '10:00 AM', 'booked_at' => now(),
        ]);

        return app(TestDriveService::class)->recordAttendance($drive, 'attended', $this->staff());
    }

    private function runSendJob(int $messageId): SendWhatsAppMessageJob
    {
        $job = (new SendWhatsAppMessageJob($messageId))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    private function send(Lead $lead, string $text, string $id): string
    {
        return app(InboundMessageHandler::class)->handle($id, $lead->wa_number, str_contains($text, ':') ? 'interactive' : 'text',
            str_contains($text, ':') ? ['button_id' => $text] : ['text' => $text]);
    }

    private function bodies()
    {
        return collect($this->gateway->sent())->pluck('payload.body')->filter()->values();
    }

    private function lead(string $number = '+919876500001', string $language = 'en', string $source = 'qr'): Lead
    {
        $lead = Lead::create(['name' => 'Fixture Customer', 'wa_number' => $number, 'language' => $language, 'source' => $source,
            'salesperson_id' => $this->seller->id, 'status' => LeadStatus::CatalogSent, 'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC')]);
        $text = ConsentText::firstOrCreate(['version' => 'fixture'], ['purpose' => 'Updates', 'controller_name' => 'CAI', 'body' => 'Synthetic consent.', 'active' => true]);
        $lead->consents()->create(['consent_text_id' => $text->id, 'purpose' => 'Updates', 'text_version' => 'fixture', 'channel' => 'qr_form', 'granted_at' => now('UTC')->subMinute()]);

        return $lead;
    }

    private function staff(StaffRole $role = StaffRole::Admin, string $mobile = '+919000000001'): User
    {
        return User::firstOrCreate(['mobile' => $mobile], ['name' => 'Test Staff', 'role' => $role, 'active' => true]);
    }
}
