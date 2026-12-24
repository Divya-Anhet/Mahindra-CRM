<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Events\LeadCaptured;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\CatalogAsset;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\FollowUpTask;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\StaffNotification;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\VehicleModel;
use App\Services\FollowUpTasks;
use App\Services\InboundMessageHandler;
use App\Services\OutboundMessageService;
use App\Services\QrTokenService;
use App\Services\TemplateRegistry;
use App\Services\WhatsApp\WhatsAppSendResult;
use App\Services\WhatsAppJourney;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ClientChangeRequirementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['udo.auth_mode' => 'local-password', 'udo.public_url' => 'https://udo.test', 'udo.whatsapp_driver' => 'fake']);
    }

    public function test_public_qr_stand_selection_preserves_token_attribution(): void
    {
        Event::fake([LeadCaptured::class]);
        $seller = $this->staff(StaffRole::Salesperson, '9876543101');
        $stand = AutoStand::create(['name' => 'Sample stand', 'locality' => 'Test locality', 'auto_count' => 1, 'active' => true]);
        $this->consentText();
        Sanctum::actingAs($seller);

        $url = $this->postJson('/api/v1/qr/general')->assertCreated()->json('data.qr_url');
        $inactiveStand = AutoStand::create(['name' => 'Inactive stand', 'locality' => 'Test locality', 'auto_count' => 1, 'active' => false]);
        $otherStand = AutoStand::create(['name' => 'Other active stand', 'locality' => 'Test locality', 'auto_count' => 1, 'active' => true]);
        $this->get($url)->assertOk()
            ->assertSee('name="stand_id"', false)
            ->assertSee('Select an Auto Stand (optional)')
            ->assertSee($stand->name)
            ->assertDontSee(' selected', false)
            ->assertDontSee($inactiveStand->name);
        $this->postJson($url.'/leads', [
            'name' => 'Inactive stand submission',
            'wa_number' => '9876543104',
            'consent' => true,
            'submission_key' => (string) Str::uuid(),
            'stand_id' => $inactiveStand->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('stand_id');
        $this->assertDatabaseMissing('leads', ['name' => 'Inactive stand submission']);
        $this->postJson($url.'/leads', [
            'name' => 'General QR without selection',
            'wa_number' => '9876543105',
            'consent' => true,
            'submission_key' => (string) Str::uuid(),
        ])->assertCreated();
        $this->assertDatabaseHas('leads', ['name' => 'General QR without selection', 'stand_id' => null, 'source' => 'general_qr']);
        $this->postJson($url.'/leads', [
            'name' => 'General QR driver',
            'language' => 'ta',
            'wa_number' => '9876543102',
            'consent' => true,
            'submission_key' => (string) Str::uuid(),
            'driver_vehicle_details' => ['purchase_preference' => 'exchange', 'registration_number' => 'tn 01 ab 1234'],
            'stand_id' => $stand->id,
            'latitude' => 11.0023,
            'longitude' => 76.9921,
        ])->assertCreated();
        $lead = Lead::where('name', 'General QR driver')->sole();
        $this->assertSame('ta', $lead->language);
        $this->assertSame('general_qr', $lead->source);
        $this->assertSame($stand->id, $lead->stand_id);
        $this->assertNull($lead->visit_id);
        $this->assertSame($seller->id, $lead->salesperson_id);
        $this->assertTrue($lead->exchange_follow_up);
        $this->assertSame('TN01AB1234', $lead->driver_vehicle_details['registration_number']);
        $this->assertSame(11.0023, $lead->latitude);
        $this->getJson("/api/v1/leads/{$lead->id}")->assertOk()
            ->assertJsonPath('data.latitude', 11.0023)
            ->assertJsonPath('data.longitude', 76.9921)
            ->assertJsonPath('data.location_description', null);
        $this->patchJson("/api/v1/leads/{$lead->id}/location", ['location_description' => 'Near the east gate'])
            ->assertOk()
            ->assertJsonPath('data.latitude', 11.0023)
            ->assertJsonPath('data.longitude', 76.9921)
            ->assertJsonPath('data.location_description', 'Near the east gate');

        $visitId = $this->postJson("/api/v1/stands/{$stand->id}/visits")->assertCreated()->json('data.id');
        $standUrl = $this->postJson("/api/v1/visits/{$visitId}/qr")->assertCreated()->json('data.qr_url');
        $this->get($standUrl)->assertOk()
            ->assertSee($stand->name)
            ->assertSee('value="'.$stand->id.'" selected', false)
            ->assertDontSee($otherStand->name);
        $this->postJson($standUrl.'/leads', [
            'name' => 'Stand QR driver', 'wa_number' => '9876543103', 'consent' => true,
            'submission_key' => (string) Str::uuid(),
            'stand_id' => $otherStand->id,
        ])->assertCreated();
        $this->assertDatabaseHas('leads', ['name' => 'Stand QR driver', 'source' => 'qr', 'stand_id' => $stand->id, 'visit_id' => $visitId]);

        $this->deleteJson('/api/v1/qr/general')->assertOk()->assertJsonPath('data.revoked_count', 1);
        $this->get($url)->assertGone();
        $this->get($standUrl)->assertOk();

        $otherSeller = $this->staff(StaffRole::Salesperson, '9876543106');
        Sanctum::actingAs($otherSeller);
        $this->getJson("/api/v1/leads/{$lead->id}")->assertNotFound();
        $this->actingAs($this->staff(StaffRole::Admin, '9876543107'), 'web')
            ->get(route('admin.leads.show', $lead))
            ->assertOk()->assertSee('Near the east gate')->assertSee('11.0023, 76.9921');
    }

    public function test_manual_follow_up_keeps_a_deactivated_stand_and_only_allows_active_reassignments(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->staff(StaffRole::Salesperson, '9876543160'));
        $original = AutoStand::create(['name' => 'Original', 'locality' => 'East', 'auto_count' => 2, 'active' => true]);
        $active = AutoStand::create(['name' => 'Current', 'locality' => 'West', 'auto_count' => 3, 'active' => true]);
        $id = $this->postJson('/api/v1/leads', [
            'name' => 'Test driver',
            'wa_number' => '9876543161',
            'stand_id' => $original->id,
            'submission_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $original->update(['active' => false]);
        $url = "/api/v1/leads/{$id}/manual";

        $this->patchJson($url, ['phone_follow_up_status' => 'contacted'])
            ->assertOk()->assertJsonPath('data.stand_id', $original->id);
        $this->assertDatabaseHas('leads', ['id' => $id, 'stand_id' => $original->id, 'phone_follow_up_status' => 'contacted']);
        $this->patchJson($url, ['stand_id' => $active->id])->assertOk()->assertJsonPath('data.stand_id', $active->id);
        $this->patchJson($url, ['stand_id' => $original->id])->assertUnprocessable()->assertJsonValidationErrors('stand_id');
        $this->assertDatabaseHas('leads', ['id' => $id, 'stand_id' => $active->id]);
        $this->patchJson($url, ['stand_id' => null])->assertOk()->assertJsonPath('data.stand_id', null);
        $this->assertDatabaseHas('leads', ['id' => $id, 'stand_id' => null, 'phone_follow_up_status' => 'contacted']);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_manual_leads_offer_english_and_tamil_and_keep_a_saved_retired_language(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->staff(StaffRole::Salesperson, '9876543170'));
        $input = ['name' => 'Language driver', 'wa_number' => '9876543171', 'submission_key' => (string) Str::uuid()];
        foreach (['hi', 'kn'] as $retiredLanguage) {
            $this->postJson('/api/v1/leads', [...$input, 'language' => $retiredLanguage])
                ->assertUnprocessable()->assertJsonValidationErrors('language');
        }
        $id = $this->postJson('/api/v1/leads', [...$input, 'language' => 'ta'])->assertCreated()->json('data.id');
        $url = "/api/v1/leads/{$id}/manual";
        $this->patchJson($url, ['language' => 'hi'])->assertUnprocessable()->assertJsonValidationErrors('language');
        $this->assertDatabaseHas('leads', ['id' => $id, 'language' => 'ta']);

        Lead::whereKey($id)->update(['language' => 'hi']);
        $this->patchJson($url, ['language' => 'hi', 'phone_follow_up_status' => 'contacted'])->assertOk();
        $this->assertDatabaseHas('leads', ['id' => $id, 'language' => 'hi', 'phone_follow_up_status' => 'contacted']);
        $this->patchJson($url, ['language' => 'kn'])->assertUnprocessable()->assertJsonValidationErrors('language');
        $this->patchJson($url, ['language' => 'en'])->assertOk();
        $this->assertDatabaseHas('leads', ['id' => $id, 'language' => 'en']);
    }

    public function test_manual_lead_never_creates_whatsapp_consent_and_only_its_owner_can_edit_it(): void
    {
        Queue::fake();
        config(['udo.lead_number_visibility' => 'masked']);
        $seller = $this->staff(StaffRole::Salesperson, '9876543110');
        $other = $this->staff(StaffRole::Salesperson, '9876543111');
        $admin = $this->staff(StaffRole::Admin, '9876543112');
        $input = ['name' => 'Manual lead', 'wa_number' => '9876543113', 'submission_key' => (string) Str::uuid()];

        Sanctum::actingAs($seller);
        $this->postJson('/api/v1/leads', [...$input, 'latitude' => 10])->assertUnprocessable();
        $id = $this->postJson('/api/v1/leads', $input)->assertCreated()->assertJsonPath('data.classification', 'E')->json('data.id');
        $this->postJson('/api/v1/leads', $input)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson('/api/v1/leads', [...$input, 'submission_key' => (string) Str::uuid()])->assertConflict();
        $this->patchJson("/api/v1/leads/{$id}/manual", ['phone_follow_up_status' => 'contacted', 'location_description' => 'Test locality'])
            ->assertOk()->assertJsonPath('data.phone_follow_up_status', 'contacted')
            ->assertJsonPath('data.wa_number', '+91********13');
        $this->assertDatabaseHas('leads', ['id' => $id, 'wa_number' => '+919876543113']);
        $this->patchJson("/api/v1/leads/{$id}/location", ['location_description' => 'Updated locality'])
            ->assertOk()->assertJsonPath('data.location_description', 'Updated locality');
        $this->assertDatabaseMissing('consents', ['lead_id' => $id]);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);

        Sanctum::actingAs($other);
        $this->patchJson("/api/v1/leads/{$id}/manual", $input)->assertNotFound();
        $this->patchJson("/api/v1/leads/{$id}/location", ['location_description' => 'Another locality'])->assertNotFound();
        $this->patchJson("/api/v1/admin/leads/{$id}/classification", ['classification' => 'B'])->assertForbidden();
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/admin/leads/{$id}/classification", ['classification' => 'B'])->assertOk()
            ->assertJsonPath('data.classification', 'B')->assertJsonPath('data.status', LeadStatus::New->value);
        $this->getJson('/api/v1/admin/leads?classification=B')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'record_id' => $id, 'action' => 'lead.classification']);
        $this->actingAs($admin, 'web')->get(route('admin.leads.show', $id))->assertOk()->assertSee('Phone follow-up')->assertSee('Assign follow-up task');
        $this->get(route('dashboard', ['classification' => 'B']))->assertOk()->assertSee('Total Bookings');
        config(['udo.lead_number_visibility' => 'masked', 'udo.whatsapp_bulk.enabled' => true]);
        $this->get(route('admin.leads.index', ['classification' => 'B']))->assertOk()
            ->assertSee('Manual lead')->assertSee('Manual entry')->assertSee('Booked')
            ->assertSee('name="lead_ids[]"', false)->assertDontSee($input['wa_number']);
    }

    public function test_classification_edits_require_admin_and_explicit_backward_permission(): void
    {
        Queue::fake();
        $seller = $this->staff(StaffRole::Salesperson, '9876543191');
        $admin = $this->staff(StaffRole::Admin, '9876543192');
        $lead = $this->lead($seller, '9876543193');
        $url = "/api/v1/admin/leads/{$lead->id}/classification";

        Sanctum::actingAs($admin);
        foreach (['T', 'B', 'R'] as $stage) {
            $this->patchJson($url, ['classification' => $stage])->assertOk()->assertJsonPath('data.classification', $stage);
        }
        $this->patchJson($url, ['classification' => 'X'])->assertUnprocessable();
        $this->patchJson($url, ['classification' => 'B'])->assertUnprocessable()->assertJsonValidationErrors('classification');
        $this->assertSame('R', $lead->fresh()->classification->value);
        $this->assertSame(3, $lead->statusHistory()->where('action', 'lead.classification')->count());

        config(['udo.classification_backward_transitions' => ['R:B']]);
        Sanctum::actingAs($seller);
        $this->patchJson($url, ['classification' => 'B'])->assertForbidden();
        Sanctum::actingAs($admin);
        $this->patchJson($url, ['classification' => 'T'])->assertUnprocessable();
        $this->patchJson($url, ['classification' => 'B'])->assertOk()->assertJsonPath('data.classification', 'B');
        $this->patchJson($url, ['classification' => 'B'])->assertOk();
        $history = $lead->statusHistory()->where('action', 'lead.classification')->get();
        $this->assertCount(4, $history);
        $this->assertSame('R', $history->last()->before_json['classification']);
        $this->assertSame('B', $history->last()->after_json['classification']);
        $this->assertSame($admin->id, $history->last()->actor_id);
    }

    public function test_tasks_require_remarks_scope_and_send_each_configured_escalation_once(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876543120');
        $other = $this->staff(StaffRole::Salesperson, '9876543121');
        $manager = $this->staff(StaffRole::Admin, '9876543122');
        $lead = $this->lead($seller, '9876543123');

        Sanctum::actingAs($manager);
        $taskId = $this->postJson("/api/v1/admin/leads/{$lead->id}/tasks", [
            'subject' => 'Phone follow-up',
            'manager_id' => $manager->id,
            'due_at' => now('Asia/Kolkata')->subDays(3)->format('Y-m-d\TH:i'),
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/tasks?status=overdue')->assertOk()->assertJsonPath('data.0.id', $taskId);
        $this->patchJson("/api/v1/tasks/{$taskId}", ['status' => 'delayed'])->assertUnprocessable();
        $this->patchJson("/api/v1/tasks/{$taskId}", ['status' => 'delayed', 'remarks' => 'Customer asked for a later call.'])
            ->assertOk()->assertJsonPath('data.status', 'delayed');

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/tasks')->assertOk()->assertJsonCount(0, 'data');
        $this->patchJson("/api/v1/tasks/{$taskId}", ['status' => 'completed'])->assertNotFound();

        app(FollowUpTasks::class)->sendDueAlerts(1440, 2880);
        app(FollowUpTasks::class)->sendDueAlerts(1440, 2880);
        $this->assertSame(1, StaffNotification::where('user_id', $seller->id)->where('type', 'task_d1')->count());
        $this->assertSame(1, StaffNotification::where('user_id', $manager->id)->where('type', 'task_escalated')->count());
        $this->assertNotNull(FollowUpTask::findOrFail($taskId)->escalated_at);
        $this->actingAs($manager, 'web')->get(route('admin.tasks.index', ['status' => 'd2']))->assertOk()->assertSee('Phone follow-up');
    }

    public function test_tasks_use_compact_pagination_with_independent_page_links_and_filters(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876543170');
        $seller = $this->staff(StaffRole::Salesperson, '9876543171');
        $lead = $this->lead($seller, '9876543172');

        foreach (range(1, 21) as $index) {
            $lead->followUpTasks()->create([
                'salesperson_id' => $seller->id,
                'subject' => 'Follow-up '.$index,
                'status' => 'pending',
                'due_at' => now(),
            ]);
            $lead->whatsappFollowUpTasks()->create([
                'assigned_staff_id' => $seller->id,
                'purpose' => 'purchase_interest',
                'journey_scope' => $index,
            ]);
        }

        $response = $this->actingAs($admin, 'web')->get(route('admin.tasks.index', ['status' => 'open', 'wa_page' => 2]));

        $response->assertOk()
            ->assertSee('aria-label="Follow-up tasks pagination"', false)
            ->assertSee('aria-label="WhatsApp tasks pagination"', false)
            ->assertSee('status=open&amp;wa_page=2&amp;page=2" rel="next"', false)
            ->assertSee('status=open&amp;wa_page=1" rel="prev"', false)
            ->assertSee('aria-current="page">2</span>', false)
            ->assertDontSee('class="w-5 h-5"', false);
    }

    public function test_whatsapp_answers_keep_stop_and_record_separate_customer_responses(): void
    {
        config(['udo.client_whatsapp_journey' => true]);
        Queue::fake();
        $seller = $this->staff(StaffRole::Salesperson, '9876543130');
        $lead = $this->lead($seller, '9876543131');
        $this->grantConsent($lead);
        foreach (['purchase_interest_question', 'finance_question'] as $template) {
            $this->recordSent($lead, $template, $template);
        }

        $handler = app(InboundMessageHandler::class);
        $this->assertSame('purchase_interest_recorded', $handler->handle('interest-1', $lead->wa_number, 'button', ['button_id' => 'purchase_interest:yes']));
        $this->assertSame('finance_assistance_recorded', $handler->handle('finance-1', $lead->wa_number, 'button', ['button_id' => 'finance_assistance:no']));
        $lead->refresh();
        $this->assertTrue($lead->purchase_interest);
        $this->assertFalse($lead->finance_assistance);
        $this->assertNull($lead->test_drive_response);
        $this->assertSame('opted_out', $handler->handle('stop-1', $lead->wa_number, 'text', ['text' => 'STOP']));
        $this->assertSame('ignored', $handler->handle('interest-2', $lead->wa_number, 'button', ['button_id' => 'purchase_interest:no']));
        $this->assertTrue($lead->fresh()->purchase_interest);
        $this->assertDatabaseHas('suppressions', ['number_hash' => MobileNumber::hashForSuppression($lead->wa_number)]);
    }

    #[TestWith(['yes', true])]
    #[TestWith(['no', false])]
    #[TestWith(['yes', false, 'no'])]
    #[TestWith(['no', true, 'yes'])]
    public function test_booking_button_waits_for_its_receipt_then_records_once(string $answer, bool $expected, ?string $newer = null): void
    {
        Queue::fake();
        config([
            'udo.client_whatsapp_journey' => true,
            'udo.whatsapp_documented_journey' => true,
            'udo.whatsapp_app_secret' => 'booking-test',
        ]);
        $lead = $this->lead($this->staff(StaffRole::Salesperson, '9876543161'), '9876543162');
        $this->grantConsent($lead);
        $lead->consents()->update(['granted_at' => now('UTC')->subMinute()]);
        $this->recordSent($lead, 'vehicle_booking_question', 'previous', 'wamid.previous');
        $prompt = $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'status' => 'queued',
            'transition_key' => 'booking:current', 'template_name' => 'vehicle_booking_question',
            'payload_redacted' => [
                'logical_template' => 'vehicle_booking_question', 'consent_id' => $lead->consents()->sole()->id,
                'dispatch_started_at' => now('UTC')->subSeconds(4)->timestamp, 'dispatch_in_flight' => true,
            ],
        ]);
        $timestamp = now('UTC')->subSeconds(3)->timestamp;
        $post = function (string $id, int $at, string $context = 'wamid.current', ?string $choice = null) use ($lead, $answer) {
            $message = [
                'id' => $id, 'from' => $lead->wa_number, 'type' => 'button', 'timestamp' => (string) $at,
                'context' => ['id' => $context], 'button' => ['payload' => 'booking_response:'.($choice ?? $answer)],
            ];
            $raw = json_encode(['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]], JSON_THROW_ON_ERROR);

            return $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'booking-test'),
                'CONTENT_TYPE' => 'application/json',
            ], $raw);
        };

        $post('wamid.stale', $timestamp - 10)->assertOk();
        $current = $prompt->payload_redacted;
        $prompt->update(['payload_redacted' => [...$current, 'consent_id' => $current['consent_id'] + 1]]);
        $post('wamid.wrong-consent', $timestamp)->assertOk();
        $prompt->update(['payload_redacted' => [...$current, 'dispatch_in_flight' => false]]);
        $post('wamid.not-started', $timestamp)->assertOk();
        $prompt->update(['payload_redacted' => $current]);
        $post('wamid.answer', $timestamp)->assertStatus(503)->assertJsonPath('status', 'retry');
        $this->assertDatabaseMissing('message_logs', ['provider_id' => 'wamid.answer']);
        $this->assertNull($lead->fresh()->booking_response);
        $prompt->update([
            'status' => 'sent', 'sent_at' => now('UTC'), 'provider_id' => 'wamid.current',
            'payload_redacted' => [...$prompt->payload_redacted, 'dispatch_in_flight' => false],
        ]);
        $post('wamid.unrelated', $timestamp, 'wamid.other')->assertOk();
        $this->assertNull($lead->fresh()->booking_response);
        if ($newer !== null) {
            $post('wamid.newer', $timestamp + 1, choice: $newer)->assertOk();
            $this->assertSame($expected, $lead->fresh()->booking_response);
        }
        $post('wamid.answer', $timestamp)->assertOk();
        $post('wamid.answer', $timestamp)->assertOk();
        $this->assertSame($expected, $lead->fresh()->booking_response);
        $this->assertSame(1, MessageLog::where('provider_id', 'wamid.answer')->count());
        $this->assertSame(1, AuditLog::where('action', 'lead.customer_response')->where('record_id', $lead->id)->count());

        if ($newer !== null) {
            $post('wamid.reaffirm', $timestamp + 3, choice: $newer)->assertOk();
            $post('wamid.late', $timestamp + 2)->assertOk();
            $post('wamid.tie', $timestamp + 3)->assertOk();
            $this->assertSame($expected, $lead->fresh()->booking_response);
            $this->assertSame(1, AuditLog::where('action', 'lead.customer_response')->count());
            $this->travel(5)->seconds();
            $post('wamid.superseded', $timestamp + 4, 'wamid.previous')->assertOk();
            $this->assertSame($expected, $lead->fresh()->booking_response);
            $post('wamid.changed', $timestamp + 5)->assertOk();
            $this->assertSame(! $expected, $lead->fresh()->booking_response);
            $this->assertSame(2, AuditLog::where('action', 'lead.customer_response')->count());
        }
    }

    public function test_legacy_booking_timestamp_and_renewed_booking_are_isolated(): void
    {
        Queue::fake();
        config(['udo.client_whatsapp_journey' => true, 'udo.whatsapp_documented_journey' => true]);
        $lead = $this->lead($this->staff(StaffRole::Salesperson, '9876543161'), '9876543162');
        $this->grantConsent($lead);
        $oldConsent = $lead->consents()->sole();
        $this->recordSent($lead, 'vehicle_booking_question', 'booking:old', 'wamid.old');
        $handler = app(InboundMessageHandler::class);
        $reply = fn (string $id, string $choice, string $context, CarbonImmutable $time) => $handler->handle(
            $id, $lead->wa_number, 'button', ['button_id' => 'booking_response:'.$choice, 'reply_to' => $context, 'provider_event' => true], $time,
        );
        $this->travel(10)->seconds();
        $now = CarbonImmutable::now('UTC');
        $this->assertSame('booking_response_recorded', $reply('old-yes', 'yes', 'wamid.old', $now->subSeconds(2)));
        // Existing receipts predate the per-question timestamp.
        $lead->messageLogs()->where('provider_id', 'wamid.old')->sole()->update([
            'payload_redacted' => ['logical_template' => 'vehicle_booking_question'],
        ]);
        $this->assertSame('ignored', $reply('old-late', 'no', 'wamid.old', $now->subSeconds(4)));
        $this->assertTrue($lead->fresh()->booking_response);

        $oldConsent->update(['withdrawn_at' => $now]);
        $this->travel(5)->seconds();
        $this->grantConsent($lead);
        $renewal = $lead->consents()->whereNull('withdrawn_at')->sole();
        $renewal->update(['channel' => 'staging_reenrollment']);
        $this->recordSent($lead, 'vehicle_booking_question', "renewed:{$renewal->id}:booking", 'wamid.new');
        $this->travel(5)->seconds();
        $now = CarbonImmutable::now('UTC');
        $this->assertSame('ignored', $reply('wrong-consent', 'yes', 'wamid.old', $now));
        $this->assertSame('booking_response_recorded', $reply('new-no', 'no', 'wamid.new', $now));
        $this->assertSame('ignored', $reply('new-late', 'yes', 'wamid.new', $now->subSeconds(2)));
        $this->assertFalse($renewal->fresh()->whatsapp_journey_answers['booking_response']);
        $this->assertTrue($lead->fresh()->booking_response);
        $this->assertSame(2, AuditLog::where('action', 'lead.customer_response')->count());
    }

    #[TestWith([true, 'FEEDBACK 5 poor service'])]
    #[TestWith([true, 'FEEDBACK 2'])]
    #[TestWith([false, 'NEGATIVE FEEDBACK poor service'])]
    #[TestWith([false, 'RATING 2'])]
    #[TestWith([false, 'RATING 1', 'other_team'])]
    #[TestWith([false, 'RATING 1', 'invalid_backup'])]
    #[TestWith([false, 'RATING 1', 'assigned_admin'])]
    public function test_feedback_escalation_uses_only_authorized_recipients(bool $documented, string $message, string $scenario = 'inactive'): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876543160');
        $seller = $this->staff(StaffRole::Salesperson, '9876543161');
        $stale = $this->staff(StaffRole::Manager, '9876543163');
        $stale->update(['active' => $scenario !== 'inactive']);
        $expected = [$admin->id];
        if (in_array($scenario, ['other_team', 'assigned_admin'], true)) {
            $manager = $this->staff(StaffRole::Manager, '9876543164');
            $seller->update(['manager_id' => $manager->id]);
            $expected = $scenario === 'assigned_admin' ? [$manager->id, $admin->id] : [$manager->id];
        }
        if (! $documented && $scenario === 'inactive') {
            $this->staff(StaffRole::Admin, '9876543165');
        }
        $lead = $this->lead($seller, '9876543162');
        $this->grantConsent($lead);
        config([
            'udo.client_whatsapp_journey' => true, 'udo.whatsapp_documented_journey' => $documented,
            'udo.feedback_manager_id' => $scenario === 'invalid_backup' ? $seller->id : $admin->id,
            'udo.low_rating_threshold' => 2,
            'udo.whatsapp_feedback_alert_below' => 3, 'udo.negative_feedback_terms' => ['poor service'],
        ]);
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now('UTC'), 'attendance' => 'attended']);
        FollowUpTask::create([
            'lead_id' => $lead->id, 'test_drive_id' => $drive->id,
            'manager_id' => $scenario === 'assigned_admin' ? $admin->id : $stale->id,
            'salesperson_id' => $seller->id, 'subject' => 'Test drive', 'due_at' => now('UTC'),
        ]);
        $logical = $documented ? TemplateRegistry::TEST_DRIVE_FEEDBACK : 'test_drive_feedback_question';
        $this->recordSent($lead, $logical, 'drive:'.$drive->id, 'wamid.feedback');
        $lead->messageLogs()->sole()->update(['payload_redacted' => [
            'logical_template' => $logical, 'feedback_drive_id' => $drive->id, 'consent_id' => $lead->consents()->sole()->id,
        ]]);
        $handler = app(InboundMessageHandler::class);
        $payload = ['text' => $message, 'reply_to' => 'wamid.feedback'];
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('wamid.rating', $lead->wa_number, 'text', $payload));
        $this->assertSame('duplicate_provider_id', $handler->handle('wamid.rating', $lead->wa_number, 'text', $payload));
        $this->assertEqualsCanonicalizing($expected, StaffNotification::where('test_drive_id', $drive->id)->pluck('user_id')->all());
    }

    public function test_feedback_and_staff_order_events_are_scoped_and_audited(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876543160');
        $seller = $this->staff(StaffRole::Salesperson, '9876543161');
        $lead = $this->lead($seller, '9876543162');
        $this->grantConsent($lead);
        config([
            'udo.client_whatsapp_journey' => true,
            'udo.feedback_manager_id' => $admin->id,
            'udo.low_rating_threshold' => 2,
        ]);
        $drive = TestDrive::create(['lead_id' => $lead->id, 'booked_at' => now('UTC'), 'attendance' => 'attended']);
        $this->recordSent($lead, 'test_drive_feedback_question', 'drive:'.$drive->id);
        $handler = app(InboundMessageHandler::class);
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('rating-1', $lead->wa_number, 'text', ['text' => 'RATING 2']));
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('review-1', $lead->wa_number, 'text', ['text' => 'NEGATIVE FEEDBACK Late handover']));
        $this->assertSame(2, $drive->fresh()->customer_rating);
        $this->assertSame('Late handover', $drive->fresh()->customer_feedback);
        $this->assertSame(1, StaffNotification::where('type', 'test_drive_feedback_alert')->where('user_id', $admin->id)->count());

        Sanctum::actingAs($admin);
        $url = "/api/v1/admin/leads/{$lead->id}/order-status";
        $this->postJson($url, ['event' => 'advance_payment_received'])->assertForbidden();
        config(['udo.order_status_source' => 'staff']);
        $this->postJson($url, ['event' => 'advance_payment_received'])->assertOk();
        $this->postJson($url, ['event' => 'advance_payment_received'])->assertOk();
        $this->postJson($url, ['event' => 'order_confirmed'])->assertOk();
        $this->assertNotNull($lead->fresh()->advance_payment_received_at);
        $this->assertNotNull($lead->fresh()->order_confirmed_at);
        $this->assertSame(LeadStatus::New, $lead->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['record_id' => $lead->id, 'actor_id' => $admin->id, 'action' => 'lead.order_confirmed']);
    }

    public function test_commercial_events_resume_once_after_mapping_without_replaying_disabled_events(): void
    {
        Queue::fake();
        $admin = $this->staff(StaffRole::Admin, '9876543172');
        $seller = $this->staff(StaffRole::Salesperson, '9876543173');
        $lead = $this->lead($seller, '9876543174');
        $this->grantConsent($lead);
        $historical = $this->lead($seller, '9876543175');
        $this->grantConsent($historical);
        config(['udo.order_status_source' => 'staff', 'udo.client_whatsapp_journey' => false]);
        $settings = AppSetting::singleton();
        $settings->update(['template_map' => []]);
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/admin/leads/{$historical->id}/order-status", ['event' => 'order_confirmed'])->assertOk();
        config(['udo.client_whatsapp_journey' => true]);

        $url = "/api/v1/admin/leads/{$lead->id}/order-status";
        $this->postJson($url, ['event' => 'advance_payment_received'])->assertOk();
        $this->postJson($url, ['event' => 'order_confirmed'])->assertOk();
        $original = $lead->fresh()->advance_payment_received_at->toIso8601String();
        $this->assertSame(2, $lead->messageLogs()->where('error_code', OutboundMessageService::COMMERCIAL_MAPPING_PENDING)->count());

        $settings->update(['template_map' => [
            'advance_payment_received' => ['name' => 'advance_notice', 'language' => 'en'],
            'order_confirmed' => ['name' => 'order_notice', 'language' => 'en'],
        ]]);
        $this->travel(1)->minutes();
        $this->postJson($url, ['event' => 'advance_payment_received'])->assertOk();
        $outbound = app(OutboundMessageService::class);
        $outbound->resumeCommercialMessages();
        $outbound->resumeCommercialMessages();

        $this->assertSame($original, $lead->fresh()->advance_payment_received_at->toIso8601String());
        $this->assertSame(['advance_notice', 'order_notice'], $lead->messageLogs()->whereNull('error_code')->orderBy('template_name')->pluck('template_name')->all());
        $this->assertFalse($historical->messageLogs()->exists());
        foreach ($lead->messageLogs()->get() as $message) {
            app()->call([(new SendWhatsAppMessageJob($message->id))->withFakeQueueInteractions(), 'handle']);
            app()->call([(new SendWhatsAppMessageJob($message->id))->withFakeQueueInteractions(), 'handle']);
        }
        $this->assertCount(2, app(WhatsAppGateway::class)->sent());
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function test_purchase_interest_acknowledges_once_in_both_journeys(bool $documented, bool $late): void
    {
        config(['udo.whatsapp_documented_journey' => $documented, 'udo.client_whatsapp_journey' => ! $documented]);
        Queue::fake();
        AppSetting::singleton()->update(['template_map' => [
            'purchase_interest_thanks' => ['name' => 'approved_interest_ack', 'language' => 'en'],
        ]]);
        $seller = $this->staff(StaffRole::Salesperson, '9876543130');
        $lead = $this->lead($seller, '9876543131');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        $this->grantConsent($lead);
        $this->recordSent($lead, $documented ? TemplateRegistry::PURCHASE_INTEREST : 'purchase_interest_question',
            'purchase-audit-prompt', 'wamid.purchase-audit-prompt');
        $received = CarbonImmutable::now('UTC');
        if ($late) {
            $this->travel(25)->hours();
        }
        $handler = app(InboundMessageHandler::class);
        $reply = ['button_id' => 'purchase_interest:yes', 'reply_to' => 'wamid.purchase-audit-prompt'];
        $this->assertSame('purchase_interest_recorded', $handler->handle('interest-ack-1', $lead->wa_number, 'button', $reply, $received));
        $this->assertSame('duplicate_provider_id', $handler->handle('interest-ack-1', $lead->wa_number, 'button', $reply, $received));
        $handler->handle('interest-ack-2', $lead->wa_number, 'button', $reply, $received);
        $ack = $lead->messageLogs()->where('payload_redacted->logical_template', 'purchase_interest_thanks')->sole();
        app()->call([(new SendWhatsAppMessageJob($ack->id))->withFakeQueueInteractions(), 'handle']);
        $sent = app(WhatsAppGateway::class)->sent();
        $this->assertCount(1, $sent);
        $this->assertSame($late ? 'template' : 'text', $sent[0]['method']);
        if ($late) {
            $this->assertSame('approved_interest_ack', $sent[0]['payload']['template_name']);
        } else {
            $this->assertStringStartsWith('Thank you for your interest in Mahindra. Our team will contact you shortly.', $sent[0]['payload']['body']);
        }
        $this->assertTrue($lead->fresh()->purchase_interest);
        $this->assertNull($lead->fresh()->test_drive_response);
        $this->assertNull($lead->fresh()->finance_assistance);
        $task = $lead->followUpTasks()->sole();
        $this->assertSame($seller->id, $task->salesperson_id);
        $this->assertNotNull($task->whatsapp_follow_up_task_id);
        $this->assertDatabaseHas('staff_notifications', [
            'user_id' => $seller->id,
            'lead_id' => $lead->id,
            'type' => $documented ? 'whatsapp_follow_up' : 'purchase_interest',
        ]);
        $this->assertSame('opted_out', $handler->handle('interest-ack-stop', $lead->wa_number, 'text', ['text' => 'STOP']));
        $this->assertSame('ignored', $handler->handle('interest-ack-3', $lead->wa_number, 'button', $reply, $received));
        $this->assertSame(1, $lead->messageLogs()->where('payload_redacted->logical_template', 'purchase_interest_thanks')->count());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_inactive_owner_routes_both_decisions_to_authorized_manager_only(bool $documented): void
    {
        Queue::fake();
        config(['udo.whatsapp_documented_journey' => $documented, 'udo.client_whatsapp_journey' => ! $documented]);
        $seller = $this->staff(StaffRole::Salesperson, '9876543180');
        $manager = $this->staff(StaffRole::Manager, '9876543181');
        $other = $this->staff(StaffRole::Salesperson, '9876543182');
        config(['udo.website_sales_assignee_id' => $other->id, 'udo.website_sales_notice' => 'Test callback']);
        $lead = $this->lead($seller, '9876543183');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        $this->grantConsent($lead);
        $seller->forceFill(['active' => false, 'manager_id' => $manager->id])->save();
        $this->recordSent($lead, $documented ? TemplateRegistry::PURCHASE_INTEREST : 'purchase_interest_question', 'interest', 'ask.interest');
        $handler = app(InboundMessageHandler::class);
        $this->assertSame('purchase_interest_recorded', $handler->handle('answer.interest', $lead->wa_number, 'button',
            ['button_id' => 'purchase_interest:yes', 'reply_to' => 'ask.interest'], CarbonImmutable::now('UTC')));
        $this->recordSent($lead, TemplateRegistry::TEST_DRIVE_QUESTION, 'drive', 'ask.drive');
        $reply = fn () => $handler->handle('answer.drive', $lead->wa_number, 'button',
            ['button_id' => 'test_drive_yes', 'reply_to' => 'ask.drive'], CarbonImmutable::now('UTC'));
        $this->assertSame('test_drive_requested', $reply());
        $this->assertSame('duplicate_provider_id', $reply());
        $this->assertSame(2, $lead->whatsappFollowUpTasks()->where('assigned_staff_id', $manager->id)->count());
        $this->assertSame(2, $lead->followUpTasks()->visibleTo($manager)->count());
        $this->assertSame(0, $lead->followUpTasks()->visibleTo($other)->count());
        $this->assertSame(2, StaffNotification::where('user_id', $manager->id)->where('lead_id', $lead->id)->count());
        $this->assertDatabaseMissing('staff_notifications', ['user_id' => $seller->id]);
        $this->assertDatabaseMissing('staff_notifications', ['user_id' => $other->id]);
        $this->assertSame($seller->id, $lead->fresh()->salesperson_id);
        $this->assertSame($lead->testDrives()->sole()->id, $lead->followUpTasks()->whereNotNull('test_drive_id')->sole()->test_drive_id);
    }

    public function test_unavailable_owner_without_authorized_manager_leaves_admin_actionable_task(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876543184');
        $admin = $this->staff(StaffRole::Admin, '9876543185');
        $unrelated = $this->staff(StaffRole::Manager, '9876543186');
        config(['udo.follow_up_automation.manager_id' => $unrelated->id]);
        $lead = $this->lead($seller, '9876543187');
        $seller->update(['role' => StaffRole::Manager]);
        $journey = app(WhatsAppJourney::class);
        $journey->recordDecision($lead, 'purchase_interest', true);
        $journey->recordDecision($lead, 'purchase_interest', true);
        $task = $lead->whatsappFollowUpTasks()->sole();
        $this->assertNull($task->assigned_staff_id);
        $this->assertSame($admin->id, StaffNotification::where('type', 'whatsapp_follow_up')->sole()->user_id);
        app(FollowUpTasks::class)->completeWhatsAppTask($task->id, $admin, allowAdmin: true);
        $this->assertSame('completed', $task->fresh()->status);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_mapped_purchase_acknowledgement_recovers_once_and_respects_consent(bool $documented): void
    {
        Queue::fake();
        config(['udo.whatsapp_documented_journey' => $documented, 'udo.client_whatsapp_journey' => ! $documented]);
        AppSetting::singleton()->update(['template_map' => []]);
        $seller = $this->staff(StaffRole::Salesperson, '9876543170');
        $outbound = app(OutboundMessageService::class);
        $lead = $this->lead($seller, '9876543171');
        $this->grantConsent($lead);
        $lead->update(['purchase_interest' => true, 'status' => LeadStatus::CatalogSent]);
        $ack = $outbound->queuePurchaseInterestAcknowledgement($lead);
        $this->assertSame('template_unmapped', $ack->error_code);
        $this->assertSame($lead->consents()->sole()->id, $ack->payload_redacted['consent_id']);
        $this->assertSame($ack->id, $outbound->queuePurchaseInterestAcknowledgement($lead)->id);
        $withdrawn = $this->lead($seller, '9876543172');
        $this->grantConsent($withdrawn);
        $withdrawn->update(['purchase_interest' => true]);
        $blocked = $outbound->queuePurchaseInterestAcknowledgement($withdrawn);
        $withdrawn->consents()->update(['withdrawn_at' => now('UTC')]);
        $resume = fn () => $documented ? app(WhatsAppJourney::class)->resumeMappedPrompts(app(TemplateRegistry::class))
            : $outbound->resumePurchaseAcknowledgements();
        $resume();
        Queue::assertNothingPushed();
        AppSetting::singleton()->update(['template_map' => ['purchase_interest_thanks' => ['name' => 'restored_ack', 'language' => 'en']]]);
        $resume();
        $resume();
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        $this->assertSame('failed', $blocked->fresh()->status);
        $this->assertSame('restored_ack', $ack->refresh()->template_name);
        $this->assertSame('queued', $ack->status);
        app()->call([new SendWhatsAppMessageJob($ack->id), 'handle']);
        $resume();
        $this->assertSame('sent', $ack->fresh()->status);
        $this->assertCount(1, app(WhatsAppGateway::class)->sent());
        $this->assertSame('restored_ack', app(WhatsAppGateway::class)->sent()[0]['payload']['template_name']);
        $this->assertSame(1, $lead->messageLogs()->count());
    }

    public function test_recovered_acknowledgement_does_not_cross_opt_out_or_changed_interest(): void
    {
        Queue::fake();
        config(['udo.whatsapp_documented_journey' => true]);
        AppSetting::singleton()->update(['template_map' => []]);
        $seller = $this->staff(StaffRole::Salesperson, '9876543160');
        $outbound = app(OutboundMessageService::class);
        $leads = [];
        foreach (['9876543161', '9876543162', '9876543163'] as $number) {
            $lead = $this->lead($seller, $number);
            $this->grantConsent($lead);
            $lead->update(['purchase_interest' => true]);
            $log = $outbound->queuePurchaseInterestAcknowledgement($lead);
            $leads[] = $lead;
        }
        // An old row without a recorded consent ID cannot be linked to a new grant.
        $log->update(['payload_redacted' => ['logical_template' => TemplateRegistry::PURCHASE_INTEREST_THANKS]]);
        $leads[2]->consents()->update(['withdrawn_at' => now('UTC')]);
        $this->grantConsent($leads[2]);
        AppSetting::singleton()->update(['template_map' => ['purchase_interest_thanks' => ['name' => 'restored_ack', 'language' => 'en']]]);
        $outbound->resumePurchaseAcknowledgements();
        Queue::assertPushed(SendWhatsAppMessageJob::class, 2);
        $this->assertSame('failed', $log->fresh()->status);
        $leads[0]->consents()->update(['withdrawn_at' => now('UTC')]);
        $this->grantConsent($leads[0]);
        $leads[1]->update(['purchase_interest' => false]);
        foreach (['consent_withdrawn', 'interest_superseded'] as $i => $error) {
            $ack = $leads[$i]->messageLogs()->sole();
            app()->call([new SendWhatsAppMessageJob($ack->id), 'handle']);
            $this->assertSame($error, $ack->fresh()->error_code);
        }
        $this->assertSame([], app(WhatsAppGateway::class)->sent());
    }

    #[TestWith(['timeout'])]
    #[TestWith(['missing_receipt'])]
    #[TestWith(['interrupted'])]
    public function test_uncertain_prompt_cannot_be_resent_by_queue_or_later_customer_reply(string $failure): void
    {
        Queue::fake();
        config(['udo.whatsapp_documented_journey' => true]);
        AppSetting::singleton()->update(['template_map' => ['purchase_interest' => ['name' => 'interest_prompt', 'language' => 'en']]]);
        $lead = $this->lead($this->staff(StaffRole::Salesperson, '9876543173'), '9876543174');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        $this->grantConsent($lead);
        $log = app(OutboundMessageService::class)->queueJourneyMessage($lead, TemplateRegistry::PURCHASE_INTEREST);
        $gateway = $this->mock(WhatsAppGateway::class);
        if ($failure === 'interrupted') {
            $log->update(['payload_redacted' => [...$log->payload_redacted, 'dispatch_in_flight' => true]]);
            $gateway->shouldNotReceive('sendTemplate');
        } else {
            $gateway->shouldReceive('sendTemplate')->once()->andReturn($failure === 'timeout'
                ? WhatsAppSendResult::transientFailure('cloud_connection_failed', 'Timeout', true)
                : WhatsAppSendResult::permanentFailure('cloud_receipt_missing', 'No receipt'));
        }
        $job = (new SendWhatsAppMessageJob($log->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertNotReleased();
        app()->call([$job, 'handle']);
        $this->assertSame('failed', $log->refresh()->status);
        $this->assertSame(MessageLog::OUTCOME_UNKNOWN, $log->error_code);
        $journey = app(WhatsAppJourney::class);
        $this->assertSame('ignored', $journey->answer($lead, 'purchase_interest:yes', CarbonImmutable::now('UTC'), null));
        $this->assertFalse($journey->readyForTestDriveAnswer($lead));
        $this->assertSame(1, $lead->messageLogs()->count());
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
    }

    public function test_bulk_messaging_skips_leads_without_an_approved_purpose_or_active_window(): void
    {
        Queue::fake();
        config(['udo.whatsapp_bulk.enabled' => true, 'udo.whatsapp_bulk.consent_purposes' => ['Approved synthetic messages']]);
        $admin = $this->staff(StaffRole::Admin, '9876543140');
        $eligible = $this->lead($admin, '9876543141');
        $noConsent = $this->lead($admin, '9876543142');
        $noWindow = $this->lead($admin, '9876543143');
        $this->grantConsent($eligible);
        $this->grantConsent($noWindow);
        foreach ([$eligible, $noConsent] as $lead) {
            $lead->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'status' => 'delivered', 'sent_at' => now('UTC'), 'payload_redacted' => []]);
        }

        $input = [
            'submission_key' => (string) Str::uuid(), 'mode' => 'session',
            'lead_ids' => [$eligible->id, $noConsent->id, $noWindow->id], 'message' => 'Synthetic campaign',
        ];
        $this->actingAs($admin, 'web')->post(route('admin.leads.whatsapp'), $input)->assertRedirect();
        $this->post(route('admin.leads.whatsapp'), $input)->assertRedirect();
        $this->assertDatabaseCount('whatsapp_campaigns', 1);
        $this->assertDatabaseHas('message_logs', ['lead_id' => $eligible->id, 'message_type' => 'campaign_session']);
        $this->assertDatabaseMissing('message_logs', ['lead_id' => $noConsent->id, 'message_type' => 'campaign_session']);
        $this->assertDatabaseMissing('message_logs', ['lead_id' => $noWindow->id, 'message_type' => 'campaign_session']);
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
    }

    public function test_website_sales_callback_uses_the_central_lead_without_whatsapp_consent(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876543170');
        config(['udo.website_sales_assignee_id' => $seller->id, 'udo.website_sales_notice' => 'Synthetic sales callback notice.']);
        $this->get(route('public.assistance'))->assertOk()->assertSee('Request a sales call');
        $input = ['name' => 'Website prospect', 'wa_number' => '9876543171', 'submission_key' => (string) Str::uuid()];
        $this->post(route('public.assistance.sales'), $input)->assertSessionHasErrors('phone_contact_requested');
        $this->post(route('public.assistance.sales'), [...$input, 'phone_contact_requested' => 1])
            ->assertRedirect(route('public.assistance'))->assertSessionHas('sales_enquiry_received', true);
        $lead = Lead::where('name', 'Website prospect')->sole();
        $this->assertSame('website', $lead->source);
        $this->assertSame($seller->id, $lead->salesperson_id);
        $this->assertDatabaseMissing('consents', ['lead_id' => $lead->id]);
        $this->assertDatabaseHas('staff_notifications', ['lead_id' => $lead->id, 'user_id' => $seller->id]);
    }

    public function test_new_lead_automation_uses_configured_routing_and_is_idempotent(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876543180');
        $exchange = $this->staff(StaffRole::Salesperson, '9876543181');
        $admin = $this->staff(StaffRole::Admin, '9876543182');
        $input = [
            'name' => 'Synthetic exchange enquiry', 'wa_number' => '9876543183',
            'submission_key' => (string) Str::uuid(),
            'driver_vehicle_details' => ['purchase_preference' => 'exchange'],
        ];
        config([
            'udo.follow_up_automation.minutes.new_lead' => 180,
            'udo.follow_up_automation.minutes.exchange' => 360,
            'udo.follow_up_automation.exchange_recipient_id' => $exchange->id,
            'udo.follow_up_automation.manager_id' => $admin->id,
        ]);
        $this->freezeTime();
        Sanctum::actingAs($seller);
        $leadId = $this->postJson('/api/v1/leads', $input)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/leads', $input)->assertOk();

        $tasks = FollowUpTask::where('lead_id', $leadId)->get()->keyBy('automation_key');
        $this->assertCount(2, $tasks);
        $this->assertSame($seller->id, $tasks['new_lead']->salesperson_id);
        $this->assertSame($exchange->id, $tasks['exchange']->salesperson_id);
        $this->assertSame($admin->id, $tasks['exchange']->manager_id);
        $this->assertTrue($tasks['exchange']->due_at->eq(now('UTC')->addHours(6)->startOfSecond()));
        $this->assertDatabaseHas('audit_logs', ['action' => 'follow_up.auto_assigned', 'record_id' => $tasks['exchange']->id]);
        $this->getJson('/api/v1/tasks')->assertOk()->assertJsonCount(1, 'data');
        config(['udo.follow_up_automation.minutes.new_lead' => null, 'udo.follow_up_automation.minutes.exchange' => null]);
        $secondId = $this->postJson('/api/v1/leads', [...$input, 'wa_number' => '9876543184', 'submission_key' => (string) Str::uuid()])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseMissing('follow_up_tasks', ['lead_id' => $secondId]);
    }

    public function test_both_whatsapp_declines_keep_their_outcomes_and_share_one_referral_prompt(): void
    {
        config(['udo.client_whatsapp_journey' => true]);
        Queue::fake();
        $seller = $this->staff(StaffRole::Salesperson, '9876543190');
        $lead = $this->lead($seller, '9876543191');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        $this->grantConsent($lead);
        AppSetting::singleton()->update(['template_map' => ['decline_thanks' => ['name' => 'test_decline_thanks', 'language' => 'en']]]);
        $this->recordSent($lead, 'purchase_interest_question', 'initial');
        $this->recordSent($lead, 'test_drive_question', 'catalog_sent', 'wamid.drive-question');
        $handler = app(InboundMessageHandler::class);

        $this->assertSame('purchase_interest_recorded', $handler->handle('interest-declined', $lead->wa_number, 'button', ['button_id' => 'purchase_interest:no']));
        $this->assertSame('test_drive_declined', $handler->handle('drive-declined', $lead->wa_number, 'button', [
            'button_id' => 'test_drive_no',
            'reply_to' => 'wamid.drive-question',
        ]));
        $lead->refresh();
        $this->assertFalse($lead->purchase_interest);
        $this->assertFalse($lead->test_drive_response);
        $this->assertSame(LeadStatus::TestDriveDeclined, $lead->status);
        $this->assertSame(1, $lead->messageLogs()->where('template_name', 'test_decline_thanks')->count());
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
    }

    public function test_reports_filter_test_drive_stage_and_export_safely_with_plate_review(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876543200');
        $admin = $this->staff(StaffRole::Admin, '9876543201');
        $first = $this->lead($seller, '9876543202');
        $first->update(['name' => '=Demo Driver', 'test_drive_response' => true, 'driver_vehicle_details' => ['registration_number' => 'TN01AA1111']]);
        $second = $this->lead($seller, '9876543203');
        $second->update(['name' => 'Second driver', 'driver_vehicle_details' => ['registration_number' => 'TN01AA1111']]);
        $second->update(['source' => 'referral']);
        TestDrive::create(['lead_id' => $first->id, 'booked_at' => now('UTC')]);
        $url = route('admin.reports.leads.export', ['test_drive_stage' => 'confirmed']);
        $this->actingAs($seller, 'web')->get($url)->assertRedirect();
        $this->actingAs($admin, 'web');
        config(['udo.lead_number_visibility' => 'masked']);
        $this->get(route('admin.leads.show', $first))->assertOk()->assertSee('Matching vehicle registration')->assertSee($second->name);

        $result = $this->get($url)->assertOk()->assertDownload('leads.csv');
        $csv = $result->streamedContent();
        $this->assertStringContainsString("'=Demo Driver", $csv);
        $this->assertStringNotContainsString($first->wa_number, $csv);
        $this->assertStringNotContainsString($second->name, $csv);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.leads_exported', 'actor_id' => $admin->id]);
        $performance = $this->get(route('admin.reports.performance.export', ['salesperson_id' => $seller->id]))
            ->assertOk()->assertDownload('salesperson-performance.csv')->streamedContent();
        $rows = explode("\n", trim($performance));
        $this->assertSame('Referral leads', str_getcsv($rows[0], escape: '')[6]);
        $this->assertSame('1', str_getcsv($rows[1], escape: '')[6]);
        $this->get(route('admin.analytics', ['salesperson_id' => $seller->id]))
            ->assertOk()->assertSee('<td data-label="Referral leads">1</td>', false);
    }

    public function test_configured_plate_reader_uses_the_qr_and_returns_one_candidate(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII=');
        config(['udo.plate_ocr_executable' => 'test-tesseract']);
        Process::fake(fn () => Process::result(output: "TN01 AB1234\n"));
        $seller = $this->staff(StaffRole::Salesperson, '9876543150');
        $issued = app(QrTokenService::class)->issueGeneral($seller);
        $this->post(route('public.qr.plate', $issued['token']), [
            'photo' => UploadedFile::fake()->createWithContent('plate.png', $png),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.registration_number', 'TN01AB1234');
        app(QrTokenService::class)->revokeGeneral($seller);
        $this->post(route('public.qr.plate', $issued['token']), [
            'photo' => UploadedFile::fake()->createWithContent('plate.png', $png),
        ], ['Accept' => 'application/json'])->assertGone();
    }

    public function test_web_catalog_upload_detects_images_and_pdfs_and_keeps_them_private(): void
    {
        config(['udo.catalog_disk' => 'local']);
        Storage::fake('local');
        $admin = $this->staff(StaffRole::Admin, '9876543170');
        $seller = $this->staff(StaffRole::Salesperson, '9876543171');
        $model = VehicleModel::create(['code' => 'TEST-CAT', 'display_name' => 'Test catalog', 'active' => false]);
        $url = route('admin.models.assets.store', $model);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII=');

        $this->actingAs($admin, 'web')->get(route('admin.models.index'))->assertOk()->assertSee('image/png');
        $this->post($url, ['language' => 'en', 'version' => 'v1', 'file' => UploadedFile::fake()->createWithContent('catalog.png', $png)])
            ->assertRedirect(route('admin.models.index'))->assertSessionHasNoErrors();

        $image = CatalogAsset::sole();
        $this->assertSame('image', $image->file_type);
        $this->assertSame('image/png', $image->mime);
        $this->assertStringEndsWith('.png', $image->storage_key);
        Storage::disk('local')->assertExists($image->storage_key);
        $preview = route('admin.assets.preview', $image);
        $this->get($preview)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($seller, 'web')->get($preview)->assertRedirect();

        $this->actingAs($admin, 'web')->post($url, [
            'language' => 'en', 'version' => 'v2',
            'file' => UploadedFile::fake()->createWithContent('catalog.pdf', "%PDF-1.4\n%%EOF"),
        ])->assertRedirect(route('admin.models.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('catalog_assets', ['original_name' => 'catalog.pdf', 'file_type' => 'pdf']);

        $plainText = UploadedFile::fake()->createWithContent('plain.txt', 'Plain text');
        $this->post($url, [
            'language' => 'en', 'version' => 'v3',
            'file' => new UploadedFile($plainText->getPathname(), 'renamed.png', 'image/png', UPLOAD_ERR_OK, true),
        ])->assertSessionHasErrors('file');
        $this->assertDatabaseMissing('catalog_assets', ['original_name' => 'renamed.png']);
    }

    private function staff(StaffRole $role, string $number): User
    {
        return User::create(['name' => 'Test '.$role->value, 'mobile' => '+91'.$number, 'role' => $role, 'active' => true]);
    }

    private function lead(User $seller, string $number): Lead
    {
        return Lead::create([
            'name' => 'Synthetic driver', 'wa_number' => '+91'.$number, 'source' => 'manual',
            'salesperson_id' => $seller->id, 'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC'),
        ]);
    }

    private function consentText(): ConsentText
    {
        return ConsentText::firstOrCreate(['version' => 'client-change-test'], [
            'purpose' => 'Approved synthetic messages', 'controller_name' => 'Test CAI',
            'body' => 'Synthetic terms for integration testing.', 'active' => true,
        ]);
    }

    private function grantConsent(Lead $lead): void
    {
        $text = $this->consentText();
        Consent::create([
            'lead_id' => $lead->id, 'consent_text_id' => $text->id, 'purpose' => $text->purpose,
            'text_version' => $text->version, 'channel' => 'qr_form', 'granted_at' => now('UTC'),
        ]);
    }

    private function recordSent(Lead $lead, string $template, string $key, ?string $providerId = null): void
    {
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'template_name' => $template,
            'provider_id' => $providerId,
            'status' => 'sent', 'sent_at' => now('UTC'), 'transition_key' => $key,
            'payload_redacted' => ['logical_template' => $template],
        ]);
    }
}
