<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\AutoStand;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Purchase;
use App\Models\Showroom;
use App\Models\Suppression;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\Visit;
use App\Models\WhatsAppCampaign;
use App\Services\InboundMessageHandler;
use App\Services\LeadStateMachine;
use App\Services\ReferralCaptureService;
use App\Services\WhatsApp\CloudWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppSendResult;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class Phase3RemediationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'udo.auth_mode' => 'local-password',
            'udo.public_url' => 'https://udo.test',
            'udo.whatsapp_driver' => 'fake',
            'udo.whatsapp_bulk.enabled' => false,
            'udo.whatsapp_bulk.rate_per_minute' => null,
        ]);
    }

    public function test_campaign_history_and_recipient_status_enforce_auth_mask_numbers_and_hide_private_paths(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876545001', 'Admin Viewer');
        $seller = $this->staff(StaffRole::Salesperson, '9876545002', 'Field Seller');
        $showroom = $this->staff(StaffRole::ShowroomStaff, '9876545003', 'Showroom Reviewer');

        $firstLead = $this->lead($seller, '9876545011', 'Ramesh Driver');
        $secondLead = $this->lead($seller, '9876545012', 'Suresh Driver');

        $campaign = WhatsAppCampaign::create([
            'submission_key' => (string) Str::uuid(),
            'created_by' => $admin->id,
            'body' => 'Visit CAI Mahindra this week for an exclusive UDO offer.',
            'attachment_path' => 'private-campaign-storage/private-brochure-secret.pdf',
            'attachment_type' => 'pdf',
        ]);

        MessageLog::create([
            'lead_id' => $firstLead->id,
            'direction' => 'out',
            'message_type' => 'campaign_session',
            'template_name' => 'bulk_campaign',
            'status' => 'delivered',
            'sent_at' => CarbonImmutable::parse('2026-12-12 10:00:00', 'UTC'),
            'provider_delivered_at' => CarbonImmutable::parse('2026-12-12 10:00:15', 'UTC')->timestamp,
            'transition_key' => "campaign:{$campaign->id}",
            'payload_redacted' => ['campaign_id' => $campaign->id],
        ]);
        MessageLog::create([
            'lead_id' => $secondLead->id,
            'direction' => 'out',
            'message_type' => 'campaign_session',
            'template_name' => 'bulk_campaign',
            'status' => 'failed',
            'error_code' => '131047',
            'error' => 'Re-engagement message needed.',
            'transition_key' => "campaign:{$campaign->id}",
            'payload_redacted' => ['campaign_id' => $campaign->id, 'secret_note' => 'do-not-render-payload'],
        ]);

        // Guests and non-admin staff cannot access campaign history or recipient details.
        $this->get(route('admin.campaigns.index'))->assertRedirect(route('login'));
        $this->get(route('admin.campaigns.show', $campaign))->assertRedirect(route('login'));
        $this->actingAs($seller, 'web')->get(route('admin.campaigns.index'))->assertRedirect();
        $this->actingAs($showroom, 'web')->get(route('admin.campaigns.show', $campaign))->assertRedirect();

        // Even if global lead visibility is full and bulk queueing is disabled, admins see read-only history with masked numbers and no private paths.
        config(['udo.lead_number_visibility' => 'full']);

        $this->actingAs($admin, 'web')
            ->get(route('admin.campaigns.index'))
            ->assertOk()
            ->assertSee('WhatsApp campaigns')
            ->assertSee('#'.$campaign->id)
            ->assertSee('Admin Viewer')
            ->assertSee('Custom message')
            ->assertSee('PDF attachment')
            ->assertDontSee('private-brochure-secret.pdf')
            ->assertDontSee('private-campaign-storage');

        $this->actingAs($admin, 'web')
            ->get(route('admin.campaigns.show', $campaign))
            ->assertOk()
            ->assertSee('WhatsApp campaign #'.$campaign->id)
            ->assertSee('Ramesh Driver')
            ->assertSee(MobileNumber::mask($firstLead->wa_number))
            ->assertSee('Suresh Driver')
            ->assertSee(MobileNumber::mask($secondLead->wa_number))
            ->assertSee('[131047] Re-engagement message needed.')
            ->assertDontSee($firstLead->wa_number)
            ->assertDontSee($secondLead->wa_number)
            ->assertDontSee('private-brochure-secret.pdf')
            ->assertDontSee('private-campaign-storage')
            ->assertDontSee('do-not-render-payload');
    }

    public function test_bulk_messaging_disabled_by_default_blocks_queueing_while_preserving_history_access(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876545021', 'Admin Operator');
        $lead = $this->lead($admin, '9876545022', 'Blocked Bulk Lead');
        $this->grantConsent($lead);
        $lead->messageLogs()->create([
            'direction' => 'in',
            'message_type' => 'text',
            'status' => 'delivered',
            'sent_at' => now('UTC'),
            'payload_redacted' => [],
        ]);

        $this->actingAs($admin, 'web')
            ->post(route('admin.leads.whatsapp'), [
                'submission_key' => (string) Str::uuid(),
                'mode' => 'session',
                'lead_ids' => [$lead->id],
                'message' => 'Should be forbidden while disabled',
            ])
            ->assertForbidden();

        $this->actingAs($admin, 'web')->get(route('admin.campaigns.index'))->assertOk();
    }

    public function test_bulk_queue_rate_limiter_paces_only_bulk_jobs_and_leaves_journey_jobs_unthrottled(): void
    {
        Queue::fake();
        Cache::flush();

        $admin = $this->staff(StaffRole::Admin, '9876545031', 'Campaign Admin');
        $first = $this->lead($admin, '9876545032', 'Bulk One');
        $second = $this->lead($admin, '9876545033', 'Bulk Two');
        $journeyLead = $this->lead($admin, '9876545034', 'Journey Driver');

        foreach ([$first, $second] as $lead) {
            $this->grantConsent($lead);
            $lead->messageLogs()->create([
                'direction' => 'in',
                'message_type' => 'text',
                'status' => 'delivered',
                'sent_at' => now('UTC'),
                'payload_redacted' => [],
            ]);
        }

        // Unconfigured bulk rate limiter resolves to Limit::none() and null retryUntil.
        config(['udo.whatsapp_bulk.enabled' => true, 'udo.whatsapp_bulk.consent_purposes' => ['Approved synthetic messages'], 'udo.whatsapp_bulk.rate_per_minute' => null]);
        $limiter = RateLimiter::limiter('whatsapp-bulk');
        $this->assertNotNull($limiter);
        $this->assertInstanceOf(Unlimited::class, $limiter(new SendWhatsAppMessageJob(1, isBulkCampaign: true)));
        $this->assertNull((new SendWhatsAppMessageJob(1, isBulkCampaign: true))->retryUntil());

        // Configured rate_per_minute applies exclusively to bulk jobs via RateLimited('whatsapp-bulk').
        config(['udo.whatsapp_bulk.rate_per_minute' => 1]);

        $this->actingAs($admin, 'web')->post(route('admin.leads.whatsapp'), [
            'submission_key' => (string) Str::uuid(),
            'mode' => 'session',
            'lead_ids' => [$first->id, $second->id],
            'message' => 'Paced bulk campaign',
        ])->assertRedirect();

        $pushedBulk = Queue::pushed(SendWhatsAppMessageJob::class);
        $this->assertCount(2, $pushedBulk);
        foreach ($pushedBulk as $job) {
            $this->assertTrue($job->isBulkCampaign);
            $this->assertNotNull($job->retryUntil());
            $this->assertContains(RateLimited::class, array_map('get_class', $job->middleware()));
        }

        // Non-bulk 1:1 journey job never attaches RateLimited middleware and returns Limit::none().
        $journeyLog = $journeyLead->messageLogs()->create([
            'direction' => 'out',
            'template_name' => 'purchase_interest',
            'message_type' => 'template',
            'status' => 'queued',
            'payload_redacted' => ['logical_template' => 'purchase_interest'],
        ]);
        $journeyJob = new SendWhatsAppMessageJob($journeyLog->id);
        $this->assertFalse($journeyJob->isBulkCampaign);
        $this->assertNull($journeyJob->retryUntil());
        $this->assertNotContains(RateLimited::class, array_map('get_class', $journeyJob->middleware()));
        $this->assertInstanceOf(Unlimited::class, $limiter($journeyJob));

        // Exhaust the per-minute bulk bucket with bulk #1; bulk #2 must be released, while 1:1 journey still executes immediately.
        $bulkJob1 = $pushedBulk[0];
        $bulkJob2 = $pushedBulk[1];
        $rateLimited1 = new RateLimited('whatsapp-bulk');
        $rateLimited2 = new RateLimited('whatsapp-bulk');

        $bulk1Executed = false;
        $rateLimited1->handle($this->fakeQueueJob($bulkJob1), function () use (&$bulk1Executed): string {
            $bulk1Executed = true;

            return 'sent';
        });
        $this->assertTrue($bulk1Executed);

        $bulk2Executed = false;
        $queueJob2 = $this->fakeQueueJob($bulkJob2);
        $rateLimited2->handle($queueJob2, function () use (&$bulk2Executed): string {
            $bulk2Executed = true;

            return 'sent';
        });
        $this->assertFalse($bulk2Executed);
        $this->assertTrue($queueJob2->released);

        // Even with bulk limiter exhausted, 1:1 journey executes with zero delay.
        $this->assertInstanceOf(Unlimited::class, $limiter($journeyJob));
    }

    public static function bulkDispatchCases(): array
    {
        return [
            'STOP during PDF upload' => ['document', 'stop'],
            'STOP during image upload' => ['image', 'stop'],
            'STOP during template check' => ['template', 'stop'],
            'language changes before worker starts' => ['template', 'language_before'],
            'language changes during template check' => ['template', 'language_during'],
            'session expires during upload' => ['document', 'expired'],
            'recipient changes during upload' => ['image', 'changed'],
            'purpose withdrawn during upload' => ['document', 'purpose'],
            'suppressed despite existing consent' => ['image', 'suppressed'],
            'campaign cancelled during upload' => ['document', 'cancelled'],
            'eligible PDF' => ['document', 'eligible'],
            'eligible image' => ['image', 'eligible'],
            'eligible custom text' => ['text', 'eligible'],
            'eligible template outside session' => ['template', 'eligible'],
        ];
    }

    #[DataProvider('bulkDispatchCases')]
    public function test_bulk_dispatch_checks_eligibility_after_provider_preparation(string $type, string $event): void
    {
        $this->freezeTime();
        Queue::fake([SendWhatsAppMessageJob::class]);
        Storage::fake('local');
        Http::preventStrayRequests();
        config([
            'udo.whatsapp_bulk.enabled' => true,
            'udo.whatsapp_bulk.consent_purposes' => ['Approved synthetic messages'],
            'udo.whatsapp_bulk.attachment_types' => ['pdf', 'png'],
            'udo.whatsapp_bulk.attachment_max_kb' => 512,
            'udo.whatsapp_graph_version' => 'v24.0',
            'udo.whatsapp_phone_number_id' => '10002',
            'udo.whatsapp_waba_id' => '10003',
            'udo.whatsapp_access_token' => 'synthetic-bulk-token',
        ]);
        $admin = $this->staff(StaffRole::Admin, '9876545091', 'Campaign Admin');
        $lead = $this->lead($admin, '9876545092', 'Campaign Recipient');
        $this->grantConsent($lead);
        $input = ['submission_key' => (string) Str::uuid(), 'lead_ids' => [$lead->id]];
        if ($type === 'template') {
            AppSetting::singleton()->update(['template_map' => [
                'bulk_campaign' => ['name' => 'synthetic_bulk', 'language' => 'en'],
            ]]);
            $input['mode'] = 'template';
        } else {
            $lead->messageLogs()->create([
                'direction' => 'in', 'message_type' => 'text', 'status' => 'delivered',
                'sent_at' => now('UTC'), 'payload_redacted' => [],
            ]);
            $input['mode'] = 'session';
            if ($type === 'text') {
                $input['message'] = 'Synthetic campaign message.';
            } else {
                $input['attachment'] = $type === 'document'
                    ? UploadedFile::fake()->createWithContent('sample.pdf', "%PDF-1.4\n%%EOF")
                    : UploadedFile::fake()->createWithContent('sample.png', base64_decode(
                        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
                    ));
            }
        }
        $this->actingAs($admin, 'web')->post(route('admin.leads.whatsapp'), $input)
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.leads.index'));
        $job = Queue::pushed(SendWhatsAppMessageJob::class)->sole();
        $this->assertTrue($job->isBulkCampaign);
        if ($event === 'language_before') {
            $lead->update(['language' => 'ta']);
        }

        // Simulate a cold worker doing the last provider request before dispatch.
        config(['udo.whatsapp_driver' => 'cloud']);
        Http::fake(function (Request $request) use ($lead, $event, $type, $job) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v24.0/10002/messages') {
                $this->assertSame($type, $request['type']);
                if ($type === 'text') {
                    $this->assertSame('Synthetic campaign message.', $request['text']['body']);
                } elseif (in_array($type, ['document', 'image'], true)) {
                    $this->assertArrayNotHasKey('caption', $request[$type]);
                }

                return Http::response(['messages' => [['id' => 'wamid.synthetic.bulk']]]);
            }
            $this->assertSame($type === 'template' ? '/v24.0/10003/message_templates' : '/v24.0/10002/media', $path);
            if ($event === 'stop') {
                $this->assertSame('opted_out', app(InboundMessageHandler::class)->handle(
                    'wamid.synthetic.stop', $lead->wa_number, 'text', ['text' => 'STOP'], CarbonImmutable::now('UTC')
                ));
            } elseif ($event === 'expired') {
                $this->travel(24)->hours();
            } elseif ($event === 'changed') {
                $lead->update(['wa_number' => '+919876545093']);
            } elseif ($event === 'language_during') {
                $lead->update(['language' => 'ta']);
            } elseif ($event === 'purpose') {
                $lead->consents()->update(['purpose' => 'Other purpose']);
            } elseif ($event === 'suppressed') {
                Suppression::create([
                    'number_hash' => MobileNumber::hashForSuppression($lead->wa_number),
                    'reason' => 'whatsapp_stop', 'created_at' => now('UTC'),
                ]);
            } elseif ($event === 'cancelled') {
                MessageLog::findOrFail($job->messageLogId)->update(['status' => 'failed', 'error_code' => 'cancelled']);
            }

            return $type === 'template'
                ? Http::response(['data' => [['name' => 'synthetic_bulk', 'language' => 'en', 'status' => 'APPROVED']]])
                : Http::response(['id' => 'synthetic-media']);
        });
        $run = fn () => app()->call([$job, 'handle'], ['gateway' => new CloudWhatsAppGateway]);
        $run();
        $run(); // A replay must never deliver the campaign twice or revive a blocked send.
        $log = MessageLog::findOrFail($job->messageLogId);
        if ($event === 'eligible') {
            Http::assertSentCount($type === 'text' ? 1 : 2);
            $this->assertSame('sent', $log->status);
            $this->assertSame('wamid.synthetic.bulk', $log->provider_id);
        } else {
            Http::assertSentCount($event === 'language_before' ? 0 : 1);
            Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/messages'));
            $this->assertSame('failed', $log->status);
            $this->assertSame(match ($event) {
                'cancelled' => 'cancelled',
                'language_before', 'language_during' => 'language_changed',
                default => 'campaign_ineligible',
            }, $log->error_code);
            $this->assertNull($log->provider_id);
        }
    }

    public function test_bulk_campaign_rate_limited_job_retains_transient_retry_budget(): void
    {
        config([
            'udo.whatsapp_bulk.enabled' => true,
            'udo.whatsapp_bulk.consent_purposes' => ['Approved synthetic messages'],
            'udo.whatsapp_bulk.rate_per_minute' => 2,
        ]);

        $admin = $this->staff(StaffRole::Admin, '9876545041', 'Retry Admin');
        $lead = $this->lead($admin, '9876545042', 'Transient Bulk Lead');
        $this->grantConsent($lead);
        $lead->messageLogs()->create([
            'direction' => 'in',
            'message_type' => 'text',
            'status' => 'delivered',
            'sent_at' => now('UTC'),
            'payload_redacted' => [],
        ]);
        $campaign = WhatsAppCampaign::create([
            'submission_key' => (string) Str::uuid(),
            'created_by' => $admin->id,
            'body' => 'Transient retry campaign',
        ]);
        $log = $lead->messageLogs()->create([
            'direction' => 'out',
            'template_name' => 'bulk_campaign',
            'message_type' => 'campaign_session',
            'status' => 'queued',
            'transition_key' => "campaign:{$campaign->id}",
            'payload_redacted' => ['campaign_id' => $campaign->id],
        ]);

        $gateway = Mockery::mock(WhatsAppGateway::class);
        $gateway->shouldReceive('sendText')->once()->andReturn(WhatsAppSendResult::transientFailure('503', 'Upstream busy'));
        $this->app->instance(WhatsAppGateway::class, $gateway);

        // Simulate a job whose attempts count already reached 6 due to prior RateLimited releases.
        $workerJob = Mockery::mock(QueueJob::class);
        $workerJob->shouldReceive('attempts')->andReturn(6);
        $workerJob->shouldReceive('release')->once()->with(30);

        $job = new SendWhatsAppMessageJob($log->id, isBulkCampaign: true);
        $job->setJob($workerJob);
        app()->call([$job, 'handle']);

        $log->refresh();
        $this->assertSame('queued', $log->status);
        $this->assertSame(1, $log->payload_redacted['bulk_delivery_attempts'] ?? null);
    }

    public function test_mobile_booked_drive_cards_match_distinct_leads_with_real_slots_in_india_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-19 19:00:00', 'UTC'));
        $seller = $this->staff(StaffRole::Salesperson, '9876545084', 'Seller');
        $other = $this->staff(StaffRole::Salesperson, '9876545085', 'Other seller');
        $stand = AutoStand::create(['name' => 'Review stand', 'locality' => 'East', 'auto_count' => 10, 'active' => true]);
        $showroom = Showroom::create(['name' => 'Review showroom', 'address' => 'Test address', 'active' => true]);
        $midnight = CarbonImmutable::parse('2026-12-20', 'Asia/Kolkata')->utc();
        $slot = ['date' => '2026-12-20', 'time_slot' => '10:00', 'showroom_id' => $showroom->id];
        $make = function (int $index, User $owner, ?int $standId) {
            $lead = $this->lead($owner, '987654509'.$index, 'Driver '.$index, $standId);
            $lead->update(['status' => LeadStatus::TestDriveRequested]);

            return $lead;
        };
        $booked = $make(0, $seller, $stand->id);
        $booked->testDrives()->create($slot + ['booked_at' => $midnight, 'attendance' => 'no_show']);
        $booked->testDrives()->create($slot + ['booked_at' => $midnight->addMinute()]);
        $make(1, $seller, $stand->id)->testDrives()->create(['booked_at' => $midnight]);
        $make(2, $seller, $stand->id)->testDrives()->create(['time_slot' => '', 'booked_at' => $midnight] + $slot);
        $make(3, $other, $stand->id)->testDrives()->create($slot + ['booked_at' => $midnight]);
        $earlier = $make(4, $seller, $stand->id);
        $earlier->testDrives()->create($slot + ['booked_at' => $midnight->subSecond()]);
        $make(5, $seller, null)->testDrives()->create($slot + ['booked_at' => $midnight]);
        $make(6, $seller, $stand->id)->testDrives()->create($slot + ['booked_at' => $midnight, 'attendance' => 'attended']);
        Sanctum::actingAs($seller);
        $dashboard = $this->getJson('/api/v1/dashboard?stand_id='.$stand->id)->assertOk();
        $dashboard->assertJsonPath('data.today_test_drives', 2)->assertJsonPath('data.upcoming_test_drives', 2);
        $url = '/api/v1/leads?stand_id='.$stand->id.'&dashboard_filter=';
        $this->getJson($url.'today_drives')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['name' => 'Driver 0'])->assertJsonFragment(['name' => 'Driver 6']);
        $this->getJson($url.'upcoming_drives')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['name' => 'Driver 0'])->assertJsonFragment(['name' => 'Driver 4']);
        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('data.today_test_drives', 3)->assertJsonPath('data.upcoming_test_drives', 3);
    }

    public function test_mobile_referral_totals_open_the_same_owned_leads_by_referring_stand(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876545071', 'Admin');
        $seller = $this->staff(StaffRole::Salesperson, '9876545072', 'Seller');
        $other = $this->staff(StaffRole::Salesperson, '9876545073', 'Other seller');
        $stand = AutoStand::create(['name' => 'North stand', 'locality' => 'North', 'auto_count' => 12, 'active' => true]);
        $second = AutoStand::create(['name' => 'South stand', 'locality' => 'South', 'auto_count' => 20, 'active' => true]);
        $referrer = $this->lead($seller, '9876545074', 'North referrer', $stand->id);
        $general = $this->lead($seller, '9876545075', 'General referrer');
        $outsider = $this->lead($other, '9876545076', 'Other referrer', $stand->id);
        foreach ([$referrer, $general, $outsider] as $index => $parent) {
            $this->assertSame('created', app(ReferralCaptureService::class)->captureFromPortal(
                $parent, $admin, '+91987654508'.$index, 'Referral '.$index, (string) Str::uuid(),
            ));
        }
        $child = Lead::where('referrer_lead_id', $referrer->id)->sole();
        $this->assertNull($child->stand_id);
        Sanctum::actingAs($seller);
        foreach ([[$stand->id, 1], [$second->id, 0], [null, 2]] as [$standId, $expected]) {
            $filters = ['stand_id' => $standId];
            $this->getJson('/api/v1/dashboard?'.http_build_query($filters))
                ->assertOk()->assertJsonPath('data.total_referrals', $expected);
            $this->getJson('/api/v1/leads?'.http_build_query($filters + ['dashboard_filter' => 'referrals']))
                ->assertOk()->assertJsonPath('meta.total', $expected)
                ->assertJsonMissing(['name' => 'Referral 2']);
        }
        $url = '/api/v1/leads?dashboard_filter=referrals&stand_id='.$stand->id;
        $this->getJson($url.'&classification=E')->assertOk()->assertJsonPath('data.0.id', $child->id);
        $this->getJson($url.'&classification=R')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/leads?stand_id='.$stand->id)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $referrer->id);

        // A later stand on the customer record must not move the referral credit.
        $child->update(['stand_id' => $second->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $child->id);
        $this->getJson('/api/v1/leads?dashboard_filter=referrals&stand_id='.$second->id)
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_analytics_stand_wise_breakdown_computes_exact_metrics_with_filters_and_ist_windows(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876545051', 'Analytics Admin');
        $suresh = $this->staff(StaffRole::Salesperson, '9876545052', 'Suresh');
        $ramesh = $this->staff(StaffRole::Salesperson, '9876545053', 'Ramesh');

        $avinashi = AutoStand::create([
            'name' => 'Avinashi Stand',
            'locality' => 'Avinashi',
            'auto_count' => 25,
            'active' => true,
        ]);
        $ukkadam = AutoStand::create([
            'name' => 'Ukkadam Stand',
            'locality' => 'Ukkadam',
            'auto_count' => 15,
            'active' => true,
        ]);

        // Dec 10 23:59:59 IST = Dec 10 18:29:59 UTC (prior day in IST)
        $beforeIstMidnight = CarbonImmutable::parse('2026-12-10 18:29:59', 'UTC');
        // Dec 11 00:00:00 IST = Dec 10 18:30:00 UTC (target day in IST)
        $afterIstMidnight = CarbonImmutable::parse('2026-12-10 18:30:00', 'UTC');
        $showroom = Showroom::create(['name' => 'Analytics Showroom', 'address' => 'Test address', 'active' => true]);
        $slot = ['showroom_id' => $showroom->id, 'date' => '2026-12-11', 'time_slot' => '11:00'];

        // 2 visits at Avinashi on Dec 11 IST by Suresh, 1 visit on Dec 10 IST by Suresh, 1 at Ukkadam on Dec 11 IST by Ramesh
        Visit::create(['salesperson_id' => $suresh->id, 'stand_id' => $avinashi->id, 'started_at' => $afterIstMidnight, 'ended_at' => $afterIstMidnight->addMinutes(30)]);
        Visit::create(['salesperson_id' => $suresh->id, 'stand_id' => $avinashi->id, 'started_at' => $afterIstMidnight->addHour(), 'ended_at' => $afterIstMidnight->addHours(2)]);
        Visit::create(['salesperson_id' => $suresh->id, 'stand_id' => $avinashi->id, 'started_at' => $beforeIstMidnight, 'ended_at' => $beforeIstMidnight->addMinutes(20)]);
        Visit::create(['salesperson_id' => $ramesh->id, 'stand_id' => $ukkadam->id, 'started_at' => $afterIstMidnight, 'ended_at' => $afterIstMidnight->addMinutes(20)]);

        // Avinashi lead 1 (Suresh, Retail R, QR, booked + attended + purchased on Dec 11 IST)
        $leadA = $this->lead($suresh, '9876545061', 'Avinashi Buyer', $avinashi->id, LeadClassification::Retail, 'qr', $afterIstMidnight);
        $confirmA = $leadA->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'test_drive_confirmation',
            'status' => 'sent',
            'sent_at' => $afterIstMidnight->addDay(),
            'payload_redacted' => [],
        ]);
        $driveA = TestDrive::create([
            'lead_id' => $leadA->id,
            'booked_at' => $afterIstMidnight,
            'attendance' => 'attended',
            'attended_at' => $afterIstMidnight->addHours(2),
            'recorded_by' => $suresh->id,
        ] + $slot);
        $driveA->forceFill(['confirmation_message_id' => $confirmA->id])->save();
        Purchase::create(['lead_id' => $leadA->id, 'verified_by' => $admin->id, 'verified_at' => $afterIstMidnight->addHours(3)]);

        // Avinashi lead 2 (Ramesh, TestDrive T, referral on Dec 11 IST, booked Dec 11 IST, no attendance/purchase)
        $leadB = $this->lead($ramesh, '9876545062', 'Avinashi Referral', $avinashi->id, LeadClassification::TestDrive, 'referral', $afterIstMidnight->addHour());
        TestDrive::create(['lead_id' => $leadB->id, 'booked_at' => $afterIstMidnight] + $slot);

        // Avinashi lead 3 (Suresh, Booked B, before IST midnight Dec 10 IST)
        $this->lead($suresh, '9876545063', 'Avinashi Prior Day', $avinashi->id, LeadClassification::Booked, 'qr', $beforeIstMidnight);

        // Ukkadam lead 1 (Ramesh, Dec 11 IST, Retail R)
        $this->lead($ramesh, '9876545064', 'Ukkadam Driver', $ukkadam->id, LeadClassification::Retail, 'qr', $afterIstMidnight);

        // Unfiltered analytics displays both stands with exact totals.
        $all = $this->actingAs($admin, 'web')
            ->get(route('admin.analytics'))
            ->assertOk()
            ->assertSee('Stand performance')
            ->assertSee('Lead locations by source')
            ->assertSee('Avinashi Stand')
            ->assertSee('Ukkadam Stand');

        /** @var LengthAwarePaginator $stands */
        $stands = $all->viewData('standPerformance');
        $byName = $stands->getCollection()->keyBy('name');

        $this->assertSame(3, $byName['Avinashi Stand']->visits_count);
        $this->assertSame(3, $byName['Avinashi Stand']->leads_count);
        $this->assertSame(2, $byName['Avinashi Stand']->booked_count);
        $this->assertSame(1, $byName['Avinashi Stand']->attended_count);
        $this->assertSame(1, $byName['Avinashi Stand']->purchased_count);
        $this->assertSame(1, $byName['Avinashi Stand']->referred_count);

        $this->assertSame(1, $byName['Ukkadam Stand']->visits_count);
        $this->assertSame(1, $byName['Ukkadam Stand']->leads_count);
        $this->assertSame(0, $byName['Ukkadam Stand']->booked_count);

        // IST date boundary filtering excludes Dec 10 IST visit & lead while keeping Dec 11 IST records.
        $istFiltered = $this->get(route('admin.analytics', [
            'from' => '2026-12-11',
            'to' => '2026-12-11',
            'salesperson_id' => $suresh->id,
            'stand_id' => $avinashi->id,
        ]))->assertOk();

        $filteredStands = $istFiltered->viewData('standPerformance')->getCollection()->keyBy('name');
        $this->assertCount(1, $filteredStands);
        $this->assertSame(2, $filteredStands['Avinashi Stand']->visits_count);
        $this->assertSame(1, $filteredStands['Avinashi Stand']->leads_count);
        $this->assertSame(1, $filteredStands['Avinashi Stand']->booked_count);
        $this->assertSame(1, $filteredStands['Avinashi Stand']->attended_count);
        $this->assertSame(1, $filteredStands['Avinashi Stand']->purchased_count);
        $this->assertSame(0, $filteredStands['Avinashi Stand']->referred_count);

        // Classification filter applies cleanly to lead-based stand metrics without failing on Visit queries.
        $classFiltered = $this->get(route('admin.analytics', ['classification' => LeadClassification::TestDrive->value]))->assertOk();
        $classStands = $classFiltered->viewData('standPerformance')->getCollection()->keyBy('name');
        $this->assertSame(1, $classStands['Avinashi Stand']->leads_count);
        $this->assertSame(1, $classStands['Avinashi Stand']->referred_count);
        $this->assertSame(0, $classStands['Ukkadam Stand']->leads_count);

        // Authorized staff can access the documented test-drive filters from the dashboard.
        $this->get(route('dashboard'))->assertOk()->assertSee('Total Enquiries')
            ->assertSee('Test Drive Booked Date (IST)');
        $this->get(route('admin.test-drives.index', ['booked_date' => '2026-12-11']))
            ->assertOk()->assertSee('Test Drive Booked Date (IST)')
            ->assertSee('Available slots')->assertSee(route('admin.test-drive-slots.index'))
            ->assertSee('value="2026-12-11"', false);
        $this->get(route('admin.test-drive-slots.index'))->assertOk()->assertSee('Test-drive slots');
    }

    public function test_web_funnel_counts_each_recorded_stage_once_and_drills_into_the_same_team_leads(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876545071', 'Funnel Admin');
        $manager = $this->staff(StaffRole::Manager, '9876545072', 'Funnel Manager');
        $seller = $this->staff(StaffRole::Salesperson, '9876545073', 'Team Seller');
        $seller->update(['manager_id' => $manager->id]);
        $other = $this->staff(StaffRole::Salesperson, '9876545074', 'Other Seller');
        $stand = AutoStand::create(['name' => 'Funnel Stand', 'locality' => 'Central', 'auto_count' => 2, 'active' => true]);
        $created = CarbonImmutable::parse('2026-12-10 18:30:00', 'UTC');
        $completed = $this->lead($seller, '9876545075', 'Rescheduled Buyer', $stand->id, source: 'qr', createdAt: $created);
        $declined = $this->lead($seller, '9876545076', 'Declined Buyer', $stand->id, source: 'qr', createdAt: $created);
        $legacy = $this->lead($seller, '9876545077', 'Legacy Catalog Buyer', $stand->id, source: 'qr', createdAt: $created);
        $legacy->update(['status' => LeadStatus::CatalogSent]);
        $outOfScope = $this->lead($other, '9876545078', 'Other Team Buyer', $stand->id, source: 'qr', createdAt: $created);
        $outOfScope->update(['status' => LeadStatus::NoShow]);
        $old = $this->lead($seller, '9876545079', 'Earlier Buyer', $stand->id, source: 'qr', createdAt: $created->subSecond());
        $old->update(['status' => LeadStatus::NoShow]);

        $state = app(LeadStateMachine::class);
        foreach ([$completed, $declined] as $lead) {
            foreach ([LeadStatus::WhatsappSent, LeadStatus::ModelSelected, LeadStatus::CatalogSent] as $stage) {
                $state->transition($lead, $stage);
            }
        }
        foreach ([
            LeadStatus::TestDriveRequested, LeadStatus::TestDriveScheduled, LeadStatus::NoShow,
            LeadStatus::TestDriveScheduled, LeadStatus::NoShow,
            LeadStatus::TestDriveScheduled, LeadStatus::TestDriveCompleted,
        ] as $stage) {
            $state->transition($completed, $stage);
        }
        $state->transition($declined, LeadStatus::TestDriveDeclined);
        $state->transition($declined, LeadStatus::Lost);

        $filters = ['from' => '2026-12-11', 'to' => '2026-12-11', 'stand_id' => $stand->id];
        $this->actingAs($manager, 'web');
        $analytics = $this->get(route('admin.analytics', $filters))->assertOk()
            ->assertSee('3 leads in scope')->assertSee('1 of 3 leads')
            ->assertSee(route('admin.leads.index', [...$filters, 'reached_status' => 'no_show']));
        $counts = $analytics->viewData('counts');
        foreach ([
            'model_selected' => 2, 'catalog_sent' => 3, 'test_drive_requested' => 1,
            'test_drive_declined' => 1, 'no_show' => 1, 'test_drive_completed' => 1,
            'test_drive_scheduled' => 1, 'purchased' => 0,
        ] as $stage => $count) {
            $this->assertSame($count, $counts[$stage], $stage);
        }
        $this->get(route('admin.leads.index', [...$filters, 'reached_status' => 'no_show']))->assertOk()
            ->assertSee('Rescheduled Buyer')->assertDontSee('Other Team Buyer')->assertDontSee('Earlier Buyer')
            ->assertViewHas('leads', fn ($leads) => $leads->total() === 1);
        $this->get(route('admin.leads.index', [...$filters, 'status' => 'no_show']))->assertOk()
            ->assertViewHas('leads', fn ($leads) => $leads->total() === 0);
        $this->get(route('admin.leads.index', [...$filters, 'reached_status' => 'catalog_sent']))->assertOk()
            ->assertViewHas('leads', fn ($leads) => $leads->total() === 3);

        Sanctum::actingAs($admin);
        $this->getJson(route('api.v1.admin.funnel', [...$filters, 'salesperson_id' => $seller->id]))
            ->assertOk()->assertJsonPath('data.no_show', 0)->assertJsonPath('data.catalog_sent', 1);
    }

    private function fakeQueueJob(SendWhatsAppMessageJob $job): object
    {
        return new class($job->isBulkCampaign)
        {
            public bool $released = false;

            public function __construct(public readonly bool $isBulkCampaign) {}

            public function release(): void
            {
                $this->released = true;
            }
        };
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

    private function lead(
        User $seller,
        string $number,
        string $name,
        ?int $standId = null,
        LeadClassification $classification = LeadClassification::Enquiry,
        string $source = 'manual',
        ?CarbonImmutable $createdAt = null,
    ): Lead {
        $lead = Lead::create([
            'name' => $name,
            'wa_number' => '+91'.$number,
            'source' => $source,
            'stand_id' => $standId,
            'salesperson_id' => $seller->id,
            'classification' => $classification,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => $createdAt ?? now('UTC'),
        ]);

        if ($createdAt !== null) {
            $lead->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
        }

        return $lead;
    }

    private function grantConsent(Lead $lead): void
    {
        $text = ConsentText::firstOrCreate(['version' => 'phase3-test'], [
            'purpose' => 'Approved synthetic messages',
            'controller_name' => 'Test CAI',
            'body' => 'Synthetic terms for Phase 3 testing.',
            'active' => true,
        ]);

        Consent::create([
            'lead_id' => $lead->id,
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC'),
        ]);
    }
}
