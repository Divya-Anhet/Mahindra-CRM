<?php

namespace Tests\Feature;

use App\Contracts\WhatsAppGateway;
use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\ConsentText;
use App\Models\Customer;
use App\Models\CustomerAllocation;
use App\Models\CustomerVisit;
use App\Models\Lead;
use App\Models\MessageLog;
use App\Models\Showroom;
use App\Models\StaffNotification;
use App\Models\Suppression;
use App\Models\TestDrive;
use App\Models\User;
use App\Models\VehicleModel;
use App\Models\WorkActivity;
use App\Services\CustomerAllocations;
use App\Services\CustomerImporter;
use App\Services\FieldCoverage;
use App\Services\FieldWork;
use App\Services\InboundMessageHandler;
use App\Services\LeadCaptureService;
use App\Services\OperationsReport;
use App\Services\OutboundMessageService;
use App\Services\PurchaseService;
use App\Services\ReferralCaptureService;
use App\Services\TargetRules;
use App\Services\TemplateRegistry;
use App\Services\TestDriveFeedback;
use App\Services\TestDriveService;
use App\Services\TravelClaims;
use App\Services\WhatsApp\FakeWhatsAppGateway;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BaselineAuditRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_def01_booking_reversal_excluded_without_rewriting_earlier_months_and_manual_retail_is_not_a_purchase(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $seller = $this->staff(StaffRole::Salesperson);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Kolkata'));
        app(TargetRules::class)->save(TargetRuleGroup::SaleEvent, ['sale_event' => 'booking'], CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'), null, $admin);

        // 1. Lead booked on Dec 10 and reversed B -> E on Dec 12 (same month) => NOT counted on Dec 15.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Kolkata'));
        $reversedSameMonth = $this->lead($seller, '+919801000001');
        $this->setClassification($reversedSameMonth, LeadClassification::Booked, $admin);
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Asia/Kolkata'));
        $this->setClassification($reversedSameMonth, LeadClassification::Enquiry, $admin);

        // 2. Lead booked on Dec 10 and reversed B -> E on Jan 5 (next month) => STILL counted in Dec historical report!
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00', 'Asia/Kolkata'));
        $reversedNextMonth = $this->lead($seller, '+919801000002');
        $this->setClassification($reversedNextMonth, LeadClassification::Booked, $admin);

        // 3. Lead booked on Dec 10 and moved B -> R manually (no Purchase row) => counts as Booking, NOT verified Retail.
        $manualRetail = $this->lead($seller, '+919801000003');
        $this->setClassification($manualRetail, LeadClassification::Booked, $admin);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00', 'Asia/Kolkata'));
        $this->setClassification($manualRetail, LeadClassification::Retail, $admin);

        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Asia/Kolkata'));
        $this->setClassification($reversedNextMonth, LeadClassification::Enquiry, $admin);

        app()->forgetInstance(TargetRules::class);
        $decCoverage = app(FieldCoverage::class)->for(collect([$seller]), CarbonImmutable::parse('2026-12-31', 'Asia/Kolkata'))[$seller->id];
        $decBookings = collect($decCoverage)->firstWhere('key', 'sales')['value'];
        $this->assertSame(2, $decBookings);

        // Dashboard vehicle_bookings for Dec 2026 also matches 2 (excludes Dec 12 reversal, keeps Jan 5 reversal & B->R).
        $decMetricCount = app(OperationsReport::class)->leads([
            'dashboard_metric' => 'vehicle_bookings',
            'from' => '2026-12-01',
            'to' => '2026-12-31',
        ])->count();
        $this->assertSame(2, $decMetricCount);

        // Manual Retail classification without a Purchase row is NOT counted as a verified Retail sale.
        app(TargetRules::class)->save(TargetRuleGroup::SaleEvent, ['sale_event' => 'retail'], CarbonImmutable::parse('2027-02-01', 'Asia/Kolkata'), null, $admin);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 10:00', 'Asia/Kolkata'));
        $manualOnly = $this->lead($seller, '+919801000004');
        $this->setClassification($manualOnly, LeadClassification::Retail, $admin);
        app()->forgetInstance(TargetRules::class);
        $febCoverage = app(FieldCoverage::class)->for(collect([$seller]), CarbonImmutable::parse('2027-02-10', 'Asia/Kolkata'))[$seller->id];
        $this->assertSame(0, collect($febCoverage)->firstWhere('key', 'sales')['value']);
    }

    public function test_def02_performance_report_and_csv_export_preserve_historical_retail_attribution_after_reallocation(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $sellerA = $this->staff(StaffRole::Salesperson);
        $sellerB = $this->staff(StaffRole::Salesperson);
        $showroom = Showroom::create(['name' => 'Perf Showroom', 'address' => 'Coimbatore', 'active' => true]);

        $lead = $this->lead($sellerA, '+919802000001');
        $customer = Customer::updateOrCreate(['mobile' => $lead->wa_number], [
            'lead_id' => $lead->id, 'name' => $lead->name, 'source' => 'enquiry', 'salesperson_id' => $sellerA->id,
        ]);
        $drive = TestDrive::create([
            'lead_id' => $lead->id, 'showroom_id' => $showroom->id, 'date' => now()->toDateString(),
            'time_slot' => '10:00', 'booked_at' => now(),
        ]);
        $lead->update(['status' => LeadStatus::TestDriveScheduled]);
        app(TestDriveService::class)->recordAttendance($drive, 'attended', $admin);
        app(PurchaseService::class)->recordVerifiedPurchase($lead->fresh(), $admin, 'Retail verified under Seller A');

        // Reallocate customer & lead to Seller B after verified purchase.
        app(CustomerAllocations::class)->allocate([$customer->id], $sellerB, CarbonImmutable::today('Asia/Kolkata'), $admin);
        $this->assertSame($sellerB->id, $lead->fresh()->salesperson_id);

        $perf = app(OperationsReport::class)->performance([])->get()->keyBy('id');
        $this->assertSame(1, (int) $perf[$sellerA->id]->purchased_count);
        $this->assertSame(0, (int) $perf[$sellerB->id]->purchased_count);

        $csv = $this->actingAs($admin, 'web')->get(route('admin.reports.performance.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("\"{$sellerA->name}\",0,0,0,0,1,0", $csv);
        $this->assertStringContainsString("\"{$sellerB->name}\",0,1,1,1,0,0", $csv);
    }

    public function test_def03_field_coverage_does_not_double_count_customer_with_enquiry_and_allocation_in_same_month(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $seller = $this->staff(StaffRole::Salesperson);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Kolkata'));
        app(TargetRules::class)->save(TargetRuleGroup::Allocation, [
            'monthly_allocation_limit' => 10,
            'allocation_counts_own_enquiries' => true,
        ], CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'), null, $admin);

        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Kolkata'));
        $customer = Customer::create(['name' => 'Dual Source Customer', 'mobile' => '+919803000001', 'source' => 'enquiry', 'salesperson_id' => $seller->id]);
        CustomerAllocation::create([
            'customer_id' => $customer->id, 'salesperson_id' => $seller->id,
            'allocated_for' => '2026-12-05', 'source' => CustomerAllocation::ENQUIRY,
        ]);
        app(CustomerAllocations::class)->allocate([$customer->id], $seller, CarbonImmutable::parse('2026-12-10', 'Asia/Kolkata'), $admin);

        app()->forgetInstance(TargetRules::class);
        $figures = app(FieldCoverage::class)->for(collect([$seller]), CarbonImmutable::parse('2026-12-10', 'Asia/Kolkata'))[$seller->id];
        $this->assertSame(1, collect($figures)->firstWhere('key', 'allocated')['value']);
        $this->assertSame(1, app(CustomerAllocations::class)->monthTotal($seller->id, CarbonImmutable::parse('2026-12-10', 'Asia/Kolkata')));
    }

    public function test_def05_manager_navigation_has_no_403_links_and_keeps_admin_routes_protected(): void
    {
        $manager = $this->staff(StaffRole::Manager);
        $seller = $this->staff(StaffRole::Salesperson);
        $seller->update(['manager_id' => $manager->id]);
        $lead = $this->lead($seller, '+919805000001');

        $this->actingAs($manager, 'web');
        $this->get(route('dashboard'))->assertOk()->assertDontSee(route('admin.stands.index'));
        $this->get(route('admin.leads.show', $lead))->assertOk()
            ->assertSee(route('admin.leads.index'))
            ->assertDontSee(route('admin.test-drives.index'));
        $this->get(route('admin.stands.index'))->assertForbidden();
        $this->get(route('admin.test-drives.index'))->assertForbidden();
    }

    public function test_def06_assigned_salesperson_sees_authorized_whatsapp_and_portal_referral_phone_while_consent_and_suppression_guards_hold(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $seller = $this->staff(StaffRole::Salesperson);
        $otherSeller = $this->staff(StaffRole::Salesperson);
        config(['udo.lead_number_visibility' => 'masked']);

        $waLead = app(LeadCaptureService::class)->captureChatSalesEnquiry($seller, [
            'name' => 'WA Callback Driver', 'wa_number' => '+919806000001', 'submission_key' => (string) Str::uuid(),
        ]);

        $referrer = $this->lead($seller, '+919806000002');
        $this->assertSame('created', app(ReferralCaptureService::class)->captureFromPortal(
            $referrer, $admin, '+919806000003', 'Portal Referred Driver', (string) Str::uuid(),
        ));
        $portalReferral = Lead::where('wa_number', '+919806000003')->sole();

        // Regular QR lead without consent must stay masked.
        $unconsentedQr = $this->lead($seller, '+919806000004');

        Sanctum::actingAs($seller);
        $this->getJson("/api/v1/leads/{$waLead->id}")->assertOk()->assertJsonPath('data.wa_number', '+919806000001');
        $this->getJson("/api/v1/leads/{$portalReferral->id}")->assertOk()->assertJsonPath('data.wa_number', '+919806000003');
        $this->getJson("/api/v1/leads/{$unconsentedQr->id}")->assertOk()->assertJsonPath('data.wa_number', MobileNumber::mask('+919806000004'));
        foreach (['referral', 'whatsapp'] as $source) {
            $unconsentedQr->update(['source' => $source, 'phone_follow_up_status' => 'pending']);
            $this->getJson("/api/v1/leads/{$unconsentedQr->id}")->assertOk()
                ->assertJsonPath('data.wa_number', MobileNumber::mask('+919806000004'));
        }

        // Other salesperson cannot read either lead.
        Sanctum::actingAs($otherSeller);
        $this->getJson("/api/v1/leads/{$waLead->id}")->assertNotFound();

        // Suppressed WhatsApp lead must revert to masked.
        Suppression::create(['number_hash' => MobileNumber::hashForSuppression('+919806000001'), 'reason' => 'opt_out']);
        Sanctum::actingAs($seller);
        $this->getJson("/api/v1/leads/{$waLead->id}")->assertOk()->assertJsonPath('data.wa_number', MobileNumber::mask('+919806000001'));
        config(['udo.lead_number_visibility' => 'full']);
        $rows = collect($this->getJson('/api/v1/leads')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(MobileNumber::mask($waLead->wa_number), $rows[$waLead->id]['wa_number']);
        $this->assertSame(MobileNumber::mask($unconsentedQr->wa_number), $rows[$unconsentedQr->id]['wa_number']);
        $this->assertSame($portalReferral->wa_number, $rows[$portalReferral->id]['wa_number']);
    }

    public function test_def07_api_funnel_exposes_reached_stages_matching_web_analytics_while_preserving_current_status_contract(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $seller = $this->staff(StaffRole::Salesperson);
        $lead = $this->lead($seller, '+919807000001');
        $lead->update(['status' => LeadStatus::CatalogSent]);
        AuditLog::record($admin, $lead, ['status' => LeadStatus::New->value], ['status' => LeadStatus::CatalogSent->value], action: 'lead.status');

        $webCounts = $this->actingAs($admin, 'web')->get(route('admin.analytics'))->assertOk()->viewData('counts')->all();

        Sanctum::actingAs($admin);
        $this->getJson(route('api.v1.admin.funnel'))->assertOk()
            ->assertJsonPath('data.new', 0)
            ->assertJsonPath('data.catalog_sent', 1)
            ->assertJsonPath('reached_stages.new', $webCounts['new'])
            ->assertJsonPath('reached_stages.catalog_sent', $webCounts['catalog_sent'])
            ->assertJsonPath('meta.data_semantics', 'current_status')
            ->assertJsonPath('meta.reached_stages_semantics', 'distinct_leads_reached');
    }

    public function test_def08_and_def16_dynamic_vehicle_menu_pagination_and_safe_failure_retry(): void
    {
        $gateway = new FakeWhatsAppGateway;
        app()->instance(WhatsAppGateway::class, $gateway);
        $seller = $this->staff(StaffRole::Salesperson);
        $lead = $this->lead($seller, '+919808000001');
        $lead->update(['status' => LeadStatus::WhatsappSent]);
        $consent = ConsentText::first() ?? ConsentText::create([
            'version' => 'audit-v1',
            'language' => 'en',
            'controller_name' => 'CAI Mahindra',
            'purpose' => 'Updates',
            'body' => 'Synthetic consent',
            'active' => true,
            'activated_at' => now(),
        ]);
        $lead->consents()->create([
            'consent_text_id' => $consent->id, 'purpose' => 'Updates', 'text_version' => 'v1', 'channel' => 'qr_form', 'granted_at' => now(),
        ]);
        MessageLog::create(['lead_id' => $lead->id, 'direction' => 'in', 'message_type' => 'text', 'provider_id' => 'in-window', 'status' => 'received', 'payload_redacted' => [], 'sent_at' => now()]);

        // 0 active models -> permanent failure without hardcoded UDO row.
        $this->assertFalse(VehicleModel::query()->exists());
        $failedLog = app(OutboundMessageService::class)->queueModelMenu($lead);
        $this->assertSame('failed', $failedLog->fresh()->status);
        $this->assertSame('no_active_vehicle_models', $failedLog->fresh()->error_code);

        // DEF-16: Activate 12 vehicle models and retry menu -> succeeds with page 1 (9 models + More vehicles = 10 rows).
        $udo = VehicleModel::create(['code' => 'UDO', 'display_name' => 'Mahindra UDO', 'active' => false, 'sort_order' => 1]);
        $this->assertSame('no_active_vehicle_models', app(OutboundMessageService::class)->queueModelMenu($lead)->fresh()->error_code);
        $this->assertCount(0, $gateway->sent());
        $udo->update(['active' => true]);
        for ($i = 2; $i <= 12; $i++) {
            VehicleModel::create(['code' => "MODEL{$i}", 'display_name' => "Mahindra Model {$i}", 'active' => true, 'sort_order' => $i]);
        }
        $retryLog = app(OutboundMessageService::class)->queueModelMenu($lead);
        $this->assertNotSame($failedLog->id, $retryLog->id);
        $this->assertSame('sent', $retryLog->fresh()->status);
        $page1Rows = $gateway->sent()[0]['payload']['sections'][0]['rows'];
        $this->assertCount(10, $page1Rows);
        $this->assertSame('model_select:UDO', $page1Rows[0]['id']);
        $this->assertSame('model_menu_page:2', $page1Rows[9]['id']);

        // Selecting model_menu_page:2 via inbound handler queues page 2 with remaining 3 models + back row.
        $outcome = app(InboundMessageHandler::class)->handle('in-page-2', $lead->wa_number, 'interactive', ['list_reply_id' => 'model_menu_page:2']);
        $this->assertSame('vehicle_menu_requested', $outcome);
        $page2Rows = $gateway->sent()[1]['payload']['sections'][0]['rows'];
        $this->assertCount(4, $page2Rows);
        $this->assertSame('model_select:MODEL10', $page2Rows[0]['id']);
        $this->assertSame('model_select:MODEL12', $page2Rows[2]['id']);
        $this->assertSame('model_menu_page:1', $page2Rows[3]['id']);
        $back = ['list_reply_id' => 'model_menu_page:1'];
        $handler = app(InboundMessageHandler::class);
        $this->assertSame('vehicle_menu_requested', $handler->handle('go-back', $lead->wa_number, 'interactive', $back));
        $this->assertSame($page1Rows, $gateway->sent()[2]['payload']['sections'][0]['rows']);
        $this->assertSame('duplicate_provider_id', $handler->handle('go-back', $lead->wa_number, 'interactive', $back));
        $this->assertCount(3, $gateway->sent());

        // DEF-16 safety: OUTCOME_UNKNOWN is never retried.
        $unknownLead = $this->lead($seller, '+919808000002');
        $unknownLead->consents()->create([
            'consent_text_id' => $consent->id, 'purpose' => 'Updates', 'text_version' => 'v1', 'channel' => 'qr_form', 'granted_at' => now(),
        ]);
        MessageLog::create(['lead_id' => $unknownLead->id, 'direction' => 'in', 'message_type' => 'text', 'provider_id' => 'in-window-2', 'status' => 'received', 'payload_redacted' => [], 'sent_at' => now()]);
        $uncertain = MessageLog::create([
            'lead_id' => $unknownLead->id, 'direction' => 'out', 'template_name' => TemplateRegistry::FIRST_CONTACT_SESSION,
            'message_type' => 'session_list', 'status' => 'failed', 'error_code' => MessageLog::OUTCOME_UNKNOWN,
            'payload_redacted' => [], 'transition_key' => "vehicle_menu:{$unknownLead->id}",
        ]);
        $same = app(OutboundMessageService::class)->queueModelMenu($unknownLead);
        $this->assertSame($uncertain->id, $same->id);
    }

    public function test_def09_still_to_visit_toggles_consistently_with_visit_requires_location(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $seller = $this->staff(StaffRole::Salesperson);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Kolkata'));
        app(TargetRules::class)->save(TargetRuleGroup::Distances, ['visit_gps_enabled' => true], CarbonImmutable::today('Asia/Kolkata'), null, $admin);
        app(TargetRules::class)->save(TargetRuleGroup::Visits, ['repeat_visit_rule' => 'daily', 'visit_requires_location' => false], CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'), null, $admin);

        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Asia/Kolkata'));
        $c1 = Customer::create(['name' => 'GPS Customer', 'mobile' => '+919809000001', 'source' => 'import']);
        $c2 = Customer::create(['name' => 'NoGPS Customer', 'mobile' => '+919809000002', 'source' => 'import']);
        app(CustomerAllocations::class)->allocate([$c1->id, $c2->id], $seller, CarbonImmutable::today('Asia/Kolkata'), $admin);
        CustomerVisit::create(['customer_id' => $c1->id, 'salesperson_id' => $seller->id, 'visited_at' => now(), 'lat' => 11.0, 'lng' => 77.0, 'submission_key' => (string) Str::uuid()]);
        CustomerVisit::create(['customer_id' => $c2->id, 'salesperson_id' => $seller->id, 'visited_at' => now(), 'lat' => null, 'lng' => null, 'submission_key' => (string) Str::uuid()]);

        app()->forgetInstance(TargetRules::class);
        $withoutGpsRule = app(FieldCoverage::class)->for(collect([$seller]), CarbonImmutable::today('Asia/Kolkata'))[$seller->id];
        $this->assertSame(0, collect($withoutGpsRule)->firstWhere('key', 'still_to_visit')['value']);
    }

    public function test_def15_batched_kilometres_match_single_activity_and_guard_missing_lng(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $seller = $this->staff(StaffRole::Salesperson);
        $showroom = Showroom::create(['name' => 'KM Showroom', 'address' => 'Test', 'lat' => 11.00, 'lng' => 77.00, 'active' => true]);
        $day = CarbonImmutable::parse('2026-12-24', 'Asia/Kolkata');
        $this->travelTo($day->setTime(8, 0));
        app(TargetRules::class)->save(TargetRuleGroup::Travel, [
            'km_method' => 'estimated', 'claim_rate_per_km' => '5.00',
            'claim_work_types' => ['field_work', 'test_drive'], 'claim_vehicle_types' => ['Car'], 'claim_approver' => 'admin',
        ], $day, null, $admin);
        app()->forgetInstance(TargetRules::class);

        Attendance::create([
            'salesperson_id' => $seller->id, 'showroom_id' => $showroom->id, 'work_date' => '2026-12-24',
            'marked_at' => $day->setTime(9, 0)->utc(), 'lat' => 11.00, 'lng' => 77.00, 'distance_metres' => 0,
        ]);
        $a1 = WorkActivity::create([
            'salesperson_id' => $seller->id, 'type' => 'test_drive', 'happened_at' => $day->setTime(10, 0)->utc(),
            'lat' => 11.10, 'lng' => 77.00, 'submission_key' => (string) Str::uuid(),
        ]);
        $missingLng = WorkActivity::create([
            'salesperson_id' => $seller->id, 'type' => 'test_drive', 'happened_at' => $day->setTime(11, 0)->utc(),
            'lat' => 11.20, 'lng' => null, 'submission_key' => (string) Str::uuid(),
        ]);

        $fw = app(FieldWork::class);
        $batched = $fw->kilometresFor(collect([$a1, $missingLng]));
        $this->assertEqualsWithDelta($fw->kilometres($a1), $batched[$a1->id], 0.001);
        $this->assertNull($fw->kilometres($missingLng));
        $this->assertNull($batched[$missingLng->id]);
        $before = WorkActivity::create([
            'salesperson_id' => $seller->id, 'type' => 'field_work', 'happened_at' => $day->setTime(8, 30)->utc(),
            'lat' => 10.9, 'lng' => 77.0, 'submission_key' => (string) Str::uuid(),
        ]);
        $this->assertNull($fw->kilometres($before));
        $this->assertEqualsWithDelta(11.12, $fw->kilometres($a1), 0.01);
        $this->assertEqualsWithDelta(22.24, $fw->dailyKilometres($seller->id, $day), 0.01);
        $this->assertSame([$before->id => null, $a1->id => 11.12], $fw->kilometresFor(collect([$before, $a1])));
        $secondSeller = $this->staff(StaffRole::Salesperson);
        $next = $day->addDays(10);
        $later = WorkActivity::create([
            'salesperson_id' => $secondSeller->id, 'type' => 'test_drive', 'happened_at' => $next->setTime(10, 0)->utc(),
            'lat' => 11.2, 'lng' => 77, 'submission_key' => (string) Str::uuid(),
        ]);
        $this->assertNull($fw->kilometresFor(collect([$a1, $later]))[$later->id]);
        Attendance::create([
            'salesperson_id' => $secondSeller->id, 'showroom_id' => $showroom->id, 'work_date' => $next->toDateString(),
            'marked_at' => $next->setTime(9, 0)->utc(), 'lat' => 11.0, 'lng' => 77, 'distance_metres' => 0,
        ]);
        $batch = $fw->kilometresFor(collect([$a1, $later]));
        $this->assertEqualsWithDelta(22.24, $batch[$later->id], 0.01);
        $this->assertEqualsWithDelta(11.12, $batch[$a1->id], 0.01);
    }

    public function test_def17_low_rating_threshold_falls_back_cleanly_between_configured_keys(): void
    {
        $feedback = app(TestDriveFeedback::class);

        config(['udo.whatsapp_feedback_alert_below' => null, 'udo.low_rating_threshold' => 2]);
        $this->assertTrue($feedback->isLowRating(2, preferStrictBelow: true));
        $this->assertFalse($feedback->isLowRating(3, preferStrictBelow: true));

        config(['udo.whatsapp_feedback_alert_below' => 3, 'udo.low_rating_threshold' => null]);
        $this->assertTrue($feedback->isLowRating(2, preferStrictBelow: false));
        $this->assertFalse($feedback->isLowRating(3, preferStrictBelow: false));
    }

    public function test_r01_5000_row_csv_import_and_r08_month_claim_limits_and_admin_approver(): void
    {
        Storage::fake(TravelClaims::DISK);
        $admin = $this->staff(StaffRole::Admin);
        $manager = $this->staff(StaffRole::Manager);
        $seller = $this->staff(StaffRole::Salesperson);
        $seller->update(['manager_id' => $manager->id]);
        $stand = AutoStand::create(['name' => 'Bulk Stand', 'locality' => 'Central', 'auto_count' => 10, 'active' => true]);
        $existingLead = $this->lead($seller, '+919500000001');

        $tmp = tempnam(sys_get_temp_dir(), 'udo_5000_');
        $fh = fopen($tmp, 'w');
        fputcsv($fh, ['name', 'mobile', 'auto_stand']);
        fputcsv($fh, ['Matched Lead', '9500000001', 'Bulk Stand']);
        fputcsv($fh, ['Dup Row', '9500000002', 'Bulk Stand']);
        fputcsv($fh, ['Dup Row Repeat', '9500000002', 'Bulk Stand']);
        fputcsv($fh, ['Invalid Row', '12345', 'Bulk Stand']);
        for ($i = 3; $i <= 4998; $i++) {
            fputcsv($fh, ["Driver {$i}", sprintf('950000%04d', $i), 'Bulk Stand']);
        }
        fclose($fh);

        $importer = app(CustomerImporter::class);
        $import = $importer->read(new UploadedFile($tmp, 'customers_5000.csv', 'text/csv', null, true), $admin);
        @unlink($tmp);
        $this->assertSame(5000, $import->rows()->count());
        $saved = $importer->save($import, [], $admin);
        $this->assertSame(4997, $saved->summary['created']);
        $this->assertSame(1, $saved->summary['linked']);
        $this->assertSame(2, $saved->summary['skipped']);
        $this->assertSame($existingLead->id, Customer::where('mobile', '+919500000001')->value('lead_id'));
        $this->assertSame(1, Lead::count());

        // R08: Monthly claim cap + rejected resubmission + admin-only approver blocking manager.
        $day = CarbonImmutable::today('Asia/Kolkata');
        app(TargetRules::class)->save(TargetRuleGroup::Travel, [
            'km_method' => 'entered', 'claim_rate_per_km' => '10.00',
            'claim_limit' => '150.00', 'claim_limit_period' => 'month',
            'claim_work_types' => ['field_work'], 'claim_vehicle_types' => ['Two-wheeler'],
            'claim_approver' => 'admin',
        ], $day, null, $admin);
        app()->forgetInstance(TargetRules::class);
        $fw = app(FieldWork::class);
        $claims = app(TravelClaims::class);

        $a1 = $fw->record($seller, ['type' => 'field_work', 'km_entered' => 10, 'submission_key' => (string) Str::uuid()]);
        $a2 = $fw->record($seller, ['type' => 'field_work', 'km_entered' => 10, 'submission_key' => (string) Str::uuid()]);
        $c1 = $claims->submit($a1, $seller, 'Two-wheeler', []);
        $c2 = $claims->submit($a2, $seller, 'Two-wheeler', []);
        $this->assertSame('100.00', $c1->amount);
        $this->assertSame('50.00', $c2->amount);

        // Manager cannot decide when approver is admin.
        $this->actingAs($manager, 'web')->patch("/admin/travel-claims/{$c1->id}", ['decision' => 'accept', 'reason' => 'Mgr try'])
            ->assertForbidden();

        // Rejecting c1 frees ₹100 of monthly cap so a3 can claim ₹100.
        $claims->decide($c1, $admin, false, 'Unclear trip');
        $a3 = $fw->record($seller, ['type' => 'field_work', 'km_entered' => 10, 'submission_key' => (string) Str::uuid()]);
        $c3 = $claims->submit($a3, $seller, 'Two-wheeler', []);
        $this->assertSame('100.00', $c3->amount);

        // Fourth claim hits monthly cap (0 remaining).
        $a4 = $fw->record($seller, ['type' => 'field_work', 'km_entered' => 5, 'submission_key' => (string) Str::uuid()]);
        $this->expectException(ValidationException::class);
        $claims->submit($a4, $seller, 'Two-wheeler', []);
    }

    public function test_def19_field_work_web_and_api_use_bounded_queries_for_estimated_kilometres(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $seller = $this->staff(StaffRole::Salesperson);
        $showroom = Showroom::create(['name' => 'Perf Showroom', 'address' => 'Main', 'lat' => 11.0, 'lng' => 77.0, 'active' => true]);
        $seller->update(['showroom_id' => $showroom->id]);

        $day = CarbonImmutable::parse('2026-12-20', 'Asia/Kolkata');
        $this->travelTo($day->setTime(9, 0));
        app(TargetRules::class)->save(TargetRuleGroup::Travel, [
            'km_method' => 'estimated',
            'claim_rate_per_km' => '5.00',
            'claim_work_types' => ['field_work'],
            'claim_vehicle_types' => ['Two-wheeler'],
        ], $day, null, $admin);
        Attendance::create([
            'salesperson_id' => $seller->id, 'showroom_id' => $showroom->id,
            'work_date' => $day->toDateString(), 'marked_at' => $day->setTime(9, 0)->utc(),
            'lat' => 11.0, 'lng' => 77.0, 'distance_metres' => 10,
        ]);

        for ($i = 1; $i <= 15; $i++) {
            WorkActivity::create([
                'salesperson_id' => $seller->id,
                'type' => 'field_work',
                'happened_at' => $day->setTime(9, $i * 3)->utc(),
                'lat' => 11.0 + ($i * 0.01),
                'lng' => 77.0,
                'submission_key' => (string) Str::uuid(),
            ]);
        }

        app()->forgetInstance(TargetRules::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($admin, 'web')->get(route('admin.field-work', ['date' => $day->toDateString()]))->assertOk();
        $webQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Pre-fix N+1 executed >= 40 queries for 15 activities; batched preload stays strictly bounded.
        $this->assertLessThan(20, $webQueries, "Expected bounded queries on /admin/field-work, got {$webQueries}");

        app()->forgetInstance(TargetRules::class);
        Sanctum::actingAs($seller);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $apiResponse = $this->getJson('/api/v1/work-activities')->assertOk();
        $apiQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(15, $apiResponse->json('data'));
        $this->assertSame(1.11, $apiResponse->json('data.0.kilometres'));
        $this->assertLessThan(15, $apiQueries, "Expected bounded queries on /api/v1/work-activities, got {$apiQueries}");
        $this->assertNull(config('udo.visit_gps_enabled'));
    }

    public function test_def20_dashboard_ratings_enforces_range_end_upper_bound(): void
    {
        $seller = $this->staff(StaffRole::Salesperson);
        $showroom = Showroom::create(['name' => 'Range Showroom', 'address' => 'Road', 'active' => true]);
        $inRangeLead = $this->lead($seller, '+919820000001');
        $afterRangeLead = $this->lead($seller, '+919820000002');

        $start = CarbonImmutable::parse('2026-12-01 00:00:00', 'Asia/Kolkata')->utc();
        $end = CarbonImmutable::parse('2026-12-10 00:00:00', 'Asia/Kolkata')->utc();

        $d1 = TestDrive::create([
            'lead_id' => $inRangeLead->id, 'showroom_id' => $showroom->id, 'date' => '2026-12-05',
            'time_slot' => '10:00', 'booked_at' => $start->addDays(4), 'attendance' => 'attended',
            'attended_at' => $start->addDays(4), 'customer_rating' => 5, 'customer_feedback' => 'Great drive',
            'feedback_at' => $start->addDays(4)->addHour(),
        ]);
        $d2 = TestDrive::create([
            'lead_id' => $afterRangeLead->id, 'showroom_id' => $showroom->id, 'date' => '2026-12-15',
            'time_slot' => '10:00', 'booked_at' => $end->addDays(5), 'attendance' => 'attended',
            'attended_at' => $end->addDays(5), 'customer_rating' => 1, 'customer_feedback' => 'Future feedback outside window',
            'feedback_at' => $end->addDays(5)->addHour(),
        ]);

        $summary = app(TestDriveFeedback::class)->dashboardRatings(TestDrive::query(), $start, $end);
        $this->assertSame(1, $summary['count']);
        $this->assertSame(5.0, $summary['average']);
        $this->assertSame([$d1->id], $summary['recent']->pluck('drive.id')->all());
        $this->assertNotContains($d2->id, $summary['recent']->pluck('drive.id')->all());
    }

    public function test_paginated_targets_change_history_renders_cleanly_past_page_one(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $rules = app(TargetRules::class);
        $day = CarbonImmutable::today('Asia/Kolkata');

        for ($i = 1; $i <= 16; $i++) {
            $rules->save(TargetRuleGroup::Distances, ['attendance_radius_metres' => 100 + $i], $day, null, $admin);
        }

        $this->actingAs($admin, 'web')
            ->get(route('admin.settings.targets.show'))
            ->assertOk()
            ->assertSee('aria-label="Pagination"', false);
    }

    public function test_def01_december_reversal_and_january_rebooking_agree_across_field_coverage_and_dashboard_without_double_counting(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $sellerA = $this->staff(StaffRole::Salesperson);
        $sellerB = $this->staff(StaffRole::Salesperson);

        // Lead 1: Booked Dec 10 by Seller A, reversed Dec 20, moved to Seller B, rebooked Jan 5 -> Dec=0, Jan=1 (Seller B).
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00', 'Asia/Kolkata'));
        $rebooked = $this->lead($sellerA, '+919801990001');
        $customer = Customer::updateOrCreate(['mobile' => $rebooked->wa_number], [
            'lead_id' => $rebooked->id, 'name' => $rebooked->name, 'source' => 'enquiry', 'salesperson_id' => $sellerA->id,
        ]);
        $this->setClassification($rebooked, LeadClassification::Booked, $admin);

        $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00', 'Asia/Kolkata'));
        $this->setClassification($rebooked, LeadClassification::Enquiry, $admin);

        $this->travelTo(CarbonImmutable::parse('2027-01-02 09:00', 'Asia/Kolkata'));
        app(CustomerAllocations::class)->allocate([$customer->id], $sellerB, CarbonImmutable::parse('2027-01-02', 'Asia/Kolkata'), $admin);

        $this->travelTo(CarbonImmutable::parse('2027-01-05 09:00', 'Asia/Kolkata'));
        $this->setClassification($rebooked->fresh(), LeadClassification::Booked, $admin);

        // Lead 2: Booked Dec 31 23:30 IST (Dec!) + duplicate B audit on Jan 10 without intervening reversal -> Dec=1, Jan=0.
        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:30', 'Asia/Kolkata'));
        $duplicateB = $this->lead($sellerA, '+919801990002');
        $this->setClassification($duplicateB, LeadClassification::Booked, $admin);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'Asia/Kolkata'));
        $this->setClassification($duplicateB, LeadClassification::Booked, $admin);

        // Lead 3: Booked Jan 1 00:15 IST (Jan!) -> Dec=0, Jan=1 (IST midnight boundary).
        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:15', 'Asia/Kolkata'));
        $janMidnight = $this->lead($sellerA, '+919801990003');
        $this->setClassification($janMidnight, LeadClassification::Booked, $admin);

        $decCoverage = app(FieldCoverage::class)->for(collect([$sellerA, $sellerB]), CarbonImmutable::parse('2026-12-31', 'Asia/Kolkata'));
        $decSellerA = collect($decCoverage[$sellerA->id])->firstWhere('key', 'bookings')['value'];
        $decSellerB = collect($decCoverage[$sellerB->id])->firstWhere('key', 'bookings')['value'];
        $decDashboard = app(OperationsReport::class)->leads([
            'dashboard_metric' => 'vehicle_bookings', 'from' => '2026-12-01', 'to' => '2026-12-31',
        ])->count();
        $this->assertSame(1, $decSellerA);
        $this->assertSame(0, $decSellerB);
        $this->assertSame(1, $decDashboard);

        $janCoverage = app(FieldCoverage::class)->for(collect([$sellerA, $sellerB]), CarbonImmutable::parse('2027-01-31', 'Asia/Kolkata'));
        $janSellerA = collect($janCoverage[$sellerA->id])->firstWhere('key', 'bookings')['value'];
        $janSellerB = collect($janCoverage[$sellerB->id])->firstWhere('key', 'bookings')['value'];
        $janDashboard = app(OperationsReport::class)->leads([
            'dashboard_metric' => 'vehicle_bookings', 'from' => '2027-01-01', 'to' => '2027-01-31',
        ])->count();
        $this->assertSame(1, $janSellerA); // Lead 3 only (Lead 2 duplicate B not double-counted)
        $this->assertSame(1, $janSellerB); // Lead 1 rebooked in Jan under Seller B
        $this->assertSame(2, $janDashboard); // Exact parity: 1 + 1 == 2
    }

    public function test_def17_low_rating_alert_policy_is_consistent_across_both_whatsapp_journeys_and_prevents_duplicate_alerts(): void
    {
        $feedback = app(TestDriveFeedback::class);

        // Conflicting keys (below=3, maxLow=3): both call sites follow one canonical policy (<= 3).
        config(['udo.whatsapp_feedback_alert_below' => 3, 'udo.low_rating_threshold' => 3]);
        $this->assertSame([true, true, false], array_map(fn (int $s): bool => $feedback->isLowRating($s, true), [2, 3, 4]));
        $this->assertSame([true, true, false], array_map(fn (int $s): bool => $feedback->isLowRating($s, false), [2, 3, 4]));

        // Only legacy strict-below key set: < 3 on both paths.
        config(['udo.whatsapp_feedback_alert_below' => 3, 'udo.low_rating_threshold' => null]);
        $this->assertSame([true, false, false], array_map(fn (int $s): bool => $feedback->isLowRating($s, true), [2, 3, 4]));
        $this->assertSame([true, false, false], array_map(fn (int $s): bool => $feedback->isLowRating($s, false), [2, 3, 4]));

        // Unconfigured: never alerts by default.
        config(['udo.whatsapp_feedback_alert_below' => null, 'udo.low_rating_threshold' => null]);
        $this->assertFalse($feedback->isLowRating(1, true));
        $this->assertFalse($feedback->isLowRating(1, false));

        // End-to-end documented journey with conflicting keys (both=3) alerts once for rating 3 and deduplicates replays.
        $admin = $this->staff(StaffRole::Admin);
        $manager = $this->staff(StaffRole::Manager);
        $seller = $this->staff(StaffRole::Salesperson);
        $seller->update(['manager_id' => $manager->id]);
        $showroom = Showroom::create(['name' => 'Alert Showroom', 'address' => 'Road', 'active' => true]);
        $lead = $this->lead($seller, '+919817990001');
        $consent = ConsentText::first() ?? ConsentText::create([
            'version' => 'def17-v1', 'language' => 'en', 'controller_name' => 'CAI Mahindra',
            'purpose' => 'Updates', 'body' => 'Consent', 'active' => true, 'activated_at' => now(),
        ]);
        $lead->consents()->create([
            'consent_text_id' => $consent->id, 'purpose' => 'Updates', 'text_version' => 'v1', 'channel' => 'qr_form', 'granted_at' => now()->subHour(),
        ]);
        $drive = TestDrive::create([
            'lead_id' => $lead->id, 'showroom_id' => $showroom->id, 'date' => now()->toDateString(),
            'time_slot' => '10:00', 'booked_at' => now()->subHours(2), 'attendance' => 'attended', 'attended_at' => now()->subHour(),
        ]);
        MessageLog::create([
            'lead_id' => $lead->id, 'direction' => 'out', 'message_type' => 'template',
            'template_name' => TemplateRegistry::TEST_DRIVE_FEEDBACK, 'provider_id' => 'wamid.fb.def17',
            'status' => 'delivered', 'sent_at' => now()->subMinutes(10),
            'payload_redacted' => ['logical_template' => TemplateRegistry::TEST_DRIVE_FEEDBACK, 'feedback_drive_id' => $drive->id, 'consent_id' => $lead->consents()->sole()->id],
        ]);
        config([
            'udo.whatsapp_documented_journey' => true,
            'udo.whatsapp_feedback_alert_below' => 3,
            'udo.low_rating_threshold' => 3,
            'udo.feedback_manager_id' => $admin->id,
        ]);

        $handler = app(InboundMessageHandler::class);
        $this->assertSame('test_drive_feedback_recorded', $handler->handle('in-def17-1', $lead->wa_number, 'text', ['text' => 'FEEDBACK 3', 'reply_to' => 'wamid.fb.def17']));
        $this->assertSame('duplicate_provider_id', $handler->handle('in-def17-1', $lead->wa_number, 'text', ['text' => 'FEEDBACK 3', 'reply_to' => 'wamid.fb.def17']));
        $this->assertSame(1, StaffNotification::where('test_drive_id', $drive->id)->where('user_id', $manager->id)->count());
    }

    public function test_def02_cross_team_reallocation_preserves_aggregate_sales_credit_without_granting_lead_record_access(): void
    {
        $admin = $this->staff(StaffRole::Admin);
        $managerA = $this->staff(StaffRole::Manager);
        $managerB = $this->staff(StaffRole::Manager);
        $sellerA = $this->staff(StaffRole::Salesperson);
        $sellerB = $this->staff(StaffRole::Salesperson);
        $sellerA->update(['manager_id' => $managerA->id]);
        $sellerB->update(['manager_id' => $managerB->id]);
        $showroom = Showroom::create(['name' => 'CrossTeam Showroom', 'address' => 'Road', 'active' => true]);
        $stand = AutoStand::create(['name' => 'CrossTeam Stand', 'locality' => 'Central', 'auto_count' => 10, 'active' => true]);

        $lead = $this->lead($sellerA, '+919802990001');
        $lead->update(['stand_id' => $stand->id, 'status' => LeadStatus::TestDriveScheduled]);
        $customer = Customer::updateOrCreate(['mobile' => $lead->wa_number], [
            'lead_id' => $lead->id, 'name' => $lead->name, 'source' => 'enquiry', 'salesperson_id' => $sellerA->id,
        ]);
        $drive = TestDrive::create([
            'lead_id' => $lead->id, 'showroom_id' => $showroom->id, 'date' => now()->toDateString(),
            'time_slot' => '10:00', 'booked_at' => now(),
        ]);
        app(TestDriveService::class)->recordAttendance($drive, 'attended', $admin);
        app(PurchaseService::class)->recordVerifiedPurchase($lead->fresh(), $admin, 'Retail under Team A');

        // Reallocate customer & lead to Seller B (Team B).
        app(CustomerAllocations::class)->allocate([$customer->id], $sellerB, CarbonImmutable::today('Asia/Kolkata'), $admin);

        // Aggregate credit remains with Seller A / Team A across Performance, Stand Performance, Field Coverage, API & CSV.
        $reports = app(OperationsReport::class);
        $teamAPerf = $reports->performance(['team_salesperson_ids' => [$sellerA->id]])->get()->sole();
        $teamBPerf = $reports->performance(['team_salesperson_ids' => [$sellerB->id]])->get()->sole();
        $this->assertSame(1, (int) $teamAPerf->purchased_count);
        $this->assertSame(0, (int) $teamBPerf->purchased_count);
        $this->assertSame(1, (int) $reports->standPerformance(['team_salesperson_ids' => [$sellerA->id]])->findOrFail($stand->id)->purchased_count);
        $this->assertSame(0, (int) $reports->standPerformance(['team_salesperson_ids' => [$sellerB->id]])->findOrFail($stand->id)->purchased_count);

        Sanctum::actingAs($admin);
        $apiPerf = collect($this->getJson('/api/v1/admin/performance')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(1, (int) $apiPerf[$sellerA->id]['purchased_count']);
        $this->assertSame(0, (int) $apiPerf[$sellerB->id]['purchased_count']);

        // Strict RBAC & privacy: historical credit NEVER grants Manager A or Seller A access to Team B's lead record.
        $this->actingAs($managerA, 'web')->get(route('admin.leads.show', $lead))->assertNotFound();
        $this->actingAs($managerA, 'web')->get(route('admin.leads.index'))->assertOk()->assertDontSee($lead->name);
        $this->actingAs($managerA, 'web')->get(route('admin.reports.performance.export'))->assertForbidden();
        Sanctum::actingAs($managerA);
        $this->getJson("/api/v1/admin/leads/{$lead->id}")->assertForbidden();
        Sanctum::actingAs($sellerA);
        $this->getJson("/api/v1/leads/{$lead->id}")->assertNotFound();

        // Current owner (Manager B and Seller B) retain authorized access.
        $this->actingAs($managerB, 'web')->get(route('admin.leads.show', $lead))->assertOk();
        Sanctum::actingAs($sellerB);
        $this->getJson("/api/v1/leads/{$lead->id}")->assertOk();
    }

    private function setClassification(Lead $lead, LeadClassification $target, User $actor): void
    {
        $before = $lead->fresh()->classification->value;
        $lead->update(['classification' => $target]);
        AuditLog::record($actor, $lead, ['classification' => $before], [
            'classification' => $target->value, 'salesperson_id' => $lead->salesperson_id,
        ], action: 'lead.classification');
    }

    private function staff(StaffRole $role): User
    {
        return User::create([
            'name' => 'Audit '.$role->value.' '.User::count(),
            'mobile' => '+91960000'.(1000 + User::count()),
            'role' => $role,
            'active' => true,
        ]);
    }

    private function lead(User $seller, string $mobile): Lead
    {
        return Lead::create([
            'name' => 'Lead '.$mobile, 'wa_number' => $mobile, 'language' => 'en', 'source' => 'qr',
            'salesperson_id' => $seller->id, 'status' => LeadStatus::New,
            'submission_key' => (string) Str::uuid(), 'last_activity_at' => now(),
        ]);
    }
}
