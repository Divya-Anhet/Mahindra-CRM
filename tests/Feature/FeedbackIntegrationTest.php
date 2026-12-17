<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\Consent;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\Showroom;
use App\Models\StaffNotification;
use App\Models\TestDrive;
use App\Models\User;
use App\Services\InboundMessageHandler;
use App\Services\LeadDataRights;
use App\Services\TemplateRegistry;
use App\Services\TestDriveFeedback;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FeedbackIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_documented_journey_feedback_appears_on_dashboard_lead_test_drives_api_and_export(): void
    {
        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => false,
            'udo.whatsapp_feedback_alert_below' => 3,
        ]);

        $admin = $this->staff(StaffRole::Admin, '9876500101');
        $seller = $this->staff(StaffRole::Salesperson, '9876500102');
        $showroom = Showroom::create(['name' => 'Coimbatore Main', 'address' => 'Avinashi Rd', 'active' => true]);
        $lead = $this->lead($seller, '9876500103', 'John stage');
        $drive = $this->attendedDrive($lead, $showroom, $admin);
        $this->recordDocumentedPrompt($lead, $drive, now('UTC')->subMinutes(5));

        $submittedAt = CarbonImmutable::now('UTC')->subMinutes(2)->startOfSecond();
        $handler = app(InboundMessageHandler::class);
        $this->assertSame(
            'test_drive_feedback_recorded',
            $handler->handle('doc-fb-1', $lead->wa_number, 'text', ['text' => 'FEEDBACK 5 Smooth delivery'], $submittedAt),
        );

        $fresh = $drive->fresh();
        $this->assertSame(5, $fresh->feedback_rating);
        $this->assertSame('Smooth delivery', $fresh->feedback_text);
        $this->assertNotNull($fresh->feedback_at);
        $this->assertSame($submittedAt->timestamp, $fresh->feedback_at->timestamp);

        $this->actingAs($admin, 'web')
            ->get(route('dashboard', ['range' => 'today']))
            ->assertOk()
            ->assertSee('5.0 / 5 from 1 ratings')
            ->assertSee('John stage')
            ->assertSee('Smooth delivery');

        $this->get(route('admin.leads.show', $lead))
            ->assertOk()
            ->assertSee('Customer rating 5 / 5')
            ->assertSee('Smooth delivery');

        $this->get(route('admin.test-drives.index'))
            ->assertOk()
            ->assertSee('5 / 5');

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/test-drives')
            ->assertOk()
            ->assertJsonPath('data.0.feedback_rating', 5)
            ->assertJsonPath('data.0.feedback_text', 'Smooth delivery');

        Sanctum::actingAs($seller);
        $this->getJson("/api/v1/leads/{$lead->id}")
            ->assertOk()
            ->assertJsonPath('data.test_drive.feedback_rating', 5)
            ->assertJsonPath('data.test_drive.feedback_text', 'Smooth delivery');

        $export = app(LeadDataRights::class)->export($lead->fresh(), $admin);
        $this->assertSame(5, $export['test_drives'][0]['resolved_feedback']['rating']);
        $this->assertSame('Smooth delivery', $export['test_drives'][0]['resolved_feedback']['comment']);
        $this->assertTrue($export['test_drives'][0]['resolved_feedback']['timestamp_known']);
    }

    public function test_historical_documented_feedback_without_feedback_at_recovers_reliable_message_timestamp(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876500111');
        $seller = $this->staff(StaffRole::Salesperson, '9876500112');
        $showroom = Showroom::create(['name' => 'WhiteField', 'address' => 'Bengaluru', 'active' => true]);
        $lead = $this->lead($seller, '9876500113', 'John stage');

        // Attended 20 days ago, but prompt + reply happened today; feedback_at is historically null.
        $oldAttendedAt = CarbonImmutable::now('UTC')->subDays(20);
        $drive = TestDrive::create([
            'lead_id' => $lead->id,
            'showroom_id' => $showroom->id,
            'date' => $oldAttendedAt->format('Y-m-d'),
            'time_slot' => '10:00',
            'booked_at' => $oldAttendedAt,
            'attendance' => 'attended',
            'attended_at' => $oldAttendedAt,
            'recorded_by' => $admin->id,
        ]);
        $drive->forceFill(['feedback_rating' => 5, 'feedback_text' => null])->save();
        DB::table('test_drives')->where('id', $drive->id)->update(['updated_at' => $oldAttendedAt]);

        $promptAt = CarbonImmutable::now('UTC')->subMinutes(10);
        $replyAt = CarbonImmutable::now('UTC')->subMinutes(4)->startOfSecond();
        $this->recordDocumentedPrompt($lead, $drive, $promptAt);
        $lead->messageLogs()->create([
            'direction' => 'in',
            'message_type' => 'text',
            'provider_id' => 'wamid.in.ignored',
            'status' => 'delivered',
            'sent_at' => $replyAt->subSeconds(45),
            'payload_redacted' => ['type' => 'text'],
        ]);
        $lead->messageLogs()->create([
            'direction' => 'in',
            'message_type' => 'text',
            'provider_id' => 'wamid.in.feedback5',
            'status' => 'delivered',
            'sent_at' => $replyAt,
            'payload_redacted' => ['type' => 'text'],
        ]);

        // Without explicit correlation metadata, rating 5 is preserved under `all` while timestamp stays unknown.
        $this->actingAs($admin, 'web')
            ->get(route('dashboard', ['range' => 'today']))
            ->assertOk()
            ->assertDontSee('John stage');

        $this->get(route('dashboard', ['range' => 'all']))
            ->assertOk()
            ->assertSee('5.0 / 5 from 1 ratings')
            ->assertSee('John stage')
            ->assertSee('Recorded time unavailable');

        // Once the feedback message carries explicit correlation (reply_to / feedback_drive_id), recovery surfaces today's reply timestamp.
        $lead->messageLogs()->where('provider_id', 'wamid.in.feedback5')->update([
            'payload_redacted' => ['type' => 'text', 'reply_to' => 'wamid.doc.fb.'.$drive->id],
        ]);

        $this->get(route('dashboard', ['range' => 'today']))
            ->assertOk()
            ->assertSee('5.0 / 5 from 1 ratings')
            ->assertSee('John stage');

        $this->get(route('admin.leads.show', $lead))
            ->assertOk()
            ->assertSee('Customer rating 5 / 5');
    }

    public function test_historical_feedback_without_any_reliable_timestamp_never_uses_attended_or_updated_at(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876500121');
        $seller = $this->staff(StaffRole::Salesperson, '9876500122');
        $lead = $this->lead($seller, '9876500123', 'Legacy Driver');

        // attended_at and updated_at are BOTH today, yet zero feedback timestamp or event evidence exists.
        $drive = TestDrive::create([
            'lead_id' => $lead->id,
            'booked_at' => now('UTC'),
            'attendance' => 'attended',
            'attended_at' => now('UTC'),
            'recorded_by' => $admin->id,
        ]);
        $drive->forceFill(['feedback_rating' => 4, 'feedback_text' => 'Historic comment'])->save();

        $this->actingAs($admin, 'web')
            ->get(route('dashboard', ['range' => 'today']))
            ->assertOk()
            ->assertSee('No feedback in this period.');

        $this->get(route('dashboard', ['range' => '7d']))
            ->assertOk()
            ->assertSee('No feedback in this period.');

        $this->get(route('dashboard', ['range' => 'all']))
            ->assertOk()
            ->assertSee('4.0 / 5 from 1 ratings')
            ->assertSee('Legacy Driver')
            ->assertSee('Historic comment')
            ->assertSee('Recorded time unavailable');

        $this->get(route('admin.leads.show', $lead))
            ->assertOk()
            ->assertSee('Customer rating 4 / 5')
            ->assertSee('Historic comment')
            ->assertSee('Recorded time unavailable');
    }

    public function test_conflicting_historical_feedback_columns_are_counted_once_and_resolved_by_evidence_without_overwriting(): void
    {
        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => true,
        ]);

        $admin = $this->staff(StaffRole::Admin, '9876500131');
        $seller = $this->staff(StaffRole::Salesperson, '9876500132');
        $showroom = Showroom::create(['name' => 'Salem', 'address' => 'Salem Main', 'active' => true]);

        // Drive A: only client prompt + client audit happened -> client columns (2 / "Needs cleaning") win even if documented columns also hold conflicting data.
        $leadA = $this->lead($seller, '9876500133', 'Client Evidence Driver');
        $driveA = $this->attendedDrive($leadA, $showroom, $admin);
        $driveA->forceFill([
            'feedback_rating' => 5,
            'feedback_text' => 'Stale doc value',
            'customer_rating' => 2,
            'customer_feedback' => 'Needs cleaning',
            'feedback_at' => now('UTC')->subMinutes(3),
        ])->save();
        $this->recordClientPrompt($leadA, $driveA);
        AuditLog::record(null, $driveA, ['customer_rating' => null], ['customer_rating' => 2, 'has_feedback' => true], action: 'test_drive.customer_feedback');

        // Drive B: documented prompt + documented audit happened -> documented columns (4 / "Quiet cabin") win and historical client columns remain untouched.
        $leadB = $this->lead($seller, '9876500134', 'Doc Evidence Driver');
        $driveB = $this->attendedDrive($leadB, $showroom, $admin);
        $driveB->forceFill([
            'feedback_rating' => 4,
            'feedback_text' => 'Quiet cabin',
            'customer_rating' => 1,
            'customer_feedback' => 'Stale client value',
            'feedback_at' => now('UTC')->subMinutes(1),
        ])->save();
        $this->recordDocumentedPrompt($leadB, $driveB, now('UTC')->subMinutes(2));
        AuditLog::record(null, $driveB, ['feedback_rating' => null], ['feedback_rating' => 4, 'has_feedback' => true], action: 'test_drive.feedback');

        // Average of [2, 4] = 3.0 from 2 ratings (each test drive counted strictly once!).
        $this->actingAs($admin, 'web')
            ->get(route('dashboard', ['range' => 'all']))
            ->assertOk()
            ->assertSee('3.0 / 5 from 2 ratings')
            ->assertSee('Needs cleaning')
            ->assertSee('Quiet cabin')
            ->assertDontSee('Stale doc value')
            ->assertDontSee('Stale client value');

        // Historical column values remain untouched.
        $this->assertSame(5, $driveA->fresh()->feedback_rating);
        $this->assertSame(2, $driveA->fresh()->customer_rating);
        $this->assertSame(4, $driveB->fresh()->feedback_rating);
        $this->assertSame(1, $driveB->fresh()->customer_rating);
    }

    public function test_both_journeys_enforce_one_feedback_per_drive_deduplicate_alerts_and_preserve_privacy(): void
    {
        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => true,
            'udo.whatsapp_feedback_alert_below' => 3,
            'udo.low_rating_threshold' => 2,
            'udo.feedback_manager_id' => null,
            'udo.showroom_staff_enabled' => true,
        ]);

        $admin = $this->staff(StaffRole::Admin, '9876500141');
        $seller = $this->staff(StaffRole::Salesperson, '9876500142');
        $showroomA = Showroom::create(['name' => 'Showroom Alpha', 'address' => 'Alpha', 'active' => true]);
        $showroomB = Showroom::create(['name' => 'Showroom Beta', 'address' => 'Beta', 'active' => true]);
        $showroomStaffB = User::create([
            'name' => 'Staff Beta',
            'mobile' => '+919876500149',
            'role' => StaffRole::ShowroomStaff,
            'showroom_id' => $showroomB->id,
            'active' => true,
        ]);

        $lead = $this->lead($seller, '9876500143', 'Dual Guard Driver');
        $drive = $this->attendedDrive($lead, $showroomA, $admin);
        $this->recordDocumentedPrompt($lead, $drive, now('UTC')->subMinutes(10));
        $this->recordClientPrompt($lead, $drive);

        $handler = app(InboundMessageHandler::class);
        $submittedAt = CarbonImmutable::now('UTC')->subMinutes(5);
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('fb-doc-1', $lead->wa_number, 'text', ['text' => 'FEEDBACK 2 Battery issue'], $submittedAt));
        // Replay and cross-journey attempts must not overwrite or duplicate alerts.
        $this->assertSame('duplicate_provider_id', $handler->handle('fb-doc-1', $lead->wa_number, 'text', ['text' => 'FEEDBACK 2 Battery issue'], $submittedAt));
        $this->assertSame('ignored', $handler->handle('fb-doc-2', $lead->wa_number, 'text', ['text' => 'FEEDBACK 5'], $submittedAt->addSecond()));
        $this->assertSame('ignored', $handler->handle('fb-client-1', $lead->wa_number, 'text', ['text' => 'RATING 5'], $submittedAt->addSeconds(2)));

        $this->assertSame(2, $drive->fresh()->feedback_rating);
        $this->assertNull($drive->fresh()->customer_rating);
        $this->assertSame(1, StaffNotification::where('user_id', $admin->id)->where('type', 'low_test_drive_rating')->count());

        // Showroom staff from Beta cannot view Alpha lead's feedback; anonymization removes feedback everywhere.
        $this->actingAs($showroomStaffB, 'web')->get(route('admin.leads.show', $lead))->assertNotFound();

        app(LeadDataRights::class)->anonymize($lead->fresh(), $admin);
        $this->actingAs($admin, 'web')
            ->get(route('dashboard', ['range' => 'all']))
            ->assertOk()
            ->assertSee('No feedback in this period.');
    }

    public function test_client_journey_records_webhook_timestamp_and_supports_flag_matrix_without_duplication(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876500151');
        $seller = $this->staff(StaffRole::Salesperson, '9876500152');
        $showroom = Showroom::create(['name' => 'Madurai', 'address' => 'Madurai', 'active' => true]);

        // Both flags off: feedback replies are ignored.
        config(['udo.whatsapp_documented_journey' => false, 'udo.client_whatsapp_journey' => false]);
        $leadOff = $this->lead($seller, '9876500153', 'Off Flag');
        $driveOff = $this->attendedDrive($leadOff, $showroom, $admin);
        $this->recordDocumentedPrompt($leadOff, $driveOff, now('UTC')->subMinutes(10));
        $this->recordClientPrompt($leadOff, $driveOff);
        $handler = app(InboundMessageHandler::class);
        $this->assertSame('ignored', $handler->handle('off-doc', $leadOff->wa_number, 'text', ['text' => 'FEEDBACK 4'], CarbonImmutable::now('UTC')->subMinutes(5)));
        $this->assertSame('ignored', $handler->handle('off-client', $leadOff->wa_number, 'text', ['text' => 'RATING 4'], CarbonImmutable::now('UTC')->subMinutes(4)));

        // Client flag only: RATING + REVIEW stores client rating + webhook timestamp + text-only feedback counted properly.
        config([
            'udo.whatsapp_documented_journey' => false,
            'udo.client_whatsapp_journey' => true,
            'udo.low_rating_threshold' => 2,
            'udo.feedback_manager_id' => $admin->id,
        ]);
        $leadClient = $this->lead($seller, '9876500154', 'Client Driver');
        $leadClient->consents()->update(['granted_at' => now('UTC')->subDays(15)]);
        $driveClient = $this->attendedDrive($leadClient, $showroom, $admin);
        $this->recordClientPrompt($leadClient, $driveClient);
        $oldFeedbackAt = CarbonImmutable::now('UTC')->subDays(10)->startOfSecond();
        $leadClient->messageLogs()->where('direction', 'out')->update(['sent_at' => $oldFeedbackAt->subHour()]);
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('client-r1', $leadClient->wa_number, 'text', ['text' => 'RATING 2'], $oldFeedbackAt));
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('client-r2', $leadClient->wa_number, 'text', ['text' => 'NEGATIVE FEEDBACK Delay at desk'], $oldFeedbackAt->addMinutes(2)));
        $this->assertSame('ignored', $handler->handle('client-r3', $leadClient->wa_number, 'text', ['text' => 'RATING 5'], $oldFeedbackAt->addMinutes(3)));

        $this->assertSame(2, $driveClient->fresh()->customer_rating);
        $this->assertSame('Delay at desk', $driveClient->fresh()->customer_feedback);
        $this->assertSame($oldFeedbackAt->addMinutes(2)->timestamp, $driveClient->fresh()->feedback_at->timestamp);

        // Text-only feedback without numeric rating added today: recent list includes it, numeric count excludes it.
        $leadTextOnly = $this->lead($seller, '9876500155', 'Text Only Driver');
        $driveTextOnly = $this->attendedDrive($leadTextOnly, $showroom, $admin);
        $this->recordClientPrompt($leadTextOnly, $driveTextOnly);
        $todayAt = CarbonImmutable::now('UTC')->subMinutes(3);
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('client-text', $leadTextOnly->wa_number, 'text', ['text' => 'REVIEW Helpful staff'], $todayAt));

        // In 7d range: only Text Only Driver appears (no numeric ratings in 7d, 10-day-old Client Driver excluded!).
        $this->actingAs($admin, 'web')
            ->get(route('dashboard', ['range' => '7d']))
            ->assertOk()
            ->assertSee('Text Only Driver')
            ->assertSee('Helpful staff')
            ->assertDontSee('Client Driver')
            ->assertDontSee('from 1 ratings');

        // In 30d range: both appear; average is 2.0 / 5 from 1 ratings!
        $this->get(route('dashboard', ['range' => '30d']))
            ->assertOk()
            ->assertSee('2.0 / 5 from 1 ratings')
            ->assertSee('Client Driver')
            ->assertSee('Text Only Driver');
    }

    public function test_historical_recovery_isolates_unrelated_messages_faqs_multiple_prompts_and_staging_twin(): void
    {
        $feedback = app(TestDriveFeedback::class);
        $admin = $this->staff(StaffRole::Admin, '9876500161');
        $seller = $this->staff(StaffRole::Salesperson, '9876500162');
        $showroom = Showroom::create(['name' => 'WhiteField', 'address' => 'BLR', 'active' => true]);

        // 1. Exact Staging Lead #19 / TestDrive #10 synthetic twin.
        // Without explicit correlation metadata, rating 5/5 is preserved while uncorroborated texts stay timestamp_known=false.
        $lead19 = $this->lead($seller, '9876500163', 'John stage');
        $lead19->consents()->delete();
        $drive10 = TestDrive::create([
            'lead_id' => $lead19->id,
            'showroom_id' => $showroom->id,
            'date' => '2026-12-16',
            'time_slot' => '10:00',
            'booked_at' => CarbonImmutable::parse('2026-12-15 11:39:43 UTC'),
            'attendance' => 'attended',
            'attended_at' => CarbonImmutable::parse('2026-12-15 11:43:38 UTC'),
        ]);
        $drive10->forceFill(['feedback_rating' => 5, 'feedback_text' => null])->save();
        $this->recordDocumentedPrompt($lead19, $drive10, CarbonImmutable::parse('2026-12-15 11:43:39 UTC'));
        $lead19->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'provider_id' => 'm157', 'status' => 'delivered', 'sent_at' => CarbonImmutable::parse('2026-12-15 11:44:04 UTC'), 'payload_redacted' => ['type' => 'text']]);
        $msg158 = $lead19->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'provider_id' => 'm158', 'status' => 'delivered', 'sent_at' => CarbonImmutable::parse('2026-12-15 11:44:49 UTC'), 'payload_redacted' => ['type' => 'text']]);

        $unannotated19 = $feedback->forDrive($drive10->fresh());
        $this->assertSame(5, $unannotated19['rating']);
        $this->assertFalse($unannotated19['timestamp_known']);

        // When explicit evidence correlates #158 (feedback_drive_id or reply_to), exact 2026-12-15T11:44:49Z is recovered.
        $msg158->update(['payload_redacted' => ['type' => 'text', 'feedback_drive_id' => $drive10->id]]);
        $resolved19 = $feedback->forDrive($drive10->fresh());
        $this->assertSame(5, $resolved19['rating']);
        $this->assertSame('2026-12-15T11:44:49+00:00', $resolved19['feedback_at']?->toIso8601String());
        $this->assertSame('message_log', $resolved19['timestamp_source']);

        // 2a. Unrelated Hi on same calendar date (and across days) or as the only surviving message NEVER attributes Hi timestamp.
        $leadSameDay = $this->lead($seller, '9876500164', 'SameDay Hi Driver');
        $leadSameDay->consents()->update(['granted_at' => now('UTC')->subDays(20)]);
        $driveSameDay = $this->attendedDrive($leadSameDay, $showroom, $admin);
        $driveSameDay->forceFill(['feedback_rating' => 4, 'feedback_text' => 'Clean auto'])->save();
        $this->recordDocumentedPrompt($leadSameDay, $driveSameDay, CarbonImmutable::now('UTC')->subDays(5));
        $leadSameDay->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'provider_id' => 'sd-1', 'status' => 'delivered', 'sent_at' => CarbonImmutable::now('UTC')->subDays(5)->addMinutes(2), 'payload_redacted' => ['type' => 'text']]);
        $leadSameDay->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'provider_id' => 'sd-hi', 'status' => 'delivered', 'sent_at' => CarbonImmutable::now('UTC')->subDays(5)->addHours(4), 'payload_redacted' => ['type' => 'text']]);

        $resolvedSameDay = $feedback->forDrive($driveSameDay->fresh());
        $this->assertFalse($resolvedSameDay['timestamp_known']);
        $this->assertNull($resolvedSameDay['feedback_at']);

        // 2b. Single surviving unrelated message (when original feedback record is absent) also stays unknown.
        $leadSurviving = $this->lead($seller, '9876500166', 'Surviving Hi Only');
        $leadSurviving->consents()->update(['granted_at' => now('UTC')->subDays(20)]);
        $driveSurviving = $this->attendedDrive($leadSurviving, $showroom, $admin);
        $driveSurviving->forceFill(['feedback_rating' => 5])->save();
        $this->recordDocumentedPrompt($leadSurviving, $driveSurviving, CarbonImmutable::now('UTC')->subDays(10));
        $leadSurviving->messageLogs()->create(['direction' => 'in', 'message_type' => 'text', 'provider_id' => 'surv-hi', 'status' => 'delivered', 'sent_at' => CarbonImmutable::now('UTC')->subMinutes(5), 'payload_redacted' => ['type' => 'text']]);

        $resolvedSurviving = $feedback->forDrive($driveSurviving->fresh());
        $this->assertFalse($resolvedSurviving['timestamp_known']);
        $this->assertNull($resolvedSurviving['feedback_at']);
        $this->actingAs($admin, 'web')->get(route('dashboard', ['range' => 'today']))->assertOk()->assertDontSee('Surviving Hi Only');
        $this->get(route('dashboard', ['range' => 'all']))->assertOk()->assertSee('Surviving Hi Only')->assertSee('Recorded time unavailable');

        // 3. Feedback followed by FAQ (hashed outbound transition), referral, finance, failed/replaced prompt, subsequent-day valid delayed reply & second drive.
        $leadFlow = $this->lead($seller, '9876500165', 'Multi Drive Flow');
        $leadFlow->consents()->update(['granted_at' => CarbonImmutable::now('UTC')->subDays(10)]);
        $driveOne = $this->attendedDrive($leadFlow, $showroom, $admin);
        $driveOne->forceFill(['feedback_rating' => 4, 'feedback_text' => 'Prompt test'])->save();
        // Failed first prompt attempt + accepted second attempt + delayed valid reply 2 days later via reply_to.
        $leadFlow->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'p-failed', 'status' => 'failed',
            'sent_at' => CarbonImmutable::now('UTC')->subDays(8),
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_FEEDBACK, 'feedback_drive_id' => $driveOne->id],
        ]);
        $acceptedPromptAt = CarbonImmutable::now('UTC')->subDays(8)->addMinutes(5)->startOfSecond();
        $leadFlow->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'p-accepted-1', 'status' => 'delivered',
            'sent_at' => $acceptedPromptAt,
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_FEEDBACK, 'feedback_drive_id' => $driveOne->id],
        ]);
        $leadFlow->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'provider_id' => 'd1-chatter', 'status' => 'delivered',
            'sent_at' => $acceptedPromptAt->addMinutes(1), 'payload_redacted' => ['type' => 'text'],
        ]);
        $driveOneReplyAt = $acceptedPromptAt->addDays(2);
        $leadFlow->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'provider_id' => 'd1-reply', 'status' => 'delivered',
            'sent_at' => $driveOneReplyAt, 'payload_redacted' => ['type' => 'text', 'reply_to' => 'p-accepted-1'],
        ]);
        // Subsequent FAQ message + hashed outbound FAQ reply + referral + finance + second drive prompt.
        $leadFlow->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'provider_id' => 'd1-faq-in', 'status' => 'delivered',
            'sent_at' => CarbonImmutable::now('UTC')->subMinutes(20), 'payload_redacted' => ['type' => 'text'],
        ]);
        $leadFlow->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'session_faq', 'provider_id' => 'd1-faq-out', 'status' => 'sent',
            'sent_at' => CarbonImmutable::now('UTC')->subMinutes(19),
            'transition_key' => 'faq:'.hash('sha256', 'd1-faq-in'),
            'payload_redacted' => ['faq_match' => ['id' => 'range']],
        ]);
        $leadFlow->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'provider_id' => 'd1-ref', 'status' => 'sent',
            'sent_at' => CarbonImmutable::now('UTC')->subMinutes(15),
            'payload_redacted' => ['logical_template' => TemplateRegistry::BOOKING_REFERRAL],
        ]);
        $driveTwo = $this->attendedDrive($leadFlow, $showroom, $admin);
        $driveTwo->forceFill(['feedback_rating' => 5])->save();
        $this->recordDocumentedPrompt($leadFlow, $driveTwo, CarbonImmutable::now('UTC')->subMinutes(10));
        $driveTwoReplyAt = CarbonImmutable::now('UTC')->subMinutes(3)->startOfSecond();
        $leadFlow->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'provider_id' => 'd2-reply', 'status' => 'delivered',
            'sent_at' => $driveTwoReplyAt, 'payload_redacted' => ['type' => 'text', 'reply_to' => 'wamid.doc.fb.'.$driveTwo->id],
        ]);

        $resOne = $feedback->forDrive($driveOne->fresh());
        $resTwo = $feedback->forDrive($driveTwo->fresh());
        $this->assertSame($driveOneReplyAt->timestamp, $resOne['feedback_at']?->timestamp);
        $this->assertSame($driveTwoReplyAt->timestamp, $resTwo['feedback_at']?->timestamp);
    }

    public function test_consent_and_drive_isolation_prevents_previous_consent_mutation_under_reenrollment(): void
    {
        Queue::fake();
        config(['udo.whatsapp_documented_journey' => false, 'udo.client_whatsapp_journey' => true]);

        $admin = $this->staff(StaffRole::Admin, '9876500171');
        $seller = $this->staff(StaffRole::Salesperson, '9876500172');
        $showroom = Showroom::create(['name' => 'Erode', 'address' => 'Erode', 'active' => true]);
        $lead = $this->lead($seller, '9876500173', 'Reenroll Guard');

        // Consent #1: attended drive #1 + client prompts sent, then withdrawn.
        $driveOld = $this->attendedDrive($lead, $showroom, $admin);
        $this->recordClientPrompt($lead, $driveOld);
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'template_name' => 'purchase_interest_question',
            'status' => 'sent', 'sent_at' => now('UTC')->subMinutes(15), 'transition_key' => 'pi_old',
            'payload_redacted' => ['logical_template' => 'purchase_interest_question'],
        ]);
        $lead->consents()->update(['granted_at' => now('UTC')->subMinutes(30), 'withdrawn_at' => now('UTC')->subMinutes(10)]);

        // Consent #2: staging_reenrollment without any prompts yet.
        $text = ConsentText::firstOrCreate(['version' => 'fb-test-v1']);
        $renewal = $lead->consents()->create([
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'staging_reenrollment',
            'granted_at' => now('UTC')->subMinutes(5),
        ]);

        $handler = app(InboundMessageHandler::class);
        $this->assertSame('ignored', $handler->handle('renew-no-prompt-rate', $lead->wa_number, 'text', ['text' => 'RATING 1'], CarbonImmutable::now('UTC')->subMinutes(2)));
        $this->assertSame('ignored', $handler->handle('renew-no-prompt-pi', $lead->wa_number, 'button', ['button_id' => 'purchase_interest:yes'], CarbonImmutable::now('UTC')->subMinutes(2)));
        $this->assertNull($driveOld->fresh()->customer_rating);
        $this->assertNull($lead->fresh()->purchase_interest);

        // New attended drive #2 gets a prompt under Consent #2 -> rating applies ONLY to drive #2 while drive #1 stays clean.
        $driveNew = $this->attendedDrive($lead, $showroom, $admin);
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'template_name' => 'test_drive_feedback_question',
            'provider_id' => 'wamid.renew.fb', 'status' => 'sent', 'sent_at' => now('UTC')->subMinutes(3),
            'transition_key' => "renewed:{$renewal->id}:".hash('sha256', 'drive:'.$driveNew->id),
            'payload_redacted' => ['logical_template' => 'test_drive_feedback_question', 'staging_consent_id' => $renewal->id, 'feedback_drive_id' => $driveNew->id],
        ]);
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('renew-valid-rate', $lead->wa_number, 'text', ['text' => 'RATING 5 Clean ride'], CarbonImmutable::now('UTC')->subMinute()));
        $this->assertNull($driveOld->fresh()->customer_rating);
        $this->assertSame(5, $driveNew->fresh()->customer_rating);
        $this->assertSame('Clean ride', $driveNew->fresh()->customer_feedback);
    }

    public function test_cloud_webhooks_reject_missing_malformed_future_and_preprompt_timestamps(): void
    {
        config([
            'udo.whatsapp_driver' => 'cloud',
            'udo.whatsapp_app_secret' => 'feedback-review-secret',
            'udo.whatsapp_phone_number_id' => 'phone-fb-1',
            'udo.whatsapp_documented_journey' => true,
            'udo.client_whatsapp_journey' => true,
            'udo.low_rating_threshold' => 3,
            'udo.feedback_manager_id' => null,
        ]);

        $admin = $this->staff(StaffRole::Admin, '9876500181');
        $seller = $this->staff(StaffRole::Salesperson, '9876500182');
        $showroom = Showroom::create(['name' => 'Cloud Hub', 'address' => 'Cloud St', 'active' => true]);
        $lead = $this->lead($seller, '9876500183', 'Cloud Webhook Guard');
        $drive = $this->attendedDrive($lead, $showroom, $admin);

        $promptAt = CarbonImmutable::now('UTC')->subHours(2)->startOfSecond();
        $lead->consents()->update(['granted_at' => $promptAt->subMinutes(10)]);
        $this->recordDocumentedPrompt($lead, $drive, $promptAt);
        $lead->messageLogs()->create([
            'direction' => 'out', 'message_type' => 'template', 'template_name' => 'test_drive_feedback_question',
            'provider_id' => 'wamid.client.cloud.1', 'status' => 'delivered', 'sent_at' => $promptAt,
            'transition_key' => 'drive:'.$drive->id,
            'payload_redacted' => ['logical_template' => 'test_drive_feedback_question', 'feedback_drive_id' => $drive->id],
        ]);

        $postWebhook = function (string $id, string $body, mixed $timestamp) use ($lead): void {
            $message = ['id' => $id, 'from' => $lead->wa_number, 'type' => 'text', 'text' => ['body' => $body]];
            if ($timestamp !== '__OMIT__') {
                $message['timestamp'] = $timestamp;
            }
            $raw = json_encode(['entry' => [['changes' => [['value' => [
                'metadata' => ['phone_number_id' => 'phone-fb-1'],
                'messages' => [$message],
            ]]]]]], JSON_THROW_ON_ERROR);
            $sig = 'sha256='.hash_hmac('sha256', $raw, 'feedback-review-secret');
            $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
                'HTTP_X_HUB_SIGNATURE_256' => $sig,
                'CONTENT_TYPE' => 'application/json',
            ], $raw)->assertOk();
        };

        $postWebhook('cloud-missing', 'RATING 1', '__OMIT__');
        $postWebhook('cloud-malformed', 'RATING 1', 'not-a-timestamp');
        $postWebhook('cloud-future', 'FEEDBACK 1', (string) CarbonImmutable::now('UTC')->addMinutes(10)->timestamp);
        $postWebhook('cloud-early', 'RATING 1', (string) $promptAt->subMinutes(5)->timestamp);

        $drive->refresh();
        $this->assertNull($drive->feedback_rating);
        $this->assertNull($drive->customer_rating);
        $this->assertNull($drive->feedback_at);
        $this->assertSame(0, StaffNotification::where('lead_id', $lead->id)->count());

        // Valid delayed webhook (customer replied 90 minutes ago) preserves the original provider timestamp.
        $validAt = $promptAt->addMinutes(30);
        $postWebhook('cloud-valid-delayed', 'RATING 4 Delayed valid', (string) $validAt->timestamp);
        $this->assertSame(4, $drive->fresh()->customer_rating);
        $this->assertSame($validAt->timestamp, $drive->fresh()->feedback_at->timestamp);
    }

    public function test_processing_time_is_separated_from_submission_time_and_respects_ist_boundaries(): void
    {
        $feedback = app(TestDriveFeedback::class);
        $admin = $this->staff(StaffRole::Admin, '9876500191');
        $seller = $this->staff(StaffRole::Salesperson, '9876500192');
        $showroom = Showroom::create(['name' => 'TZ Showroom', 'address' => 'IST Rd', 'active' => true]);

        // 1. Processing-time-only evidence (AuditLog::created_at & StaffNotification::created_at today, no feedback_at or message_log).
        $leadProc = $this->lead($seller, '9876500193', 'Processing Only');
        $driveProc = $this->attendedDrive($leadProc, $showroom, $admin);
        $driveProc->forceFill(['feedback_rating' => 2, 'feedback_text' => 'Wait time'])->save();
        AuditLog::record(null, $driveProc, ['feedback_rating' => null], ['feedback_rating' => 2, 'has_feedback' => true], action: 'test_drive.feedback');
        StaffNotification::create(['user_id' => $admin->id, 'type' => 'low_test_drive_rating', 'subject' => 'Low', 'event_key' => 'low_test_drive_rating:'.$driveProc->id, 'lead_id' => $leadProc->id, 'test_drive_id' => $driveProc->id]);

        $resProc = $feedback->forDrive($driveProc->fresh());
        $this->assertFalse($resProc['timestamp_known']);
        $this->assertNull($resProc['feedback_at']);
        $this->assertNotNull($resProc['recorded_at']);
        $this->actingAs($admin, 'web')->get(route('dashboard', ['range' => 'today']))->assertOk()->assertDontSee('Processing Only');
        $this->get(route('dashboard', ['range' => 'all']))->assertOk()->assertSee('Processing Only')->assertSee('Recorded time unavailable')->assertSee('Processed ');

        // 2. Delayed AuditLog (today) vs older MessageLog.sent_at (5 days ago) -> MessageLog wins; Audit payload feedback_at also works!
        $leadDelay = $this->lead($seller, '9876500194', 'Message Wins Delay');
        $driveDelay = $this->attendedDrive($leadDelay, $showroom, $admin);
        $driveDelay->forceFill(['customer_rating' => 5, 'customer_feedback' => 'Nice'])->save();
        $msgTime = CarbonImmutable::now('UTC')->subDays(5)->startOfSecond();
        $this->recordClientPrompt($leadDelay, $driveDelay);
        $leadDelay->messageLogs()->where('direction', 'out')->update(['sent_at' => $msgTime->subMinute()]);
        $leadDelay->messageLogs()->create([
            'direction' => 'in', 'message_type' => 'text', 'provider_id' => 'delay-in', 'status' => 'delivered',
            'sent_at' => $msgTime, 'payload_redacted' => ['type' => 'text', 'feedback_drive_id' => $driveDelay->id],
        ]);
        AuditLog::record(null, $driveDelay, null, ['customer_rating' => 5, 'has_feedback' => true], action: 'test_drive.customer_feedback');

        $resDelay = $feedback->forDrive($driveDelay->fresh());
        $this->assertTrue($resDelay['timestamp_known']);
        $this->assertSame($msgTime->timestamp, $resDelay['feedback_at']?->timestamp);
        $this->assertSame('message_log', $resDelay['timestamp_source']);

        // 3. Explicit audit payload feedback_at (when TestDrive row lacks feedback_at) + IST midnight check.
        $leadIst = $this->lead($seller, '9876500195', 'IST Boundary Driver');
        $driveIst = $this->attendedDrive($leadIst, $showroom, $admin);
        $istStartUtc = CarbonImmutable::now('Asia/Kolkata')->startOfDay()->setTimezone('UTC');
        $afterMidnightIst = $istStartUtc->addMinutes(5);
        $driveIst->forceFill(['feedback_rating' => 5, 'feedback_text' => 'Morning IST'])->save();
        AuditLog::record(null, $driveIst, null, ['feedback_rating' => 5, 'feedback_at' => $afterMidnightIst->toIso8601String()], action: 'test_drive.feedback');

        $resIst = $feedback->forDrive($driveIst->fresh());
        $this->assertTrue($resIst['timestamp_known']);
        $this->assertSame('audit_payload', $resIst['timestamp_source']);
        $this->assertSame($afterMidnightIst->timestamp, $resIst['feedback_at']?->timestamp);
        $this->get(route('dashboard', ['range' => 'today']))
            ->assertOk()
            ->assertSee('IST Boundary Driver')
            ->assertSee(DisplayTime::format($afterMidnightIst));
    }

    public function test_paginated_api_collections_keep_feedback_queries_bounded_without_n_plus_one(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876500201');
        $seller = $this->staff(StaffRole::Salesperson, '9876500202');
        $otherSeller = $this->staff(StaffRole::Salesperson, '9876500203');
        $showroom = Showroom::create(['name' => 'Batch Hub', 'address' => 'Batch Rd', 'active' => true]);

        $createBatch = function (User $owner, int $count, string $phonePrefix) use ($admin, $showroom): void {
            for ($i = 1; $i <= $count; $i++) {
                $lead = $this->lead($owner, $phonePrefix.str_pad((string) $i, 3, '0', STR_PAD_LEFT), "Batch {$owner->id}-{$i}");
                $drive = $this->attendedDrive($lead, $showroom, $admin);
                $drive->forceFill(['feedback_rating' => 5, 'feedback_text' => "Note {$i}"])->save();
                $this->recordDocumentedPrompt($lead, $drive, CarbonImmutable::now('UTC')->subMinutes(10));
                $lead->messageLogs()->create([
                    'direction' => 'in', 'message_type' => 'text', 'provider_id' => "b-{$owner->id}-{$i}",
                    'status' => 'delivered', 'sent_at' => CarbonImmutable::now('UTC')->subMinutes(5), 'payload_redacted' => ['type' => 'text'],
                ]);
            }
        };

        $measure = function (User $leadOwner) use ($admin): array {
            Sanctum::actingAs($admin);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/admin/test-drives')->assertOk();
            $tdCount = count(DB::getQueryLog());

            Sanctum::actingAs($leadOwner);
            DB::flushQueryLog();
            $this->getJson('/api/v1/leads')->assertOk();
            $leadCount = count(DB::getQueryLog());
            DB::disableQueryLog();

            return ['drives' => $tdCount, 'leads' => $leadCount];
        };

        $sellerSmall = $this->staff(StaffRole::Salesperson, '9876500204');
        $createBatch($sellerSmall, 2, '9876511');
        $small = $measure($sellerSmall);

        $createBatch($seller, 10, '9876522');
        $large = $measure($seller);

        $this->assertSame($small['drives'], $large['drives']);
        $this->assertSame($small['leads'], $large['leads']);
        $this->assertLessThanOrEqual(12, $large['drives']);
        $this->assertLessThanOrEqual(12, $large['leads']);

        // Other salesperson still cannot access seller's or sellerSmall's leads.
        Sanctum::actingAs($otherSeller);
        $this->getJson('/api/v1/leads')->assertOk()->assertJsonCount(0, 'data');

        // Preloaded feedback cache on a TestDrive model clears on save() and refresh().
        $leadMut = $this->lead($seller, '9876500209', 'Cache Invalidation');
        $driveMut = $this->attendedDrive($leadMut, $showroom, $admin);
        $feedbackSvc = app(TestDriveFeedback::class);
        $this->assertNull($feedbackSvc->forDrive($driveMut));
        $driveMut->update(['customer_rating' => 5, 'customer_feedback' => 'Refreshed comment', 'feedback_at' => now('UTC')]);
        $driveMut->refresh();
        $resolvedMut = $feedbackSvc->forDrive($driveMut);
        $this->assertSame(5, $resolvedMut['rating']);
        $this->assertSame('Refreshed comment', $resolvedMut['comment']);
    }

    private function staff(StaffRole $role, string $mobile): User
    {
        return User::create(['name' => 'Staff '.$role->value, 'mobile' => '+91'.$mobile, 'role' => $role, 'active' => true]);
    }

    private function lead(User $seller, string $mobile, string $name): Lead
    {
        $lead = Lead::create([
            'name' => $name,
            'wa_number' => '+91'.$mobile,
            'language' => 'en',
            'source' => 'qr',
            'salesperson_id' => $seller->id,
            'status' => LeadStatus::TestDriveCompleted,
            'submission_key' => (string) Str::uuid(),
            'last_activity_at' => now('UTC'),
        ]);

        $text = ConsentText::firstOrCreate(['version' => 'fb-test-v1'], [
            'purpose' => 'Approved synthetic messages',
            'controller_name' => 'Test CAI',
            'body' => 'Synthetic consent.',
            'active' => true,
        ]);

        Consent::create([
            'lead_id' => $lead->id,
            'consent_text_id' => $text->id,
            'purpose' => $text->purpose,
            'text_version' => $text->version,
            'channel' => 'qr_form',
            'granted_at' => now('UTC')->subHour(),
        ]);

        return $lead;
    }

    private function attendedDrive(Lead $lead, Showroom $showroom, User $recorder): TestDrive
    {
        return TestDrive::create([
            'lead_id' => $lead->id,
            'showroom_id' => $showroom->id,
            'date' => now('UTC')->format('Y-m-d'),
            'time_slot' => '10:00',
            'booked_at' => now('UTC')->subMinutes(30),
            'attendance' => 'attended',
            'attended_at' => now('UTC')->subMinutes(15),
            'recorded_by' => $recorder->id,
        ]);
    }

    private function recordDocumentedPrompt(Lead $lead, TestDrive $drive, CarbonInterface $sentAt): void
    {
        $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'session_text',
            'provider_id' => 'wamid.doc.fb.'.$drive->id,
            'status' => 'delivered',
            'sent_at' => $sentAt,
            'payload_redacted' => [
                'logical_template' => TemplateRegistry::TEST_DRIVE_FEEDBACK,
                'feedback_drive_id' => $drive->id,
                'dispatch_started_at' => $sentAt->timestamp,
            ],
        ]);
    }

    private function recordClientPrompt(Lead $lead, TestDrive $drive): void
    {
        $lead->messageLogs()->create([
            'direction' => 'out',
            'message_type' => 'template',
            'template_name' => 'test_drive_feedback_question',
            'provider_id' => 'wamid.client.fb.'.$drive->id,
            'status' => 'delivered',
            'sent_at' => now('UTC')->subMinutes(12),
            'transition_key' => 'drive:'.$drive->id,
            'payload_redacted' => ['logical_template' => 'test_drive_feedback_question'],
        ]);
    }
}
