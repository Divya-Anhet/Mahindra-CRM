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
use App\Models\StaffNotification;
use App\Models\Suppression;
use App\Models\TestDrive;
use App\Models\TestDriveSlot;
use App\Models\User;
use App\Models\VehicleModel;
use App\Models\Visit;
use App\Services\ConsentWithdrawalService;
use App\Services\InboundMessageHandler;
use App\Services\LeadCaptureService;
use App\Services\LeadStateMachine;
use App\Services\OutboundMessageService;
use App\Services\QrTokenService;
use App\Services\TemplateRegistry;
use App\Services\TestDriveService;
use App\Services\WhatsApp\DeliveryStatuses;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Services\WhatsAppJourney;
use App\Support\DisplayTime;
use App\Support\MobileNumber;
use App\Support\UdoLanguage;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    public function test_renewed_journey_accepts_fresh_answers_without_changing_history(): void
    {
        config(['udo.whatsapp_documented_journey' => true]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $lead->forceFill(['purchase_interest' => true, 'test_drive_response' => true, 'finance_assistance' => false])->save();
        $priorDrive = $lead->testDrives()->create(['booked_at' => now()->subDay(), 'attendance' => 'attended']);
        $showroom = Showroom::create(['name' => 'Review showroom', 'address' => 'Test address', 'active' => true]);
        $confirmation = $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'wamid.previous-confirmation',
            'status' => 'delivered', 'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_CONFIRMATION],
            'sent_at' => now('UTC')->subDay(),
        ]);
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'wamid.previous-journey',
            'status' => 'delivered', 'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_QUESTION],
            'sent_at' => now('UTC')->subDays(2),
        ]);
        $activeDrive = $lead->testDrives()->create([
            'showroom_id' => $showroom->id, 'date' => today()->addDays(2)->toDateString(),
            'time_slot' => '10:00 AM', 'booked_at' => now('UTC')->subDay(),
        ]);
        $activeDrive->confirmationMessage()->associate($confirmation)->save();
        $priorTask = DB::table('whatsapp_follow_up_tasks')->insertGetId([
            'lead_id' => $lead->id, 'assigned_staff_id' => $seller->id, 'purpose' => 'purchase_interest', 'status' => 'completed',
        ]);
        app(ConsentWithdrawalService::class)->withdraw($lead, 'previous journey opted out', $admin);
        $args = ['lead-id' => $lead->id, '--confirm-staging' => true, '--consent-reference' => 'Fresh consent fixture'];
        $this->artisan('udo:reenroll-staging-lead', $args)->assertSuccessful();
        $this->artisan('udo:reenroll-staging-lead', $args)->assertFailed();
        $renewal = $lead->consents()->whereNull('withdrawn_at')->sole();
        $this->assertNull($renewal->whatsapp_journey_answers);

        $inbound = app(InboundMessageHandler::class);
        $this->assertSame('model_selected', $inbound->handle('renew-model', $lead->wa_number, 'button', ['button_id' => 'model_select:UDO']));
        $purchasePrompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::PURCHASE_INTEREST)->latest('id')->firstOrFail();
        $this->assertSame('ignored', $inbound->handle('renew-unlinked-purchase', $lead->wa_number, 'button', ['button_id' => 'purchase_interest:no']));
        $this->assertSame('purchase_interest_recorded', $inbound->handle('renew-purchase', $lead->wa_number, 'button', [
            'button_id' => 'purchase_interest:yes', 'reply_to' => $purchasePrompt->provider_id,
        ]));
        $prompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_QUESTION)->latest('id')->firstOrFail();
        $this->assertSame('ignored', $inbound->handle('renew-old', $lead->wa_number, 'button', [
            'button_id' => 'test_drive_yes', 'reply_to' => 'wamid.previous-journey',
        ]));
        $this->assertSame('test_drive_already_scheduled', $inbound->handle('renew-drive', $lead->wa_number, 'button', [
            'button_id' => 'test_drive_no', 'reply_to' => $prompt->provider_id,
        ]));
        $financePrompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::FINANCE_ASSISTANCE)->latest('id')->firstOrFail();
        $this->assertSame('finance_assistance_recorded', $inbound->handle('renew-finance', $lead->wa_number, 'button', [
            'button_id' => 'finance_assistance:yes', 'reply_to' => $financePrompt->provider_id,
        ]));
        $answers = $renewal->fresh()->whatsapp_journey_answers;
        $this->assertCount(3, $answers);
        $this->assertTrue($answers['purchase_interest']);
        $this->assertFalse($answers['test_drive_response']);
        $this->assertTrue($answers['finance_assistance']);
        $this->assertTrue($lead->fresh()->test_drive_response);
        $this->assertFalse($lead->fresh()->finance_assistance);
        $this->assertFalse(Lead::withConfirmedTestDriveInterest()->whereKey($lead->id)->exists());
        $renewal->forceFill(['whatsapp_journey_answers' => [...$answers, 'test_drive_response' => true]])->save();
        $this->assertTrue(Lead::withConfirmedTestDriveInterest()->whereKey($lead->id)->exists());
        $renewal->forceFill(['whatsapp_journey_answers' => $answers])->save();
        $this->assertSame('attended', $priorDrive->fresh()->attendance);
        $this->assertSame(LeadStatus::TestDriveScheduled, $lead->fresh()->status);
        $this->assertSame($confirmation->id, $activeDrive->fresh()->confirmation_message_id);
        $this->assertSame(2, $lead->testDrives()->count());
        $this->assertDatabaseHas('whatsapp_follow_up_tasks', ['id' => $priorTask, 'journey_scope' => 0, 'status' => 'completed']);
        $this->assertDatabaseHas('whatsapp_follow_up_tasks', ['lead_id' => $lead->id, 'journey_scope' => $renewal->id, 'purpose' => 'purchase_interest']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        app(FakeWhatsAppGateway::class)->reset();
    }

    #[TestWith(['ta', 'ஆம்'])]
    #[TestWith(['kn', 'ಹೌದು'])]
    #[TestWith(['hi', 'हाँ'])]
    public function test_localized_qr_and_whatsapp_keep_interactive_ids_and_match_only_approved_catalogues(string $locale, string $yes): void
    {
        config(['udo.whatsapp_documented_journey' => true]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);
        $registry = app(TemplateRegistry::class);
        $this->assertNull($registry->resolve(TemplateRegistry::FIRST_CONTACT, $locale));
        $settings = AppSetting::singleton();
        $settings->update(['template_map' => [...$settings->template_map,
            TemplateRegistry::FIRST_CONTACT.':'.$locale => ['name' => 'test_'.$locale, 'language' => $locale],
        ]]);
        $this->assertSame('udo_first_contact', $registry->resolve(TemplateRegistry::FIRST_CONTACT, 'en')['name']);
        $asset = CatalogAsset::sole()->replicate();
        $asset->language = $locale;
        $asset->version = 'v2';
        $asset->storage_key = 'catalog-assets/sample-'.$locale.'.pdf';
        Storage::disk('local')->put($asset->storage_key, '%PDF-1.4 fake');
        $asset->save();
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver', $locale);
        $this->assertSame($locale, $lead->language);
        $this->assertSame('test_'.$locale, $lead->messageLogs()->sole()->template_name);
        $inbound = app(InboundMessageHandler::class);
        $reply = fn (string $id, string $button) => $inbound->handle($id, $lead->wa_number, 'interactive', ['button_id' => $button]);
        $this->assertSame('vehicle_menu_requested', $reply('menu', 'open_udo_menu'));
        $this->assertSame('model_selected', $reply('model', 'model_select:UDO'));
        $this->assertSame('purchase_interest_recorded', $reply('interest', 'purchase_interest:yes'));
        $sent = collect(app(WhatsAppGateway::class)->sent());
        $this->assertSame($asset->storage_key, $sent->sole('method', 'document')['payload']['storage_key']);
        $this->assertNotSame('Thank you for choosing CAI Mahindra. Which vehicle do you like?', $sent->sole('method', 'interactive_list')['payload']['body']);
        $buttons = $sent->pluck('payload.buttons.0')->filter()->values();
        $this->assertSame(['purchase_interest:yes', 'test_drive_yes'], $buttons->pluck('id')->all());
        $this->assertSame([$yes, $yes], $buttons->pluck('title')->all());
        $this->assertSame('Yes', UdoLanguage::text('en', 'Yes'));
        $text = ['text' => UdoLanguage::text($locale, 'No')];
        $this->assertSame('ignored', $inbound->handle('unquoted-decline', $lead->wa_number, 'text', $text));
        $prompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_QUESTION)->sole();
        $this->assertSame('test_drive_declined', $inbound->handle('localized-decline', $lead->wa_number, 'text', [
            ...$text, 'reply_to' => $prompt->provider_id,
        ]));
        $this->assertSame('finance_assistance_recorded', $reply('finance', 'finance_assistance:no'));
    }

    public function test_missing_translated_catalogue_resumes_after_approval_without_repeating_or_contacting_opted_out_leads(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $model = $this->createModelWithApprovedAsset($admin);
        $asset = CatalogAsset::sole()->replicate();
        $asset->fill(['language' => 'ta', 'version' => 'v2-ta', 'storage_key' => 'catalog-assets/sample-ta.pdf', 'approved' => false])->save();
        Storage::disk('local')->put($asset->storage_key, '%PDF-1.4 sample');
        $outbound = app(OutboundMessageService::class);

        $waiting = [];
        foreach (['9876543001', '9876543002', '9876543003'] as $number) {
            $lead = $this->captureQrLead($seller, $stand, $number, 'Synthetic Driver', 'ta');
            $lead->update(['status' => LeadStatus::ModelSelected, 'model_id' => $model->id]);
            $lead->messageLogs()->create([
                'direction' => 'in', 'status' => 'delivered', 'message_type' => 'interactive', 'sent_at' => now('UTC'), 'payload_redacted' => [],
            ]);
            $this->assertSame('no_approved_catalog_asset', $outbound->queueCatalog($lead, $model, 'missing-test')->error_code);
            $waiting[] = $lead;
        }
        [$eligible, $optedOut, $uncertain] = $waiting;
        app(ConsentWithdrawalService::class)->withdraw($optedOut, 'staging test', $admin);
        $uncertain->messageLogs()->create([
            'direction' => 'out', 'status' => 'failed', 'message_type' => 'media',
            'error_code' => MessageLog::OUTCOME_UNKNOWN,
            'payload_redacted' => ['logical_template' => TemplateRegistry::CATALOG],
        ]);

        $outbound->resumeMissingCatalogues();
        $gateway = app(WhatsAppGateway::class);
        $this->assertSame([], $gateway->sent());
        $asset->update(['approved' => true]);
        $outbound->resumeMissingCatalogues();
        $outbound->resumeMissingCatalogues();
        $documents = collect($gateway->sent())->where('method', 'document')->values();
        $this->assertCount(1, $documents);
        $this->assertSame($asset->storage_key, $documents[0]['payload']['storage_key']);
        $this->assertSame(LeadStatus::CatalogSent, $eligible->fresh()->status);
        $this->assertSame(LeadStatus::ModelSelected, $uncertain->fresh()->status);
    }

    public function test_catalogue_requeues_once_when_the_driver_reopens_an_expired_session(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $model = $this->createModelWithApprovedAsset($admin);
        $asset = CatalogAsset::sole();
        $asset->update(['language' => 'ta']);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Synthetic Driver', 'ta');
        $lead->update(['status' => LeadStatus::ModelSelected, 'model_id' => $model->id]);
        $inbound = $lead->messageLogs()->create([
            'direction' => 'in', 'status' => 'delivered', 'message_type' => 'interactive',
            'sent_at' => now('UTC'), 'payload_redacted' => [],
        ]);
        Queue::fake([SendWhatsAppMessageJob::class]);
        $outbound = app(OutboundMessageService::class);
        $initial = $outbound->queueCatalog($lead, $model, "model_selected:{$lead->id}:{$model->id}");
        $inbound->update(['sent_at' => now('UTC')->subDay()->subSecond()]);
        app()->call([(new SendWhatsAppMessageJob($initial->id))->withFakeQueueInteractions(), 'handle']);
        $this->assertSame('template_unmapped', $initial->fresh()->error_code);

        $attempts = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::CATALOG);
        $outbound->resumeMissingCatalogues();
        $this->assertSame($initial->id, $attempts->sole()->id);
        $lead->messageLogs()->create([
            'direction' => 'in', 'status' => 'delivered', 'message_type' => 'text',
            'sent_at' => now('UTC'), 'payload_redacted' => [],
        ]);

        $outbound->resumeMissingCatalogues();
        $outbound->resumeMissingCatalogues();
        $retry = (clone $attempts)->where('status', 'queued')->sole();
        Queue::assertPushed(SendWhatsAppMessageJob::class, fn ($job) => $job->messageLogId === $retry->id);
        app()->call([(new SendWhatsAppMessageJob($retry->id))->withFakeQueueInteractions(), 'handle']);
        $outbound->resumeMissingCatalogues();

        $this->assertSame('failed', $initial->fresh()->status);
        $this->assertCount(2, $attempts->get());
        $this->assertSame(LeadStatus::CatalogSent, $lead->fresh()->status);
        $document = collect(app(WhatsAppGateway::class)->sent())->sole('method', 'document');
        $this->assertSame($asset->storage_key, $document['payload']['storage_key']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_documented_journey_routes_purchase_interest_and_sends_only_one_decline_referral(bool $interested): void
    {
        config(['udo.whatsapp_documented_journey' => true, 'udo.referral_intake' => 'web']);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $inbound = app(InboundMessageHandler::class);
        $reply = fn (string $id, string $button) => $inbound->handle($id, $lead->wa_number, 'interactive', ['button_id' => $button]);

        $this->assertSame('vehicle_menu_requested', $reply('journey-menu', 'open_udo_menu'));
        $this->assertSame('model_selected', $reply('journey-model', 'model_select:UDO'));
        $this->assertSame('ignored', $reply('journey-early', 'test_drive_yes'));
        $answer = $interested ? 'purchase_interest:yes' : 'purchase_interest:no';
        $this->assertSame('purchase_interest_recorded', $reply('journey-interest', $answer));
        if (! $interested) {
            $this->assertFalse($lead->fresh()->purchase_interest);
            $this->assertSame('ignored', $reply('journey-interest-repeat', $answer));
            $this->assertSame('ignored', $reply('journey-unexpected-drive', 'test_drive_yes'));
            $this->assertSame('ignored', $reply('journey-unexpected-finance', 'finance_assistance:yes'));
            $this->assertNull($lead->fresh()->test_drive_response);
            $this->assertNull($lead->fresh()->finance_assistance);
            $this->assertFalse($lead->testDrives()->exists());
            $this->assertSame([TemplateRegistry::DECLINE_THANKS], $lead->messageLogs()
                ->where('direction', 'out')->whereIn('payload_redacted->logical_template', [
                    TemplateRegistry::DECLINE_THANKS, TemplateRegistry::TEST_DRIVE_QUESTION, TemplateRegistry::FINANCE_ASSISTANCE,
                ])->pluck('payload_redacted')->pluck('logical_template')->all());
            $this->assertSame('Open referral form', collect(app(WhatsAppGateway::class)->sent())
                ->sole('method', 'url_button')['payload']['label']);

            $stalePrompt = $lead->messageLogs()->create([
                'direction' => 'out', 'message_type' => 'template', 'status' => 'queued',
                'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_QUESTION],
            ]);
            app()->call([(new SendWhatsAppMessageJob($stalePrompt->id))->withFakeQueueInteractions(), 'handle']);
            $this->assertSame('purchase_interest_declined', $stalePrompt->fresh()->error_code);

            return;
        }
        $prompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_QUESTION)->sole();
        $this->assertSame('test_drive_declined', $inbound->handle('journey-drive', $lead->wa_number, 'button', [
            'button_id' => 'test_drive_no', 'reply_to' => $prompt->provider_id,
        ]));
        $this->assertSame('finance_assistance_recorded', $reply('journey-finance', 'finance_assistance:yes'));
        $sent = collect(app(WhatsAppGateway::class)->sent());
        $this->assertSame('Thank you for choosing CAI Mahindra. Which vehicle do you like?', $sent->sole('method', 'interactive_list')['payload']['body']);
        $this->assertSame('Mahindra UDO', $sent->sole('method', 'document')['payload']['caption']);
        $questions = $sent
            ->filter(fn (array $send) => isset($send['payload']['buttons']))
            ->pluck('payload.body')
            ->values()->all();
        $this->assertSame([
            'Are you interested in purchasing a new Mahindra vehicle?',
            'Would you like to book a test drive?',
            'Do you require assistance with vehicle finance?',
        ], $questions);
        $this->assertSame('ignored', $reply('journey-finance-repeat', 'finance_assistance:no'));
        $this->assertSame([true, false, true], array_values($lead->fresh()->only([
            'purchase_interest', 'test_drive_response', 'finance_assistance',
        ])));
        $this->assertSame(1, $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::DECLINE_THANKS)->count());
        $this->assertDatabaseHas('whatsapp_follow_up_tasks', [
            'lead_id' => $lead->id, 'assigned_staff_id' => $seller->id, 'purpose' => 'finance_assistance',
        ]);
        $this->assertSame('opted_out', $inbound->handle('journey-stop', $lead->wa_number, 'text', ['text' => 'STOP']));
        $this->assertSame('ignored', $reply('journey-after-stop', 'finance_assistance:yes'));
    }

    public function test_completed_drive_requests_feedback_and_low_rating_alerts_admin_once(): void
    {
        config(['udo.whatsapp_documented_journey' => true, 'udo.whatsapp_feedback_alert_below' => 3]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Town Hub', 'address' => '100 Town Rd', 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $lead->update(['status' => LeadStatus::TestDriveScheduled]);
        $drive = $lead->testDrives()->create([
            'showroom_id' => $showroom->id, 'date' => today()->toDateString(),
            'time_slot' => '10:00 AM', 'booked_at' => now(),
        ]);
        $inbound = app(InboundMessageHandler::class);
        $reply = fn (string $id, string $message) => $inbound->handle($id, $lead->wa_number, 'text', ['text' => $message]);

        $this->assertSame('ignored', $reply('feedback-early', 'FEEDBACK 1 Early'));
        $lead->messageLogs()->where('direction', 'in')->update(['sent_at' => now()->subDays(2)]);
        $this->authenticate($admin);
        $this->postJson("/api/v1/admin/test-drives/{$drive->id}/attendance", ['attendance' => 'attended'])->assertOk();
        $attempts = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_FEEDBACK);
        $this->assertSame('template_unmapped', $attempts->sole()->error_code);
        $settings = AppSetting::singleton();
        $settings->update(['template_map' => [
            ...$settings->template_map,
            TemplateRegistry::TEST_DRIVE_FEEDBACK => ['name' => 'udo_drive_feedback', 'language' => 'en'],
        ]]);
        $journey = app(WhatsAppJourney::class);
        $journey->resumeMappedPrompts(app(TemplateRegistry::class));
        $journey->resumeMappedPrompts(app(TemplateRegistry::class));
        $this->assertSame(2, $attempts->count());
        $this->assertSame('sent', $attempts->latest('id')->firstOrFail()->status);
        $failure = function (string $error, ?string $providerId = null) use ($attempts): void {
            $this->postSignedWebhook(['entry' => [['changes' => [['value' => ['statuses' => [[
                'id' => $providerId ?? $attempts->latest('id')->firstOrFail()->provider_id,
                'status' => 'failed', 'errors' => [['code' => $error]],
            ]]]]]]]])->assertOk();
        };
        $sent = $attempts->latest('id')->firstOrFail();
        $providerId = $sent->provider_id;
        $sent->update(['provider_id' => null, 'status' => 'queued']);
        $failure('131016', $providerId);
        $this->postSignedWebhook(['entry' => [['changes' => [['value' => ['statuses' => [[
            'id' => $providerId, 'status' => 'sent',
        ]]]]]]]])->assertOk();
        $this->assertDatabaseHas('pending_whatsapp_statuses', ['provider_id' => $providerId, 'status' => 'failed']);
        $sent->update(['provider_id' => $providerId, 'status' => 'sent']);
        app(DeliveryStatuses::class)->reconcilePending();
        $this->assertSame('131016', $sent->fresh()->error_code);
        $this->assertDatabaseMissing('pending_whatsapp_statuses', ['provider_id' => $providerId]);
        $journey->resumeMappedPrompts(app(TemplateRegistry::class));
        $this->assertSame(2, $attempts->count());
        $this->travel(6)->minutes();
        $journey->resumeMappedPrompts(app(TemplateRegistry::class));
        $this->assertSame(3, $attempts->count());
        $failure('131016');
        $this->travel(11)->minutes();
        $journey->resumeMappedPrompts(app(TemplateRegistry::class));
        $this->assertSame(4, $attempts->count());
        $failure('131016');
        $this->travel(20)->minutes();
        $journey->resumeMappedPrompts(app(TemplateRegistry::class));
        $this->assertSame(4, $attempts->count());
        $last = $attempts->latest('id')->firstOrFail();
        $this->postSignedWebhook(['entry' => [['changes' => [['value' => ['statuses' => [[
            'id' => $last->provider_id, 'status' => 'delivered',
        ]]]]]]]])->assertOk();
        $this->assertSame('test_drive_feedback_recorded', $reply('feedback-valid', 'FEEDBACK 2 Long wait'));
        $this->assertSame('ignored', $reply('feedback-repeat', 'FEEDBACK 5'));
        $this->assertDatabaseHas('test_drives', ['id' => $drive->id, 'feedback_rating' => 2, 'feedback_text' => 'Long wait']);
        $this->assertDatabaseHas('staff_notifications', [
            'user_id' => $admin->id, 'test_drive_id' => $drive->id, 'type' => 'low_test_drive_rating',
        ]);
    }

    #[TestWith(['en', true])]
    #[TestWith(['ta', false])]
    #[TestWith(['kn', true])]
    #[TestWith(['hi', false])]
    public function test_attended_drive_feedback_uses_a_localized_rating_list_and_optional_comment(string $locale, bool $openWindow): void
    {
        config(['udo.whatsapp_documented_journey' => true, 'udo.whatsapp_feedback_alert_below' => 3, 'udo.chatbot.enabled' => true]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Town Hub', 'address' => '100 Town Rd', 'active' => true]);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver', $locale);
        $lead->update(['status' => LeadStatus::TestDriveScheduled]);
        AppSetting::singleton()->update(['template_map' => [
            TemplateRegistry::TEST_DRIVE_FEEDBACK.':'.$locale => ['name' => 'udo_legacy_feedback', 'language' => $locale],
            TemplateRegistry::TEST_DRIVE_FEEDBACK_INVITATION.':'.$locale => ['name' => 'udo_feedback_invitation', 'language' => $locale],
        ]]);
        $drive = $lead->testDrives()->create([
            'showroom_id' => $showroom->id, 'date' => today()->toDateString(),
            'time_slot' => '10:00 AM', 'booked_at' => now(),
        ]);
        if ($openWindow) {
            app(InboundMessageHandler::class)->handle('open-session', $lead->wa_number, 'text', ['text' => 'Thanks']);
        }
        $webhook = function (array $fields) use ($lead): void {
            $message = ['from' => $lead->wa_number, 'timestamp' => now('UTC')->timestamp, ...$fields];
            $this->postSignedWebhook(['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]])->assertOk();
        };
        $attempts = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_FEEDBACK);
        $gateway = app(WhatsAppGateway::class);
        $gateway->reset();
        $this->authenticate($admin);
        $this->postJson("/api/v1/admin/test-drives/{$drive->id}/attendance", ['attendance' => 'attended'])->assertOk();

        if (! $openWindow) {
            $invite = $attempts->sole();
            $this->assertSame('feedback_invitation', $invite->message_type);
            $this->assertSame('udo_feedback_invitation', $gateway->sent()[0]['payload']['template_name']);
            $this->assertSame(["feedback_open:{$invite->id}"], $gateway->sent()[0]['payload']['quick_replies']);
            $fields = ['type' => 'button', 'context' => ['id' => $invite->provider_id],
                'button' => ['payload' => "feedback_open:{$invite->id}"]];
            $webhook(['id' => 'open-rating', ...$fields]);
            $webhook(['id' => 'open-rating-again', ...$fields]);
            $this->assertSame(2, $attempts->count());
        }

        $session = $attempts->latest('id')->firstOrFail();
        $list = collect($gateway->sent())->sole('method', 'interactive_list')['payload'];
        $this->assertSame(UdoLanguage::text($locale, 'Rate test drive'), $list['button_text']);
        $this->assertLessThanOrEqual(20, mb_strlen($list['button_text']));
        $rows = $list['sections'][0]['rows'];
        $this->assertSame(['⭐ 1', '⭐⭐ 2', '⭐⭐⭐ 3', '⭐⭐⭐⭐ 4', '⭐⭐⭐⭐⭐ 5'], array_column($rows, 'title'));
        $this->assertSame(UdoLanguage::text($locale, 'Poor'), $rows[1]['description']);
        $this->assertSame("feedback_rate:{$session->id}:2", $rows[1]['id']);

        $rating = ['type' => 'interactive', 'interactive' => ['list_reply' => ['id' => $rows[1]['id']]]];
        $webhook(['id' => 'wrong-rating-context', 'context' => ['id' => 'other-prompt'], ...$rating]);
        $this->assertNull($drive->fresh()->feedback_rating);
        $closing = $lead->messageLogs()->where('template_name', 'journey_closing');
        $this->assertFalse($closing->exists());
        $webhook(['id' => 'correct-rating-context', 'context' => ['id' => $session->provider_id], ...$rating]);
        $webhook(['id' => 'correct-rating-context', 'context' => ['id' => $session->provider_id], ...$rating]);
        $webhook(['id' => 'already-rated', 'context' => ['id' => $session->provider_id], ...$rating]);
        $this->assertSame(2, $drive->fresh()->feedback_rating);
        $this->assertNotNull($drive->fresh()->feedback_at);
        $this->assertNull($drive->fresh()->feedback_text);
        $this->assertSame(1, StaffNotification::where('lead_id', $lead->id)
            ->where('user_id', $admin->id)->where('type', 'low_test_drive_rating')->count());

        $thanks = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_FEEDBACK_THANKS)->sole();
        $webhook(['id' => 'unrelated-text', 'type' => 'text', 'text' => ['body' => 'I have another question.']]);
        $this->assertNull($drive->fresh()->feedback_text);
        $webhook(['id' => 'optional-comment', 'type' => 'text', 'context' => ['id' => $thanks->provider_id], 'text' => ['body' => 'Long wait']]);
        $webhook(['id' => 'second-comment', 'type' => 'text', 'context' => ['id' => $thanks->provider_id], 'text' => ['body' => 'Another comment']]);
        $this->assertSame('Long wait', $drive->fresh()->feedback_text);
        if (($copy = WhatsAppJourney::closingText($locale)) !== null) {
            $this->assertSame('sent', $closing->sole()->status);
            $this->assertCount(1, collect($gateway->sent())->where('payload.body', $copy));
        } else {
            $this->assertFalse($closing->exists());
        }
    }

    public static function promptReplyTypes(): array
    {
        return ['button reply' => ['button'], 'plain-text reply' => ['plain'], 'quoted reply' => ['quote']];
    }

    public function test_unquoted_booking_reply_requires_delivery_before_the_original_event(): void
    {
        config(['udo.whatsapp_documented_journey' => true]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $inbound = app(InboundMessageHandler::class);
        $inbound->handle('strict-model', $lead->wa_number, 'interactive', ['button_id' => 'model_select:UDO']);
        $inbound->handle('strict-interest', $lead->wa_number, 'interactive', ['button_id' => 'purchase_interest:yes']);
        $question = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_QUESTION)->sole();
        $sentAt = CarbonImmutable::now('UTC');
        $this->travel(10)->seconds();
        $reply = fn (string $id, ?CarbonImmutable $at, ?string $context = null, string $answer = 'Yes') => $this->postSignedWebhook(['entry' => [['changes' => [['value' => ['messages' => [[
            'id' => $id, 'from' => $lead->wa_number, 'type' => 'text', 'text' => ['body' => $answer],
            'timestamp' => $at?->timestamp, 'context' => ['id' => $context],
        ]]]]]]]]);
        $receipt = fn (string $status, CarbonImmutable $at) => $this->postSignedWebhook(['entry' => [['changes' => [['value' => ['statuses' => [[
            'id' => $question->provider_id, 'status' => $status, 'timestamp' => $at->timestamp,
        ]]]]]]]])->assertOk();

        $reply('strict-before-delivery', $sentAt->addSecond())->assertOk();
        $this->assertFalse($lead->testDrives()->exists());
        $receipt('read', $sentAt->addSeconds(8));
        $receipt('delivered', $sentAt->addSeconds(4));
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'strict-referral',
            'status' => 'delivered', 'payload_redacted' => ['logical_template' => TemplateRegistry::DECLINE_THANKS],
            'sent_at' => $sentAt->addSeconds(5), 'provider_delivered_at' => $sentAt->addSeconds(6)->timestamp,
        ]);
        $reply('strict-unrelated-yes', $sentAt->addSeconds(7))->assertOk();
        $this->assertFalse($lead->testDrives()->exists());
        $reply('strict-before-delivery', $sentAt->addSecond())->assertOk();
        $reply('strict-out-of-order', $sentAt->addSeconds(2))->assertOk();
        $reply('strict-tied', $sentAt->addSeconds(4))->assertOk();
        $reply('strict-missing', null)->assertOk();
        $this->assertFalse($lead->testDrives()->exists());
        $reply('strict-bare-no', $sentAt->addSeconds(7), answer: 'No')->assertOk();
        $this->assertSame(LeadStatus::CatalogSent, $lead->fresh()->status);
        $reply('strict-valid', $sentAt->addSeconds(5), $question->provider_id)->assertOk();
        $reply('strict-valid', $sentAt->addSeconds(5), $question->provider_id)->assertOk();
        $reply('strict-second-yes', $sentAt->addSeconds(6))->assertOk();
        $this->assertSame(1, $lead->testDrives()->count());
        $this->assertSame(LeadStatus::TestDriveRequested, $lead->fresh()->status);
    }

    public function test_receipt_is_applied_immediately_if_sender_finishes_between_lookup_and_buffering(): void
    {
        $this->freezeTime();
        $lead = Lead::create([
            'name' => 'Receipt Test', 'language' => 'en', 'source' => 'qr', 'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC'),
        ]);
        $message = $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'status' => 'queued',
            'payload_redacted' => ['dispatch_started_at' => now()->subSeconds(2)->timestamp],
        ]);
        $providerId = 'wamid.concurrent-send';
        $statuses = app(DeliveryStatuses::class);
        // Simulate a worker linking the ID and checking for receipts just before the insert.
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($message, $providerId, $statuses): void {
            if (str_starts_with($sql, 'insert') && str_contains($sql, 'pending_whatsapp_statuses') && in_array($providerId, $bindings, true)) {
                $message->update(['provider_id' => $providerId, 'status' => 'sent', 'sent_at' => now('UTC')]);
                $statuses->reconcile($providerId);
            }
        });
        $deliveredAt = now()->subSecond()->timestamp;

        $statuses->record(['id' => $providerId, 'status' => 'delivered', 'timestamp' => $deliveredAt]);

        $this->assertSame('delivered', $message->refresh()->status);
        $this->assertSame($deliveredAt, $message->provider_delivered_at);
        $this->assertDatabaseMissing('pending_whatsapp_statuses', ['provider_id' => $providerId]);
    }

    public function test_receipt_maintenance_is_scheduled_without_template_approval_configuration(): void
    {
        config(['udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => null, 'udo.whatsapp_documented_journey' => false]);
        $schedule = app(Schedule::class);
        $event = collect($schedule->events())->firstWhere('description', 'udo-whatsapp-receipts');
        $this->assertNotNull($event);
        $this->assertTrue($event->filtersPass(app()));
        $this->assertTrue($event->withoutOverlapping);
        $approval = collect($schedule->events())->firstWhere('description', 'udo-whatsapp-first-contact');
        $this->assertFalse($approval->filtersPass(app()));

        $lead = Lead::create([
            'name' => 'Receipt Test', 'language' => 'en', 'source' => 'qr', 'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC'),
        ]);
        $statuses = app(DeliveryStatuses::class);
        $statuses->record(['id' => 'scheduled-match', 'status' => 'delivered', 'timestamp' => now('UTC')->timestamp]);
        $statuses->record(['id' => 'scheduled-expired', 'status' => 'failed']);
        $statuses->record(['id' => 'scheduled-edge', 'status' => 'delivered']);
        DB::table('pending_whatsapp_statuses')->whereIn('provider_id', ['scheduled-match', 'scheduled-expired'])
            ->update(['received_at' => now('UTC')->subDays(8)]);
        $this->freezeTime();
        DB::table('pending_whatsapp_statuses')->where('provider_id', 'scheduled-edge')->update(['received_at' => now('UTC')->subDays(7)]);
        $message = $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'scheduled-match',
            'status' => 'sent', 'payload_redacted' => [], 'sent_at' => now('UTC')->subMinute(),
        ]);
        Http::preventStrayRequests();
        $event->run(app());
        $event->run(app());
        $this->assertSame('delivered', $message->fresh()->status);
        $this->assertNotNull($message->fresh()->provider_delivered_at);
        $this->assertDatabaseMissing('pending_whatsapp_statuses', ['provider_id' => 'scheduled-match']);
        $this->assertDatabaseMissing('pending_whatsapp_statuses', ['provider_id' => 'scheduled-expired']);
        $this->assertDatabaseHas('pending_whatsapp_statuses', ['provider_id' => 'scheduled-edge']);
        config(['udo.whatsapp_waba_id' => '10001']);
        $this->assertTrue($event->filtersPass(app()));
        $this->assertTrue($approval->filtersPass(app()));
    }

    #[TestWith([false, 'text'])]
    #[TestWith([false, 'button'])]
    #[TestWith([true, 'text'])]
    #[TestWith([true, 'button'])]
    public function test_legacy_booking_rejects_unquoted_referral_reply_and_unoffered_slots(bool $flipAfterQuestion, string $replyType): void
    {
        config(['udo.whatsapp_documented_journey' => false, 'udo.slot_strategy' => 'driver_picked']);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Integrity stand', 'locality' => 'Town', 'auto_count' => 18, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Integrity showroom', 'address' => 'Town', 'active' => true]);
        $slot = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => today()->addDays(2), 'time_slot' => '11:00', 'active' => true]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $other = $this->captureQrLead($seller, $stand, '9876543002', 'Another Test Driver');
        $handler = app(InboundMessageHandler::class);
        $handler->handle('integrity-model', $lead->wa_number, 'button', ['button_id' => 'model_select:UDO']);
        $handler->handle('other-integrity-model', $other->wa_number, 'button', ['button_id' => 'model_select:UDO']);
        $question = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_QUESTION)->sole();
        config(['udo.whatsapp_documented_journey' => $flipAfterQuestion]);
        $this->assertSame('ignored', $handler->handle('integrity-bare', $lead->wa_number, 'text', ['text' => 'Yes']));
        $this->assertSame('ignored', $handler->handle('integrity-no', $lead->wa_number, 'text', ['text' => 'No']));
        $beforeOffer = ['list_reply_id' => 'slot_select:'.$slot->id, 'reply_to' => $question->provider_id];
        $this->assertSame('ignored', $handler->handle('integrity-no-offer', $lead->wa_number, 'interactive', $beforeOffer));
        $answer = $replyType === 'text' ? ['text' => 'Yes'] : ['button_id' => 'test_drive_yes'];
        $otherQuestion = $this->driveQuestionId($other);
        $this->assertSame('ignored', $handler->handle('integrity-other-customer-question', $lead->wa_number, $replyType, [...$answer, 'reply_to' => $otherQuestion]));
        $this->travel(25)->hours();
        $event = CarbonImmutable::now('UTC')->subHours(1)->subSeconds(2);
        $this->assertSame('ignored', $handler->handle('integrity-no-timestamp', $lead->wa_number, $replyType, [...$answer, 'reply_to' => $question->provider_id, 'provider_event' => true]));
        foreach (['malformed', (string) now('UTC')->addSecond()->timestamp] as $index => $timestamp) {
            $this->postSignedWebhook(['entry' => [['changes' => [['value' => ['messages' => [[
                'id' => "integrity-invalid-time-{$index}", 'from' => $lead->wa_number, 'type' => 'text',
                'text' => ['body' => 'Yes'], 'timestamp' => $timestamp, 'context' => ['id' => $question->provider_id],
            ]]]]]]]])->assertOk();
            $this->assertNull($lead->messageLogs()->where('provider_id', "integrity-invalid-time-{$index}")->sole()->sent_at);
            $this->assertSame(0, $lead->testDrives()->count());
        }
        $this->assertSame('test_drive_requested', $handler->handle('integrity-yes', $lead->wa_number, $replyType, [...$answer, 'reply_to' => $question->provider_id, 'provider_event' => true], $event));
        $offer = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_SLOT_CHOICE)->sole();
        $pick = ['list_reply_id' => 'slot_select:'.$slot->id];
        $this->assertSame('test_drive_requested', $handler->handle('other-integrity-yes', $other->wa_number, $replyType, [...$answer, 'reply_to' => $otherQuestion]));
        $otherOffer = $other->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_SLOT_CHOICE)->sole();
        $this->assertSame('ignored', $handler->handle('integrity-other-customer-offer', $lead->wa_number, 'interactive', [...$pick, 'reply_to' => $otherOffer->provider_id]));
        $manifest = $offer->payload_redacted;
        $offer->update(['payload_redacted' => [...$manifest, 'slot_offer' => [...$manifest['slot_offer'], 'drive_id' => $other->testDrives()->sole()->id]]]);
        $this->assertSame('ignored', $handler->handle('integrity-other-drive-offer', $lead->wa_number, 'interactive', [...$pick, 'reply_to' => $offer->provider_id]));
        $offer->update(['payload_redacted' => $manifest]);
        $unoffered = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => today()->addDays(2), 'time_slot' => '12:00', 'active' => true]);
        $this->assertSame('ignored', $handler->handle('integrity-unoffered', $lead->wa_number, 'interactive', [
            'list_reply_id' => 'slot_select:'.$unoffered->id, 'reply_to' => $offer->provider_id,
        ]));
        $this->assertSame('ignored', $handler->handle('integrity-wrong-offer', $lead->wa_number, 'interactive', [...$pick, 'reply_to' => $question->provider_id]));
        $slot->update(['active' => false]);
        $this->assertSame('test_drive_slot_unavailable', $handler->handle('integrity-unavailable', $lead->wa_number, 'interactive', [...$pick, 'reply_to' => $offer->provider_id]));
        $this->assertNull($slot->fresh()->test_drive_id);
        $replacement = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_SLOT_CHOICE)->latest('id')->firstOrFail();
        $this->assertNotSame($offer->id, $replacement->id);
        $slot->update(['active' => true]);
        $this->assertSame('ignored', $handler->handle('integrity-superseded', $lead->wa_number, 'interactive', [...$pick, 'reply_to' => $offer->provider_id]));
        $pick = ['list_reply_id' => 'slot_select:'.$unoffered->id];
        $this->assertSame('test_drive_slot_selected', $handler->handle('integrity-slot', $lead->wa_number, 'interactive', [...$pick, 'reply_to' => $replacement->provider_id]));
        $this->assertSame('duplicate_provider_id', $handler->handle('integrity-slot', $lead->wa_number, 'interactive', [...$pick, 'reply_to' => $replacement->provider_id]));
        $this->assertSame($lead->testDrives()->sole()->id, $unoffered->fresh()->test_drive_id);
    }

    #[TestWith([false, 'rejected'])]
    #[TestWith([true, 'rejected'])]
    #[TestWith([false, 'delivery_failed'])]
    #[TestWith([true, 'delivery_failed'])]
    #[TestWith([false, 'interrupted'])]
    #[TestWith([true, 'interrupted'])]
    #[TestWith([false, 'uncertain'])]
    #[TestWith([true, 'uncertain'])]
    public function test_slot_replacement_recovery(bool $documented, string $replacementOutcome): void
    {
        config(['udo.whatsapp_documented_journey' => false, 'udo.slot_strategy' => 'driver_picked']);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Replacement stand', 'locality' => 'Town', 'auto_count' => 18, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Replacement showroom', 'address' => 'Town', 'active' => true]);
        $taken = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => today()->addDays(2), 'time_slot' => '11:00', 'active' => true]);
        $free = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => today()->addDays(2), 'time_slot' => '12:00', 'active' => true]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $handler = app(InboundMessageHandler::class);
        $handler->handle('replacement-model', $lead->wa_number, 'button', ['button_id' => 'model_select:UDO']);
        config(['udo.whatsapp_documented_journey' => $documented]);
        $handler->handle('replacement-yes', $lead->wa_number, 'button', ['button_id' => 'test_drive_yes', 'reply_to' => $this->driveQuestionId($lead)]);
        $offers = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_SLOT_CHOICE);
        $original = (clone $offers)->sole();
        $taken->update(['active' => false]);
        if ($replacementOutcome === 'rejected') {
            app(WhatsAppGateway::class)->failNextPermanent();
        }
        if (in_array($replacementOutcome, ['interrupted', 'uncertain'], true)) {
            Queue::fake([SendWhatsAppMessageJob::class]);
        }
        $pick = fn (TestDriveSlot $slot): array => ['list_reply_id' => 'slot_select:'.$slot->id, 'reply_to' => $original->provider_id];
        $this->assertSame('test_drive_slot_unavailable', $handler->handle('replacement-taken', $lead->wa_number, 'interactive', $pick($taken)));
        $replacement = (clone $offers)->latest('id')->firstOrFail();
        if (in_array($replacementOutcome, ['interrupted', 'uncertain'], true)) {
            if ($replacementOutcome === 'interrupted') {
                $replacement->update(['payload_redacted' => [...$replacement->payload_redacted, 'dispatch_in_flight' => true]]);
            } else {
                config(['udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => null, 'udo.whatsapp_phone_number_id' => '10002',
                    'udo.whatsapp_graph_version' => 'v24.0', 'udo.whatsapp_access_token' => 'synthetic']);
                app()->forgetInstance(WhatsAppGateway::class);
                Http::preventStrayRequests();
                Http::fake(['https://graph.facebook.com/v24.0/10002/messages' => Http::response([], 504)]);
            }
            $job = (new SendWhatsAppMessageJob($replacement->id))->withFakeQueueInteractions();
            app()->call([$job, 'handle']);
            app()->call([$job, 'handle']);
            if ($replacementOutcome === 'uncertain') {
                Http::assertSentCount(1);
                config(['udo.whatsapp_driver' => 'fake']);
                app()->forgetInstance(WhatsAppGateway::class);
            }
            $this->assertSame('slot_dispatch_outcome_unknown', $replacement->fresh()->error_code);
            $this->assertSame('test_drive_slot_unavailable', $handler->handle('replacement-unknown', $lead->wa_number, 'interactive', $pick($free)));
            $this->assertSame(2, (clone $offers)->count());
            $this->assertNull($free->fresh()->test_drive_id);
            $this->authenticate($admin);
            $drive = $lead->testDrives()->sole();
            $this->patchJson("/api/v1/admin/test-drives/{$drive->id}", [
                'showroom_id' => $showroom->id, 'date' => $free->date->toDateString(), 'time_slot' => $free->time_slot,
            ])->assertOk();
            $this->assertSame($showroom->id, $drive->fresh()->showroom_id);

            return;
        }
        if ($replacementOutcome === 'delivery_failed') {
            $this->assertSame('sent', $replacement->status);
            app(DeliveryStatuses::class)->record(['id' => $replacement->provider_id, 'status' => 'failed']);
            $this->assertSame('test_drive_slot_unavailable', $handler->handle('replacement-recover', $lead->wa_number, 'interactive', $pick($free)));
            $this->assertNull($free->fresh()->test_drive_id);
            $fresh = (clone $offers)->latest('id')->firstOrFail();
            $this->assertNotSame($replacement->id, $fresh->id);
            app(DeliveryStatuses::class)->record(['id' => $replacement->provider_id, 'status' => 'delivered', 'timestamp' => now()->timestamp]);
            $this->assertSame('ignored', $handler->handle('replacement-out-of-order', $lead->wa_number, 'interactive',
                [...$pick($free), 'reply_to' => $replacement->provider_id]));
            $this->assertSame('test_drive_slot_selected', $handler->handle('replacement-current', $lead->wa_number, 'interactive',
                [...$pick($free), 'reply_to' => $fresh->provider_id]));

            return;
        }
        $this->assertSame('failed', (clone $offers)->latest('id')->firstOrFail()->status);
        Queue::fake([SendWhatsAppMessageJob::class]);
        $this->assertSame('test_drive_slot_unavailable', $handler->handle('replacement-retry', $lead->wa_number, 'interactive', $pick($taken)));
        $this->assertSame('queued', (clone $offers)->latest('id')->firstOrFail()->status);
        $this->assertSame('test_drive_slot_unavailable', $handler->handle('replacement-another-taken', $lead->wa_number, 'interactive', $pick($taken)));
        $this->assertSame(3, (clone $offers)->count());
        $this->assertSame('test_drive_slot_selected', $handler->handle('replacement-free', $lead->wa_number, 'interactive', $pick($free)));
        $this->assertSame($lead->testDrives()->sole()->id, $free->fresh()->test_drive_id);
    }

    public static function catalogDispatchCases(): array
    {
        return [
            'revoked document' => ['pdf', true, true, false],
            'revoked image' => ['image', true, true, false],
            'revoked template' => ['pdf', false, true, false],
            'authorized document' => ['pdf', true, false, false],
            'authorized image' => ['image', true, false, false],
            'authorized template' => ['pdf', false, false, false],
            'uncertain document' => ['pdf', true, false, true],
        ];
    }

    #[DataProvider('catalogDispatchCases')]
    public function test_catalog_final_dispatch_rechecks_approval_and_does_not_resend_unknown_outcomes(string $type, bool $session, bool $revoke, bool $uncertain): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Catalog stand', 'locality' => 'Town', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $model = $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Catalog Driver');
        $lead->update(['status' => LeadStatus::ModelSelected, 'model_id' => $model->id]);
        $asset = CatalogAsset::where('model_id', $model->id)->sole();
        if ($type === 'image') {
            $asset->update(['file_type' => 'image', 'storage_key' => 'audit/catalog.png', 'original_name' => 'catalog.png']);
            Storage::disk('local')->put($asset->storage_key, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X3ioAAAAASUVORK5CYII='));
        }
        if ($session) {
            $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'status' => 'delivered', 'payload_redacted' => [], 'sent_at' => now()]);
        }

        config(['udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => null,
            'udo.whatsapp_graph_version' => 'v24.0', 'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_access_token' => 'synthetic']);
        app()->forgetInstance(WhatsAppGateway::class);
        Queue::fake([SendWhatsAppMessageJob::class]);
        Http::preventStrayRequests();
        $submitted = 0;
        Http::fake([
            'https://graph.facebook.com/v24.0/10002/media' => function () use ($asset, $revoke) {
                if ($revoke) {
                    DB::transaction(fn () => CatalogAsset::lockForUpdate()->findOrFail($asset->id)->update(['approved' => false]));
                }

                return Http::response(['id' => 'prepared-media']);
            },
            'https://graph.facebook.com/v24.0/10002/messages' => function () use (&$submitted, $uncertain) {
                $submitted++;

                return $uncertain ? Http::response(['error' => ['code' => 130429]], 504) : Http::response(['messages' => [['id' => 'wamid.catalog-authorized']]]);
            },
        ]);
        $log = app(OutboundMessageService::class)->queueCatalog($lead, $model, 'catalog-integrity');
        $send = fn () => app()->call([(new SendWhatsAppMessageJob($log->id))->withFakeQueueInteractions(), 'handle']);
        $send();
        $send();
        $this->assertSame($revoke ? 0 : 1, $submitted);
        $this->assertSame($revoke ? 'asset_unapproved' : ($uncertain ? 'catalog_dispatch_outcome_unknown' : null), $log->fresh()->error_code);
        $this->assertSame($revoke || $uncertain ? 'failed' : 'sent', $log->fresh()->status);
    }

    #[DataProvider('promptReplyTypes')]
    public function test_whatsapp_journey_recovers_failed_prompts_without_recording_early_replies(string $replyType): void
    {
        config(['udo.whatsapp_documented_journey' => true]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $other = $this->staff(StaffRole::Salesperson, '+919333333303');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $inbound = app(InboundMessageHandler::class);
        $reply = fn (string $id, string $button) => $inbound->handle($id, $lead->wa_number, 'interactive', ['button_id' => $button]);
        $messages = fn (string $purpose) => $lead->messageLogs()->where('payload_redacted->logical_template', $purpose);

        $this->assertSame('model_selected', $reply('recover-model', 'model_select:UDO'));
        $messages(TemplateRegistry::PURCHASE_INTEREST)->update(['status' => 'failed', 'provider_id' => null]);
        $this->assertSame('ignored', $reply('recover-interest-early', 'purchase_interest:yes'));
        $this->assertNull($lead->fresh()->purchase_interest);
        $this->assertEquals(2, $messages(TemplateRegistry::PURCHASE_INTEREST)->count());
        $messages(TemplateRegistry::PURCHASE_INTEREST)->latest('id')->firstOrFail()
            ->update(['status' => 'failed', 'provider_id' => null, 'error_code' => 'template_unmapped']);
        $journey = app(WhatsAppJourney::class);
        $templates = app(TemplateRegistry::class);
        $journey->resumeMappedPrompts($templates);
        $this->assertEquals(2, $messages(TemplateRegistry::PURCHASE_INTEREST)->count());
        $settings = AppSetting::singleton();
        $settings->update(['template_map' => [
            ...$settings->template_map,
            TemplateRegistry::PURCHASE_INTEREST => ['name' => 'udo_purchase_interest', 'language' => 'en'],
        ]]);
        $journey->resumeMappedPrompts($templates);
        $journey->resumeMappedPrompts($templates);
        $this->assertEquals(3, $messages(TemplateRegistry::PURCHASE_INTEREST)->count());
        $this->assertSame('purchase_interest_recorded', $reply('recover-interest', 'purchase_interest:yes'));

        $question = $messages(TemplateRegistry::TEST_DRIVE_QUESTION)->sole();
        $supersededProviderId = $question->provider_id;
        $metadata = $question->payload_redacted;
        unset($metadata['dispatch_started_at']);
        $question->update(['status' => 'queued', 'provider_id' => null, 'payload_redacted' => $metadata]);
        $this->assertSame('ignored', $inbound->handle('recover-drive-early', $lead->wa_number, 'text', ['text' => 'Yes']));
        $this->assertNull($lead->fresh()->test_drive_response);
        $messages(TemplateRegistry::TEST_DRIVE_QUESTION)->update(['status' => 'failed']);
        $this->assertSame('ignored', $reply('recover-drive-retry', 'test_drive_yes'));
        $this->assertSame('ignored', $inbound->handle(
            'recover-drive-delayed', $lead->wa_number, 'text', ['text' => 'Yes'], CarbonImmutable::now('UTC')->subMinute(),
        ));
        $this->assertSame('ignored', $inbound->handle(
            'recover-drive-wrong-context', $lead->wa_number, 'button',
            ['button_id' => 'test_drive_yes', 'reply_to' => $supersededProviderId],
        ));
        $question = $messages(TemplateRegistry::TEST_DRIVE_QUESTION)->latest('id')->firstOrFail();
        $context = $question->provider_id;
        $receivedAt = now('UTC')->timestamp;
        $question->update([
            'status' => 'queued', 'provider_id' => null, 'sent_at' => null,
            'payload_redacted' => [...$question->payload_redacted, 'dispatch_in_flight' => true],
        ]);
        $payload = ['entry' => [['changes' => [['value' => ['messages' => [[
            'id' => 'recover-drive', 'from' => $lead->wa_number, 'timestamp' => (string) $receivedAt,
            ...match ($replyType) {
                'button' => ['type' => 'button', 'context' => ['id' => $context], 'button' => ['payload' => 'test_drive_no']],
                'quote' => ['type' => 'text', 'context' => ['id' => $context], 'text' => ['body' => 'No']],
                default => ['type' => 'text', 'text' => ['body' => 'No']],
            },
        ]]]]]]]];
        $this->postSignedWebhook($payload)->assertStatus($replyType === 'plain' ? 200 : 503);
        if ($replyType !== 'plain') {
            $this->assertDatabaseMissing('message_logs', ['provider_id' => 'recover-drive']);
        }
        $this->assertNull($lead->fresh()->test_drive_response);
        $this->travel(3)->seconds();
        $question->update(['status' => 'sent', 'provider_id' => $context, 'sent_at' => now('UTC')]);
        $this->postSignedWebhook($payload)->assertOk();
        $this->postSignedWebhook($payload)->assertOk();
        if ($replyType === 'plain') {
            $this->assertNull($lead->fresh()->test_drive_response);
            $this->assertSame('test_drive_declined', $inbound->handle('recover-drive-confirmed', $lead->wa_number, 'button', [
                'button_id' => 'test_drive_no', 'reply_to' => $context,
            ]));
        }
        $this->assertSame(LeadStatus::TestDriveDeclined, $lead->fresh()->status);
        $this->assertSame(1, $lead->messageLogs()->where('provider_id', 'recover-drive')->count());

        $messages(TemplateRegistry::DECLINE_THANKS)->update(['status' => 'failed', 'provider_id' => null]);
        $this->assertSame('finance_assistance_recorded', $reply('recover-finance', 'finance_assistance:no'));
        $this->assertEquals(2, $messages(TemplateRegistry::DECLINE_THANKS)->count());
        $reply('recover-finance-repeat', 'finance_assistance:no');
        $this->assertEquals(2, $messages(TemplateRegistry::DECLINE_THANKS)->count());

        $task = DB::table('whatsapp_follow_up_tasks')->where('lead_id', $lead->id)->sole();
        $this->authenticate($other);
        $this->getJson('/api/v1/whatsapp-follow-ups')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/whatsapp-follow-ups/{$task->id}/complete")->assertNotFound();
        $this->authenticate($seller);
        $this->getJson('/api/v1/whatsapp-follow-ups')->assertOk()->assertJsonPath('data.0.id', $task->id);
        $this->postJson("/api/v1/whatsapp-follow-ups/{$task->id}/complete")->assertNoContent();
        $this->postJson("/api/v1/whatsapp-follow-ups/{$task->id}/complete")->assertNoContent();
        $this->getJson('/api/v1/whatsapp-follow-ups')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('whatsapp_follow_up_tasks', 1);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'follow_up.completed')->count());
    }

    #[TestWith([TemplateRegistry::FIRST_CONTACT, 'open_udo_menu', 'button'])]
    #[TestWith([TemplateRegistry::FIRST_CONTACT_REFERRAL, 'open_udo_menu', 'button'])]
    #[TestWith([TemplateRegistry::FIRST_CONTACT, 'model_select:UDO', 'button'])]
    #[TestWith([TemplateRegistry::FIRST_CONTACT, 'model_select:UDO', 'interactive'])]
    #[TestWith([TemplateRegistry::FIRST_CONTACT, 'model_select:UDO', 'interactive', true])]
    public function test_early_vehicle_reply_waits_for_welcome_receipt_and_replays_once(string $logical, string $action, string $type, bool $secondStep = false): void
    {
        Queue::fake();
        config([
            'udo.whatsapp_driver' => 'fake', 'udo.whatsapp_app_secret' => 'vehicle-test',
            'udo.whatsapp_documented_journey' => true, 'udo.client_whatsapp_journey' => true,
        ]);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $model = $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $this->assertSame(LeadStatus::New, $lead->status);
        $welcome = $lead->messageLogs()->sole();
        if ($secondStep) {
            $welcome->update(['status' => 'sent', 'provider_id' => 'wamid.first', 'sent_at' => now('UTC')]);
            app(LeadStateMachine::class)->transition($lead, LeadStatus::WhatsappSent);
            $this->assertSame('vehicle_menu_requested', app(InboundMessageHandler::class)->handle(
                'wamid.open', $lead->wa_number, 'button', ['button_id' => 'open_udo_menu', 'reply_to' => 'wamid.first'],
            ));
            $welcome = $lead->messageLogs()->where('transition_key', "vehicle_menu:{$lead->id}")->sole();
        }
        $outboundCount = $secondStep ? 2 : 1;
        $this->travel(5)->seconds();
        $started = now('UTC')->timestamp;
        $meta = [...$welcome->payload_redacted, 'logical_template' => $logical, 'dispatch_started_at' => $started];
        $welcome->update(['payload_redacted' => $meta]);
        $post = function (string $id, int $timestamp, string $context = 'wamid.welcome') use ($type, $action, $lead) {
            $message = [
                'id' => $id, 'from' => ltrim($lead->wa_number, '+'), 'timestamp' => (string) $timestamp,
                'type' => $type, 'context' => ['id' => $context],
                $type => $type === 'button' ? ['payload' => $action] : ['list_reply' => ['id' => $action]],
            ];

            return $this->postSignedWebhook(['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]]);
        };

        $post('wamid.queued', $started)->assertOk();
        $welcome->update(['payload_redacted' => [...$meta, 'dispatch_in_flight' => true, 'consent_id' => $meta['consent_id'] + 1]]);
        $post('wamid.wrong-consent', $started)->assertOk();
        $welcome->update(['payload_redacted' => [...$meta, 'dispatch_in_flight' => true]]);
        $post('wamid.stale', $started - 1)->assertOk();
        $post('wamid.early', $started)->assertStatus(503)->assertJsonPath('status', 'retry');
        $this->assertDatabaseMissing('message_logs', ['provider_id' => 'wamid.early']);
        $this->assertSame($outboundCount, $lead->messageLogs()->where('direction', 'out')->count());

        $this->travel(2)->seconds();
        $welcome->update([
            'status' => 'sent', 'sent_at' => now('UTC'), 'provider_id' => 'wamid.welcome',
            'payload_redacted' => [...$meta, 'dispatch_in_flight' => false],
        ]);
        if (! $secondStep) {
            app(LeadStateMachine::class)->transition($lead, LeadStatus::WhatsappSent);
        }
        $post('wamid.unrelated', $started, 'wamid.other')->assertOk();
        $this->assertSame($outboundCount, $lead->messageLogs()->where('direction', 'out')->count());
        $post('wamid.early', $started)->assertOk();
        $post('wamid.early', $started)->assertOk();
        $this->assertSame(1, $lead->messageLogs()->where('provider_id', 'wamid.early')->count());
        $next = $lead->messageLogs()->where('direction', 'out')->where('id', '>', $welcome->id)->sole();
        $menu = $action === 'open_udo_menu';
        $this->assertSame($menu ? "vehicle_menu:{$lead->id}" : "model_selected:{$lead->id}:{$model->id}", $next->transition_key);
        $this->assertSame($menu ? LeadStatus::WhatsappSent : LeadStatus::ModelSelected, $lead->fresh()->status);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_qr_welcome_checks_uncached_approval_without_waiting_for_the_minute_scheduler(bool $withStand): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v24.0/10001/message_templates*' => Http::response([
                'data' => [['name' => 'udo_first_contact', 'language' => 'en', 'status' => 'APPROVED']],
            ]),
            'https://graph.facebook.com/v24.0/10002/messages' => Http::response(['messages' => [['id' => 'wamid.immediate-welcome']]]),
        ]);
        $this->configureTemplates($this->staff(StaffRole::Admin, '+919333333301'));
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);

        $lead = $this->captureQrLead($seller, $withStand ? $stand : null, '9876543001', 'Test Driver');

        $this->assertSame($withStand ? $stand->id : null, $lead->stand_id);
        $this->assertSame(LeadStatus::WhatsappSent, $lead->fresh()->status);
        $this->assertSame('wamid.immediate-welcome', $lead->messageLogs()->sole()->provider_id);
        app(OutboundMessageService::class)->queueFirstContact($lead);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'template.name') === 'udo_first_contact'
            && data_get($request->data(), 'template.components.0.parameters.*.text') === ['Test Driver', $withStand ? 'Town Hall' : 'CAI Mahindra']);
    }

    public function test_cloud_welcome_waits_for_approval_and_resumes_without_another_scan(): void
    {
        VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true, 'sort_order' => 1]);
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
        Http::assertSentCount(1);
        $this->assertSame(0, $welcomeAttempts);
        $this->assertFalse($lead->messageLogs()->exists());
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

    public function test_chatbot_hi_precedes_pending_qr_first_contact_and_does_not_consume_the_vehicle_menu(): void
    {
        VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true, 'sort_order' => 1]);
        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token', 'udo.chatbot.enabled' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/v24.0/10002/messages' => Http::sequence()
            ->push(['messages' => [['id' => 'wamid.welcome']]])
            ->push(['messages' => [['id' => 'wamid.vehicle']]])]);
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $inbound = app(InboundMessageHandler::class);
        $receivedAt = CarbonImmutable::now('UTC');
        $greet = fn () => $inbound->handle('wamid.greet', $lead->wa_number, 'text', ['text' => ' Hi '], $receivedAt);
        $this->assertSame('chat_welcome_queued', $greet());
        $this->assertSame('duplicate_provider_id', $greet());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => data_get($request->data(), 'interactive.action.buttons.*.reply.title') === ['Sales', 'Service']);
        $this->assertSame(LeadStatus::New, $lead->fresh()->status);
        $this->assertSame('first_contact_queued', $inbound->handle('wamid.next', $lead->wa_number, 'text', ['text' => 'UDO'], $receivedAt));
        $this->assertSame(LeadStatus::WhatsappSent, $lead->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_cloud_inbound_text_queues_the_udo_menu_while_template_approval_is_pending(): void
    {
        VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => true, 'sort_order' => 1]);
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
        $inbound->handle('wamid.hello', $lead->wa_number, 'text', ['text' => 'Hi'], CarbonImmutable::now('UTC'));
        $this->travel(2)->seconds();
        $inbound->handle('wamid.model', $lead->wa_number, 'interactive', [
            'list_reply_id' => 'model_select:UDO', 'reply_to' => 'wamid.udo-menu',
        ], CarbonImmutable::now('UTC'));

        $this->assertSame(LeadStatus::CatalogSent, $lead->fresh()->status);
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'document.id') === 'demo-catalog-media');
        Http::assertSent(fn ($request): bool => data_get($request->data(), 'interactive.action.buttons.1.reply.id') === 'test_drive_no');

        $this->travel(2)->seconds();
        $inbound->handle('wamid.decline', $lead->wa_number, 'interactive', ['button_id' => 'test_drive_no', 'reply_to' => $this->driveQuestionId($lead)], CarbonImmutable::now('UTC'));
        $this->assertSame(LeadStatus::TestDriveDeclined, $lead->fresh()->status);
        $this->assertSame('session_text', $lead->messageLogs()->where('direction', 'out')->latest('id')->firstOrFail()->message_type);

        $sent = Http::recorded(fn ($request) => data_get($request->data(), 'type') === 'text')->sole();
        $this->assertMatchesRegularExpression('~https://wa\.me/15551599477\?text=[^\s]+~', data_get($sent[0]->data(), 'text.body'));
        preg_match('~https://wa\.me/15551599477\?text=([^\s]+)~', data_get($sent[0]->data(), 'text.body'), $link);
        $optIn = str_replace('[type your full name]', 'Referred Driver', rawurldecode($link[1]));
        $receivedAt = CarbonImmutable::now('UTC');
        $this->assertSame('unknown_lead', $inbound->handle('wamid.tampered', '9876543002', 'text', ['text' => str_replace('I agree', 'I do not agree', $optIn)], $receivedAt));
        $this->assertSame('referral_captured', $inbound->handle('wamid.referred', '9876543002', 'text', ['text' => $optIn], $receivedAt));
        $inbound->handle('wamid.referred', '9876543002', 'text', ['text' => $optIn], $receivedAt);
        $referred = Lead::where('wa_number', '+919876543002')->sole();
        $this->assertSame($lead->id, $referred->referrer_lead_id);
        $this->assertSame($seller->id, $referred->salesperson_id);
        $this->assertSame('whatsapp_referral', $referred->consents()->sole()->channel);
        $this->assertSame('wamid.referred-menu', $referred->messageLogs()->where('direction', 'out')->sole()->provider_id);
    }

    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    public function test_driver_picked_finance_waits_for_confirmation_and_respects_existing_answers(bool $available, bool $alreadyAnswered): void
    {
        config(['udo.whatsapp_documented_journey' => true, 'udo.client_whatsapp_journey' => true, 'udo.slot_strategy' => 'driver_picked']);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Test showroom', 'address' => 'Town', 'active' => true]);
        $date = now('Asia/Kolkata')->addDay()->toDateString();
        $slot = TestDriveSlot::create(['showroom_id' => $showroom->id, 'date' => $date, 'time_slot' => '11:00', 'active' => $available]);
        $this->configureTemplates($admin);
        $this->createModelWithApprovedAsset($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $handler = app(InboundMessageHandler::class);
        $reply = fn (string $id, string $button) => $handler->handle($id, $lead->wa_number, 'interactive', ['button_id' => $button]);
        $reply('menu', 'open_udo_menu');
        $reply('model', 'model_select:UDO');
        $reply('purchase', 'purchase_interest:yes');
        if ($alreadyAnswered) {
            $lead->update(['finance_assistance' => true]);
        }
        $gateway = app(WhatsAppGateway::class);
        $gateway->reset();
        $this->assertSame('test_drive_requested', $handler->handle('drive', $lead->wa_number, 'interactive', [
            'button_id' => 'test_drive_yes', 'reply_to' => $this->driveQuestionId($lead),
        ]));
        $drive = $lead->testDrives()->sole();
        $journey = app(WhatsAppJourney::class);
        $journey->retryOutstandingOffers($lead->fresh());
        $this->assertNull($journey->latestAttempt($lead, TemplateRegistry::FINANCE_ASSISTANCE));
        $offer = collect($gateway->sent())->sole();
        if ($available) {
            $this->assertSame('interactive_list', $offer['method']);
            $this->assertStringContainsString('received your Mahindra UDO test-drive request', $offer['payload']['body']);
            $this->assertSame(['slot_select:'.$slot->id], array_column($offer['payload']['sections'][0]['rows'], 'id'));
            $selection = ['list_reply_id' => 'slot_select:'.$slot->id, 'reply_to' => $journey->slotOffers($lead, $drive->id)->sole()->provider_id];
            $this->assertSame('test_drive_slot_selected', $handler->handle('slot', $lead->wa_number, 'interactive', $selection));
            $this->assertSame($drive->id, $slot->fresh()->test_drive_id);
        } else {
            $this->assertSame('text', $offer['method']);
            $this->assertStringContainsString('Staff will confirm', $offer['payload']['body']);
            app(TestDriveService::class)->assignOrConfirm($drive, $showroom, $date, '16:00', $admin);
        }
        $this->assertSame(LeadStatus::TestDriveScheduled, $lead->fresh()->status);
        $journey->retryOutstandingOffers($lead->fresh());
        $this->assertSame($alreadyAnswered ? ['interactive_list', 'template'] : [$offer['method'], 'template', 'reply_buttons'], array_column($gateway->sent(), 'method'));
        $this->assertSame('udo_test_drive_confirmation', $gateway->sent()[1]['payload']['template_name']);
        if (! $alreadyAnswered) {
            $this->assertSame('finance_assistance:yes', $gateway->sent()[2]['payload']['buttons'][0]['id']);
            $this->assertFalse($journey->closingMessageSent($lead));
            $finance = $journey->latestAttempt($lead, TemplateRegistry::FINANCE_ASSISTANCE);
            $this->assertSame('finance_assistance_recorded', $handler->handle('drive-finance', $lead->wa_number, 'interactive', [
                'button_id' => 'finance_assistance:yes', 'reply_to' => $finance->provider_id,
            ]));
            $this->assertCount(3, $gateway->sent());
            $this->assertFalse($journey->closingMessageSent($lead));
        }
    }

    public function test_decline_sends_a_button_that_opens_the_signed_web_referral_form(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        app(OutboundMessageService::class)->queueTestDriveQuestion($lead, 'referral-fixture:drive');

        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token', 'udo.referral_intake' => 'web',
            'udo.public_url' => 'https://staging.example.test',
        ]);
        app()->forgetInstance(WhatsAppGateway::class);
        Http::fake([
            'https://graph.facebook.com/v24.0/10002/messages' => Http::response(['messages' => [['id' => 'wamid.web-referral-button']]]),
        ]);

        app(InboundMessageHandler::class)->handle(
            'wamid.referral-decline', $lead->wa_number, 'interactive', ['button_id' => 'test_drive_no', 'reply_to' => $this->driveQuestionId($lead)], CarbonImmutable::now('UTC'),
        );

        [$request] = Http::recorded()->sole();
        $payload = $request->data();
        $url = data_get($payload, 'interactive.action.parameters.url');
        $this->assertSame(LeadStatus::TestDriveDeclined, $lead->fresh()->status);
        $this->assertSame('cta_url', data_get($payload, 'interactive.type'));
        $this->assertSame('cta_url', data_get($payload, 'interactive.action.name'));
        $this->assertSame('Open referral form', data_get($payload, 'interactive.action.parameters.display_text'));
        $this->assertStringContainsString('may be eligible for rewards', data_get($payload, 'interactive.body.text'));
        $this->assertStringStartsWith("https://staging.example.test/p/r/{$lead->id}?", $url);
        $this->assertStringNotContainsString($url, data_get($payload, 'interactive.body.text'));
        $this->assertDatabaseHas('message_logs', ['provider_id' => 'wamid.web-referral-button', 'message_type' => 'session_url_button']);
        $this->get($url)->assertOk()
            ->assertSee('Test invited you')
            ->assertSee('WhatsApp mobile number')
            ->assertSee('I agree to receive these WhatsApp updates.');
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

    #[TestWith(['open', ['text']])]
    #[TestWith(['expired', ['template']])]
    #[TestWith(['closed_during_review', ['template']])]
    #[TestWith(['rejected_session', ['text', 'template']])]
    #[TestWith(['stop_before_fallback', ['text']])]
    #[TestWith(['unresolved_parameter', ['template']])]
    #[TestWith(['uncertain', ['text']])]
    #[TestWith(['pending', []])]
    #[TestWith(['stop', []])]
    #[TestWith(['reassigned', []])]
    public function test_mapped_booking_uses_approved_copy_only_for_an_eligible_open_chat(string $scenario, array $expectedTypes): void
    {
        $this->freezeTime();
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Demo showroom', 'address' => 'Demo Road', 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $lead->update(['status' => LeadStatus::TestDriveRequested]);
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now('UTC')]);
        $lead->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'status' => 'delivered',
            'sent_at' => $scenario === 'expired' ? now('UTC')->subDay() : now('UTC')->subSeconds(141),
            'payload_redacted' => [],
        ]);
        $this->enableMappedCloud();
        Http::fake([
            'https://graph.facebook.com/v24.0/10003/message_templates*' => function () use ($scenario, $lead, $drive) {
                if ($scenario === 'stop') {
                    $lead->consents()->update(['withdrawn_at' => now('UTC')]);
                } elseif ($scenario === 'reassigned') {
                    TestDrive::whereKey($drive->id)->update(['confirmation_message_id' => null]);
                } elseif ($scenario === 'closed_during_review') {
                    $this->travel(1)->day();
                }
                $body = 'Hi {{driver_name}}, confirmed for {{date}} at {{time_slot}}. {{showroom_name}}, {{showroom_address}}.';

                return Http::response(['data' => [[
                    'name' => 'udo_test_drive_confirmation', 'language' => 'en',
                    'status' => $scenario === 'pending' ? 'PENDING' : 'APPROVED',
                    'components' => [
                        ['type' => 'BODY', 'text' => $body.($scenario === 'unresolved_parameter' ? '{{extra}}' : '')],
                        ['type' => 'FOOTER', 'text' => 'Bring your driving licence.'],
                    ],
                ]]]);
            },
            'https://graph.facebook.com/v24.0/10004/messages' => function ($request) use ($scenario, $lead) {
                if ($scenario === 'uncertain') {
                    return Http::response(['error' => ['code' => 131047]], 503);
                }
                if ($scenario === 'stop_before_fallback' && $request['type'] === 'text') {
                    $lead->consents()->update(['withdrawn_at' => now('UTC')]);

                    return Http::response(['error' => ['code' => 131047]], 400);
                }
                if ($scenario === 'rejected_session' && $request['type'] === 'text') {
                    return Http::response(['error' => ['code' => 131047]], 400);
                }

                return Http::response(['messages' => [['id' => 'wamid.booking']]]);
            },
        ]);

        app(TestDriveService::class)->assignOrConfirm($drive, $showroom, '2026-12-21', '10:30 AM IST', $admin);
        $attempt = $lead->messageLogs()->where('template_name', 'udo_test_drive_confirmation')->sole();
        app()->call([new SendWhatsAppMessageJob($attempt->id), 'handle']);

        $sends = Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'));
        $this->assertSame($expectedTypes, $sends->map(fn ($pair) => $pair[0]['type'])->values()->all());
        if (in_array('text', $expectedTypes, true)) {
            $this->assertSame("Hi Test Driver, confirmed for 2026-12-21 at 10:30 AM IST. Demo showroom, Demo Road.\nBring your driving licence.",
                data_get($sends->first()[0]->data(), 'text.body'));
        }
        if (in_array('template', $expectedTypes, true)) {
            $this->assertSame('date', data_get($sends->last()[0]->data(), 'template.components.0.parameters.1.parameter_name'));
        }
        $error = match ($scenario) {
            'uncertain' => MessageLog::OUTCOME_UNKNOWN,
            'pending' => TemplateRegistry::APPROVAL_PENDING,
            'reassigned' => 'slot_superseded',
            'stop', 'stop_before_fallback' => 'consent_withdrawn',
            default => null,
        };
        $this->assertSame($error, $attempt->error_code);
        $this->assertSame($error === null ? LeadStatus::TestDriveScheduled : LeadStatus::TestDriveRequested, $lead->fresh()->status);
    }

    public function test_mapped_booking_question_and_order_use_approved_buttons_and_text_in_an_open_chat(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'status' => 'delivered', 'sent_at' => now('UTC'), 'payload_redacted' => []]);
        $this->enableMappedCloud();
        config(['udo.client_whatsapp_journey' => true]);
        AppSetting::singleton()->update(['template_map' => [
            'vehicle_booking_question' => ['name' => 'book', 'language' => 'en'],
            'order_confirmed' => ['name' => 'order', 'language' => 'en'],
        ]]);
        Http::fake([
            'https://graph.facebook.com/v24.0/10003/message_templates*' => function ($request) {
                $name = $request['name'];
                $components = [['type' => 'BODY', 'text' => $name === 'book' ? 'Proceed with booking?' : 'Order confirmed.']];
                if ($name === 'book') {
                    $components[] = ['type' => 'FOOTER', 'text' => 'Reply STOP to opt out.'];
                    $components[] = ['type' => 'BUTTONS', 'buttons' => [
                        ['type' => 'QUICK_REPLY', 'text' => 'Yes'], ['type' => 'QUICK_REPLY', 'text' => 'No'],
                    ]];
                } else {
                    $components[0]['text'] .= "\nReply STOP to opt out.";
                }

                return Http::response(['data' => [['name' => $name, 'language' => 'en', 'status' => 'APPROVED', 'components' => $components]]]);
            },
            'https://graph.facebook.com/v24.0/10004/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.ask']]])->push(['messages' => [['id' => 'wamid.order']]]),
        ]);

        $outbound = app(OutboundMessageService::class);
        $outbound->queueCustomerTemplate($lead, 'vehicle_booking_question', 'booking:1');
        $outbound->queueCustomerTemplate($lead, 'order_confirmed', 'order:1');

        Http::assertSent(fn ($request) => data_get($request->data(), 'interactive.body.text') === 'Proceed with booking?'
            && data_get($request->data(), 'interactive.action.buttons.*.reply.id') === ['booking_response:yes', 'booking_response:no']);
        Http::assertSent(fn ($request) => data_get($request->data(), 'text.body') === 'Order confirmed.');
        $this->assertSame('session_reply_buttons', MessageLog::where('provider_id', 'wamid.ask')->sole()->message_type);
        $this->assertSame('session_text', MessageLog::where('provider_id', 'wamid.order')->sole()->message_type);
    }

    public function test_mapped_notices_use_the_recipient_window_and_keep_unsupported_formats_native(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Town Hall', 'locality' => 'Central', 'auto_count' => 18, 'active' => true]);
        $lead = $this->captureQrLead($seller, $stand, '9876543001', 'Test Driver');
        $other = $this->captureQrLead($seller, $stand, '9876543002', 'Second Driver');
        $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'status' => 'delivered', 'sent_at' => now('UTC'), 'payload_redacted' => []]);
        $this->enableMappedCloud();
        config(['udo.client_whatsapp_journey' => true, 'udo.referrer_whatsapp_notices' => true]);
        AppSetting::singleton()->update(['template_map' => [
            'advance_payment_received' => ['name' => 'paid', 'language' => 'en'],
            'bonus_payout_update' => ['name' => 'payout', 'language' => 'en'],
            'order_confirmed' => ['name' => 'order_media', 'language' => 'en'],
        ]]);
        Http::fake([
            'https://graph.facebook.com/v24.0/10003/message_templates*' => function ($request) {
                $components = match ($request['name']) {
                    'paid' => [['type' => 'BODY', 'text' => 'Advance received.']],
                    'payout' => [['type' => 'BODY', 'text' => 'Status {{2}} for {{1}}.']],
                    'order_media' => [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Order confirmed.']],
                };

                return Http::response(['data' => [['name' => $request['name'], 'language' => 'en', 'status' => 'APPROVED', 'components' => $components]]]);
            },
            'https://graph.facebook.com/v24.0/10004/messages' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.paid']]])->push(['messages' => [['id' => 'wamid.payout']]])
                ->push(['messages' => [['id' => 'wamid.other']]])->push(['messages' => [['id' => 'wamid.media']]]),
        ]);

        $fields = ['bonus_status' => 'paid', 'bonus_type' => 'purchase'];
        $outbound = app(OutboundMessageService::class);
        $outbound->queueCustomerTemplate($lead, 'advance_payment_received', 'advance:1');
        $outbound->queueReferrerNotice($lead, TemplateRegistry::BONUS_PAYOUT_UPDATE, 'payout:1', $fields);
        $outbound->queueReferrerNotice($other, TemplateRegistry::BONUS_PAYOUT_UPDATE, 'payout:2', $fields);
        $outbound->queueCustomerTemplate($lead, 'order_confirmed', 'order:1');

        $sends = Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'))->values();
        $this->assertCount(4, $sends);
        $this->assertSame('Advance received.', $sends[0][0]['text']['body']);
        $this->assertSame('Status paid for purchase.', $sends[1][0]['text']['body']);
        $this->assertSame('payout', $sends[2][0]['template']['name']);
        $this->assertSame('order_media', $sends[3][0]['template']['name']);
    }

    private function enableMappedCloud(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud', 'udo.whatsapp_waba_id' => '10003',
            'udo.whatsapp_phone_number_id' => '10004', 'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_access_token' => 'test-token',
        ]);
        app()->forgetInstance(WhatsAppGateway::class);
        Http::preventStrayRequests();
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
                            'timestamp' => (string) now('UTC')->timestamp,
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
                            'context' => ['id' => $this->driveQuestionId($lead)],
                            'timestamp' => (string) now('UTC')->timestamp,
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
            'timestamp' => (string) now('UTC')->timestamp,
            'context' => ['id' => $this->driveQuestionId($lead)],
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
        $inbound->handle('wamid.in.no1', $leadNo->wa_number, 'interactive', ['button_id' => 'test_drive_no', 'reply_to' => $this->driveQuestionId($leadNo)]);

        $leadNo->refresh();
        $this->assertSame(LeadStatus::TestDriveDeclined, $leadNo->status);
        $this->assertDatabaseMissing('test_drives', ['lead_id' => $leadNo->id]);
        $lastSent = $gateway->sent()[count($gateway->sent()) - 1];
        $this->assertSame('udo_decline_thanks', $lastSent['payload']['template_name']);
        $this->assertArrayNotHasKey('referral_link', $lastSent['payload']['placeholders']);

        // Lead 2 requests drive -> scheduled -> no_show -> rescheduled -> scheduled.
        $leadResched = $this->captureQrLead($salesperson, $stand, '9876543003', 'Resched Driver');
        $inbound->handle('wamid.in.m2', $leadResched->wa_number, 'interactive', ['list_reply_id' => 'UDO']);
        $inbound->handle('wamid.in.yes2', $leadResched->wa_number, 'interactive', ['button_id' => 'test_drive_yes', 'reply_to' => $this->driveQuestionId($leadResched)]);

        $drive = TestDrive::where('lead_id', $leadResched->id)->firstOrFail();
        $requestTime = now('UTC')->subDay()->startOfMinute();
        $drive->forceFill(['created_at' => $requestTime, 'booked_at' => $requestTime])->save();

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
        $drive->refresh();
        $this->assertTrue($drive->created_at->equalTo($requestTime));
        $this->assertTrue($drive->booked_at->greaterThan($requestTime));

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
        $this->authenticate($salesperson);
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('data.today_test_drives', 1);
        $this->getJson('/api/v1/leads?dashboard_filter=today_drives')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $leadResched->id);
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
        $this->authenticate($salesperson);
        $this->patchJson("/api/v1/admin/assets/{$assetId}", ['approved' => true])->assertForbidden();
        $this->assertFalse($asset->fresh()->approved);
        $this->authenticate($admin);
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
        $this->patchJson("/api/v1/admin/assets/{$assetId}", ['approved' => false])
            ->assertOk()->assertJsonPath('data.approved', false);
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

        $this->assertSame('test_drive_requested', $inbound->handle('wamid.yes.1', $lead->wa_number, 'interactive', ['button_id' => 'test_drive_yes', 'reply_to' => $this->driveQuestionId($lead)]));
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
            ->assertDontSee('15 Dec 2026 · 11:00 AM');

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

    public function test_workspace_business_settings_leave_whatsapp_setup_intact(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333317');
        $existingMap = [
            'first_contact' => ['name' => 'welcome_en', 'language' => 'en_US'],
            'first_contact:ta' => ['name' => 'welcome_ta', 'language' => 'ta'],
        ];
        AppSetting::singleton()->update(['template_map' => $existingMap, 'whatsapp_waba_ids' => ['10001']]);

        $this->actingAs($admin, 'web')->patch('/admin/settings', [
            'bonus_test_drive_amount' => '400',
            'bonus_purchase_amount' => '200',
            'retention_days' => '45',
            'vehicle_brands' => 'TVS, Mahindra',
        ])->assertRedirect('/admin/settings');

        $settings = AppSetting::singleton();
        $this->assertSame($existingMap, $settings->template_map);
        $this->assertSame(['10001'], $settings->whatsapp_waba_ids);
        $this->assertSame(['TVS', 'Mahindra'], $settings->vehicle_brands);
        $this->assertSame('400.00', $settings->bonus_test_drive_amount);
        $this->assertSame(45, $settings->retention_days);
        $this->assertDatabaseHas('audit_logs', ['action' => 'app_settings.updated', 'actor_id' => $admin->id]);
    }

    public function test_workspace_business_page_only_shows_business_fields_and_a_link_to_template_mapping(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919333333317');
        AppSetting::singleton()->update(['template_map' => [
            'first_contact' => ['name' => 'welcome_en', 'language' => 'en_US'],
        ]]);
        Http::preventStrayRequests();

        $this->actingAs($admin, 'web')->get('/admin/settings?check_whatsapp=1')
            ->assertOk()
            ->assertSeeText('Save business settings')
            ->assertSee(route('admin.settings.message-templates'))
            ->assertDontSeeText('Check Meta approval')
            ->assertDontSee('welcome_en')
            ->assertDontSee('whatsapp_waba_ids');

        Http::assertNothingSent();
    }

    public function test_documented_message_template_mapping_is_editable_by_admin_only(): void
    {
        $manager = $this->staff(StaffRole::Manager, '+919333333318');
        $admin = $this->staff(StaffRole::Admin, '+919333333317');
        $settings = AppSetting::singleton();
        $settings->update([
            'whatsapp_waba_ids' => ['10001'],
            'bonus_test_drive_amount' => '400.00',
            'template_map' => [
                'first_contact:ta' => ['name' => 'welcome_ta', 'language' => 'ta'],
                'first_contact:hi' => ['name' => 'welcome_hi', 'language' => 'hi'],
                'purchase_interest:ta' => ['name' => 'cleared_ta', 'language' => 'ta'],
            ],
        ]);
        $path = route('admin.settings.message-templates');
        Http::preventStrayRequests();

        $this->actingAs($manager, 'web')->get($path)->assertForbidden();
        $this->actingAs($admin, 'web')->get($path)->assertOk()
            ->assertSeeText('Message template mapping')->assertSee('welcome_ta')->assertDontSee('welcome_hi')->assertDontSee('whatsapp_waba_ids');

        $this->patch('/admin/settings', [
            'templates' => [
                'first_contact' => ['name' => 'welcome_en', 'language' => 'en_US'],
                'first_contact:ta' => ['name' => 'welcome_ta', 'language' => 'ta'],
            ],
        ])->assertRedirect('/admin/settings');

        $this->assertSame('welcome_en', $settings->fresh()->template_map['first_contact']['name']);
        $this->assertSame('welcome_ta', $settings->fresh()->template_map['first_contact:ta']['name']);
        $this->assertSame('welcome_hi', $settings->fresh()->template_map['first_contact:hi']['name']);
        $this->assertArrayNotHasKey('purchase_interest:ta', $settings->fresh()->template_map);
        $this->assertSame(['10001'], $settings->fresh()->whatsapp_waba_ids);
        $this->assertSame('400.00', $settings->fresh()->bonus_test_drive_amount);
        Http::assertNothingSent();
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

        $this->get('/admin/settings')->assertOk()->assertSee('Message template mapping');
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

    public function test_staff_slot_dropdown_and_whatsapp_share_available_appointments(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Asia/Kolkata'));
        config(['udo.slot_strategy' => 'driver_picked']);
        $admin = $this->staff(StaffRole::Admin, '+919333333301');
        $seller = $this->staff(StaffRole::Salesperson, '+919333333302');
        $stand = AutoStand::create(['name' => 'Slot stand', 'locality' => 'Central', 'auto_count' => 8, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Slot showroom', 'address' => 'Test address', 'active' => true]);
        $otherShowroom = Showroom::create(['name' => 'Other showroom', 'address' => 'Test address', 'active' => true]);
        $this->configureTemplates($admin);
        $lead = $this->captureQrLead($seller, $stand, '9876543030', 'Staff slot lead');
        $whatsappLead = $this->captureQrLead($seller, $stand, '9876543031', 'WhatsApp slot lead');
        $lead->update(['status' => LeadStatus::TestDriveRequested]);
        $whatsappLead->update(['status' => LeadStatus::TestDriveRequested]);
        $drive = $lead->testDrives()->create(['booked_at' => now('UTC')]);
        $whatsappDrive = $whatsappLead->testDrives()->create(['booked_at' => now('UTC')]);
        $scope = ['showroom_id' => $showroom->id, 'date' => '2026-12-20'];
        $slot = TestDriveSlot::create($scope + ['time_slot' => '11:00']);
        $next = TestDriveSlot::create($scope + ['time_slot' => '12:00']);
        TestDriveSlot::create($scope + ['time_slot' => '10:00']);
        TestDriveSlot::create($scope + ['time_slot' => '13:00', 'active' => false]);
        $otherSlot = TestDriveSlot::create(['showroom_id' => $otherShowroom->id, 'date' => $scope['date'], 'time_slot' => '14:00']);

        // A historical staff booking may predate inventory tracking.
        $legacyLead = $this->captureQrLead($seller, $stand, '9876543032', 'Legacy booked lead');
        $legacyLead->testDrives()->create($scope + ['time_slot' => '15:00', 'booked_at' => now('UTC')]);
        TestDriveSlot::create($scope + ['time_slot' => '15:00']);
        $list = route('admin.test-drives.available-slots', [$drive, ...$scope]);
        $update = route('admin.test-drives.update', $drive);
        $this->actingAs($seller, 'web')->getJson($list)->assertRedirect(route('login'));
        $this->actingAs($admin, 'web')->getJson($list)->assertOk()
            ->assertExactJson(['data' => [['id' => $slot->id, 'time_slot' => '11:00'], ['id' => $next->id, 'time_slot' => '12:00']]]);
        $this->get(route('admin.test-drives.index'))->assertOk()
            ->assertSee('name="slot_choice"', false)->assertDontSee('name="time_slot" type="text"', false);
        $this->patchJson($update, $scope + ['slot_choice' => $otherSlot->id])->assertUnprocessable();
        $this->patch($update, $scope + ['slot_choice' => $slot->id])->assertRedirect(route('admin.test-drives.index'));
        $this->assertSame($drive->id, $slot->fresh()->test_drive_id);
        $this->assertSame('11:00', $drive->fresh()->time_slot);
        $this->patch($update, $scope + ['slot_choice' => 'current', 'assigned_staff_id' => $admin->id])
            ->assertRedirect(route('admin.test-drives.index'));
        $this->assertSame($admin->id, $drive->fresh()->assigned_staff_id);
        $this->patchJson(route('admin.test-drives.update', $whatsappDrive), $scope + ['slot_choice' => $slot->id])
            ->assertUnprocessable();

        $gateway = app(WhatsAppGateway::class);
        $gateway->reset();
        $whatsappLead->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'status' => 'received', 'sent_at' => now('UTC'), 'payload_redacted' => [],
        ]);
        app(OutboundMessageService::class)->queueTestDriveSlots($whatsappLead->fresh(), $whatsappDrive->id, 'slots-after-staff-booking');
        $offer = collect($gateway->sent())->sole();
        $this->assertSame(['slot_select:'.$next->id, 'slot_select:'.$otherSlot->id], array_column($offer['payload']['sections'][0]['rows'], 'id'));

        $this->patch($update, $scope + ['slot_choice' => $next->id])->assertRedirect(route('admin.test-drives.index'));
        $this->assertNull($slot->fresh()->test_drive_id);
        $this->assertSame($drive->id, $next->fresh()->test_drive_id);
        $this->getJson($list)->assertExactJson(['data' => [['id' => $slot->id, 'time_slot' => '11:00']]]);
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
            "The test team can clarify the checklist.\n\nCheck the approved test-drive checklist with reception.",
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

        app(OutboundMessageService::class)->queueTestDriveQuestion($lead, 'faq:drive');
        $this->assertSame('test_drive_requested', $inbound->handle('wamid.faq.yes', $lead->wa_number, 'text', ['text' => 'Yes', 'reply_to' => $this->driveQuestionId($lead)]));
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

    public function test_documented_journey_routes_faq_without_treating_it_as_booking_intent(): void
    {
        config(['udo.whatsapp_documented_journey' => true]);
        [$lead] = $this->prepareFaqLead('9876543227');
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([], 503)]);
        $inbound = app(InboundMessageHandler::class);
        $inbound->handle('active-faq-model', $lead->wa_number, 'button', ['button_id' => 'model_select:UDO']);
        $inbound->handle('active-faq-interest', $lead->wa_number, 'button', ['button_id' => 'purchase_interest:yes']);
        $this->assertSame('faq_queued', $inbound->handle('active-faq', $lead->wa_number, 'text', ['text' => 'What paperwork should I bring?']));
        $this->assertSame('ignored', $inbound->handle('active-faq-yes', $lead->wa_number, 'text', ['text' => 'Yes']));
        $this->assertFalse($lead->testDrives()->exists());
        $prompt = $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_QUESTION)->sole();
        $this->assertSame('test_drive_requested', $inbound->handle('active-faq-confirm', $lead->wa_number, 'button', [
            'button_id' => 'test_drive_yes', 'reply_to' => $prompt->provider_id,
        ]));
        $this->assertSame(1, $lead->testDrives()->count());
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

    private function driveQuestionId(Lead $lead): string
    {
        return $lead->messageLogs()->where('payload_redacted->logical_template', TemplateRegistry::TEST_DRIVE_QUESTION)->latest('id')->firstOrFail()->provider_id;
    }

    private function captureQrLead(User $salesperson, ?AutoStand $stand, string $tenDigitMobile, string $name, string $locale = 'en'): Lead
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

        $qr = app(QrTokenService::class);
        if ($stand === null) {
            $token = $qr->issueGeneral($salesperson)['token'];
        } else {
            $visit = Visit::where('salesperson_id', $salesperson->id)
                ->where('stand_id', $stand->id)
                ->whereNull('ended_at')
                ->first()
                ?? Visit::create(['salesperson_id' => $salesperson->id, 'stand_id' => $stand->id, 'started_at' => now('UTC')]);

            $token = $qr->issue($visit, $salesperson)['token'];
        }

        $payload = [
            'name' => $name,
            'wa_number' => $tenDigitMobile,
            'language' => $locale,
            'consent' => '1',
            'submission_key' => (string) Str::uuid(),
        ];
        if (isset(UdoLanguage::SELECTABLE[$locale])) {
            $this->post("/p/q/{$token}/leads", $payload)->assertCreated();
        } else {
            // The form no longer offers this language. Existing leads keep it.
            $this->assertSame('created', app(LeadCaptureService::class)->captureFromQr($token, $payload)['outcome']);
        }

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
