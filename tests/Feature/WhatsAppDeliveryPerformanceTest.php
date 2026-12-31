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
use App\Models\User;
use App\Models\VehicleModel;
use App\Services\LeadCaptureService;
use App\Services\LeadDataRights;
use App\Services\OutboundMessageService;
use App\Services\QrTokenService;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\CloudWhatsAppGateway;
use App\Services\WhatsApp\DeliveryStatuses;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WhatsAppDeliveryPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(StaffRole $role, string $mobile): User
    {
        return User::create([
            'name' => 'Perf '.$role->value,
            'mobile' => $mobile,
            'password' => 'Passw0rd!9',
            'role' => $role,
            'active' => true,
        ]);
    }

    private function configureCloudAndTemplates(User $admin): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002',
            'udo.whatsapp_graph_version' => 'v25.0',
            'udo.whatsapp_access_token' => 'test-token',
            'udo.whatsapp_template_approval_ttl_minutes' => 30,
            'udo.whatsapp_media_cache_ttl_minutes' => 28800,
        ]);
        app()->forgetInstance(WhatsAppGateway::class);

        AppSetting::singleton()->update([
            'template_map' => [
                TemplateRegistry::FIRST_CONTACT => ['name' => 'udo_first_contact', 'language' => 'en_US'],
                TemplateRegistry::CATALOG_PDF => ['name' => 'udo_catalog_pdf', 'language' => 'en_US'],
                TemplateRegistry::PURCHASE_INTEREST => ['name' => 'udo_purchase_interest', 'language' => 'en_US'],
                TemplateRegistry::TEST_DRIVE_QUESTION => ['name' => 'udo_test_drive_question', 'language' => 'en_US'],
            ],
            'updated_by' => $admin->id,
        ]);
    }

    public function test_positive_template_approval_cache_stays_warm_30_minutes_and_dispatches_qr_welcome_immediately(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919333300101');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919333300102');
        $stand = AutoStand::create(['name' => 'Central Stand', 'locality' => 'Central', 'auto_count' => 10, 'active' => true]);
        $this->configureCloudAndTemplates($admin);
        ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);

        Http::preventStrayRequests();
        $approvalFetches = 0;
        Http::fake([
            'https://graph.facebook.com/v25.0/10001/message_templates*' => function () use (&$approvalFetches) {
                $approvalFetches++;

                return Http::response([
                    'data' => [['name' => 'udo_first_contact', 'language' => 'en_US', 'status' => 'APPROVED', 'components' => []]],
                ]);
            },
            'https://graph.facebook.com/v25.0/10002/messages' => Http::response(['messages' => [['id' => 'wamid.fast-welcome-1']]]),
        ]);

        $registry = app(TemplateRegistry::class);
        $this->assertTrue($registry->templateApproved(['name' => 'udo_first_contact', 'language' => 'en_US'], checkOnCacheMiss: true));
        $this->assertSame(1, $approvalFetches);

        // Travel 15 minutes forward (beyond legacy 2-minute TTL, inside new 30-minute positive TTL).
        $this->travel(15)->minutes();
        Queue::fake([SendWhatsAppMessageJob::class]);
        config(['udo.whatsapp_queues.interactive' => 'whatsapp-interactive', 'udo.whatsapp_queues.bulk' => 'whatsapp-bulk']);

        $qr = app(QrTokenService::class)->issueGeneral($seller);
        $capture = app(LeadCaptureService::class)->captureFromQr($qr['token'], [
            'name' => 'Fast Driver',
            'wa_number' => '9876543210',
            'language' => 'en',
            'stand_id' => $stand->id,
            'consent' => true,
            'submission_key' => (string) Str::uuid(),
        ]);

        $this->assertSame('created', $capture['outcome']);
        $this->assertSame(1, $approvalFetches, 'Warm 30-minute cache must not re-query Meta on QR submit.');
        Queue::assertPushed(SendWhatsAppMessageJob::class, function (SendWhatsAppMessageJob $job): bool {
            return $job->queue === 'whatsapp-interactive' && ! $job->isBulkCampaign;
        });

        $log = $capture['lead']->messageLogs()->sole();
        $this->assertIsInt(data_get($log->payload_redacted, 'timing.queued_at_ms'));
    }

    public function test_bulk_jobs_route_to_bulk_queue_while_interactive_jobs_route_to_interactive_queue(): void
    {
        config([
            'udo.whatsapp_queues.interactive' => null,
            'udo.whatsapp_queues.bulk' => null,
        ]);
        $this->assertNull((new SendWhatsAppMessageJob(100, isBulkCampaign: false))->queue);
        $this->assertNull((new SendWhatsAppMessageJob(100, isBulkCampaign: true))->queue);

        config([
            'udo.whatsapp_queues.interactive' => 'whatsapp-interactive',
            'udo.whatsapp_queues.bulk' => 'whatsapp-bulk',
        ]);

        $interactiveJob = new SendWhatsAppMessageJob(101, isBulkCampaign: false);
        $bulkJob = new SendWhatsAppMessageJob(102, isBulkCampaign: true);

        $this->assertSame('whatsapp-interactive', $interactiveJob->queue);
        $this->assertSame('whatsapp-bulk', $bulkJob->queue);
    }

    public function test_bare_meta_code_100_does_not_evict_healthy_media_cache_or_double_send(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('catalogs/udo.pdf', '%PDF-1.4 healthy pdf');
        $admin = $this->createStaff(StaffRole::Admin, '+919333300251');
        $this->configureCloudAndTemplates($admin);

        Http::preventStrayRequests();
        $uploads = 0;
        $sends = 0;
        Http::fake([
            'https://graph.facebook.com/v25.0/10002/media' => function () use (&$uploads) {
                $uploads++;

                return Http::response(['id' => 'healthy-media-id']);
            },
            'https://graph.facebook.com/v25.0/10002/messages' => function () use (&$sends) {
                $sends++;
                if ($sends === 2) {
                    return Http::response(['error' => ['code' => 100, 'message' => 'Invalid parameter']], 400);
                }

                return Http::response(['messages' => [['id' => 'wamid.ok-'.$sends]]]);
            },
        ]);

        $gateway = app(CloudWhatsAppGateway::class);
        $this->assertTrue($gateway->sendDocument('+919876543221', 'local', 'catalogs/udo.pdf', 'UDO.pdf')->accepted);
        $fail = $gateway->sendDocument('+919876543222', 'local', 'catalogs/udo.pdf', 'UDO.pdf');
        $this->assertFalse($fail->accepted);
        $this->assertSame('100', $fail->errorCode);
        $this->assertSame(1, $uploads, 'Code 100 must not evict cached media or trigger re-upload.');
        $this->assertSame(2, $sends, 'Code 100 must not trigger a duplicate send.');
    }

    public function test_send_job_expired_media_reupload_rechecks_revocation_and_retries_transient_reupload(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('catalogs/udo.pdf', '%PDF-1.4 catalog');
        $admin = $this->createStaff(StaffRole::Admin, '+919333300261');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919333300262');
        $this->configureCloudAndTemplates($admin);

        $model = VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true, 'sort_order' => 1]);
        $asset = CatalogAsset::create([
            'model_id' => $model->id, 'language' => 'en', 'file_type' => 'pdf', 'version' => 1,
            'storage_key' => 'catalogs/udo.pdf', 'original_name' => 'UDO.pdf', 'mime' => 'application/pdf',
            'size' => 16, 'approved' => true, 'approved_by' => $admin->id, 'approved_at' => now(),
        ]);
        $text = ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);
        $makeLead = function (string $mobile) use ($seller, $text): Lead {
            $lead = Lead::create([
                'name' => 'Cat Driver', 'wa_number' => $mobile, 'language' => 'en', 'source' => 'general_qr',
                'salesperson_id' => $seller->id, 'status' => LeadStatus::ModelSelected,
                'submission_key' => (string) Str::uuid(), 'last_activity_at' => now(),
            ]);
            Consent::create([
                'lead_id' => $lead->id, 'consent_text_id' => $text->id, 'purpose' => 'WhatsApp updates',
                'text_version' => 'v1', 'channel' => 'qr_form', 'granted_at' => now(),
            ]);
            $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'status' => 'delivered', 'payload_redacted' => [], 'sent_at' => now()]);

            return $lead;
        };

        $mode = 'seed';
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v25.0/10002/media' => function () use (&$mode, $asset) {
                if ($mode === 'transient_reupload') {
                    return Http::response([], 503);
                }
                if ($mode === 'revoke_during_reupload') {
                    DB::transaction(fn () => CatalogAsset::lockForUpdate()->findOrFail($asset->id)->update(['approved' => false]));

                    return Http::response(['id' => 'media-revoked']);
                }

                return Http::response(['id' => 'media-seeded']);
            },
            'https://graph.facebook.com/v25.0/10002/messages' => function ($request) use (&$mode) {
                if ($mode !== 'seed' && data_get($request->data(), 'document.id') === 'media-seeded') {
                    return Http::response(['error' => ['code' => 131053]], 400);
                }

                return Http::response(['messages' => [['id' => 'wamid.cat-'.Str::random(6)]]]);
            },
        ]);

        Queue::fake([SendWhatsAppMessageJob::class]);
        $outbound = app(OutboundMessageService::class);

        $l1 = $makeLead('+919876543231');
        $log1 = $outbound->queueCatalog($l1, $model, 'cat-seed');
        app()->call([(new SendWhatsAppMessageJob($log1->id))->withFakeQueueInteractions(), 'handle']);
        $this->assertSame('sent', $log1->fresh()->status);

        $mode = 'transient_reupload';
        $l2 = $makeLead('+919876543232');
        $log2 = $outbound->queueCatalog($l2, $model, 'cat-transient');
        app()->call([(new SendWhatsAppMessageJob($log2->id))->withFakeQueueInteractions(), 'handle']);
        $this->assertSame('queued', $log2->fresh()->status);
        $this->assertSame('media_upload_unconfirmed', $log2->fresh()->error_code);

        $mode = 'seed';
        $l3 = $makeLead('+919876543233');
        $log3 = $outbound->queueCatalog($l3, $model, 'cat-reseed');
        app()->call([(new SendWhatsAppMessageJob($log3->id))->withFakeQueueInteractions(), 'handle']);

        $mode = 'revoke_during_reupload';
        $l4 = $makeLead('+919876543234');
        $log4 = $outbound->queueCatalog($l4, $model, 'cat-revoke');
        app()->call([(new SendWhatsAppMessageJob($log4->id))->withFakeQueueInteractions(), 'handle']);
        $this->assertSame('failed', $log4->fresh()->status);
        $this->assertSame('asset_unapproved', $log4->fresh()->error_code);
    }

    public function test_admin_sync_invalidates_warm_30_minute_template_approval_cache(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919333300271');
        $this->configureCloudAndTemplates($admin);
        $status = 'APPROVED';
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v25.0/10001/message_templates*' => function () use (&$status) {
                return Http::response([
                    'data' => [['id' => 'tpl-1', 'name' => 'udo_first_contact', 'language' => 'en_US', 'status' => $status, 'category' => 'UTILITY', 'components' => []]],
                ]);
            },
        ]);

        $registry = app(TemplateRegistry::class);
        $this->assertTrue($registry->templateApproved(['name' => 'udo_first_contact', 'language' => 'en_US'], checkOnCacheMiss: true));

        $status = 'PAUSED';
        $this->actingAs($admin)->post(route('admin.settings.message-templates.sync'))->assertRedirect();
        $this->assertFalse($registry->templateApproved(['name' => 'udo_first_contact', 'language' => 'en_US'], checkOnCacheMiss: true));
    }

    public function test_cloud_gateway_caches_media_id_across_customers_and_self_heals_expired_media(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('catalogs/udo.pdf', '%PDF-1.4 fake catalog content');

        $admin = $this->createStaff(StaffRole::Admin, '+919333300201');
        $this->configureCloudAndTemplates($admin);

        Http::preventStrayRequests();
        $uploads = 0;
        $sends = 0;
        $expireNextCachedSend = false;
        Http::fake([
            'https://graph.facebook.com/v25.0/10002/media' => function () use (&$uploads) {
                $uploads++;

                return Http::response(['id' => 'media-id-'.$uploads]);
            },
            'https://graph.facebook.com/v25.0/10002/messages' => function ($request) use (&$sends, &$expireNextCachedSend) {
                $sends++;
                if ($expireNextCachedSend && data_get($request->data(), 'document.id') === 'media-id-1') {
                    $expireNextCachedSend = false;

                    return Http::response(['error' => ['code' => 131053, 'message' => 'Media expired']], 400);
                }

                return Http::response(['messages' => [['id' => 'wamid.doc-'.$sends]]]);
            },
        ]);

        $gateway = app(CloudWhatsAppGateway::class);
        $authCalls = 0;
        $authorize = function () use (&$authCalls) {
            $authCalls++;

            return null;
        };

        // 1. First customer: uploads once and caches media-id-1.
        $r1 = $gateway->sendDocument('+919876543211', 'local', 'catalogs/udo.pdf', 'Mahindra-UDO.pdf', 'Mahindra UDO', $authorize);
        $this->assertTrue($r1->accepted);
        $this->assertSame(1, $uploads);
        $this->assertSame(1, $authCalls);

        // 2. Second customer: hits cached media-id-1 (0 extra uploads!), still executes authorizeDispatch!
        $r2 = $gateway->sendDocument('+919876543212', 'local', 'catalogs/udo.pdf', 'Mahindra-UDO.pdf', 'Mahindra UDO', $authorize);
        $this->assertTrue($r2->accepted);
        $this->assertSame(1, $uploads, 'Second PDF send must reuse cached Meta media ID.');
        $this->assertSame(2, $authCalls, 'authorizeDispatch must always run even on cached media.');

        // 3. Third customer with expired Meta media error (131053): evicts cache, re-uploads media-id-2, succeeds!
        $expireNextCachedSend = true;
        $r3 = $gateway->sendDocument('+919876543213', 'local', 'catalogs/udo.pdf', 'Mahindra-UDO.pdf', 'Mahindra UDO', $authorize);
        $this->assertTrue($r3->accepted);
        $this->assertSame(2, $uploads, 'Expired cached media must self-heal via single re-upload.');
        $this->assertSame(4, $authCalls, 'authorizeDispatch must re-run after expired-media re-upload.');
    }

    public function test_sanitized_millisecond_timing_metrics_are_recorded_through_delivery_and_contain_no_pii(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919333300301');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919333300302');
        $stand = AutoStand::create(['name' => 'Timing Stand', 'locality' => 'North', 'auto_count' => 8, 'active' => true]);
        ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);
        AppSetting::singleton()->update([
            'template_map' => [
                TemplateRegistry::FIRST_CONTACT => ['name' => 'udo_first_contact', 'language' => 'en_US'],
            ],
            'updated_by' => $admin->id,
        ]);

        $qr = app(QrTokenService::class)->issueGeneral($seller);
        $capture = app(LeadCaptureService::class)->captureFromQr($qr['token'], [
            'name' => 'Timing Driver',
            'wa_number' => '9876543299',
            'language' => 'en',
            'stand_id' => $stand->id,
            'consent' => true,
            'submission_key' => (string) Str::uuid(),
        ]);

        $log = $capture['lead']->messageLogs()->where('direction', 'out')->sole();
        $this->assertSame('sent', $log->status);
        $timing = data_get($log->payload_redacted, 'timing');
        $this->assertIsArray($timing);
        $this->assertIsInt($timing['queued_at_ms']);
        $this->assertIsInt($timing['worker_started_at_ms']);
        $this->assertIsInt($timing['meta_request_at_ms']);
        $this->assertIsInt($timing['meta_completed_at_ms']);
        $this->assertLessThan(1000, $timing['queue_wait_ms']);
        $this->assertLessThan(1000, $timing['app_total_ms']);

        $deliveredTs = CarbonImmutable::now('UTC')->timestamp;
        app(DeliveryStatuses::class)->record([
            'id' => $log->provider_id,
            'status' => 'delivered',
            'timestamp' => $deliveredTs,
        ]);

        $fresh = $log->fresh();
        $this->assertSame('delivered', $fresh->status);
        $this->assertSame($deliveredTs * 1000, data_get($fresh->payload_redacted, 'timing.delivered_at_ms'));
        $this->assertStringNotContainsString('9876543299', json_encode($fresh->payload_redacted));

        app(LeadDataRights::class)->anonymize($capture['lead']->fresh(), $admin);
        app(DeliveryStatuses::class)->record([
            'id' => $log->provider_id,
            'status' => 'read',
            'timestamp' => $deliveredTs + 5,
        ]);
        $this->assertSame([], $log->fresh()->payload_redacted);
    }

    public function test_resume_approved_first_contacts_skips_leads_without_active_consent(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919333300401');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919333300402');
        $this->configureCloudAndTemplates($admin);
        $qr = app(QrTokenService::class)->issueGeneral($seller);

        // Old QR lead with withdrawn consent must NOT trigger per-minute Meta API approval polling.
        $lead = Lead::create([
            'name' => 'No Consent Lead',
            'wa_number' => '+919876543288',
            'language' => 'en',
            'source' => 'general_qr',
            'salesperson_id' => $seller->id,
            'qr_code_id' => $qr['qr_code']->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now(),
        ]);
        $text = ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);
        Consent::create([
            'lead_id' => $lead->id, 'consent_text_id' => $text->id, 'purpose' => 'WhatsApp updates',
            'text_version' => 'v1', 'channel' => 'qr_form', 'granted_at' => now()->subDay(), 'withdrawn_at' => now(),
        ]);

        Http::preventStrayRequests();
        Http::fake();

        app(OutboundMessageService::class)->resumeApprovedFirstContacts();
        Http::assertNothingSent();
    }

    public function test_burst_qr_dispatch_records_sub_second_application_timing_without_duplicates(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919333300501');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919333300502');
        $stand = AutoStand::create(['name' => 'Burst Stand', 'locality' => 'East', 'auto_count' => 25, 'active' => true]);
        ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);
        AppSetting::singleton()->update([
            'template_map' => [
                TemplateRegistry::FIRST_CONTACT => ['name' => 'udo_first_contact', 'language' => 'en_US'],
            ],
            'updated_by' => $admin->id,
        ]);

        $qr = app(QrTokenService::class)->issueGeneral($seller);
        $capture = app(LeadCaptureService::class);

        for ($i = 0; $i < 20; $i++) {
            $mobile = '98765001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $res = $capture->captureFromQr($qr['token'], [
                'name' => 'Burst Driver '.$i,
                'wa_number' => $mobile,
                'language' => 'en',
                'stand_id' => $stand->id,
                'consent' => true,
                'submission_key' => (string) Str::uuid(),
            ]);
            $this->assertSame('created', $res['outcome']);
        }

        $logs = MessageLog::where('direction', 'out')->where('status', 'sent')->get();
        $this->assertCount(20, $logs);
        foreach ($logs as $log) {
            $this->assertLessThan(1000, data_get($log->payload_redacted, 'timing.app_total_ms'));
        }
    }

    public function test_priority_database_queue_preempts_bulk_campaigns_and_preserves_default_jobs(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919333300601');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919333300602');
        $text = ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);
        AppSetting::singleton()->update([
            'template_map' => [
                TemplateRegistry::FIRST_CONTACT => ['name' => 'udo_first_contact', 'language' => 'en_US'],
                'bulk_campaign' => ['name' => 'udo_bulk_promo', 'language' => 'en_US'],
            ],
            'updated_by' => $admin->id,
        ]);

        config([
            'queue.default' => 'database',
            'udo.whatsapp_queues.interactive' => 'whatsapp-interactive',
            'udo.whatsapp_queues.bulk' => 'whatsapp-bulk',
            'udo.whatsapp_bulk.enabled' => true,
            'udo.whatsapp_bulk.consent_purposes' => ['WhatsApp updates'],
        ]);
        DB::table('jobs')->delete();

        $makeLog = function (string $mobile, bool $isBulk) use ($seller, $text): MessageLog {
            $lead = Lead::create([
                'name' => ($isBulk ? 'Bulk ' : 'Interactive ').$mobile,
                'wa_number' => $mobile,
                'language' => 'en',
                'source' => 'general_qr',
                'salesperson_id' => $seller->id,
                'status' => LeadStatus::New,
                'submission_key' => (string) Str::uuid(),
                'last_activity_at' => now(),
            ]);
            Consent::create([
                'lead_id' => $lead->id, 'consent_text_id' => $text->id, 'purpose' => 'WhatsApp updates',
                'text_version' => 'v1', 'channel' => 'qr_form', 'granted_at' => now(),
            ]);

            return MessageLog::create([
                'lead_id' => $lead->id,
                'direction' => 'out',
                'template_name' => $isBulk ? 'udo_bulk_promo' : 'udo_first_contact',
                'message_type' => 'template',
                'status' => 'queued',
                'transition_key' => ($isBulk ? 'bulk:' : 'lead_captured:').$lead->id,
                'payload_redacted' => [
                    'logical_template' => $isBulk ? 'bulk_campaign' : TemplateRegistry::FIRST_CONTACT,
                    'language' => 'en_US',
                    'placeholders' => $isBulk ? [] : ['driver_name' => $lead->name, 'stand_name' => 'CAI Mahindra'],
                ],
            ]);
        };

        // Enqueue 5 bulk jobs FIRST, then 1 default-queue job, then 1 interactive WhatsApp job LAST.
        $bulkLogs = [];
        for ($i = 0; $i < 5; $i++) {
            $log = $makeLog('+91987650100'.$i, true);
            $bulkLogs[] = $log;
            SendWhatsAppMessageJob::dispatch($log->id, isBulkCampaign: true);
        }
        Cache::forget('qa-priority-default-ran');
        dispatch(function (): void {
            Cache::put('qa-priority-default-ran', true, 60);
        })->onQueue('default');
        $interactiveLog = $makeLog('+919876501099', false);
        SendWhatsAppMessageJob::dispatch($interactiveLog->id, isBulkCampaign: false);

        $this->assertSame(5, DB::table('jobs')->where('queue', 'whatsapp-bulk')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'whatsapp-interactive')->count());

        $worker = app('queue.worker');
        $options = new WorkerOptions('test', 0, 128, 60, 0.2, 3);
        $queues = 'whatsapp-interactive,default,whatsapp-bulk';

        // Pop #1 MUST execute interactive WhatsApp message ahead of all 5 queued bulk jobs!
        $worker->runNextJob('database', $queues, $options);
        $this->assertSame('sent', $interactiveLog->fresh()->status);
        $this->assertFalse((bool) Cache::get('qa-priority-default-ran', false));
        $this->assertSame('queued', $bulkLogs[0]->fresh()->status);

        // Pop #2 MUST execute default-queue job ahead of bulk jobs!
        $worker->runNextJob('database', $queues, $options);
        $this->assertTrue((bool) Cache::get('qa-priority-default-ran', false));
        $this->assertSame('queued', $bulkLogs[0]->fresh()->status);

        // Pops #3..#7 drain all 5 bulk jobs cleanly in order.
        for ($i = 0; $i < 5; $i++) {
            $worker->runNextJob('database', $queues, $options);
            $this->assertSame('sent', $bulkLogs[$i]->fresh()->status);
        }
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_provider_rejection_132015_invalidates_warm_30_minute_approval_cache_and_marks_pending(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919333300701');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919333300702');
        $this->configureCloudAndTemplates($admin);

        $text = ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);
        $lead = Lead::create([
            'name' => 'Paused Tpl Driver', 'wa_number' => '+919876543277', 'language' => 'en',
            'source' => 'general_qr', 'salesperson_id' => $seller->id, 'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(), 'last_activity_at' => now(),
        ]);
        Consent::create([
            'lead_id' => $lead->id, 'consent_text_id' => $text->id, 'purpose' => 'WhatsApp updates',
            'text_version' => 'v1', 'channel' => 'qr_form', 'granted_at' => now(),
        ]);

        $metaStatus = 'APPROVED';
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v25.0/10001/message_templates*' => function () use (&$metaStatus) {
                return Http::response([
                    'data' => [['name' => 'udo_first_contact', 'language' => 'en_US', 'status' => $metaStatus, 'components' => []]],
                ]);
            },
            'https://graph.facebook.com/v25.0/10002/messages' => Http::response(['error' => ['code' => 132015, 'message' => 'Template paused']], 400),
        ]);

        $registry = app(TemplateRegistry::class);
        $this->assertTrue($registry->templateApproved(['name' => 'udo_first_contact', 'language' => 'en_US'], checkOnCacheMiss: true));

        // Meta pauses the template while our 30-min cache is still warm -> SendWhatsAppMessageJob catches 132015,
        // refreshes approval live, evicts warm positive cache, and transitions cleanly to APPROVAL_PENDING.
        $metaStatus = 'PAUSED';
        $log = MessageLog::create([
            'lead_id' => $lead->id, 'direction' => 'out', 'template_name' => 'udo_first_contact',
            'message_type' => 'template', 'status' => 'queued', 'transition_key' => 'lead_captured:'.$lead->id,
            'payload_redacted' => [
                'logical_template' => TemplateRegistry::FIRST_CONTACT,
                'language' => 'en_US',
                'placeholders' => ['driver_name' => 'Paused Tpl Driver', 'stand_name' => 'CAI Mahindra'],
            ],
        ]);
        app()->call([(new SendWhatsAppMessageJob($log->id))->withFakeQueueInteractions(), 'handle']);

        $this->assertSame('queued', $log->fresh()->status);
        $this->assertSame(TemplateRegistry::APPROVAL_PENDING, $log->fresh()->error_code);
        $this->assertFalse($registry->templateApproved(['name' => 'udo_first_contact', 'language' => 'en_US']));
    }
}
