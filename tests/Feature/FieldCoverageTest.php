<?php

namespace Tests\Feature;

use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\Customer;
use App\Models\CustomerAllocation;
use App\Models\CustomerVisit;
use App\Models\Lead;
use App\Models\Purchase;
use App\Models\StandThreshold;
use App\Models\User;
use App\Services\CustomerAllocations;
use App\Services\FieldCoverage;
use App\Services\HistoricalSalesAttribution;
use App\Services\OperationsReport;
use App\Services\PurchaseService;
use App\Services\TargetRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class FieldCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));
        $this->admin = $this->staff();
        $this->seller = $this->staff(StaffRole::Salesperson, '+919000000002');
    }

    public function test_repeat_visit_rules_count_the_documented_example(): void
    {
        $customers = collect(range(1, 7))->map(fn (int $n) => $this->customer($n));
        // Two customers were already visited this month. Today has 8 visits to 7 customers.
        $this->visit($customers[0], '2026-12-10 11:00');
        $this->visit($customers[1], '2026-12-10 12:00');
        $customers->each(fn (Customer $customer) => $this->visit($customer, '2026-12-24 10:00'));
        $this->visit($customers[6], '2026-12-24 11:00');

        $this->assertSame(['value' => 8, 'target' => null], $this->figure('visited_today'));
        foreach (['2027-01' => ['monthly', 5], '2027-02' => ['daily', 7], '2027-03' => ['every', 8]] as $month => [$rule, $expected]) {
            $this->travelTo(CarbonImmutable::parse($month.'-24 12:00', 'Asia/Kolkata'));
            CustomerVisit::query()->update(['visited_at' => DB::raw("TIMESTAMP(CONCAT('$month', DATE_FORMAT(visited_at, '-%d %H:%i:%s')))")]);
            $this->rule(TargetRuleGroup::Visits, ['repeat_visit_rule' => $rule], $month);
            $this->assertSame($expected, $this->figure('visited_today')['value'], $rule);
            $this->assertSame(7, $this->figure('covered')['value']);
        }
    }

    public function test_targets_locations_and_still_to_visit(): void
    {
        $this->rule(TargetRuleGroup::Allocation, ['monthly_allocation_limit' => 200]);
        $this->rule(TargetRuleGroup::DailyTargets, ['daily_visit_target' => 10, 'daily_allocation_target' => 5]);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Kolkata'));
        $this->rule(TargetRuleGroup::Distances, ['visit_gps_enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));
        $this->rule(TargetRuleGroup::Visits, ['repeat_visit_rule' => 'daily', 'visit_requires_location' => true]);
        $customers = collect(range(1, 4))->map(fn (int $n) => $this->customer($n));
        app(CustomerAllocations::class)->allocate($customers->pluck('id')->all(), $this->seller, CarbonImmutable::today('Asia/Kolkata'), $this->admin);
        $this->visit($customers[0], '2026-12-24 10:00', 11.0);
        $this->visit($customers[1], '2026-12-24 10:30');
        $this->visit($customers[2], '2026-12-24 10:45', 11.0);
        CustomerVisit::where('customer_id', $customers[2]->id)->update(['lng' => null]);

        $this->assertSame(['value' => 4, 'target' => 200], $this->figure('allocated'));
        $this->assertSame(['value' => 4, 'target' => 5], $this->figure('allocated_today'));
        $this->assertSame(['value' => 1, 'target' => 10], $this->figure('visited_today'));
        $this->assertSame(3, $this->figure('still_to_visit')['value']);
        $this->assertSame(1, $this->figure('covered')['value']);
    }

    public function test_allocated_for_the_day_shows_without_a_daily_allocation_target(): void
    {
        $customers = collect(range(1, 3))->map(fn (int $n) => $this->customer($n));
        app(CustomerAllocations::class)->allocate($customers->pluck('id')->all(), $this->seller, CarbonImmutable::today('Asia/Kolkata'), $this->admin);

        $this->assertSame(['value' => 3, 'target' => null], $this->figure('allocated_today'));
    }

    public function test_reallocation_preserves_prior_sales_credits_future_sales_and_reports_ambiguous_records(): void
    {
        $second = $this->staff(StaffRole::Salesperson, '+919000000003');
        $bookedBefore = $this->lead(1);
        $retailBefore = $this->lead(2);
        $retailBefore->update(['status' => LeadStatus::TestDriveCompleted]);
        $bookedAfter = $this->lead(3);
        $retailAfter = $this->lead(4);
        $retailAfter->update(['status' => LeadStatus::TestDriveCompleted]);

        // Booking and retail recorded while seller 1 owns the leads.
        AuditLog::record($this->admin, $bookedBefore, ['classification' => 'E'], [
            'classification' => LeadClassification::Booked->value, 'salesperson_id' => $this->seller->id,
        ], action: 'lead.classification');
        app(PurchaseService::class)->recordVerifiedPurchase($retailBefore, $this->admin);

        // Move all four customers (and their linked leads) to seller 2.
        $this->travelTo(CarbonImmutable::parse('2026-12-24 14:00', 'Asia/Kolkata'));
        $customerIds = [$bookedBefore->customer->id, $retailBefore->customer->id, $bookedAfter->customer->id, $retailAfter->customer->id];
        app(CustomerAllocations::class)->allocate($customerIds, $second, CarbonImmutable::today('Asia/Kolkata'), $this->admin);

        // Booking and retail recorded after the move belong to seller 2.
        AuditLog::record($this->admin, $bookedAfter, ['classification' => 'E'], [
            'classification' => LeadClassification::Booked->value, 'salesperson_id' => $second->id,
        ], action: 'lead.classification');
        app(PurchaseService::class)->recordVerifiedPurchase($retailAfter, $this->admin);

        $coverage = app(FieldCoverage::class)->for(collect([$this->seller, $second]), CarbonImmutable::today('Asia/Kolkata'));
        $pick = fn (int $userId, string $key): int => collect($coverage[$userId])->firstWhere('key', $key)['value'];

        $this->assertSame(1, $pick($this->seller->id, 'bookings'));
        $this->assertSame(1, $pick($this->seller->id, 'retails'));
        $this->assertSame(1, $pick($second->id, 'bookings'));
        $this->assertSame(1, $pick($second->id, 'retails'));

        // Ambiguous legacy purchase (no snapshot, moved without covering allocation interval) is reported, not misattributed.
        $ambiguousLead = $this->lead(5);
        $ambiguousCustomer = $ambiguousLead->customer;
        $ambiguousCustomer->allocations()->update([
            'created_at' => CarbonImmutable::parse('2026-12-01 08:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-05 08:00', 'UTC'),
        ]);
        $ambiguousCustomer->allocations()->create([
            'salesperson_id' => $second->id,
            'allocated_for' => '2026-12-10',
            'source' => CustomerAllocation::ALLOCATED,
            'created_at' => CarbonImmutable::parse('2026-12-10 08:00', 'UTC'),
        ]);
        Purchase::create([
            'lead_id' => $ambiguousLead->id,
            'salesperson_id' => null,
            'verified_by' => $this->admin->id,
            'verified_at' => CarbonImmutable::parse('2026-12-07 08:00', 'UTC'),
        ]);

        $ambiguous = app(HistoricalSalesAttribution::class)->ambiguousRecords();
        $this->assertCount(1, $ambiguous);
        $this->assertSame($ambiguousLead->id, $ambiguous[0]['lead_id']);
        $retailBefore->purchase()->update(['salesperson_id' => null]);
        $performance = app(OperationsReport::class)->performance([])->get()->keyBy('id');
        $this->assertEquals(1, $performance[$this->seller->id]->purchased_count);
        $this->assertEquals(1, $performance[$second->id]->purchased_count);
        $stand = AutoStand::create(['name' => 'Coverage', 'locality' => 'Town', 'auto_count' => 5, 'active' => true]);
        $retailBefore->update(['stand_id' => $stand->id]);
        $retailAfter->update(['stand_id' => $stand->id]);
        $ambiguousLead->update(['stand_id' => $stand->id]);
        $reports = app(OperationsReport::class);
        $this->assertEquals(1, $reports->standPerformance(['salesperson_id' => $this->seller->id])->findOrFail($stand->id)->purchased_count);
        $this->assertEquals(1, $reports->standPerformance(['team_salesperson_ids' => [$second->id]])->findOrFail($stand->id)->purchased_count);
        $this->assertEquals(0, $reports->standPerformance(['team_salesperson_ids' => []])->findOrFail($stand->id)->purchased_count);
        $this->assertEquals(3, $reports->standPerformance([])->findOrFail($stand->id)->purchased_count);
        $this->artisan('udo:audit-sales-attribution')->assertExitCode(1);
    }

    public function test_a_change_to_retail_next_month_leaves_this_month_counting_bookings(): void
    {
        $this->assertSame(0, $this->figure('bookings')['value']);
        $this->assertSame(0, $this->figure('retails')['value']);
        $this->rule(TargetRuleGroup::SaleEvent, ['sale_event' => 'booking']);
        $this->rule(TargetRuleGroup::SaleEvent, ['sale_event' => 'retail'], '2027-01');
        $this->rule(TargetRuleGroup::MonthlySales, ['monthly_sales_target' => 5]);

        $booked = [$this->lead(1), $this->lead(2)];
        foreach ($booked as $lead) {
            AuditLog::record($this->admin, $lead, ['classification' => 'E'], ['classification' => LeadClassification::Booked->value], action: 'lead.classification');
        }
        Purchase::create(['lead_id' => $this->lead(3)->id, 'verified_by' => $this->admin->id, 'verified_at' => now('UTC')]);
        $this->assertSame(['value' => 2, 'target' => 5], $this->figure('sales'));

        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00', 'Asia/Kolkata'));
        Purchase::create(['lead_id' => $booked[0]->id, 'verified_by' => $this->admin->id, 'verified_at' => now('UTC')]);
        AuditLog::record($this->admin, $booked[1], ['classification' => 'E'], ['classification' => LeadClassification::Booked->value], action: 'lead.classification');
        $this->assertSame(1, $this->figure('sales')['value']);
        $this->assertSame(2, $this->figure('sales', '2026-12-31')['value']);
    }

    public function test_page_api_and_mobile_dashboard_show_only_chosen_figures_and_permitted_people(): void
    {
        $manager = $this->staff(StaffRole::Manager, '+919000000004');
        $this->seller->update(['manager_id' => $manager->id, 'name' => 'Team Seller']);
        $this->staff(StaffRole::Salesperson, '+919000000003')->update(['name' => 'Other Seller']);
        $this->rule(TargetRuleGroup::Reporting, ['coverage_figures' => ['visited_today', 'covered']]);

        $this->actingAs($manager, 'web')->get('/admin/field-coverage')->assertOk()
            ->assertSee('Team Seller')->assertDontSee('Other Seller')->assertSee('Visited today')->assertDontSee('Still to visit');
        $this->get('/admin/field-coverage?date=2026-12-25')->assertSessionHasErrors('date');
        $this->authenticate($manager);
        $this->getJson('/api/v1/admin/field-coverage?date=2026-12-23')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('date', '2026-12-23');
        $this->authenticate($this->seller);
        $this->getJson('/api/v1/admin/field-coverage')->assertForbidden();
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('data.field_coverage.0.key', 'visited_today')->assertJsonCount(2, 'data.field_coverage');
    }

    public function test_daily_and_monthly_allocations_toggle_independently_across_web_api_overview_and_mobile(): void
    {
        $customer = $this->customer(1);
        app(CustomerAllocations::class)->allocate([$customer->id], $this->seller, CarbonImmutable::today('Asia/Kolkata'), $this->admin);

        // Blank configuration shows both monthly and daily allocations alongside all other figures.
        $this->authenticate($this->seller);
        $blankKeys = collect($this->getJson('/api/v1/dashboard')->assertOk()->json('data.field_coverage'))->pluck('key')->all();
        $this->assertSame(['allocated', 'allocated_today', 'visited_today', 'still_to_visit', 'covered', 'bookings', 'retails'], $blankKeys);

        // Selecting monthly allocation only hides Allocated for the day everywhere.
        $this->rule(TargetRuleGroup::Reporting, ['coverage_figures' => ['allocated']]);
        $this->actingAs($this->admin, 'web')->get('/admin/field-coverage')->assertOk()
            ->assertSee('Allocated this month')->assertDontSee('Allocated for the day');
        $this->actingAs($this->admin, 'web')->get('/')->assertOk()
            ->assertSee('Field Coverage Status')->assertSee('Allocated this month')->assertDontSee('Allocated for the day');
        $this->authenticate($this->admin);
        $this->getJson('/api/v1/admin/field-coverage')->assertOk()
            ->assertJsonCount(1, 'data.0.figures')
            ->assertJsonPath('data.0.figures.0.key', 'allocated');
        $this->authenticate($this->seller);
        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonCount(1, 'data.field_coverage')
            ->assertJsonPath('data.field_coverage.0.key', 'allocated');

        // Selecting daily allocation only hides Allocated this month everywhere.
        $this->rule(TargetRuleGroup::Reporting, ['coverage_figures' => ['allocated_today']]);
        $this->actingAs($this->admin, 'web')->get('/admin/field-coverage')->assertOk()
            ->assertSee('Allocated for the day')->assertDontSee('Allocated this month');
        $this->actingAs($this->admin, 'web')->get('/')->assertOk()
            ->assertSee('Allocated for the day')->assertDontSee('Allocated this month');
        $this->authenticate($this->admin);
        $this->getJson('/api/v1/admin/field-coverage')->assertOk()
            ->assertJsonCount(1, 'data.0.figures')
            ->assertJsonPath('data.0.figures.0.key', 'allocated_today');
        $this->authenticate($this->seller);
        $this->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonCount(1, 'data.field_coverage')
            ->assertJsonPath('data.field_coverage.0.key', 'allocated_today');

        // Selecting both shows both in canonical order.
        $this->rule(TargetRuleGroup::Reporting, ['coverage_figures' => ['allocated_today', 'allocated']]);
        $this->authenticate($this->seller);
        $bothKeys = collect($this->getJson('/api/v1/dashboard')->assertOk()->json('data.field_coverage'))->pluck('key')->all();
        $this->assertSame(['allocated', 'allocated_today'], $bothKeys);
    }

    public function test_migration_preserves_allocated_today_for_preexisting_saved_coverage_figures(): void
    {
        $legacyId = DB::table('target_rules')->insertGetId([
            'key' => 'coverage_figures',
            'scope_id' => 0,
            'salesperson_id' => null,
            'effective_from' => '2026-12-20',
            'value' => json_encode(['allocated', 'sales']),
            'updated_by' => $this->admin->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $withoutAllocatedId = DB::table('target_rules')->insertGetId([
            'key' => 'coverage_figures',
            'scope_id' => 0,
            'salesperson_id' => null,
            'effective_from' => '2026-12-21',
            'value' => json_encode(['visited_today', 'sales']),
            'updated_by' => $this->admin->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $blankId = DB::table('target_rules')->insertGetId([
            'key' => 'coverage_figures',
            'scope_id' => 0,
            'salesperson_id' => null,
            'effective_from' => '2026-12-22',
            'value' => null,
            'updated_by' => $this->admin->id,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        $migration = require database_path('migrations/2026_12_27_000100_preserve_allocated_today_in_saved_coverage_figures.php');
        $migration->up();
        // Idempotent when executed again.
        $migration->up();

        $this->assertSame(['allocated', 'allocated_today', 'sales'], json_decode((string) DB::table('target_rules')->where('id', $legacyId)->value('value'), true));
        $this->assertSame(['visited_today', 'sales'], json_decode((string) DB::table('target_rules')->where('id', $withoutAllocatedId)->value('value'), true));
        $this->assertNull(DB::table('target_rules')->where('id', $blankId)->value('value'));

        // On the legacy date, both allocated and allocated_today remain visible.
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00', 'Asia/Kolkata'));
        $keys = collect(app(FieldCoverage::class)->for(collect([$this->seller]), CarbonImmutable::today('Asia/Kolkata'))[$this->seller->id])
            ->pluck('key')->all();
        $this->assertSame(['allocated', 'allocated_today', 'bookings', 'retails'], $keys);
    }

    public function test_admin_overview_field_coverage_respects_rules_team_scope_and_existing_crm_metrics(): void
    {
        $manager = $this->staff(StaffRole::Manager, '+919000000004');
        $this->seller->update(['manager_id' => $manager->id, 'name' => 'Alpha Seller']);
        $otherSeller = $this->staff(StaffRole::Salesperson, '+919000000003');
        $otherSeller->update(['name' => 'Outside Seller']);

        $this->rule(TargetRuleGroup::MonthlySales, ['monthly_sales_target' => 5]);
        $this->rule(TargetRuleGroup::DailyTargets, ['daily_allocation_target' => 4, 'daily_visit_target' => 6]);
        $this->rule(TargetRuleGroup::Visits, ['repeat_visit_rule' => 'daily']);
        $this->rule(TargetRuleGroup::SaleEvent, ['sale_event' => 'booking']);
        $this->rule(TargetRuleGroup::SaleEvent, ['sale_event' => 'retail'], '2027-01');

        $customer = $this->customer(1);
        app(CustomerAllocations::class)->allocate([$customer->id], $this->seller, CarbonImmutable::today('Asia/Kolkata'), $this->admin);
        $this->visit($customer, '2026-12-24 10:00');
        $bookedLead = $this->lead(1);
        AuditLog::record($this->admin, $bookedLead, ['classification' => 'E'], [
            'classification' => LeadClassification::Booked->value,
            'salesperson_id' => $this->seller->id,
        ], action: 'lead.classification');

        // Admin sees both salespeople, configured targets, Booking-based sales, and intact CRM funnel KPIs.
        $this->actingAs($this->admin, 'web')->get('/')->assertOk()
            ->assertSee('Total Enquiries')
            ->assertSee('Retail Conversions')
            ->assertSee('Total Bookings')
            ->assertSee('Field Coverage Status')
            ->assertSee('Alpha Seller')
            ->assertSee('Outside Seller')
            ->assertSee('Sales this month')
            ->assertSee('of 5')
            ->assertSee('of 4')
            ->assertSee('of 6')
            ->assertDontSee('Bookings this month');

        // Manager sees only their own team and cannot expose another team's salesperson via salesperson_id.
        $this->actingAs($manager, 'web')->get('/')->assertOk()
            ->assertSee('Field Coverage Status')
            ->assertSee('Your team')
            ->assertSee('Alpha Seller')
            ->assertDontSee('Outside Seller');

        $this->actingAs($manager, 'web')->get('/?salesperson_id='.$otherSeller->id)->assertOk()
            ->assertSee('No active salespeople in this scope.')
            ->assertDontSee('Outside Seller');

        // Next month switches automatically to Retail without altering December's Booking count.
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00', 'Asia/Kolkata'));
        $this->actingAs($this->admin, 'web')->get('/')->assertOk()
            ->assertSee('Field Coverage Status')
            ->assertSee('Sales this month');
        $this->assertSame(0, $this->figure('sales')['value']);
        $this->assertSame(1, $this->figure('sales', '2026-12-31')['value']);
    }

    public function test_admin_overview_field_coverage_stays_compact_and_respects_individual_overrides(): void
    {
        $this->seller->update(['name' => 'Seller 01']);
        for ($i = 2; $i <= 6; $i++) {
            $this->staff(StaffRole::Salesperson, '+91900000001'.$i)->update(['name' => "Seller 0{$i}"]);
        }

        // Individual override when Everyone has no target: row keeps its override without fabricating a partial combined target.
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Kolkata'));
        app(TargetRules::class)->save(
            TargetRuleGroup::SaleEvent,
            ['sale_event' => 'booking'],
            CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'),
            null,
            $this->admin,
        );
        app(TargetRules::class)->save(
            TargetRuleGroup::MonthlySales,
            ['monthly_sales_target' => 7],
            CarbonImmutable::parse('2026-12-01', 'Asia/Kolkata'),
            $this->seller,
            $this->admin,
        );
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));

        $this->actingAs($this->admin, 'web')->get('/')->assertOk()
            ->assertSee('Showing 5 of 6 active salespeople.')
            ->assertSee('of 7')
            ->assertViewHas('fieldCoverage', function (array $summary): bool {
                $names = array_column($summary['rows'], 'name');
                $salesTotal = collect($summary['totals'])->firstWhere('key', 'sales');

                return $summary['total_salespeople'] === 6
                    && $names === ['Seller 01', 'Seller 02', 'Seller 03', 'Seller 04', 'Seller 05']
                    && $salesTotal !== null
                    && $salesTotal['target'] === null;
            });

        // Filtering Overview to one salesperson narrows Field Coverage to that person and keeps their target in totals.
        $this->actingAs($this->admin, 'web')->get('/?salesperson_id='.$this->seller->id)->assertOk()
            ->assertDontSee('Showing 5 of 6 active salespeople.')
            ->assertSee('of 7')
            ->assertViewHas('fieldCoverage', function (array $summary): bool {
                $names = array_column($summary['rows'], 'name');
                $salesTotal = collect($summary['totals'])->firstWhere('key', 'sales');

                return $summary['total_salespeople'] === 1
                    && $names === ['Seller 01']
                    && $salesTotal !== null
                    && $salesTotal['target'] === 7;
            });
    }

    public function test_stand_categories_follow_the_chosen_count_including_the_exact_limits(): void
    {
        StandThreshold::updateOrCreate(['id' => StandThreshold::ID], ['weak_max' => 1, 'hot_min' => 2]);
        $stand = AutoStand::create(['name' => 'Basis Stand', 'locality' => 'Market', 'auto_count' => 50, 'active' => true]);
        $this->customer(1, ['stand_id' => $stand->id]);
        $this->authenticate($this->seller);
        $this->getJson('/api/v1/stands?category=hot')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'hot');

        // Counting rule changes start on the first of next month, leaving the current month on auto count.
        $this->rule(TargetRuleGroup::StandClassification, ['stand_count_basis' => 'customers'], '2027-01');
        $this->getJson('/api/v1/stands?category=hot')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'hot');

        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:05', 'Asia/Kolkata'));
        $this->getJson('/api/v1/stands?category=hot')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/stands?category=weak')->assertOk()->assertJsonPath('data.0.category', 'weak')->assertJsonPath('data.0.customer_count', 1);
        $this->customer(2, ['stand_id' => $stand->id]);
        $this->getJson('/api/v1/stands?category=hot')->assertOk()->assertJsonPath('data.0.category', 'hot');
        $this->getJson("/api/v1/stands/{$stand->id}")->assertOk()->assertJsonPath('data.category', 'hot');
        $this->actingAs($this->admin, 'web')->get('/admin/stands')->assertOk()->assertSee('Customers');
        $this->get('/admin/settings/stand-thresholds')->assertOk()->assertSee('customer count');
    }

    public function test_historical_monthly_allocation_excludes_future_allocations_and_preserves_past_ownership(): void
    {
        $second = $this->staff(StaffRole::Salesperson, '+919000000003');
        $early = $this->customer(1);
        $future = $this->customer(2);
        $crossMonth = $this->customer(3);

        // Dec 5: allocate $early and $crossMonth to seller 1.
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00', 'Asia/Kolkata'));
        app(CustomerAllocations::class)->allocate([$early->id, $crossMonth->id], $this->seller, CarbonImmutable::parse('2026-12-05', 'Asia/Kolkata'), $this->admin);

        // Dec 15: move $early from seller 1 to seller 2.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
        app(CustomerAllocations::class)->allocate([$early->id], $second, CarbonImmutable::parse('2026-12-15', 'Asia/Kolkata'), $this->admin);

        // Dec 20: allocate $future to seller 1.
        $this->travelTo(CarbonImmutable::parse('2026-12-20 11:00', 'Asia/Kolkata'));
        app(CustomerAllocations::class)->allocate([$future->id], $this->seller, CarbonImmutable::parse('2026-12-20', 'Asia/Kolkata'), $this->admin);

        // Jan 5: move $crossMonth from seller 1 to seller 2.
        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Asia/Kolkata'));
        app(CustomerAllocations::class)->allocate([$crossMonth->id], $second, CarbonImmutable::parse('2027-01-05', 'Asia/Kolkata'), $this->admin);

        $coverage = app(FieldCoverage::class);
        $allocatedFor = function (User $person, string $date) use ($coverage): int {
            $figures = $coverage->for(collect([$person]), CarbonImmutable::parse($date, 'Asia/Kolkata'))[$person->id];

            return collect($figures)->firstWhere('key', 'allocated')['value'];
        };

        // Reviewing Dec 10 excludes the Dec 20 future allocation and keeps $early under seller 1 (before Dec 15 move).
        $this->assertSame(2, $allocatedFor($this->seller, '2026-12-10'));
        $this->assertSame(0, $allocatedFor($second, '2026-12-10'));

        // Reviewing Dec 15 reflects the same-month move of $early to seller 2 while still excluding Dec 20.
        $this->assertSame(1, $allocatedFor($this->seller, '2026-12-15'));
        $this->assertSame(1, $allocatedFor($second, '2026-12-15'));

        // Reviewing Dec 31 includes Dec 20 and preserves $crossMonth under seller 1 despite the Jan 5 move.
        $this->assertSame(2, $allocatedFor($this->seller, '2026-12-31'));
        $this->assertSame(1, $allocatedFor($second, '2026-12-31'));

        // Reviewing Jan 5 counts only Jan allocations.
        $this->assertSame(0, $allocatedFor($this->seller, '2027-01-05'));
        $this->assertSame(1, $allocatedFor($second, '2027-01-05'));
    }

    public function test_historical_field_coverage_preserves_visibility_configured_on_that_date(): void
    {
        // Dec 23 had default blank (all figures); on Dec 24 admin restricts visibility to visited_today only.
        $this->rule(TargetRuleGroup::Reporting, ['coverage_figures' => ['visited_today']]);

        $coverage = app(FieldCoverage::class);
        $dec23Keys = collect($coverage->for(collect([$this->seller]), CarbonImmutable::parse('2026-12-23', 'Asia/Kolkata'))[$this->seller->id])
            ->pluck('key')->all();
        $dec24Keys = collect($coverage->for(collect([$this->seller]), CarbonImmutable::parse('2026-12-24', 'Asia/Kolkata'))[$this->seller->id])
            ->pluck('key')->all();

        $this->assertSame(['allocated', 'allocated_today', 'visited_today', 'still_to_visit', 'covered', 'bookings', 'retails'], $dec23Keys);
        $this->assertSame(['visited_today'], $dec24Keys);
    }

    /** @return array{value: int, target: int|null} */
    private function figure(string $key, ?string $date = null): array
    {
        $day = $date === null ? CarbonImmutable::today('Asia/Kolkata') : CarbonImmutable::parse($date, 'Asia/Kolkata');
        $figure = collect(app(FieldCoverage::class)->for(collect([$this->seller]), $day)[$this->seller->id])->firstWhere('key', $key);
        $this->assertNotNull($figure, "Missing figure {$key}.");

        return ['value' => $figure['value'], 'target' => $figure['target']];
    }

    private function rule(TargetRuleGroup $group, array $values, ?string $month = null): void
    {
        $today = CarbonImmutable::today('Asia/Kolkata');
        $start = $month === null ? $today->startOfMonth() : CarbonImmutable::parse($month.'-01', 'Asia/Kolkata');
        if ($group->startsMonthly() && $start->lt(app(TargetRules::class)->earliestStart($group))) {
            // A rule for a month already under way must have been saved the month before.
            $now = CarbonImmutable::now('Asia/Kolkata');
            $this->travelTo($start->subDay());
            app(TargetRules::class)->save($group, $values, $start, null, $this->admin);
            $this->travelTo($now);

            return;
        }
        app(TargetRules::class)->save($group, $values, $group->startsMonthly() ? $start : $today, null, $this->admin);
    }

    private function visit(Customer $customer, string $at, ?float $lat = null): void
    {
        CustomerVisit::create(['customer_id' => $customer->id, 'salesperson_id' => $this->seller->id,
            'visited_at' => CarbonImmutable::parse($at, 'Asia/Kolkata')->utc(), 'lat' => $lat, 'lng' => $lat === null ? null : 76.9,
            'submission_key' => (string) Str::uuid()]);
    }

    private function customer(int $n, array $attributes = []): Customer
    {
        return Customer::create($attributes + ['name' => "Customer {$n}", 'mobile' => '+91987650000'.$n, 'source' => 'import']);
    }

    private function lead(int $n): Lead
    {
        return Lead::create(['name' => "Lead {$n}", 'wa_number' => '+91987651000'.$n, 'source' => 'manual', 'salesperson_id' => $this->seller->id,
            'status' => LeadStatus::New, 'submission_key' => (string) Str::uuid(), 'last_activity_at' => now('UTC')]);
    }

    private function staff(StaffRole $role = StaffRole::Admin, string $mobile = '+919000000001'): User
    {
        return User::create(['name' => 'Test Staff', 'mobile' => $mobile, 'role' => $role, 'active' => true]);
    }

    private function authenticate(User $user): void
    {
        Auth::forgetGuards();
        $this->withToken($user->createToken('fixture')->plainTextToken);
    }
}
