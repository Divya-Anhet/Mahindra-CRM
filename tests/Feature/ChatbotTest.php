<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AutoStand;
use App\Models\ChatbotDelivery;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\StaffNotification;
use App\Models\Suppression;
use App\Models\User;
use App\Services\ChatbotFlowService;
use App\Services\InboundMessageHandler;
use App\Services\OutboundMessageService;
use App\Services\WhatsApp\DeliveryStatuses;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppSendResult;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class ChatbotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'udo.whatsapp_driver' => 'fake',
            'udo.chatbot.enabled' => true,
            'udo.client_whatsapp_journey' => false,
            'udo.whatsapp_documented_journey' => true,
            'udo.public_url' => 'https://udo.test',
        ]);
    }

    public function test_first_time_whatsapp_hi_sends_welcome_without_granting_consent_and_deduplicates(): void
    {
        $gateway = Mockery::mock(WhatsAppGateway::class);
        $gateway->shouldReceive('sendReplyButtons')
            ->once()
            ->withArgs(function (string $to, string $body, array $buttons): bool {
                return $to === '+919876560001'
                    && $body === 'Welcome to Mahindra! How can we assist you today?'
                    && $buttons === [
                        ['id' => 'chat:sales', 'title' => 'Sales'],
                        ['id' => 'chat:service', 'title' => 'Service'],
                    ];
            })
            ->andReturn(WhatsAppSendResult::accepted('wamid.bot.welcome.1'));
        $this->app->instance(WhatsAppGateway::class, $gateway);

        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('chat_welcome_sent', $inbound->handle('wamid.hi.1', '9876560001', 'text', ['text' => 'Hi']));
        $this->assertSame('duplicate_provider_id', $inbound->handle('wamid.hi.1', '9876560001', 'text', ['text' => 'Hi']));

        // Must never auto-create a lead or grant marketing consent merely from greeting.
        $this->assertDatabaseMissing('leads', ['wa_number' => '+919876560001']);
        $this->assertDatabaseCount('consents', 0);
    }

    public function test_first_contact_receipt_reconciles_early_failure_then_delivery_and_rejects_stale_events(): void
    {
        $statuses = app(DeliveryStatuses::class);
        $id = 'wamid.direct.greeting';
        $gateway = Mockery::mock(WhatsAppGateway::class);
        $gateway->shouldReceive('sendReplyButtons')->once()->andReturnUsing(function () use ($id, $statuses) {
            $statuses->record(['id' => $id, 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Private detail']]]);

            return WhatsAppSendResult::accepted($id);
        });
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $hi = fn () => app(InboundMessageHandler::class)->handle('direct-hi', '9876560091', 'text', ['text' => 'Hi']);
        $this->assertSame('chat_welcome_sent', $hi());
        $receipt = ChatbotDelivery::sole();
        $this->assertSame($id, $receipt->provider_id);
        $this->assertSame('failed', $receipt->status);
        $this->assertSame('131026', $receipt->error_code);
        $this->assertDatabaseCount('pending_whatsapp_statuses', 0);
        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('consents', 0);
        foreach (['9876560091', 'Private detail', 'direct-hi', 'Welcome to Mahindra'] as $private) {
            $this->assertStringNotContainsString($private, $receipt->toJson());
        }
        $time = now('UTC')->timestamp;
        $statuses->record(['id' => $id, 'status' => 'delivered', 'timestamp' => $time]);
        $statuses->record(['id' => $id, 'status' => 'read']);
        $statuses->record(['id' => $id, 'status' => 'failed']);
        $this->assertSame('read', $receipt->refresh()->status);
        $this->assertNull($receipt->error_code);
        $this->assertSame($time, $receipt->provider_delivered_at);
        Cache::forget('wa_bot_msg:'.hash('sha256', 'direct-hi'));
        $this->assertSame('duplicate_provider_id', $hi());
    }

    public function test_scheduled_reconciliation_also_matches_first_contact_receipts(): void
    {
        $statuses = app(DeliveryStatuses::class);
        $statuses->record(['id' => 'bot.delayed', 'status' => 'delivered']);
        $receipt = ChatbotDelivery::create([
            'event_hash' => hash('sha256', 'delayed'), 'provider_id' => 'bot.delayed',
            'action' => 'chat_service_sent', 'status' => 'sent',
        ]);
        $statuses->reconcilePending();
        $this->assertSame('delivered', $receipt->fresh()->status);
        $this->assertDatabaseCount('pending_whatsapp_statuses', 0);
    }

    public function test_released_suppression_allows_requested_callback_without_automatic_consent(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876560092', 'Seller');
        config(['udo.website_sales_assignee_id' => $seller->id, 'udo.website_sales_notice' => 'Sales will call.']);
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $handler = app(InboundMessageHandler::class);
        $number = '+919876560093';
        $this->assertSame('opted_out', $handler->handle('old-stop', $number, 'text', ['text' => 'STOP']));
        $sales = fn () => $handler->handle('new-choice', $number, 'button', ['button_id' => 'chat:sales']);
        $this->assertSame('suppressed', $sales());
        Suppression::where('number_hash', MobileNumber::hashForSuppression($number))->update(['released_at' => now('UTC')]);
        $this->assertSame('chat_sales_sent', $sales());
        $this->assertSame('chat_sales_captured', $handler->handle('new-name', $number, 'text', ['text' => 'Sample Customer']));
        $this->assertSame($seller->id, Lead::sole()->salesperson_id);
        $this->assertDatabaseCount('suppressions', 1);
        $this->assertDatabaseCount('consents', 0);
        $this->assertSame('Sales will call.', $gateway->sent()[1]['payload']['body']);
        $this->assertDatabaseCount('chatbot_deliveries', 2);
        Cache::forget('wa_bot_msg:'.hash('sha256', 'new-name'));
        $this->assertSame('duplicate_provider_id', $handler->handle('new-name', $number, 'text', ['text' => 'Sample Customer']));
    }

    public function test_invalid_callback_number_and_disabled_sales_recipient_cannot_trigger_a_promise(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876560094', 'Seller');
        config(['udo.website_sales_assignee_id' => $seller->id, 'udo.website_sales_notice' => 'Sales will call.']);
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $handler = app(InboundMessageHandler::class);
        $sales = fn ($id, $number) => $handler->handle($id, $number, 'button', ['button_id' => 'chat:sales']);
        $this->assertSame('chat_sales_sent', $sales('unsupported', '15550101111'));
        $this->assertStringNotContainsString('full name', $gateway->sent()[0]['payload']['body']);
        $this->assertSame('unknown_lead', $handler->handle('unsupported-name', '15550101111', 'text', ['text' => 'Example Customer']));
        $this->assertDatabaseCount('leads', 0);
        $this->assertSame('chat_sales_sent', $sales('supported', '9876560095'));
        $gateway->failNextTransient();
        $confirm = fn () => $handler->handle('retry-name', '9876560095', 'text', ['text' => 'Example Customer']);
        $this->assertSame('retry_chatbot', $confirm());
        $seller->forceFill(['active' => false])->save();
        $this->assertSame('ignored', $confirm());
        $this->assertDatabaseCount('leads', 1);
        $this->assertCount(2, $gateway->sent());
    }

    public function test_conflicting_submission_cannot_confirm_a_sales_callback(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876560094', 'Seller');
        config(['udo.website_sales_assignee_id' => $seller->id, 'udo.website_sales_notice' => 'Sales will call.']);
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $handler = app(InboundMessageHandler::class);
        $this->assertSame('chat_sales_sent', $handler->handle('choice', '9876560095', 'button', ['button_id' => 'chat:sales']));
        Lead::create([
            'name' => 'Different Customer', 'wa_number' => '+919876560096', 'source' => 'website',
            'salesperson_id' => $seller->id, 'status' => LeadStatus::New, 'last_activity_at' => now('UTC'),
            'submission_key' => app(ChatbotFlowService::class)->deterministicUuid('conflicting-name'),
        ]);
        $this->assertSame('chat_sales_unconfirmed', $handler->handle('conflicting-name', '9876560095', 'text', ['text' => 'Sample Customer']));
        $this->assertStringContainsString('could not confirm', $gateway->sent()[1]['payload']['body']);
        $this->assertDatabaseCount('leads', 1);
        $this->assertDatabaseCount('staff_notifications', 0);
    }

    public function test_existing_sales_callback_uses_active_owner_then_configured_backup_without_granting_lead_access(): void
    {
        Queue::fake();
        $seller = $this->staff(StaffRole::Salesperson, '9876560097', 'Owner');
        $backup = $this->staff(StaffRole::Salesperson, '9876560098', 'Backup');
        config(['udo.website_sales_assignee_id' => $backup->id, 'udo.website_sales_notice' => 'Sales will call.']);
        $lead = Lead::create([
            'name' => 'Customer', 'wa_number' => '+919876560099', 'source' => 'website',
            'salesperson_id' => $seller->id, 'status' => LeadStatus::New, 'last_activity_at' => now('UTC'),
            'submission_key' => (string) Str::uuid(),
        ]);
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $sales = fn ($id) => app(InboundMessageHandler::class)->handle($id, $lead->wa_number, 'button', ['button_id' => 'chat:sales']);
        $send = function () use ($lead, $gateway) {
            $log = $lead->messageLogs()->where('template_name', 'chat_sales')->latest('id')->firstOrFail();
            app()->call([new SendWhatsAppMessageJob($log->id), 'handle']);

            return collect($gateway->sent())->last()['payload']['body'];
        };
        $this->assertSame('chat_sales_requested', $sales('owner'));
        $this->assertSame($seller->id, StaffNotification::sole()->user_id);
        $this->assertStringContainsString('will follow up', $send());
        $seller->forceFill(['active' => false])->save();
        $this->assertSame('chat_sales_requested', $sales('backup'));
        $this->assertSame('duplicate_provider_id', $sales('backup'));
        $this->assertStringContainsString('will follow up', $send());
        $notice = StaffNotification::where('user_id', $backup->id)->sole();
        $this->assertSame($lead->wa_number, $notice->callback_phone);
        $this->assertNotSame($lead->wa_number, $notice->getRawOriginal('callback_phone'));
        $this->assertSame($seller->id, $lead->fresh()->salesperson_id);
        Sanctum::actingAs($backup);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.0.callback_phone', $lead->wa_number)
            ->assertJsonPath('data.0.lead_id', null);
        $seller->forceFill(['active' => true, 'role' => StaffRole::Admin])->save();
        $this->assertSame('chat_sales_requested', $sales('changed-role'));
        config(['udo.website_sales_assignee_id' => null]);
        $this->getJson('/api/v1/notifications')->assertOk()->assertDontSee($lead->wa_number);
        $this->assertStringNotContainsString('will follow up', $send());
        $this->assertSame('chat_sales_info_queued', $sales('unavailable'));
        $this->assertStringContainsString('temporarily unavailable', $send());
        $this->assertDatabaseCount('staff_notifications', 3);
        $this->assertDatabaseCount('consents', 0);
    }

    public function test_first_time_whatsapp_sales_captures_central_lead_without_consent_or_duplicates(): void
    {
        $salesAssignee = $this->staff(StaffRole::Salesperson, '9876560010', 'Chatbot Sales');
        config([
            'udo.website_sales_assignee_id' => $salesAssignee->id,
            'udo.website_sales_notice' => 'Our sales representative will call you back.',
            'udo.sales_contact' => '+919800000010',
        ]);

        $gateway = Mockery::mock(WhatsAppGateway::class);
        $gateway->shouldReceive('sendText')->once()
            ->withArgs(fn (string $to, string $body): bool => $to === '+919876560011' && str_contains($body, 'Reply with your full name') && ! str_contains($body, 'Reply STOP'))
            ->andReturn(WhatsAppSendResult::accepted('wamid.bot.sales'));
        $gateway->shouldReceive('sendText')->once()
            ->with('+919876560011', 'Our sales representative will call you back.')
            ->andReturn(WhatsAppSendResult::accepted('wamid.bot.sales.confirmed'));
        $this->app->instance(WhatsAppGateway::class, $gateway);

        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('chat_sales_sent', $inbound->handle('wamid.sales.btn', '9876560011', 'interactive', ['button_id' => 'chat:sales']));
        $this->assertSame('chat_sales_captured', $inbound->handle('wamid.sales.name', '9876560011', 'text', ['text' => 'Karthik Driver']));

        $lead = Lead::where('wa_number', '+919876560011')->sole();
        $this->assertSame('whatsapp', $lead->source);
        $this->assertSame('Karthik Driver', $lead->name);
        $this->assertSame($salesAssignee->id, $lead->salesperson_id);
        $this->assertSame('pending', $lead->phone_follow_up_status);
        $this->assertDatabaseMissing('consents', ['lead_id' => $lead->id]);
        $this->assertDatabaseHas('staff_notifications', ['user_id' => $salesAssignee->id, 'lead_id' => $lead->id]);

        // Duplicate replay does not create a second lead.
        $this->assertSame('duplicate_provider_id', $inbound->handle('wamid.sales.name', '9876560011', 'text', ['text' => 'Karthik Driver']));
        $this->assertDatabaseCount('leads', 1);
    }

    public function test_sales_prompt_and_confirmation_replay_without_duplicate_capture_then_allow_customer_initiated_help(): void
    {
        Queue::fake();
        $seller = $this->staff(StaffRole::Salesperson, '9876560080', 'Sales');
        config([
            'udo.website_sales_assignee_id' => $seller->id,
            'udo.website_sales_notice' => 'Sales will call.',
            'udo.service_contact' => '+919800000020',
        ]);
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $inbound = app(InboundMessageHandler::class);
        $number = '+919876560081';
        $sales = fn () => $inbound->handle('sales-choice', $number, 'interactive', ['button_id' => 'chat:sales']);
        $name = fn () => $inbound->handle('sales-name', $number, 'text', ['text' => 'Demo Customer']);
        $gateway->failNextTransient();
        $this->assertSame('retry_chatbot', $sales());
        $this->assertSame('unknown_lead', $inbound->handle('early-name', $number, 'text', ['text' => 'Early Name']));
        $this->assertDatabaseCount('leads', 0);
        $this->assertSame('chat_sales_sent', $sales());
        $gateway->failNextTransient();
        $this->assertSame('retry_chatbot', $name());
        $lead = Lead::where('wa_number', $number)->sole();
        $notices = StaffNotification::count();
        $this->assertSame('chat_sales_captured', $name());
        $this->assertSame('duplicate_provider_id', $name());
        $this->assertSame($notices, StaffNotification::count());
        $this->assertCount(2, $gateway->sent());
        $this->assertSame('Sales will call.', $gateway->sent()[1]['payload']['body']);

        $this->assertSame('chat_welcome_queued', $inbound->handle('return-hi', $number, 'text', ['text' => 'Hi']));
        $welcome = $lead->messageLogs()->where('template_name', 'chat_welcome')->sole();
        $gateway->failNextTransient();
        app()->call([new SendWhatsAppMessageJob($welcome->id), 'handle']);
        $this->assertSame('customer_session', $welcome->fresh()->message_type);
        app()->call([new SendWhatsAppMessageJob($welcome->id), 'handle']);
        $this->assertSame(['Sales', 'Service'], array_column($gateway->sent()[2]['payload']['buttons'], 'title'));
        $this->assertSame('chat_service_requested', $inbound->handle('service-choice', $number, 'button', ['button_id' => 'chat:service']));
        $service = $lead->messageLogs()->where('template_name', 'chat_service')->sole();
        $this->assertDatabaseCount('consents', 0);
        $this->assertNotNull(app(OutboundMessageService::class)->canSendToLead($lead));
        $this->assertSame('opted_out', $inbound->handle('stop-return', $number, 'text', ['text' => 'STOP']));
        app()->call([new SendWhatsAppMessageJob($service->id), 'handle']);
        $this->assertSame('failed', $service->fresh()->status);
        $this->assertSame('ignored', $inbound->handle('hi-again', $number, 'text', ['text' => 'Hi']));
        $this->assertCount(3, $gateway->sent());
    }

    public function test_service_prompts_and_callback_confirmation_retry_by_signed_webhook_without_duplicate_notifications(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876560082', 'Service');
        config([
            'udo.whatsapp_app_secret' => 'synthetic-secret',
            'udo.chatbot.service_assignee_id' => $admin->id,
            'udo.chatbot.service_notice' => 'Service will call.',
        ]);
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        foreach (['chat:service', 'chat:service_callback', 'Demo Customer'] as $index => $input) {
            $message = [
                'id' => 'service-'.$index, 'from' => '919876560083', 'timestamp' => now()->timestamp,
                ...($index === 2 ? ['type' => 'text', 'text' => ['body' => $input]]
                    : ['type' => 'interactive', 'interactive' => ['button_reply' => ['id' => $input]]]),
            ];
            $payload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]], JSON_THROW_ON_ERROR);
            $deliver = fn () => $this->call('POST', '/api/v1/webhooks/whatsapp', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'synthetic-secret'),
            ], content: $payload);
            $gateway->failNextTransient();
            $deliver()->assertStatus(503);
            $deliver()->assertOk();
            $deliver()->assertOk();
            $this->assertCount($index + 1, $gateway->sent());
        }
        $this->assertSame('Service will call.', $gateway->sent()[2]['payload']['body']);
        $this->assertDatabaseCount('chatbot_deliveries', 3);
        $status = ['id' => $gateway->sent()[2]['provider_id'], 'status' => 'failed', 'errors' => [['code' => 131026]]];
        $payload = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [$status]]]]]]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/whatsapp', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'synthetic-secret'),
        ], content: $payload)->assertOk();
        $this->assertDatabaseHas('chatbot_deliveries', ['provider_id' => $status['id'], 'status' => 'failed', 'error_code' => '131026']);
        $this->assertDatabaseCount('pending_whatsapp_statuses', 0);
        $this->assertSame(1, StaffNotification::where('type', 'service_callback')->count());
        $this->assertDatabaseCount('consents', 0);
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_sales_reply_respects_uncertain_delivery_expiry_and_stop_between_attempts(): void
    {
        $gateway = Mockery::mock(WhatsAppGateway::class);
        $gateway->shouldReceive('sendText')->twice()->andReturn(
            WhatsAppSendResult::transientFailure('timeout', 'Unknown outcome', true),
            WhatsAppSendResult::transientFailure('429', 'Try later'),
        );
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $inbound = app(InboundMessageHandler::class);
        $sales = fn ($id, $time = null) => $inbound->handle($id, '9876560084', 'button', ['button_id' => 'chat:sales'], $time);
        $this->assertSame('ignored', $sales('expired', CarbonImmutable::now()->subDay()));
        $this->assertSame('chat_reply_outcome_unknown', $sales('ambiguous'));
        $this->assertDatabaseHas('chatbot_deliveries', ['status' => 'outcome_unknown', 'provider_id' => null]);
        $this->assertSame('duplicate_provider_id', $sales('ambiguous'));
        $this->assertSame('retry_chatbot', $sales('rate-limit'));
        $this->assertSame('opted_out', $inbound->handle('stop', '9876560084', 'text', ['text' => 'STOP']));
        $this->assertSame('suppressed', $sales('rate-limit'));
    }

    public function test_late_sales_retry_cannot_redirect_a_service_callback(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876560085', 'Sales');
        $admin = $this->staff(StaffRole::Admin, '9876560086', 'Service');
        config([
            'udo.website_sales_assignee_id' => $seller->id,
            'udo.website_sales_notice' => 'Sales will call.',
            'udo.chatbot.service_assignee_id' => $admin->id,
            'udo.chatbot.service_notice' => 'Service will call.',
        ]);
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $inbound = app(InboundMessageHandler::class);
        $sales = fn () => $inbound->handle('late-sales', '9876560087', 'button', ['button_id' => 'chat:sales']);
        $gateway->failNextTransient();
        $this->assertSame('retry_chatbot', $sales());
        $this->assertSame('chat_service_prompted', $inbound->handle('new-service', '9876560087', 'button', ['button_id' => 'chat:service_callback']));
        $this->assertSame('ignored', $sales());
        $this->assertSame('chat_service_callback_requested', $inbound->handle('service-name', '9876560087', 'text', ['text' => 'Service Customer']));
        $this->assertDatabaseHas('staff_notifications', ['type' => 'service_callback', 'user_id' => $admin->id]);
        $this->assertDatabaseCount('leads', 0);
        $this->assertCount(2, $gateway->sent());
    }

    public function test_first_time_welcome_retries_only_an_explicit_temporary_failure(): void
    {
        config(['udo.whatsapp_app_secret' => 'test-webhook-secret']);
        $gateway = new FakeWhatsAppGateway;
        $gateway->failNextTransient();
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $message = [
            'id' => 'wamid.welcome.retry',
            'from' => '919876560051',
            'type' => 'text',
            'timestamp' => now('UTC')->timestamp,
            'text' => ['body' => 'Hi'],
        ];
        $payload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]], JSON_THROW_ON_ERROR);
        $deliver = fn () => $this->call('POST', '/api/v1/webhooks/whatsapp', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'test-webhook-secret'),
        ], content: $payload);

        $deliver()->assertStatus(503);
        $this->assertSame([], $gateway->sent());
        $deliver()->assertOk();
        $deliver()->assertOk();
        $this->assertCount(1, $gateway->sent());
        $this->assertSame(['Sales', 'Service'], array_column($gateway->sent()[0]['payload']['buttons'], 'title'));
    }

    public function test_welcome_stops_retrying_after_permanent_rejection_opt_out_or_four_attempts(): void
    {
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $inbound = app(InboundMessageHandler::class);
        $greet = fn (string $id, string $number) => $inbound->handle($id, $number, 'text', ['text' => 'Hi']);

        $gateway->failNextPermanent();
        $this->assertSame('chat_welcome_failed', $greet('wamid.permanent', '9876560052'));
        $this->assertSame('duplicate_provider_id', $greet('wamid.permanent', '9876560052'));

        $gateway->failNextTransient();
        $this->assertSame('retry_welcome', $greet('wamid.after.stop', '9876560053'));
        $this->assertSame('opted_out', $inbound->handle('wamid.stop.between.retries', '9876560053', 'text', ['text' => 'STOP']));
        $this->assertSame('suppressed', $greet('wamid.after.stop', '9876560053'));

        foreach (['retry_welcome', 'retry_welcome', 'retry_welcome', 'chat_welcome_failed'] as $expected) {
            $gateway->failNextTransient();
            $this->assertSame($expected, $greet('wamid.exhausted', '9876560054'));
        }
        $this->assertSame('duplicate_provider_id', $greet('wamid.exhausted', '9876560054'));
        $this->assertSame([], $gateway->sent());
    }

    public function test_whatsapp_service_does_not_fabricate_contacts_and_supports_configured_callback(): void
    {
        config(['udo.service_contact' => null, 'udo.chatbot.service_assignee_id' => null, 'udo.chatbot.service_notice' => null]);

        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('chat_service_unconfigured', $inbound->handle('wamid.svc.unconf', '9876560021', 'interactive', ['button_id' => 'chat:service']));

        $serviceAssignee = $this->staff(StaffRole::Admin, '9876560020', 'Service Coordinator');
        config([
            'udo.service_contact' => '+919800000020',
            'udo.chatbot.service_assignee_id' => $serviceAssignee->id,
            'udo.chatbot.service_notice' => 'Mahindra Service will contact you.',
        ]);

        $gateway = Mockery::mock(WhatsAppGateway::class);
        $gateway->shouldReceive('sendReplyButtons')
            ->once()
            ->withArgs(fn (string $to, string $body, array $buttons): bool => $to === '+919876560022'
                && str_contains($body, '+919800000020')
                && ! str_contains($body, 'Reply STOP')
                && $buttons === [['id' => 'chat:service_callback', 'title' => 'Request callback']])
            ->andReturn(WhatsAppSendResult::accepted('wamid.bot.svc.1'));
        $gateway->shouldReceive('sendText')->once()
            ->with('+919876560022', 'Reply with your full name so the Mahindra Service team can call you back.')
            ->andReturn(WhatsAppSendResult::accepted('wamid.bot.svc.2'));
        $gateway->shouldReceive('sendText')->once()
            ->with('+919876560022', 'Mahindra Service will contact you.')
            ->andReturn(WhatsAppSendResult::accepted('wamid.bot.svc.3'));
        $this->app->instance(WhatsAppGateway::class, $gateway);

        $this->assertSame('chat_service_sent', $inbound->handle('wamid.svc.menu', '9876560022', 'interactive', ['button_id' => 'chat:service']));
        $this->assertSame('chat_service_prompted', $inbound->handle('wamid.svc.cb', '9876560022', 'interactive', ['button_id' => 'chat:service_callback']));
        $this->assertSame('chat_service_callback_requested', $inbound->handle('wamid.svc.name', '9876560022', 'text', ['text' => 'Mani Service']));

        $this->assertDatabaseHas('staff_notifications', [
            'user_id' => $serviceAssignee->id,
            'type' => 'service_callback',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chatbot.service_callback']);
        $this->assertDatabaseMissing('leads', ['wa_number' => '+919876560022']);
        $this->assertDatabaseCount('consents', 0);
        $this->actingAs($serviceAssignee, 'web')->get(route('notifications.index'))
            ->assertOk()->assertSee('tel:+919876560022');
    }

    public function test_unknown_whatsapp_stop_creates_suppression_and_blocks_subsequent_chatbot_messages(): void
    {
        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('opted_out', $inbound->handle('wamid.stop.unknown', '9876560031', 'text', ['text' => 'STOP']));
        $this->assertDatabaseCount('suppressions', 1);
        $this->assertSame('suppressed', $inbound->handle('wamid.hi.after.stop', '9876560031', 'text', ['text' => 'Hi']));
    }

    public function test_new_stop_reactivates_released_suppression_without_a_lead_or_enabled_chatbot(): void
    {
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $inbound = app(InboundMessageHandler::class);
        $number = '+919876560032';
        $hash = MobileNumber::hashForSuppression($number);

        $this->assertSame('opted_out', $inbound->handle('wamid.stop.old', $number, 'text', ['text' => 'STOP']));
        Suppression::where('number_hash', $hash)->update(['released_at' => now('UTC')]);
        config(['udo.chatbot.enabled' => false]);

        $this->assertSame('duplicate_provider_id', $inbound->handle('wamid.stop.old', $number, 'text', ['text' => 'STOP']));
        $this->assertFalse(Suppression::active()->where('number_hash', $hash)->exists());
        $this->assertSame('opted_out', $inbound->handle('wamid.stop.new', $number, 'text', ['text' => 'STOP']));
        $this->assertTrue(Suppression::active()->where('number_hash', $hash)->exists());
        $this->assertSame('duplicate_provider_id', $inbound->handle('wamid.stop.new', $number, 'text', ['text' => 'STOP']));
        $this->assertDatabaseCount('suppressions', 1);

        config(['udo.chatbot.enabled' => true]);
        $this->assertSame('suppressed', $inbound->handle('wamid.hi.suppressed', $number, 'text', ['text' => 'Hi']));
        $this->assertSame([], $gateway->sent());
    }

    public function test_existing_lead_chatbot_preserves_active_journey_state_and_rejects_future_timestamps(): void
    {
        Queue::fake();
        $seller = $this->staff(StaffRole::Salesperson, '9876560040', 'Journey Seller');
        $stand = AutoStand::create(['name' => 'Bot Stand', 'locality' => 'East', 'auto_count' => 12, 'active' => true]);
        ConsentText::create(['version' => 'bot-v1', 'purpose' => 'Product updates', 'controller_name' => 'CAI', 'body' => 'Synthetic consent.', 'active' => true]);

        $lead = Lead::create([
            'name' => 'Active Journey Driver',
            'wa_number' => '+919876560041',
            'source' => 'qr',
            'stand_id' => $stand->id,
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::CatalogSent,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);
        $lead->forceFill(['purchase_interest' => true])->save();
        $lead->consents()->create([
            'consent_text_id' => ConsentText::firstOrFail()->id,
            'purpose' => 'Product updates',
            'text_version' => 'bot-v1',
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subMinutes(10),
        ]);

        $inbound = app(InboundMessageHandler::class);
        config(['udo.service_contact' => '+919800000040', 'udo.whatsapp_driver' => 'cloud']);

        // Future timestamp rejected.
        $this->assertSame('ignored', $inbound->handle('wamid.future.bot', '9876560049', 'text', ['text' => 'Hi', 'provider_event' => true], CarbonImmutable::now('UTC')->addMinutes(5)));

        // Valid Hi greeting on active lead queues chat_welcome without disturbing LeadStatus::CatalogSent or purchase_interest.
        $gateway = new FakeWhatsAppGateway;
        $this->app->instance(WhatsAppGateway::class, $gateway);
        $this->assertSame('chat_welcome_queued', $inbound->handle('wamid.existing.hi', $lead->wa_number, 'text', ['text' => 'Hi', 'provider_event' => true], CarbonImmutable::now('UTC')));
        $lead->refresh();
        $this->assertSame(LeadStatus::CatalogSent, $lead->status);
        $this->assertTrue($lead->purchase_interest);
        $this->assertDatabaseHas('message_logs', ['lead_id' => $lead->id, 'template_name' => 'chat_welcome', 'message_type' => 'customer_session']);
        $log = MessageLog::where('lead_id', $lead->id)->where('template_name', 'chat_welcome')->sole();

        app()->call([new SendWhatsAppMessageJob($log->id), 'handle']);

        $this->assertSame('Welcome to Mahindra! How can we assist you today?', $gateway->sent()[0]['payload']['body']);
        $this->assertSame(['Sales', 'Service'], array_column($gateway->sent()[0]['payload']['buttons'], 'title'));

        $service = $this->staff(StaffRole::Admin, '9876560042', 'Service Coordinator');
        config([
            'udo.chatbot.service_assignee_id' => $service->id,
            'udo.chatbot.service_notice' => 'Mahindra Service will contact you.',
        ]);
        $this->assertSame('chat_service_callback_requested', $inbound->handle(
            'wamid.existing.service', $lead->wa_number, 'interactive', ['button_id' => 'chat:service_callback'], CarbonImmutable::now('UTC'),
        ));
        $callback = $lead->messageLogs()->where('template_name', 'chat_service_callback')->sole();
        app()->call([new SendWhatsAppMessageJob($callback->id), 'handle']);
        $this->assertSame('Mahindra Service will contact you.', $gateway->sent()[1]['payload']['body']);
        $this->assertDatabaseHas('staff_notifications', ['user_id' => $service->id, 'lead_id' => $lead->id, 'type' => 'service_callback']);
        $this->assertSame('chat_service_callback_requested', $inbound->handle(
            'wamid.existing.service.again', $lead->wa_number, 'interactive', ['button_id' => 'chat:service_callback'], CarbonImmutable::now('UTC'),
        ));
        $later = $lead->messageLogs()->where('template_name', 'chat_service_callback')->latest('id')->firstOrFail();
        $service->forceFill(['active' => false])->save();
        app()->call([new SendWhatsAppMessageJob($later->id), 'handle']);
        $this->assertSame('service_unavailable', $later->fresh()->error_code);
        $this->assertCount(2, $gateway->sent());
    }

    public function test_website_interactive_chatbot_shares_backend_flow_and_records_sales_and_service_requests(): void
    {
        config([
            'udo.sales_contact' => null,
            'udo.service_contact' => null,
            'udo.website_sales_assignee_id' => null,
            'udo.website_sales_notice' => null,
            'udo.chatbot.service_assignee_id' => null,
            'udo.chatbot.service_notice' => null,
        ]);

        // Returns 404 while unconfigured rather than showing fabricated contacts.
        $this->get(route('public.assistance'))->assertNotFound();

        $sales = $this->staff(StaffRole::Salesperson, '9876560050', 'Web Sales Assignee');
        $serviceAdmin = $this->staff(StaffRole::Admin, '9876560051', 'Web Service Assignee');
        config([
            'udo.sales_contact' => '+919800000050',
            'udo.service_contact' => '+919800000051',
            'udo.website_sales_assignee_id' => $sales->id,
            'udo.website_sales_notice' => 'Sales callback consent notice.',
            'udo.chatbot.service_assignee_id' => $serviceAdmin->id,
            'udo.chatbot.service_notice' => 'Service callback notice.',
        ]);

        $this->get(route('public.assistance'))
            ->assertOk()
            ->assertSee('Mahindra UDO Assistant')
            ->assertSee('Welcome to Mahindra! How can we assist you today?');

        $this->postJson(route('public.assistance.chat'), ['action' => 'select_sales'])
            ->assertOk()
            ->assertJsonPath('data.form', 'sales')
            ->assertJsonPath('data.contact.value', '+919800000050');

        $this->postJson(route('public.assistance.chat'), ['action' => 'select_service'])
            ->assertOk()
            ->assertJsonPath('data.form', 'service')
            ->assertJsonPath('data.contact.value', '+919800000051');

        $this->postJson(route('public.assistance.chat'), [
            'action' => 'submit_sales_enquiry',
            'name' => 'Web Chatbot Buyer',
            'wa_number' => '9876560052',
            'submission_key' => (string) Str::uuid(),
            'phone_contact_requested' => 1,
        ])->assertOk()->assertJsonPath('data.messages.0', 'Sales callback consent notice.');

        $salesLead = Lead::where('wa_number', '+919876560052')->sole();
        $this->assertSame('website', $salesLead->source);
        $this->assertSame($sales->id, $salesLead->salesperson_id);
        $this->assertDatabaseMissing('consents', ['lead_id' => $salesLead->id]);

        $callback = [
            'action' => 'submit_service_callback',
            'name' => 'Service Caller',
            'wa_number' => '9876560053',
            'submission_key' => (string) Str::uuid(),
            'phone_contact_requested' => 1,
        ];
        $this->postJson(route('public.assistance.chat'), [...$callback, 'wa_number' => '123'])
            ->assertUnprocessable()->assertJsonValidationErrors('wa_number');
        $this->postJson(route('public.assistance.chat'), $callback)->assertOk()
            ->assertJsonPath('data.messages.0', 'Service callback notice.');
        $this->postJson(route('public.assistance.chat'), $callback)->assertOk();

        $notification = StaffNotification::where('user_id', $serviceAdmin->id)->where('type', 'service_callback')->sole();
        $this->assertNull($notification->lead_id);
        $this->assertNotSame('+919876560053', $notification->getRawOriginal('callback_phone'));
        $this->assertArrayNotHasKey('callback_phone', $notification->toArray());
        $this->assertDatabaseHas('audit_logs', ['action' => 'chatbot.service_callback']);
        $this->assertDatabaseMissing('leads', ['wa_number' => '+919876560053']);
        $this->assertDatabaseCount('consents', 0);
        $this->actingAs($serviceAdmin, 'web')->get(route('notifications.index'))
            ->assertOk()->assertSee('tel:+919876560053');
        $otherAdmin = $this->staff(StaffRole::Admin, '9876560055', 'Unassigned Admin');
        $this->actingAs($otherAdmin, 'web')->get(route('notifications.index'))
            ->assertOk()->assertDontSee('+919876560053');
    }

    public function test_assigned_salesperson_can_retrieve_service_callback_number_on_mobile(): void
    {
        $assignee = $this->staff(StaffRole::Salesperson, '9876560060', 'Service Assignee');
        $other = $this->staff(StaffRole::Salesperson, '9876560061', 'Other Salesperson');
        config([
            'udo.chatbot.service_assignee_id' => $assignee->id,
            'udo.chatbot.service_notice' => 'Synthetic callback notice.',
        ]);
        $this->postJson(route('public.assistance.chat'), [
            'action' => 'submit_service_callback',
            'name' => 'Synthetic Caller',
            'wa_number' => '9876560062',
            'submission_key' => (string) Str::uuid(),
            'phone_contact_requested' => 1,
        ])->assertOk();
        $url = '/api/v1/notifications';
        $this->getJson($url)->assertUnauthorized();
        Sanctum::actingAs($assignee);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.callback_phone', '+919876560062');
        Sanctum::actingAs($other);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data')->assertDontSee('+919876560062');
    }

    public function test_website_chatbot_only_offers_reachable_destinations(): void
    {
        config([
            'udo.sales_contact' => '+919800000057',
            'udo.service_contact' => null,
            'udo.website_sales_assignee_id' => null,
            'udo.chatbot.service_assignee_id' => null,
        ]);
        $route = route('public.assistance.chat');
        $this->postJson($route, ['action' => 'select_sales'])->assertOk()
            ->assertJsonPath('data.options', [['id' => 'welcome', 'label' => 'Main menu']]);
        $this->postJson($route, ['action' => 'select_service'])->assertNotFound();

        config(['udo.sales_contact' => null, 'udo.service_contact' => '+919800000058']);
        $this->postJson($route, ['action' => 'select_service'])->assertOk()
            ->assertJsonPath('data.options', [['id' => 'welcome', 'label' => 'Main menu']]);
        $this->postJson($route, ['action' => 'select_sales'])->assertNotFound();
    }

    public function test_website_service_callback_rejects_staff_who_cannot_sign_in(): void
    {
        $showroomStaff = $this->staff(StaffRole::ShowroomStaff, '9876560063', 'Disabled showroom role');
        config([
            'udo.showroom_staff_enabled' => false,
            'udo.sales_contact' => '+919800000057',
            'udo.service_contact' => null,
            'udo.chatbot.service_assignee_id' => $showroomStaff->id,
            'udo.chatbot.service_notice' => 'Synthetic callback notice.',
        ]);
        $route = route('public.assistance.chat');
        $this->postJson($route, ['action' => 'welcome'])->assertOk()
            ->assertJsonPath('data.options', [['id' => 'sales', 'label' => 'Sales']]);
        $this->postJson($route, [
            'action' => 'submit_service_callback',
            'name' => 'Synthetic Caller',
            'wa_number' => '9876560064',
            'submission_key' => (string) Str::uuid(),
            'phone_contact_requested' => true,
        ])->assertStatus(503);
        $this->assertDatabaseMissing('staff_notifications', ['user_id' => $showroomStaff->id, 'type' => 'service_callback']);
    }

    private function staff(StaffRole $role, string $number, string $name): User
    {
        return User::create([
            'name' => $name,
            'mobile' => '+91'.$number,
            'role' => $role,
            'active' => true,
        ]);
    }
}
