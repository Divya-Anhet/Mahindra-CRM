<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Services\WhatsApp\CloudWhatsAppGateway;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class CloudWhatsAppGatewayTest extends TestCase
{
    private const GRAPH_URL = 'https://graph.facebook.com/v24.0/123456';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_phone_number_id' => '123456',
            'udo.whatsapp_access_token' => 'synthetic-test-token',
        ]);

        Http::preventStrayRequests();
    }

    public function test_sends_approved_template_with_positional_body_and_quick_replies(): void
    {
        Http::fake([self::GRAPH_URL.'/messages' => Http::response(['messages' => [['id' => 'wamid.first-contact']]])]);

        $gateway = app(WhatsAppGateway::class);
        $this->assertInstanceOf(CloudWhatsAppGateway::class, $gateway);
        $result = $gateway->sendTemplate('+919876543001', 'udo_welcome', 'en', [
            'driver_name' => 'Test Driver',
            'stand_name' => 'Test Stand',
        ], quickReplies: ['model_select:UDO']);

        $this->assertSame('wamid.first-contact', $result->providerId);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === self::GRAPH_URL.'/messages'
                && $request->hasHeader('Authorization', 'Bearer synthetic-test-token')
                && $request['to'] === '919876543001'
                && $request['type'] === 'template'
                && $request['template']['language'] === ['code' => 'en']
                && $request['template']['components'] === [
                    [
                        'type' => 'body',
                        'parameters' => [
                            ['type' => 'text', 'text' => 'Test Driver'],
                            ['type' => 'text', 'text' => 'Test Stand'],
                        ],
                    ],
                    [
                        'type' => 'button',
                        'sub_type' => 'quick_reply',
                        'index' => '0',
                        'parameters' => [['type' => 'payload', 'payload' => 'model_select:UDO']],
                    ],
                ];
        });
    }

    public function test_uploads_private_pdf_and_uses_its_meta_id_in_template_and_session(): void
    {
        Storage::fake('local')->put('catalog/udo.pdf', "%PDF-1.4\n");
        Http::fake([
            self::GRAPH_URL.'/media' => function (Request $request) {
                $this->assertStringContainsString('filename="UDO.pdf"', $request->body());
                $this->assertStringContainsString('application/pdf', $request->body());

                return Http::response(['id' => 'meta-media-id']);
            },
            self::GRAPH_URL.'/messages' => Http::response(['messages' => [['id' => 'wamid.catalog']]]),
        ]);
        $gateway = app(WhatsAppGateway::class);

        $template = $gateway->sendTemplate('+919876543001', 'udo_catalog_pdf', 'en', media: [
            'file_type' => 'pdf',
            'disk' => 'local',
            'storage_key' => 'catalog/udo.pdf',
            'filename' => 'UDO.pdf',
        ]);
        $session = $gateway->sendDocument('+919876543001', 'local', 'catalog/udo.pdf', 'UDO.pdf');

        $this->assertTrue($template->accepted);
        $this->assertTrue($session->accepted);
        $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0]);
        $this->assertCount(3, $requests);
        $this->assertSame(self::GRAPH_URL.'/media', $requests[0]->url());
        $this->assertSame([
            'type' => 'header',
            'parameters' => [['type' => 'document', 'document' => ['id' => 'meta-media-id', 'filename' => 'UDO.pdf']]],
        ], $requests[1]['template']['components'][0]);
        $this->assertSame(['id' => 'meta-media-id', 'filename' => 'UDO.pdf'], $requests[2]['document']);
    }

    public function test_only_the_preparatory_upload_is_safe_to_retry_after_a_server_error(): void
    {
        Storage::fake('local')->put('catalog/udo.pdf', "%PDF-1.4\n");
        Http::fake([
            self::GRAPH_URL.'/media' => Http::sequence()->push([], 503)->push(['id' => 'media-id']),
            self::GRAPH_URL.'/messages' => Http::response([], 503),
        ]);
        $gateway = app(WhatsAppGateway::class);
        $send = fn () => $gateway->sendDocument('+919876543001', 'local', 'catalog/udo.pdf', 'UDO.pdf');
        $upload = $send();
        $this->assertTrue($upload->isTransientFailure());
        $this->assertFalse($upload->outcomeUncertain);
        $this->assertSame('media_upload_unconfirmed', $upload->errorCode);
        $this->assertTrue($send()->outcomeUncertain);
        Http::assertSentCount(3);
    }

    public function test_sends_session_buttons_and_lists_with_stable_reply_ids(): void
    {
        Http::fake([self::GRAPH_URL.'/messages' => Http::response(['messages' => [['id' => 'wamid.reply']]])]);
        $gateway = app(WhatsAppGateway::class);

        $this->assertTrue($gateway->sendReplyButtons('+919876543001', 'Book a test drive?', [
            ['id' => 'test_drive_yes', 'title' => 'Yes'],
            ['id' => 'test_drive_no', 'title' => 'No'],
        ])->accepted);
        $this->assertTrue($gateway->sendInteractiveList('+919876543001', 'Select a model', 'Models', [
            ['title' => 'Mahindra', 'rows' => [['id' => 'model_select:UDO', 'title' => 'Mahindra UDO']]],
        ])->accepted);

        Http::assertSent(fn (Request $request): bool => data_get($request->data(), 'interactive.action.buttons.0.reply.id') === 'test_drive_yes');
        Http::assertSent(fn (Request $request): bool => data_get($request->data(), 'interactive.action.sections.0.rows.0.id') === 'model_select:UDO');
    }

    public function test_sends_faq_text_as_a_session_message(): void
    {
        Http::fake([self::GRAPH_URL.'/messages' => Http::response(['messages' => [['id' => 'wamid.faq']]])]);

        $result = app(WhatsAppGateway::class)->sendText('+919876543001', 'Approved FAQ answer');

        $this->assertSame('wamid.faq', $result->providerId);
        Http::assertSent(fn (Request $request): bool => $request['type'] === 'text'
            && $request['text']['body'] === 'Approved FAQ answer');
    }

    public function test_classifies_provider_errors_without_persisting_raw_provider_details(): void
    {
        Http::fake([
            self::GRAPH_URL.'/messages' => Http::sequence()
                ->push(['error' => ['code' => 130429, 'message' => 'private provider detail']], 400)
                ->push(['error' => ['code' => 132001, 'message' => 'private provider detail']], 400)
                ->push(['messages' => []], 200),
        ]);
        $gateway = app(WhatsAppGateway::class);

        $retry = $gateway->sendTemplate('+919876543001', 'udo_test', 'en');
        $rejected = $gateway->sendTemplate('+919876543001', 'udo_test', 'en');
        $missingReceipt = $gateway->sendTemplate('+919876543001', 'udo_test', 'en');

        $this->assertTrue($retry->isTransientFailure());
        $this->assertSame('130429', $retry->errorCode);
        $this->assertFalse($rejected->isTransientFailure());
        $this->assertSame('132001', $rejected->errorCode);
        $this->assertStringNotContainsString('private provider detail', $rejected->errorMessage);
        $this->assertSame('cloud_receipt_missing', $missingReceipt->errorCode);
    }
}
