<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Suppression;
use App\Models\User;
use App\Models\WhatsAppCampaign;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\DeliveryStatuses;
use App\Support\MobileNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class BulkWhatsAppReadinessTest extends TestCase
{
    use RefreshDatabase;

    private function createStaff(StaffRole $role, string $mobile): User
    {
        return User::create([
            'name' => 'Bulk '.$role->value,
            'mobile' => $mobile,
            'role' => $role,
            'password' => 'MahindraUdo2027!',
            'active' => true,
        ]);
    }

    private function createLeadWithConsent(User $seller, ConsentText $text, string $mobile, bool $openWindow = false, ?string $purpose = null): Lead
    {
        $lead = Lead::create([
            'name' => 'Driver '.substr($mobile, -4),
            'wa_number' => $mobile,
            'language' => 'en',
            'source' => 'general_qr',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now(),
        ]);

        Consent::create([
            'lead_id' => $lead->id,
            'consent_text_id' => $text->id,
            'purpose' => $purpose ?? $text->purpose,
            'text_version' => $text->version,
            'channel' => 'qr_form',
            'granted_at' => now()->subHour(),
        ]);

        if ($openWindow) {
            $lead->messageLogs()->create([
                'direction' => 'in',
                'message_type' => 'text',
                'status' => 'delivered',
                'payload_redacted' => [],
                'sent_at' => now('UTC')->subMinutes(15),
            ]);
        }

        return $lead;
    }

    public function test_bulk_whatsapp_multi_select_attachments_dedupe_stop_history_and_rbac(): void
    {
        Storage::fake('local');
        config([
            'udo.whatsapp_bulk.enabled' => true,
            'udo.whatsapp_bulk.consent_purposes' => ['WhatsApp updates'],
            'udo.whatsapp_bulk.attachment_types' => ['pdf', 'jpg', 'png'],
            'udo.whatsapp_bulk.attachment_max_kb' => 512,
            'udo.whatsapp_queues.interactive' => 'whatsapp-interactive',
            'udo.whatsapp_queues.bulk' => 'whatsapp-bulk',
        ]);

        $admin = $this->createStaff(StaffRole::Admin, '+919555500001');
        $manager = $this->createStaff(StaffRole::Manager, '+919555500002');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919555500003');
        $text = ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);

        $eligibleOpen = $this->createLeadWithConsent($seller, $text, '+919876511001', openWindow: true);
        $eligibleClosed = $this->createLeadWithConsent($seller, $text, '+919876511002', openWindow: false);
        $suppressed = $this->createLeadWithConsent($seller, $text, '+919876511003', openWindow: true);
        $wrongPurpose = $this->createLeadWithConsent($seller, $text, '+919876511004', openWindow: true, purpose: 'Other purpose');

        Suppression::create([
            'number_hash' => MobileNumber::hashForSuppression($suppressed->wa_number),
            'reason' => 'whatsapp_stop',
            'created_at' => now(),
        ]);

        // Manager cannot queue bulk campaigns or read campaign history.
        $this->actingAs($manager, 'web')->get(route('admin.campaigns.index'))->assertForbidden();
        $this->actingAs($manager, 'web')->post(route('admin.leads.whatsapp'), [
            'submission_key' => (string) Str::uuid(),
            'lead_ids' => [$eligibleOpen->id],
            'mode' => 'session',
            'message' => 'Manager attempt',
        ])->assertForbidden();

        // Disallowed attachment type and attachments in template mode are rejected.
        $this->actingAs($admin, 'web')->post(route('admin.leads.whatsapp'), [
            'submission_key' => (string) Str::uuid(),
            'lead_ids' => [$eligibleOpen->id],
            'mode' => 'session',
            'message' => 'Bad file',
            'attachment' => UploadedFile::fake()->create('script.exe', 10, 'application/octet-stream'),
        ])->assertSessionHasErrors('attachment');

        $this->actingAs($admin, 'web')->post(route('admin.leads.whatsapp'), [
            'submission_key' => (string) Str::uuid(),
            'lead_ids' => [$eligibleOpen->id],
            'mode' => 'template',
            'attachment' => UploadedFile::fake()->create('brochure.pdf', 20, 'application/pdf'),
        ])->assertSessionHasErrors('attachment');

        // Multi-select session campaign with valid PDF attachment queues ONLY the eligible open-window lead.
        $submissionKey = (string) Str::uuid();
        $payload = [
            'submission_key' => $submissionKey,
            'lead_ids' => [$eligibleOpen->id, $eligibleClosed->id, $suppressed->id, $wrongPurpose->id],
            'mode' => 'session',
            'message' => 'Showroom test drive camp this Sunday.',
            'attachment' => UploadedFile::fake()->create('camp.pdf', 50, 'application/pdf'),
        ];

        $this->actingAs($admin, 'web')->post(route('admin.leads.whatsapp'), $payload)
            ->assertRedirect(route('admin.leads.index'))
            ->assertSessionHas('success', 'Queued for 1 leads. Skipped 3 ineligible leads.');

        // Replaying the exact submission_key creates zero duplicate campaigns or message logs.
        $this->actingAs($admin, 'web')->post(route('admin.leads.whatsapp'), $payload)
            ->assertRedirect(route('admin.leads.index'))
            ->assertSessionHas('success', 'This message was already submitted.');

        $campaign = WhatsAppCampaign::sole();
        $this->assertSame('pdf', $campaign->attachment_type);
        $this->assertNotNull($campaign->attachment_path);

        $log = MessageLog::where('transition_key', "campaign:{$campaign->id}")->sole();
        $this->assertSame($eligibleOpen->id, $log->lead_id);
        $this->assertSame('sent', $log->status);

        // Simulate provider delivery receipt and inspect Campaign History & Detail views.
        app(DeliveryStatuses::class)->record([
            'id' => $log->provider_id,
            'status' => 'delivered',
            'timestamp' => now('UTC')->timestamp,
        ]);

        $this->actingAs($admin, 'web')->get(route('admin.campaigns.index'))
            ->assertOk()
            ->assertSee('Custom message')
            ->assertSee('PDF attachment')
            ->assertSee('View recipients');

        $this->actingAs($admin, 'web')->get(route('admin.campaigns.show', $campaign))
            ->assertOk()
            ->assertSee('Showroom test drive camp this Sunday.')
            ->assertSee($eligibleOpen->name)
            ->assertDontSee($eligibleOpen->wa_number);
    }

    public function test_interactive_message_executes_without_delay_even_while_a_bulk_job_is_already_executing(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919555500011');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919555500012');
        $text = ConsentText::create([
            'version' => 'v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'WhatsApp updates', 'body' => 'Consent text', 'active' => true, 'created_by' => $admin->id,
        ]);

        config([
            'queue.default' => 'database',
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_waba_id' => '10001',
            'udo.whatsapp_phone_number_id' => '10002',
            'udo.whatsapp_graph_version' => 'v25.0',
            'udo.whatsapp_access_token' => 'test-token',
            'udo.whatsapp_queues.interactive' => 'whatsapp-interactive',
            'udo.whatsapp_queues.bulk' => 'whatsapp-bulk',
            'udo.whatsapp_bulk.enabled' => true,
            'udo.whatsapp_bulk.consent_purposes' => ['WhatsApp updates'],
        ]);
        app()->forgetInstance(WhatsAppGateway::class);

        AppSetting::singleton()->update([
            'template_map' => [
                TemplateRegistry::FIRST_CONTACT => ['name' => 'udo_first_contact', 'language' => 'en_US'],
                'bulk_campaign' => ['name' => 'udo_bulk_promo', 'language' => 'en_US'],
            ],
            'updated_by' => $admin->id,
        ]);
        DB::table('jobs')->delete();

        $bulkLead1 = $this->createLeadWithConsent($seller, $text, '+919876522001');
        $bulkLead2 = $this->createLeadWithConsent($seller, $text, '+919876522002');
        $interactiveLead = $this->createLeadWithConsent($seller, $text, '+919876522099');

        $makeLog = static fn (Lead $lead, bool $isBulk): MessageLog => MessageLog::create([
            'lead_id' => $lead->id,
            'direction' => 'out',
            'template_name' => $isBulk ? 'udo_bulk_promo' : 'udo_first_contact',
            'message_type' => 'template',
            'status' => 'queued',
            'transition_key' => ($isBulk ? 'campaign:99:' : 'lead_captured:').$lead->id,
            'payload_redacted' => [
                'logical_template' => $isBulk ? 'bulk_campaign' : TemplateRegistry::FIRST_CONTACT,
                'language' => 'en_US',
                'placeholders' => $isBulk ? [] : ['driver_name' => $lead->name, 'stand_name' => 'CAI Mahindra'],
            ],
        ]);

        $bulkLog1 = $makeLog($bulkLead1, true);
        $bulkLog2 = $makeLog($bulkLead2, true);
        $interactiveLog = $makeLog($interactiveLead, false);

        SendWhatsAppMessageJob::dispatch($bulkLog1->id, isBulkCampaign: true);
        SendWhatsAppMessageJob::dispatch($bulkLog2->id, isBulkCampaign: true);

        $executionOrder = [];
        $worker = app('queue.worker');
        $options = new WorkerOptions('test', 0, 128, 60, 0.2, 3);

        Http::preventStrayRequests();
        Http::fake([
            'https://graph.facebook.com/v25.0/10001/message_templates*' => Http::response([
                'data' => [
                    ['name' => 'udo_first_contact', 'language' => 'en_US', 'status' => 'APPROVED', 'components' => []],
                    ['name' => 'udo_bulk_promo', 'language' => 'en_US', 'status' => 'APPROVED', 'components' => []],
                ],
            ]),
            'https://graph.facebook.com/v25.0/10002/messages' => function ($request) use (&$executionOrder, $interactiveLog, $worker, $options) {
                $template = data_get($request->data(), 'template.name');
                $to = (string) data_get($request->data(), 'to');

                if ($template === 'udo_bulk_promo' && str_ends_with($to, '22001')) {
                    $executionOrder[] = 'bulk_1_started';

                    // While bulk job #1 is actively executing, an interactive message arrives
                    // and a dedicated interactive worker processes it immediately without waiting for bulk_1 to finish.
                    SendWhatsAppMessageJob::dispatch($interactiveLog->id, isBulkCampaign: false);
                    $worker->runNextJob('database', 'whatsapp-interactive,default', $options);

                    $executionOrder[] = 'bulk_1_completed';

                    return Http::response(['messages' => [['id' => 'wamid.bulk-1']]]);
                }

                if ($template === 'udo_first_contact') {
                    $executionOrder[] = 'interactive_completed';

                    return Http::response(['messages' => [['id' => 'wamid.interactive-1']]]);
                }

                $executionOrder[] = 'bulk_2_completed';

                return Http::response(['messages' => [['id' => 'wamid.bulk-2']]]);
            },
        ]);

        // Bulk worker begins executing bulk job #1; interactive job completes BEFORE bulk job #1 finishes.
        $worker->runNextJob('database', 'whatsapp-bulk', $options);
        $worker->runNextJob('database', 'whatsapp-bulk', $options);

        $this->assertSame([
            'bulk_1_started',
            'interactive_completed',
            'bulk_1_completed',
            'bulk_2_completed',
        ], $executionOrder);
        $this->assertSame('sent', $interactiveLog->fresh()->status);
        $this->assertSame('sent', $bulkLog1->fresh()->status);
        $this->assertSame('sent', $bulkLog2->fresh()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }
}
