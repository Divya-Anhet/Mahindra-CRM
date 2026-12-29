<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\ConsentText;
use App\Models\Customer;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\User;
use App\Services\ChatbotFlowService;
use App\Services\CustomerAllocations;
use App\Services\FollowUpTasks;
use App\Services\InboundMessageHandler;
use App\Services\LeadCaptureService;
use App\Services\OutboundMessageService;
use App\Services\TargetRules;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Services\WhatsAppJourney;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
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

    public function test_closing_message_sends_after_unanswered_final_question_handles_delayed_reply_and_reenrollment(): void
    {
        $lead = $this->lead('+919876500077');
        $lead->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'status' => 'delivered',
            'sent_at' => now('UTC'), 'payload_redacted' => [],
        ]);
        $lead->forceFill(['purchase_interest' => true, 'test_drive_response' => true])->save();

        // Dispatch the final automated question (finance_assistance). Customer never answers it.
        app(OutboundMessageService::class)->queueJourneyMessage($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        $this->assertSame([self::CLOSING], $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING)->values()->all());

        // Retrying sendClosingMessage or receiving a delayed answer never sends a duplicate closing message.
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
        $financePrompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::FINANCE_ASSISTANCE)->sole();
        $this->assertSame('finance_assistance_recorded', app(InboundMessageHandler::class)->handle('late-fin-1', $lead->wa_number, 'interactive', [
            'button_id' => 'finance_assistance:yes', 'reply_to' => $financePrompt->provider_id,
        ]));
        $this->assertCount(1, $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING));

        // Re-enrollment opens a fresh consent scope, allowing a new closing message once the new journey finishes.
        $text = ConsentText::firstOrFail();
        $lead->consents()->create([
            'consent_text_id' => $text->id, 'purpose' => 'Updates', 'text_version' => 'fixture',
            'channel' => 'staging_reenrollment', 'granted_at' => now('UTC'),
        ]);
        $this->assertFalse(app(WhatsAppJourney::class)->closingMessageSent($lead));
        app(OutboundMessageService::class)->queueJourneyMessage($lead, TemplateRegistry::FINANCE_ASSISTANCE);
        $this->assertCount(2, $this->bodies()->filter(fn (string $body): bool => $body === self::CLOSING));
        $this->assertTrue(app(WhatsAppJourney::class)->closingMessageSent($lead));
    }

    public function test_closing_message_is_sent_once_and_hi_opens_the_menu_without_a_second_welcome(): void
    {
        $lead = $this->lead();
        $this->decline($lead);
        app(WhatsAppJourney::class)->sendClosingMessage($lead);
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
        $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'status' => 'delivered', 'sent_at' => now('UTC'), 'payload_redacted' => []]);
        app(OutboundMessageService::class)->queueJourneyMessage($lead, TemplateRegistry::PURCHASE_INTEREST);
        $prompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::PURCHASE_INTEREST)->sole();
        $this->assertSame('purchase_interest_recorded', app(InboundMessageHandler::class)->handle('decline-'.$lead->id, $lead->wa_number, 'interactive', [
            'button_id' => 'purchase_interest:no', 'reply_to' => $prompt->provider_id,
        ]));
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
