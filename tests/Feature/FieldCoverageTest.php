<?php

namespace Tests\Feature;

use App\Enums\LeadClassification;
use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\Customer;
use App\Models\CustomerVisit;
use App\Models\Lead;
use App\Models\Purchase;
use App\Models\StandThreshold;
use App\Models\User;
use App\Services\CustomerAllocations;
use App\Services\FieldCoverage;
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
        $this->rule(TargetRuleGroup::Visits, ['repeat_visit_rule' => 'daily', 'visit_requires_location' => true]);
        $customers = collect(range(1, 4))->map(fn (int $n) => $this->customer($n));
        app(CustomerAllocations::class)->allocate($customers->pluck('id')->all(), $this->seller, CarbonImmutable::today('Asia/Kolkata'), $this->admin);
        $this->visit($customers[0], '2026-12-24 10:00', 11.0);
        $this->visit($customers[1], '2026-12-24 10:30');

        $this->assertSame(['value' => 4, 'target' => 200], $this->figure('allocated'));
        $this->assertSame(['value' => 4, 'target' => 5], $this->figure('allocated_today'));
        $this->assertSame(['value' => 1, 'target' => 10], $this->figure('visited_today'));
        $this->assertSame(2, $this->figure('still_to_visit')['value']);
        $this->assertSame(1, $this->figure('covered')['value']);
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

    public function test_stand_categories_follow_the_chosen_count_including_the_exact_limits(): void
    {
        StandThreshold::updateOrCreate(['id' => StandThreshold::ID], ['weak_max' => 1, 'hot_min' => 2]);
        $stand = AutoStand::create(['name' => 'Basis Stand', 'locality' => 'Market', 'auto_count' => 50, 'active' => true]);
        $this->customer(1, ['stand_id' => $stand->id]);
        $this->authenticate($this->seller);
        $this->getJson('/api/v1/stands?category=hot')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'hot');

        $this->rule(TargetRuleGroup::Reporting, ['stand_count_basis' => 'customers']);
        $this->getJson('/api/v1/stands?category=hot')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/stands?category=weak')->assertOk()->assertJsonPath('data.0.category', 'weak')->assertJsonPath('data.0.customer_count', 1);
        $this->customer(2, ['stand_id' => $stand->id]);
        $this->getJson('/api/v1/stands?category=hot')->assertOk()->assertJsonPath('data.0.category', 'hot');
        $this->getJson("/api/v1/stands/{$stand->id}")->assertOk()->assertJsonPath('data.category', 'hot');
        $this->actingAs($this->admin, 'web')->get('/admin/stands')->assertOk()->assertSee('Customers');
        $this->get('/admin/settings/stand-thresholds')->assertOk()->assertSee('customer count');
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
            $this->travelTo($start->subDay());
            app(TargetRules::class)->save($group, $values, $start, null, $this->admin);
            $this->travelTo($start->addDays(23)->setTime(12, 0));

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
