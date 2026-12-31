<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Customer;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\StaffNotification;
use App\Models\Suppression;
use App\Models\User;
use App\Models\WhatsAppFollowUpTask;
use App\Services\ChatbotFlowService;
use App\Services\ConsentWithdrawalService;
use App\Services\InboundMessageHandler;
use App\Services\LeadCaptureService;
use App\Services\LeadDataRights;
use App\Services\OutboundMessageService;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppSendResult;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppAuditRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private User $admin;

    private User $managerA;

    private User $managerB;

    private User $sellerA;

    private User $sellerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'Audit Admin', 'mobile' => '+919000010001', 'role' => StaffRole::Admin, 'active' => true]);
        $this->managerA = User::create(['name' => 'Manager A', 'mobile' => '+919000010002', 'role' => StaffRole::Manager, 'active' => true]);
        $this->managerB = User::create(['name' => 'Manager B', 'mobile' => '+919000010003', 'role' => StaffRole::Manager, 'active' => true]);
        $this->sellerA = User::create(['name' => 'Seller A', 'mobile' => '+919000010004', 'role' => StaffRole::Salesperson, 'manager_id' => $this->managerA->id, 'active' => true]);
        $this->sellerB = User::create(['name' => 'Seller B', 'mobile' => '+919000010005', 'role' => StaffRole::Salesperson, 'manager_id' => $this->managerB->id, 'active' => true]);
    }

    public function test_wa01_stop_during_template_approval_lookup_blocks_template_dispatch(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_waba_id' => '1103485782762672',
            'udo.whatsapp_phone_number_id' => '1548524248346347',
            'udo.whatsapp_graph_version' => 'v25.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);

        $lead = Lead::create([
            'name' => 'Race Driver', 'wa_number' => '+919876543201', 'source' => 'qr',
            'language' => 'en', 'salesperson_id' => $this->sellerA->id,
            'status' => LeadStatus::New, 'submission_key' => 'wa01-race-lead',
            'last_activity_at' => now('UTC'),
        ]);
        $text = ConsentText::create(['version' => 'v-wa01', 'purpose' => 'whatsapp_updates', 'controller_name' => 'CAI Mahindra', 'language' => 'en', 'body' => 'Consent', 'active' => true]);
        $consent = Consent::create([
            'lead_id' => $lead->id, 'consent_text_id' => $text->id,
            'purpose' => 'qr', 'text_version' => 'v-wa01', 'channel' => 'qr', 'granted_at' => now('UTC'),
        ]);

        $log = MessageLog::create([
            'lead_id' => $lead->id, 'direction' => 'out',
            'template_name' => 'mahindra_udo_welcome_v1', 'message_type' => 'template',
            'status' => 'queued', 'transition_key' => 'lead_captured:'.$lead->id,
            'payload_redacted' => [
                'logical_template' => TemplateRegistry::FIRST_CONTACT,
                'language' => 'en_US',
                'consent_id' => $consent->id,
                'placeholders' => ['driver_name' => 'Race Driver', 'stand_name' => 'Stand A'],
            ],
        ]);

        // Simulate STOP arriving while Meta template-approval HTTP check is in flight.
        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => function () use ($lead) {
                app(ConsentWithdrawalService::class)->withdraw($lead, 'whatsapp_stop');

                return Http::response([
                    'data' => [[
                        'name' => 'mahindra_udo_welcome_v1', 'language' => 'en_US', 'status' => 'APPROVED',
                        'components' => [['type' => 'BODY', 'text' => 'Hello {{1}} from {{2}}.']],
                    ]],
                ], 200);
            },
        ]);

        $gateway = new class extends FakeWhatsAppGateway
        {
            public int $templateCalls = 0;

            public function sendTemplate(
                string $to,
                string $templateName,
                string $language,
                array $placeholders = [],
                ?array $media = null,
                array $quickReplies = [],
                bool $namedParameters = false,
                ?Closure $authorizeDispatch = null,
                ?Closure $clearAuthorization = null,
            ): WhatsAppSendResult {
                $this->templateCalls++;

                return WhatsAppSendResult::accepted('wamid.should.not.send');
            }
        };
        $this->app->instance(WhatsAppGateway::class, $gateway);

        app()->call([new SendWhatsAppMessageJob($log->id), 'handle']);

        $this->assertSame(0, $gateway->templateCalls);
        $this->assertSame('failed', $log->fresh()->status);
    }

    public function test_wa02_anonymize_during_inflight_send_does_not_resurrect_pii(): void
    {
        $lead = Lead::create([
            'name' => 'Erasure Driver', 'wa_number' => '+919876543202', 'source' => 'qr',
            'language' => 'en', 'salesperson_id' => $this->sellerA->id,
            'status' => LeadStatus::New, 'submission_key' => 'wa02-erase-lead',
            'last_activity_at' => now('UTC'),
        ]);
        $text = ConsentText::create(['version' => 'v-wa02', 'purpose' => 'whatsapp_updates', 'controller_name' => 'CAI Mahindra', 'language' => 'en', 'body' => 'Consent', 'active' => true]);
        Consent::create([
            'lead_id' => $lead->id, 'consent_text_id' => $text->id,
            'purpose' => 'qr', 'text_version' => 'v-wa02', 'channel' => 'qr', 'granted_at' => now('UTC'),
        ]);
        $log = MessageLog::create([
            'lead_id' => $lead->id, 'direction' => 'out',
            'template_name' => 'mahindra_udo_welcome_v1', 'message_type' => 'template',
            'status' => 'queued', 'transition_key' => 'lead_captured:'.$lead->id,
            'payload_redacted' => [
                'logical_template' => TemplateRegistry::FIRST_CONTACT,
                'language' => 'en',
                'placeholders' => ['driver_name' => 'Erasure Driver', 'stand_name' => 'Stand A'],
            ],
        ]);

        $admin = $this->admin;
        $gateway = new class($lead, $admin) extends FakeWhatsAppGateway
        {
            public function __construct(private Lead $lead, private User $admin) {}

            public function sendTemplate(
                string $to,
                string $templateName,
                string $language,
                array $placeholders = [],
                ?array $media = null,
                array $quickReplies = [],
                bool $namedParameters = false,
                ?Closure $authorizeDispatch = null,
                ?Closure $clearAuthorization = null,
            ): WhatsAppSendResult {
                // Anonymize the lead while the provider HTTP call is in flight.
                app(LeadDataRights::class)->anonymize($this->lead, $this->admin);

                return WhatsAppSendResult::accepted('wamid.accepted.during.erasure');
            }
        };

        $this->app->instance(WhatsAppGateway::class, $gateway);

        app()->call([new SendWhatsAppMessageJob($log->id), 'handle']);

        $this->assertSame([], $log->fresh()->payload_redacted);
        $this->assertNotNull($lead->fresh()->anonymized_at);
    }

    public function test_wa02b_anonymize_during_approval_pending_does_not_resurrect_pii(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_waba_id' => '1103485782762672',
            'udo.whatsapp_phone_number_id' => '1548524248346347',
            'udo.whatsapp_graph_version' => 'v25.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);

        $lead = Lead::create([
            'name' => 'Pending Erase Driver', 'wa_number' => '+919876543212', 'source' => 'qr',
            'language' => 'en', 'salesperson_id' => $this->sellerA->id,
            'status' => LeadStatus::New, 'submission_key' => 'wa02b-erase-lead',
            'last_activity_at' => now('UTC'),
        ]);
        $text = ConsentText::create(['version' => 'v-wa02b', 'purpose' => 'whatsapp_updates', 'controller_name' => 'CAI Mahindra', 'language' => 'en', 'body' => 'Consent', 'active' => true]);
        Consent::create([
            'lead_id' => $lead->id, 'consent_text_id' => $text->id,
            'purpose' => 'qr', 'text_version' => 'v-wa02b', 'channel' => 'qr', 'granted_at' => now('UTC'),
        ]);
        $log = MessageLog::create([
            'lead_id' => $lead->id, 'direction' => 'out',
            'template_name' => 'mahindra_udo_pending_tpl_v1', 'message_type' => 'template',
            'status' => 'queued', 'transition_key' => 'lead_captured:'.$lead->id,
            'payload_redacted' => [
                'logical_template' => TemplateRegistry::FIRST_CONTACT,
                'language' => 'en_US',
                'placeholders' => ['driver_name' => 'Pending Erase Driver', 'stand_name' => 'Stand A'],
            ],
        ]);

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => function () use ($lead) {
                // Lead is anonymized while Meta approval check returns PENDING.
                app(LeadDataRights::class)->anonymize($lead, $this->admin);

                return Http::response([
                    'data' => [[
                        'name' => 'mahindra_udo_pending_tpl_v1', 'language' => 'en_US', 'status' => 'PENDING',
                        'components' => [['type' => 'BODY', 'text' => 'Hello {{1}} from {{2}}.']],
                    ]],
                ], 200);
            },
        ]);

        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);

        app()->call([new SendWhatsAppMessageJob($log->id), 'handle']);

        $freshLog = $log->fresh();
        $this->assertSame([], $freshLog->payload_redacted);
        $this->assertSame('failed', $freshLog->status);
        $this->assertSame('data_erasure', $freshLog->error_code);
    }

    public function test_wa03_unknown_number_stop_succeeds_even_with_future_provider_timestamp_skew(): void
    {
        config(['udo.whatsapp_driver' => 'cloud']);
        $number = '+919876543203';
        $hash = MobileNumber::hashForSuppression($number);
        Cache::put("wa_bot_state:{$hash}", ['step' => 'awaiting_sales_name'], now('UTC')->addMinutes(30));

        $outcome = app(InboundMessageHandler::class)->handle(
            'wamid.skew.stop.1',
            $number,
            'text',
            ['text' => 'STOP', 'provider_event' => true],
            CarbonImmutable::now('UTC')->addSeconds(5),
        );

        $this->assertSame('opted_out', $outcome);
        $this->assertTrue(Suppression::active()->where('number_hash', $hash)->exists());
        $this->assertNull(Cache::get("wa_bot_state:{$hash}"));
    }

    public function test_wa04_website_sales_enquiry_creates_customer_request_task_even_when_new_lead_automation_is_on(): void
    {
        config(['udo.follow_up_automation.minutes.new_lead' => 60]);

        $lead = app(LeadCaptureService::class)->captureWebsiteEnquiry($this->sellerA, [
            'name' => 'Website Prospect',
            'wa_number' => '9876543204',
            'submission_key' => 'wa04-web-lead-1',
        ]);

        $task = FollowUpTask::where('lead_id', $lead->id)->firstOrFail();
        $this->assertTrue($task->isCustomerRequest());
    }

    public function test_wa07_chatbot_sales_retry_allows_allocated_salesperson_not_only_lead_owner(): void
    {
        config([
            'udo.whatsapp_driver' => 'fake',
            'udo.chatbot.enabled' => true,
            'udo.website_sales_assignee_id' => $this->sellerA->id,
            'udo.website_sales_notice' => 'Sales will call you shortly.',
        ]);

        $chatbot = app(ChatbotFlowService::class);
        $providerId = 'wamid.retry.sales.1';

        // Chatbot captured a lead for an imported customer allocated to sellerB (different from default sales_assignee sellerA).
        Lead::create([
            'name' => 'Allocated Driver', 'wa_number' => '+919876543207', 'source' => 'whatsapp',
            'language' => 'en', 'salesperson_id' => $this->sellerB->id,
            'status' => LeadStatus::New, 'submission_key' => $chatbot->deterministicUuid($providerId),
            'last_activity_at' => now('UTC'),
        ]);
        $confirmKey = $chatbot->confirmationKey('+919876543207', $providerId);
        Cache::put($confirmKey, 'sales', now('UTC')->addHours(2));

        $outcome = $chatbot->handleUnknownWhatsApp(
            '+919876543207',
            'text',
            ['text' => 'Allocated Driver'],
            $providerId,
            CarbonImmutable::now('UTC'),
        );

        $this->assertSame('chat_sales_captured', $outcome);
    }

    public function test_wa08_resumed_bulk_messages_dispatch_with_bulk_rate_limiter_flag(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_waba_id' => '1103485782762672',
            'udo.whatsapp_graph_version' => 'v25.0',
            'udo.whatsapp_access_token' => 'test-token',
            'udo.whatsapp_bulk.enabled' => true,
            'udo.whatsapp_bulk.consent_purposes' => ['bulk_updates'],
        ]);

        $lead = Lead::create([
            'name' => 'Bulk Driver', 'wa_number' => '+919876543208', 'source' => 'qr',
            'language' => 'en', 'salesperson_id' => $this->sellerA->id,
            'status' => LeadStatus::CatalogSent, 'submission_key' => 'wa08-bulk-lead',
            'last_activity_at' => now('UTC'),
        ]);
        $text = ConsentText::create(['version' => 'v-wa08', 'purpose' => 'bulk_updates', 'controller_name' => 'CAI Mahindra', 'language' => 'en', 'body' => 'Consent', 'active' => true]);
        Consent::create([
            'lead_id' => $lead->id, 'consent_text_id' => $text->id,
            'purpose' => 'bulk_updates', 'text_version' => 'v-wa08', 'channel' => 'qr', 'granted_at' => now('UTC'),
        ]);
        $log = MessageLog::create([
            'lead_id' => $lead->id, 'direction' => 'out',
            'template_name' => 'mahindra_udo_bulk_v1', 'message_type' => 'template',
            'status' => 'queued', 'error_code' => TemplateRegistry::APPROVAL_PENDING,
            'transition_key' => 'campaign:99',
            'payload_redacted' => ['logical_template' => 'bulk_campaign', 'language' => 'en_US'],
        ]);

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => Http::response([
                'data' => [[
                    'name' => 'mahindra_udo_bulk_v1', 'language' => 'en_US', 'status' => 'APPROVED',
                    'components' => [['type' => 'BODY', 'text' => 'Special UDO offer!']],
                ]],
            ], 200),
        ]);
        Bus::fake();

        app(OutboundMessageService::class)->resumeApprovedMessages();

        Bus::assertDispatched(SendWhatsAppMessageJob::class, fn (SendWhatsAppMessageJob $job): bool => $job->messageLogId === $log->id
            && $job->isBulkCampaign === true);
    }

    public function test_wa09_website_sales_enquiry_for_existing_lead_notifies_salesperson(): void
    {
        config([
            'udo.website_sales_assignee_id' => $this->sellerA->id,
            'udo.website_sales_notice' => 'Sales will call you shortly.',
        ]);

        $lead = Lead::create([
            'name' => 'Existing Driver', 'wa_number' => '+919876543209', 'source' => 'qr',
            'language' => 'en', 'salesperson_id' => $this->sellerA->id,
            'status' => LeadStatus::WhatsappSent, 'submission_key' => 'wa09-existing-lead',
            'last_activity_at' => now('UTC'),
        ]);

        $res = app(ChatbotFlowService::class)->captureWebsiteSalesEnquiry([
            'name' => 'Existing Driver',
            'wa_number' => '9876543209',
            'submission_key' => 'wa09-sub-1',
        ]);

        $this->assertSame('acknowledged', $res['outcome']);
        $this->assertTrue(FollowUpTask::where('lead_id', $lead->id)->where('salesperson_id', $this->sellerA->id)->exists());
        $this->assertTrue(StaffNotification::where('user_id', $this->sellerA->id)->where('lead_id', $lead->id)->exists());
    }

    public function test_wa11_template_registry_does_not_negative_cache_meta_outages(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_waba_id' => '1103485782762672',
            'udo.whatsapp_graph_version' => 'v25.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);

        Http::fake([
            'graph.facebook.com/v25.0/1103485782762672/message_templates*' => Http::sequence()
                ->push(['error' => ['message' => 'Temporary outage']], 503)
                ->push(['data' => [[
                    'name' => 'mahindra_udo_welcome_v1', 'language' => 'en_US', 'status' => 'APPROVED',
                    'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}, welcome to {{2}}.']],
                ]]], 200),
        ]);

        $registry = app(TemplateRegistry::class);
        $tpl = ['name' => 'mahindra_udo_welcome_v1', 'language' => 'en_US'];

        // First call sees HTTP 503 -> returns null, does NOT cache false.
        $this->assertNull($registry->approvedCopy($tpl, checkOnCacheMiss: true));
        // Second call immediately retries Meta and succeeds without waiting 2 minutes.
        $this->assertNotNull($registry->approvedCopy($tpl, checkOnCacheMiss: true));
    }

    public function test_tm11_manager_tasks_scopes_unlinked_whatsapp_tasks_by_lead_team(): void
    {
        $leadTeamB = Lead::create([
            'name' => 'Team B Driver', 'wa_number' => '+919876543211', 'source' => 'qr',
            'language' => 'en', 'salesperson_id' => $this->sellerB->id,
            'status' => LeadStatus::CatalogSent, 'submission_key' => 'tm11-lead-b',
            'last_activity_at' => now('UTC'),
        ]);
        // Unlinked WhatsApp task assigned to Seller A (Manager A's team) for a lead belonging to Manager B's team.
        WhatsAppFollowUpTask::create([
            'lead_id' => $leadTeamB->id,
            'assigned_staff_id' => $this->sellerA->id,
            'journey_scope' => 0,
            'purpose' => 'finance_assistance',
            'status' => 'pending',
        ]);

        $this->actingAs($this->managerA, 'web')
            ->get('/admin/tasks')
            ->assertOk()
            ->assertDontSeeText('Team B Driver');

        $this->actingAs($this->managerB, 'web')
            ->get('/admin/tasks')
            ->assertOk()
            ->assertSeeText('Team B Driver');
    }
}
