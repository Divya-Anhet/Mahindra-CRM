<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\AutoStand;
use App\Models\CatalogAsset;
use App\Models\ConsentText;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Purchase;
use App\Models\Showroom;
use App\Models\TestDriveSlot;
use App\Models\User;
use App\Models\VehicleModel;
use App\Models\Visit;
use App\Services\ConsentWithdrawalService;
use App\Services\CustomerAllocations;
use App\Services\FollowUpTasks;
use App\Services\InboundMessageHandler;
use App\Services\OutboundMessageService;
use App\Services\PurchaseService;
use App\Services\QrTokenService;
use App\Services\StaffOtp;
use App\Services\TargetRules;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\DeliveryStatuses;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class WhatsAppJourneyConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        // These workers need committed fixtures. Each case starts with a fresh isolated test schema.
        $this->refreshTestDatabase();
        RefreshDatabaseState::$migrated = false;
    }

    public function test_two_workers_cannot_book_the_same_delivered_question_twice(): void
    {
        config(['udo.whatsapp_documented_journey' => true, 'udo.slot_strategy' => 'staff_assigned']);
        $lead = $this->lead();
        $this->grantConsent($lead);
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'wamid.concurrent-prompt',
            'status' => 'delivered', 'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_QUESTION],
            'sent_at' => now('UTC')->subMinute(), 'provider_delivered_at' => now('UTC')->subSeconds(30)->timestamp,
        ]);

        $worker = $this->worker(<<<'PHP'
        echo app(App\Services\InboundMessageHandler::class)->handle(
            'concurrent-second', '+919876543099', 'text', ['text' => 'Yes', 'reply_to' => 'wamid.concurrent-prompt'],
            Carbon\CarbonImmutable::now('UTC')
        );
        PHP);

        try {
            DB::transaction(function () use ($lead, $worker): void {
                Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
                $this->startWorker($worker);
                $this->assertSame('test_drive_requested', app(InboundMessageHandler::class)->handle(
                    'concurrent-first', $lead->wa_number, 'text', ['text' => 'Yes', 'reply_to' => 'wamid.concurrent-prompt'], CarbonImmutable::now('UTC'),
                ));
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringContainsString('ignored', $worker->getOutput());
            $this->assertSame(1, $lead->testDrives()->count());
            $this->assertSame(LeadStatus::TestDriveRequested, $lead->fresh()->status);
        } finally {
            $worker->stop();
        }
    }

    public function test_competing_workers_cannot_assign_the_same_slot(): void
    {
        config(['udo.whatsapp_documented_journey' => false, 'udo.slot_strategy' => 'driver_picked']);
        $showroom = Showroom::create(['name' => 'Concurrent showroom', 'address' => 'Test', 'active' => true]);
        $slot = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => today()->addDays(2), 'time_slot' => '11:00', 'active' => true]);
        $first = $this->lead();
        $second = $this->lead('+919876543098');
        foreach ([$first, $second] as $index => $lead) {
            $this->grantConsent($lead);
            $lead->update(['status' => LeadStatus::TestDriveRequested]);
            $drive = $lead->testDrives()->create(['booked_at' => now('UTC')]);
            $lead->messageLogs()->create([
                'direction' => 'out', 'message_type' => 'session_list', 'provider_id' => "wamid.slot-{$index}",
                'status' => 'sent', 'sent_at' => now('UTC'),
                'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_SLOT_CHOICE,
                    'slot_offer' => ['drive_id' => $drive->id, 'slot_ids' => [$slot->id]]],
            ]);
        }
        $worker = $this->worker(<<<PHP
        config(['udo.slot_strategy' => 'driver_picked']);
        echo app(App\Services\InboundMessageHandler::class)->handle('slot-contender', '+919876543098',
            'interactive', ['list_reply_id' => 'slot_select:{$slot->id}', 'reply_to' => 'wamid.slot-1']);
        PHP);

        try {
            DB::transaction(function () use ($slot, $first, $worker): void {
                TestDriveSlot::lockForUpdate()->findOrFail($slot->id);
                $this->startWorker($worker);
                $this->assertSame('test_drive_slot_selected', app(InboundMessageHandler::class)->handle('slot-winner', $first->wa_number,
                    'interactive', ['list_reply_id' => "slot_select:{$slot->id}", 'reply_to' => 'wamid.slot-0']));
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringContainsString('test_drive_slot_unavailable', $worker->getOutput());
            $this->assertSame($first->testDrives()->sole()->id, $slot->fresh()->test_drive_id);
            $this->assertNull($second->testDrives()->sole()->showroom_id);
        } finally {
            $worker->stop();
        }
    }

    public function test_two_workers_can_redeem_an_otp_only_once(): void
    {
        $mobile = '+919876543098';
        $staff = User::create(['name' => 'OTP test', 'role' => StaffRole::Salesperson, 'active' => true, 'mobile' => $mobile]);
        $config = ['cache.default' => 'database', 'udo.auth_mode' => 'otp', 'udo.otp_delivery_url' => 'https://sms.example.test/send', 'udo.otp_delivery_token' => 'synthetic'];
        config($config);
        Http::preventStrayRequests();
        Http::fake(['https://sms.example.test/send' => Http::response()]);
        app(StaffOtp::class)->send($mobile);
        $otp = Http::recorded()->sole()[0]['otp'];
        $settings = var_export($config, true);
        $operation = <<<PHP
        config({$settings});
        try {
            echo 'accepted:' . app(App\Services\StaffOtp::class)->verify('{$mobile}', '{$otp}')->id;
        } catch (Illuminate\Validation\ValidationException) {
            echo 'rejected';
        }
        PHP;
        $first = $this->worker($operation);
        $second = $this->worker($operation);
        $key = 'udo:staff-otp:'.hash_hmac('sha256', $mobile, (string) config('app.key'));
        $lock = Cache::lock($key.':lock', 15);
        $this->assertTrue($lock->get());
        try {
            $this->startWorker($first);
            $this->startWorker($second);
            $lock->release();
            foreach ([$first, $second] as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            }
            $combined = $first->getOutput().$second->getOutput();
            $this->assertSame(1, substr_count($combined, "accepted:{$staff->id}"));
            $this->assertSame(1, substr_count($combined, 'rejected'));
            $this->assertNull(Cache::get($key));
        } finally {
            $lock->release();
            $first->stop();
            $second->stop();
        }
    }

    public function test_a_concurrent_slot_offer_replacement_invalidates_the_old_reply(): void
    {
        config(['udo.slot_strategy' => 'driver_picked']);
        $lead = $this->lead();
        $this->grantConsent($lead);
        $lead->update(['status' => LeadStatus::TestDriveRequested]);
        $drive = $lead->testDrives()->create(['booked_at' => now('UTC')]);
        $showroom = Showroom::create(['name' => 'Replacement showroom', 'address' => 'Test', 'active' => true]);
        $slot = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => today()->addDays(2), 'time_slot' => '11:00', 'active' => true]);
        $offer = [
            'direction' => 'out', 'message_type' => 'session_list',
            'status' => 'sent', 'sent_at' => now('UTC'),
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_SLOT_CHOICE,
                'slot_offer' => ['drive_id' => $drive->id, 'slot_ids' => [$slot->id]]],
        ];
        $lead->messageLogs()->create([...$offer, 'provider_id' => 'wamid.slot-original']);
        $worker = $this->worker(<<<PHP
        config(['udo.slot_strategy' => 'driver_picked']);
        echo app(App\Services\InboundMessageHandler::class)->handle('old-slot-reply', '{$lead->wa_number}',
            'interactive', ['list_reply_id' => 'slot_select:{$slot->id}', 'reply_to' => 'wamid.slot-original']);
        PHP);
        try {
            DB::transaction(function () use ($lead, $offer, $worker): void {
                Lead::lockForUpdate()->findOrFail($lead->id);
                $this->startWorker($worker);
                $lead->messageLogs()->create([...$offer, 'provider_id' => 'wamid.slot-replacement']);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringEndsWith('ignored', $worker->getOutput());
            $this->assertNull($slot->fresh()->test_drive_id);
            $this->assertSame('test_drive_slot_selected', app(InboundMessageHandler::class)->handle('new-slot-reply', $lead->wa_number,
                'interactive', ['list_reply_id' => "slot_select:{$slot->id}", 'reply_to' => 'wamid.slot-replacement']));
            $this->assertSame($drive->id, $slot->fresh()->test_drive_id);
        } finally {
            $worker->stop();
        }
    }

    public function test_two_workers_queue_only_one_replacement_for_an_unavailable_slot(): void
    {
        config(['udo.slot_strategy' => 'driver_picked']);
        Queue::fake([SendWhatsAppMessageJob::class]);
        $lead = $this->lead();
        $this->grantConsent($lead);
        $lead->update(['status' => LeadStatus::TestDriveRequested]);
        $drive = $lead->testDrives()->create(['booked_at' => now('UTC')]);
        $showroom = Showroom::create(['name' => 'Replacement showroom', 'address' => 'Test', 'active' => true]);
        $slot = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => today()->addDays(2), 'time_slot' => '11:00', 'active' => false]);
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'session_list', 'provider_id' => 'wamid.replacement-origin',
            'status' => 'sent', 'sent_at' => now('UTC'),
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_SLOT_CHOICE,
                'slot_offer' => ['drive_id' => $drive->id, 'slot_ids' => [$slot->id]]],
        ]);
        $worker = $this->worker(<<<PHP
        config(['udo.slot_strategy' => 'driver_picked']);
        Illuminate\Support\Facades\Queue::fake([App\Jobs\SendWhatsAppMessageJob::class]);
        echo app(App\Services\InboundMessageHandler::class)->handle('second-replacement-request', '{$lead->wa_number}',
            'interactive', ['list_reply_id' => 'slot_select:{$slot->id}', 'reply_to' => 'wamid.replacement-origin']);
        PHP);
        try {
            DB::transaction(function () use ($lead, $slot, $worker): void {
                Lead::lockForUpdate()->findOrFail($lead->id);
                $this->startWorker($worker);
                $this->assertSame('test_drive_slot_unavailable', app(InboundMessageHandler::class)->handle('first-replacement-request',
                    $lead->wa_number, 'interactive', ['list_reply_id' => "slot_select:{$slot->id}", 'reply_to' => 'wamid.replacement-origin']));
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringEndsWith('test_drive_slot_unavailable', $worker->getOutput());
            $this->assertSame(1, $lead->messageLogs()->where('status', 'queued')
                ->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_SLOT_CHOICE)->count());
            $this->assertNull($slot->fresh()->test_drive_id);
        } finally {
            $worker->stop();
        }
    }

    public function test_concurrent_reenrollment_creates_one_new_consent_and_welcome(): void
    {
        $staff = User::create(['name' => 'QR test', 'role' => StaffRole::Salesperson, 'active' => true, 'mobile' => '+919876543097']);
        $stand = AutoStand::create(['name' => 'Concurrent stand', 'locality' => 'Test', 'auto_count' => 1, 'active' => true]);
        $visit = Visit::create(['stand_id' => $stand->id, 'salesperson_id' => $staff->id, 'started_at' => now('UTC')]);
        $qr = app(QrTokenService::class)->issue($visit, $staff)['qr_code'];
        $lead = $this->lead();
        $lead->update(['qr_code_id' => $qr->id]);
        $this->grantConsent($lead);
        $showroom = Showroom::create(['name' => 'Returning showroom', 'address' => 'Test', 'active' => true]);
        $slot = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => today()->addDays(2), 'time_slot' => '11:00', 'active' => true]);
        $drive = $lead->testDrives()->create(['booked_at' => now('UTC')]);
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'session_list', 'provider_id' => 'wamid.previous-grant-slot',
            'status' => 'sent', 'sent_at' => now('UTC'),
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_SLOT_CHOICE,
                'slot_offer' => ['drive_id' => $drive->id, 'slot_ids' => [$slot->id]]],
        ]);
        app(ConsentWithdrawalService::class)->withdraw($lead, 'concurrent test withdrawal');
        AppSetting::singleton()->update(['template_map' => [TemplateRegistry::FIRST_CONTACT => ['name' => 'test_welcome', 'language' => 'en']]]);
        $args = ['lead-id' => $lead->id, '--confirm-staging' => true, '--consent-reference' => 'Synthetic consent'];
        $options = var_export($args, true);
        $worker = $this->worker("echo Illuminate\Support\Facades\Artisan::call('udo:reenroll-staging-lead', {$options});");
        $oldReply = $this->worker(<<<PHP
        config(['udo.slot_strategy' => 'driver_picked']);
        echo app(App\Services\InboundMessageHandler::class)->handle('previous-consent-reply', '{$lead->wa_number}',
            'interactive', ['list_reply_id' => 'slot_select:{$slot->id}', 'reply_to' => 'wamid.previous-grant-slot']);
        PHP);

        try {
            DB::transaction(function () use ($lead, $worker, $oldReply, $args): void {
                Lead::lockForUpdate()->findOrFail($lead->id);
                $this->startWorker($worker);
                $this->startWorker($oldReply);
                $this->assertSame(0, Artisan::call('udo:reenroll-staging-lead', $args));
                // Exercise the old reply against a returning lead at the same booking step.
                $lead->fresh()->update(['status' => LeadStatus::TestDriveRequested]);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringEndsWith('1', $worker->getOutput());
            $this->assertSame(1, $lead->consents()->where('channel', 'staging_reenrollment')->whereNull('withdrawn_at')->count());
            $this->assertSame(1, $lead->consents()->whereNotNull('withdrawn_at')->count());
            $this->assertSame(1, $lead->messageLogs()->where('transition_key', 'like', 'lead_reenrolled:%')->count());
            $this->assertSame(0, $oldReply->wait(), $oldReply->getErrorOutput());
            $this->assertStringEndsWith('ignored', $oldReply->getOutput());
            $this->assertNull($slot->fresh()->test_drive_id);
        } finally {
            $worker->stop();
            $oldReply->stop();
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_catalog_revocation_is_ordered_against_authorization_across_workers(bool $revokeBeforeAuthorization): void
    {
        config(['udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => null,
            'udo.whatsapp_graph_version' => 'v24.0', 'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_access_token' => 'synthetic']);
        app()->forgetInstance(WhatsAppGateway::class);
        Queue::fake([SendWhatsAppMessageJob::class]);
        Storage::fake('local');
        Storage::disk('local')->put('catalog/race.pdf', '%PDF-1.4 fake');
        $lead = $this->lead();
        $this->grantConsent($lead);
        $lead->update(['status' => LeadStatus::ModelSelected]);
        $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'status' => 'delivered', 'payload_redacted' => [], 'sent_at' => now('UTC')]);
        $admin = User::create(['name' => 'Catalog admin', 'role' => StaffRole::Admin, 'active' => true, 'mobile' => '+919876543097']);
        $model = VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true, 'sort_order' => 1]);
        $asset = CatalogAsset::create([
            'model_id' => $model->id, 'file_type' => 'pdf', 'language' => 'en', 'version' => 'v1',
            'storage_key' => 'catalog/race.pdf', 'original_name' => 'race.pdf', 'mime' => 'application/pdf', 'size' => 13,
            'approved' => true, 'approved_by' => $admin->id, 'approved_at' => now('UTC'),
        ]);
        $worker = $this->worker(<<<PHP
        \$request = Illuminate\Http\Request::create('/admin/assets', 'PATCH', ['approved' => false]);
        \$request->setUserResolver(fn () => App\Models\User::findOrFail({$admin->id}));
        app(App\Http\Controllers\Master\CatalogAssetController::class)->update(\$request, App\Models\CatalogAsset::findOrFail({$asset->id}));
        echo 'revoked';
        PHP);
        $revoke = function () use ($worker): void {
            $this->startWorker($worker);
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringEndsWith('revoked', $worker->getOutput());
        };
        $revoked = false;
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v24.0/10002/media' => function () use ($revoke, $revokeBeforeAuthorization, &$revoked) {
                if ($revokeBeforeAuthorization && ! $revoked) {
                    $revoke();
                    $revoked = true;
                }

                return Http::response(['id' => 'race-media']);
            },
            'https://graph.facebook.com/v24.0/10002/messages' => function () use ($revoke, &$revoked) {
                if (! $revoked) {
                    $revoke();
                    $revoked = true;

                    return Http::response(['messages' => [['id' => 'wamid.race-catalog']]]);
                }

                return Http::response(['messages' => [['id' => 'wamid.reapproved-catalog']]]);
            },
        ]);
        $outbound = app(OutboundMessageService::class);
        $message = $outbound->queueCatalog($lead, $model, 'catalog-race');
        $next = $outbound->queueCatalog($lead, $model, 'catalog-next');

        try {
            foreach ([$message, $next] as $log) {
                app()->call([(new SendWhatsAppMessageJob($log->id))->withFakeQueueInteractions(), 'handle']);
            }
            Http::assertSentCount($revokeBeforeAuthorization ? 1 : 2);
            $this->assertFalse($asset->fresh()->approved);
            $this->assertSame($revokeBeforeAuthorization ? 'asset_unapproved' : null, $message->fresh()->error_code);
            $this->assertSame($revokeBeforeAuthorization ? null : 'wamid.race-catalog', $message->fresh()->provider_id);
            $this->assertSame('asset_unapproved', $next->fresh()->error_code);
            $this->assertDatabaseHas('audit_logs', ['action' => 'catalog_asset.approval', 'actor_id' => $admin->id]);
            $asset->fresh()->update(['approved' => true, 'approved_by' => $admin->id, 'approved_at' => now('UTC')]);
            $retryLead = $lead->fresh();
            $retryLead->update(['status' => LeadStatus::ModelSelected]);
            $retry = $outbound->queueCatalog($retryLead, $model, 'catalog-reapproved');
            app()->call([(new SendWhatsAppMessageJob($retry->id))->withFakeQueueInteractions(), 'handle']);
            $this->assertSame('wamid.reapproved-catalog', $retry->fresh()->provider_id);
            $this->assertSame('sent', $retry->fresh()->status);
        } finally {
            $worker->stop();
        }
    }

    private function grantConsent(Lead $lead): void
    {
        $text = ConsentText::firstOrCreate(['version' => 'concurrent-test'], [
            'purpose' => 'Test', 'controller_name' => 'Test',
            'body' => 'Test fixture consent.', 'active' => true,
        ]);
        $lead->consents()->create([
            'consent_text_id' => $text->id, 'purpose' => 'Test', 'text_version' => $text->version,
            'channel' => 'referral_form', 'granted_at' => now('UTC')->subMinutes(2),
        ]);
    }

    public function test_cleanup_preserves_a_receipt_when_a_worker_is_attaching_its_message(): void
    {
        $lead = $this->lead();
        $message = $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'status' => 'queued', 'payload_redacted' => [],
        ]);
        app(DeliveryStatuses::class)->record(['id' => 'wamid.concurrent-receipt', 'status' => 'failed', 'errors' => [['code' => 131016]]]);
        DB::table('pending_whatsapp_statuses')->where('provider_id', 'wamid.concurrent-receipt')
            ->update(['received_at' => now('UTC')->subDays(8)]);
        $worker = $this->worker('app(App\Services\WhatsApp\DeliveryStatuses::class)->reconcilePending();');

        try {
            DB::transaction(function () use ($message, $worker): void {
                $message->update(['provider_id' => 'wamid.concurrent-receipt', 'status' => 'sent', 'sent_at' => now('UTC')]);
                $this->startWorker($worker);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertSame('131016', $message->fresh()->error_code);
            $this->assertDatabaseMissing('pending_whatsapp_statuses', ['provider_id' => 'wamid.concurrent-receipt']);
        } finally {
            $worker->stop();
        }
    }

    public function test_concurrent_workers_record_only_one_feedback_and_alert_per_attended_drive(): void
    {
        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => true,
            'udo.whatsapp_feedback_alert_below' => 3,
        ]);
        $admin = User::create(['name' => 'Concurrent Admin', 'mobile' => '+919876543091', 'role' => StaffRole::Admin, 'active' => true]);
        $lead = $this->lead('+919876543090');
        $this->grantConsent($lead);
        $lead->update(['status' => LeadStatus::TestDriveCompleted]);
        $drive = $lead->testDrives()->create([
            'booked_at' => now('UTC')->subMinutes(30),
            'attendance' => 'attended',
            'attended_at' => now('UTC')->subMinutes(15),
        ]);
        $sentAt = now('UTC')->subMinute();
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'wamid.concurrent-doc-fb',
            'status' => 'delivered', 'sent_at' => $sentAt,
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_FEEDBACK, 'feedback_drive_id' => $drive->id],
        ]);
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'wamid.concurrent-client-fb',
            'status' => 'delivered', 'sent_at' => $sentAt, 'transition_key' => 'drive:'.$drive->id,
            'payload_redacted' => ['logical_template' => 'test_drive_feedback_question', 'feedback_drive_id' => $drive->id],
        ]);

        $worker = $this->worker(<<<'PHP'
        config(['udo.whatsapp_documented_journey' => true, 'udo.client_whatsapp_journey' => true, 'udo.low_rating_threshold' => 3]);
        echo app(App\Services\InboundMessageHandler::class)->handle(
            'concurrent-fb-second', '+919876543090', 'text', ['text' => 'RATING 5'],
            Carbon\CarbonImmutable::now('UTC')
        );
        PHP);

        try {
            DB::transaction(function () use ($lead, $worker): void {
                Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
                $this->startWorker($worker);
                $this->assertSame('test_drive_feedback_recorded', app(InboundMessageHandler::class)->handle(
                    'concurrent-fb-first', $lead->wa_number, 'text', ['text' => 'FEEDBACK 1 Late'], CarbonImmutable::now('UTC'),
                ));
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringContainsString('ignored', $worker->getOutput());
            $this->assertSame(1, $drive->fresh()->feedback_rating);
            $this->assertNull($drive->fresh()->customer_rating);
            $closing = $lead->messageLogs()->where('template_name', 'journey_closing')->sole();
            $this->assertSame('sent', $closing->status);
            $this->assertNotNull($closing->provider_id);
            $this->assertDatabaseCount('staff_notifications', 1);
            $this->assertDatabaseHas('staff_notifications', ['user_id' => $admin->id, 'type' => 'low_test_drive_rating', 'test_drive_id' => $drive->id]);
        } finally {
            $worker->stop();
        }
    }

    public function test_concurrent_verified_purchases_create_one_purchase_and_one_notification(): void
    {
        config(['udo.whatsapp_documented_journey' => true, 'udo.client_whatsapp_journey' => true]);
        $admin = User::create(['name' => 'Purchase Admin', 'mobile' => '+919876543080', 'role' => StaffRole::Admin, 'active' => true]);
        $seller = User::create(['name' => 'Purchase Seller', 'mobile' => '+919876543081', 'role' => StaffRole::Salesperson, 'active' => true]);
        AppSetting::singleton()->update(['template_map' => [
            TemplateRegistry::PURCHASE_UPDATE => ['name' => 'doc_purchase_tpl', 'language' => 'en'],
            'vehicle_purchased' => ['name' => 'client_purchase_tpl', 'language' => 'en'],
        ]]);
        $lead = Lead::create([
            'name' => 'Concurrent Buyer', 'wa_number' => '+919876543082',
            'language' => 'en', 'source' => 'qr', 'salesperson_id' => $seller->id,
            'status' => LeadStatus::TestDriveCompleted,
            'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC'),
        ]);
        $this->grantConsent($lead);

        $worker = $this->worker(<<<PHP
        config(['udo.whatsapp_documented_journey' => true, 'udo.client_whatsapp_journey' => true]);
        try {
            app(App\Services\PurchaseService::class)->recordVerifiedPurchase(
                App\Models\Lead::findOrFail({$lead->id}),
                App\Models\User::findOrFail({$admin->id}),
                'Worker purchase',
            );
            echo 'created';
        } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            echo 'conflict';
        }
        PHP);

        try {
            DB::transaction(function () use ($lead, $admin, $worker): void {
                Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
                $this->startWorker($worker);
                $purchase = app(PurchaseService::class)->recordVerifiedPurchase($lead->fresh(), $admin, 'Primary purchase');
                $this->assertInstanceOf(Purchase::class, $purchase);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringContainsString('conflict', $worker->getOutput());
            $this->assertSame(1, Purchase::where('lead_id', $lead->id)->count());
            $this->assertSame(1, $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::PURCHASE_UPDATE)->count());
            $this->assertSame(0, $lead->messageLogs()->where('payload_redacted->logical_template', 'vehicle_purchased')->count());
        } finally {
            $worker->stop();
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_callback_requests_and_customer_allocation_keep_one_task_with_the_current_owner(bool $allocateFirst): void
    {
        $former = User::create(['name' => 'Former owner', 'mobile' => '+919000000080', 'role' => StaffRole::Salesperson, 'active' => true]);
        $current = User::create(['name' => 'Current owner', 'mobile' => '+919000000081', 'role' => StaffRole::Salesperson, 'active' => true]);
        $admin = User::create(['name' => 'Allocator', 'mobile' => '+919000000083', 'role' => StaffRole::Admin, 'active' => true]);
        $lead = $this->lead();
        $lead->update(['salesperson_id' => $former->id]);
        $customer = Customer::updateOrCreate(['mobile' => $lead->wa_number], [
            'lead_id' => $lead->id, 'name' => $lead->name, 'source' => 'import', 'salesperson_id' => $former->id,
        ]);

        $allocation = <<<PHP
        app(App\Services\CustomerAllocations::class)->allocate(
            [{$customer->id}], App\Models\User::findOrFail({$current->id}),
            Carbon\CarbonImmutable::today('Asia/Kolkata'), App\Models\User::findOrFail({$admin->id}),
        );
        PHP;
        $request = <<<PHP
        \$task = app(App\Services\FollowUpTasks::class)->requestFromCustomer(App\Models\Lead::findOrFail({$lead->id}));
        echo 'task:'.\$task->id;
        PHP;
        $worker = $this->worker($allocateFirst ? $request : $allocation);

        try {
            DB::transaction(function () use ($lead, $customer, $current, $admin, $worker, $allocateFirst): void {
                Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
                if ($allocateFirst) {
                    app(CustomerAllocations::class)->allocate([$customer->id], $current, CarbonImmutable::today('Asia/Kolkata'), $admin);
                }
                $this->startWorker($worker);
                $waiting = false;
                for ($attempt = 0; $attempt < 100 && ! $waiting; $attempt++) {
                    $waiting = collect(DB::select('SHOW FULL PROCESSLIST'))->contains(
                        fn (object $process): bool => str_contains(strtolower($process->Info ?? ''), 'from `leads`')
                            && str_contains(strtolower($process->Info ?? ''), 'for update'),
                    );
                    if (! $waiting) {
                        usleep(20_000);
                    }
                }
                $this->assertTrue($waiting, 'The second connection must contend for the locked lead row.');
                $first = app(FollowUpTasks::class)->requestFromCustomer($lead);
                $this->assertSame($first->id, app(FollowUpTasks::class)->requestFromCustomer($lead)->id);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $task = $lead->followUpTasks()->open()->sole();
            $this->assertSame($current->id, $task->salesperson_id);
            if ($allocateFirst) {
                $this->assertStringContainsString('task:'.$task->id, $worker->getOutput());
            }
        } finally {
            $worker->stop();
        }
    }

    public function test_concurrent_next_unallocated_allocations_claim_disjoint_customers_without_stealing(): void
    {
        $sellerA = User::create(['name' => 'Seller Batch A', 'mobile' => '+919000000090', 'role' => StaffRole::Salesperson, 'active' => true]);
        $sellerB = User::create(['name' => 'Seller Batch B', 'mobile' => '+919000000091', 'role' => StaffRole::Salesperson, 'active' => true]);
        $admin = User::create(['name' => 'Batch Allocator', 'mobile' => '+919000000092', 'role' => StaffRole::Admin, 'active' => true]);
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            $ids[] = Customer::create([
                'name' => sprintf('Pool Customer %02d', $i),
                'mobile' => sprintf('+9198765900%02d', $i),
                'source' => 'import',
            ])->id;
        }

        $workerCode = <<<PHP
        \$res = app(App\Services\CustomerAllocations::class)->allocateNextUnallocated(
            App\Models\Customer::query()->whereNull('anonymized_at'),
            3,
            App\Models\User::findOrFail({$sellerB->id}),
            Carbon\CarbonImmutable::today('Asia/Kolkata'),
            App\Models\User::findOrFail({$admin->id}),
        );
        echo 'allocated:'.\$res['allocated'];
        PHP;
        $worker = $this->worker($workerCode);

        try {
            DB::transaction(function () use ($ids, $sellerA, $admin, $worker): void {
                Customer::whereKey($ids[0])->lockForUpdate()->firstOrFail();
                $this->startWorker($worker);
                $waiting = false;
                for ($attempt = 0; $attempt < 100 && ! $waiting; $attempt++) {
                    $waiting = collect(DB::select('SHOW FULL PROCESSLIST'))->contains(
                        fn (object $process): bool => str_contains(strtolower($process->Info ?? ''), 'from `customers`')
                            && str_contains(strtolower($process->Info ?? ''), 'for update'),
                    );
                    if (! $waiting) {
                        usleep(20_000);
                    }
                }
                $this->assertTrue($waiting, 'The second connection must contend for the locked unallocated customer row.');
                app(CustomerAllocations::class)->allocateNextUnallocated(
                    Customer::query()->whereNull('anonymized_at'),
                    3,
                    $sellerA,
                    CarbonImmutable::today('Asia/Kolkata'),
                    $admin,
                );
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringContainsString('allocated:3', $worker->getOutput());
            $this->assertSame(3, Customer::where('salesperson_id', $sellerA->id)->count());
            $this->assertSame(3, Customer::where('salesperson_id', $sellerB->id)->count());
            $this->assertSame(0, Customer::whereNull('salesperson_id')->count());
        } finally {
            $worker->stop();
        }
    }

    public function test_two_admins_cannot_exceed_the_same_salespersons_monthly_limit(): void
    {
        $seller = User::create(['name' => 'Recipient', 'mobile' => '+919000000090', 'role' => StaffRole::Salesperson, 'active' => true]);
        $first = User::create(['name' => 'Allocator A', 'mobile' => '+919000000091', 'role' => StaffRole::Admin, 'active' => true]);
        $second = User::create(['name' => 'Allocator B', 'mobile' => '+919000000092', 'role' => StaffRole::Admin, 'active' => true]);
        $day = CarbonImmutable::today('Asia/Kolkata')->addMonthNoOverflow()->startOfMonth();
        app(TargetRules::class)->save(TargetRuleGroup::Allocation, [
            'monthly_allocation_limit' => 1, 'allocation_limit_action' => 'block',
        ], $day, $seller, $first);
        foreach (['+919876590001', '+919876590002'] as $mobile) {
            Customer::create(['name' => 'Pool customer', 'mobile' => $mobile, 'source' => 'import']);
        }
        $worker = $this->worker(<<<PHP
        try {
            app(App\Services\CustomerAllocations::class)->allocateNextUnallocated(App\Models\Customer::query(), 1,
                App\Models\User::findOrFail({$seller->id}), Carbon\CarbonImmutable::parse('{$day->toDateString()}', 'Asia/Kolkata'),
                App\Models\User::findOrFail({$second->id}));
        } catch (Illuminate\Validation\ValidationException \$error) {
            echo \$error->errors()['customer_ids'][0] ?? '';
        }
        PHP);
        try {
            DB::transaction(function () use ($seller, $first, $day, $worker): void {
                User::whereKey($seller->id)->lockForUpdate()->firstOrFail();
                $this->startWorker($worker);
                app(CustomerAllocations::class)->allocateNextUnallocated(Customer::query(), 1, $seller, $day, $first);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringContainsString('The limit is 1.', $worker->getOutput());
            $this->assertSame(1, Customer::where('salesperson_id', $seller->id)->count());
            $this->assertSame(1, Customer::whereNull('salesperson_id')->count());
        } finally {
            $worker->stop();
        }
    }

    public function test_concurrent_menu_retries_replace_a_failed_attempt_once(): void
    {
        Queue::fake();
        $lead = $this->lead();
        $this->grantConsent($lead);
        $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'provider_id' => 'menu-window', 'status' => 'received', 'sent_at' => now('UTC'), 'payload_redacted' => []]);
        $failed = $lead->messageLogs()->create(['direction' => 'out', 'message_type' => 'session_list', 'template_name' => TemplateRegistry::FIRST_CONTACT_SESSION, 'status' => 'failed',
            'error_code' => 'no_active_vehicle_models', 'transition_key' => "vehicle_menu:{$lead->id}", 'payload_redacted' => []]);
        $worker = $this->worker(<<<PHP
        Illuminate\Support\Facades\Queue::fake();
        echo 'menu:'.app(App\Services\OutboundMessageService::class)->queueModelMenu(App\Models\Lead::findOrFail({$lead->id}))->id;
        PHP);
        try {
            $replacement = DB::transaction(function () use ($lead, $worker) {
                Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
                $this->startWorker($worker);

                return app(OutboundMessageService::class)->queueModelMenu($lead);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $this->assertStringContainsString('menu:'.$replacement->id, $worker->getOutput());
            $this->assertNull($failed->fresh()->transition_key);
            $this->assertSame(1, $lead->messageLogs()->where('direction', 'out')->where('status', 'queued')->count());
            Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        } finally {
            $worker->stop();
        }
    }

    private function lead(string $number = '+919876543099'): Lead
    {
        return Lead::create([
            'name' => 'Concurrent Journey', 'wa_number' => $number,
            'language' => 'en', 'source' => 'qr', 'status' => LeadStatus::CatalogSent,
            'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC'),
        ]);
    }

    private function startWorker(Process $worker): void
    {
        $worker->start();
        $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'worker ready')), $worker->getErrorOutput());
    }

    private function worker(string $operation): Process
    {
        $bootstrap = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $db = $app['db']->connection();
        if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
            || $db->selectOne('SELECT DATABASE() AS name')->name !== 'cai_mahindra_udo_test'
            || $db->getConfig('username') !== 'udo_test') {
            throw new RuntimeException('Concurrency worker requires the isolated MySQL test schema.');
        }
        config(['udo.whatsapp_driver' => 'fake', 'udo.whatsapp_documented_journey' => true, 'udo.slot_strategy' => 'staff_assigned']);
        echo "worker ready\n";
        flush();
        PHP;

        return new Process([PHP_BINARY, '-r', $bootstrap."\n".$operation], base_path(), ['APP_ENV' => 'testing'], timeout: 20);
    }
}
