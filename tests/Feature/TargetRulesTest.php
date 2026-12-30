<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\AuditLog;
use App\Models\TargetRule;
use App\Models\User;
use App\Services\TargetRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class TargetRulesTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private const URL = '/api/v1/admin/settings/targets';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));
    }

    public function test_nothing_is_preset_and_first_setup_starts_from_the_next_month(): void
    {
        $this->authenticate($this->staff());
        $this->assertDatabaseCount('target_rules', 0);
        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.groups.allocation.values.monthly_allocation_limit.value', null)
            ->assertJsonPath('data.groups.allocation.earliest_start', '2027-01-01');

        // Even first-time setup never alters a month already in progress.
        $this->patchJson(self::URL.'/allocation', ['monthly_allocation_limit' => 30, 'allocation_limit_action' => 'block', 'starts_on' => '2026-12'])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');

        $this->patchJson(self::URL.'/allocation', ['monthly_allocation_limit' => 30, 'allocation_limit_action' => 'block', 'starts_on' => '2027-01'])
            ->assertOk()->assertJsonPath('data.groups.allocation.values.monthly_allocation_limit.value', null)
            ->assertJsonPath('data.groups.allocation.values.monthly_allocation_limit.scheduled.0', ['starts_on' => '2027-01-01', 'value' => 30])
            ->assertJsonPath('data.groups.allocation.earliest_start', '2027-01-01');

        // Verify month-boundary transition in Asia/Kolkata (IST = UTC+5:30).
        $rules = app(TargetRules::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 18:29:59', 'UTC'));
        $this->assertNull($rules->value('monthly_allocation_limit'));
        $this->assertSame('2027-01-01', $rules->earliestStart(TargetRuleGroup::Allocation)->toDateString());

        $this->travelTo(CarbonImmutable::parse('2026-12-31 18:30:00', 'UTC'));
        $this->assertSame(30, $rules->value('monthly_allocation_limit'));
        $this->assertSame('2027-02-01', $rules->earliestStart(TargetRuleGroup::Allocation)->toDateString());
    }

    public function test_changing_booking_to_retail_next_month_leaves_this_month_unchanged(): void
    {
        $admin = $this->staff();
        $this->authenticate($admin);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Kolkata'));
        $this->patchJson(self::URL.'/sale-event', ['sale_event' => 'booking', 'starts_on' => '2026-12'])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));

        $this->patchJson(self::URL.'/sale-event', ['sale_event' => 'retail', 'starts_on' => '2026-12'])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->patchJson(self::URL.'/sale-event', ['sale_event' => 'retail', 'starts_on' => '2026-11'])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
        $this->patchJson(self::URL.'/sale-event', ['sale_event' => 'retail', 'starts_on' => '2027-01'])->assertOk()
            ->assertJsonPath('data.groups.sale-event.values.sale_event.value', 'booking')
            ->assertJsonPath('data.groups.sale-event.values.sale_event.scheduled.0', ['starts_on' => '2027-01-01', 'value' => 'retail']);

        $rules = app(TargetRules::class);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00', 'Asia/Kolkata'));
        $this->assertSame('retail', $rules->value('sale_event'));
        $this->assertSame('booking', $rules->value('sale_event', on: CarbonImmutable::parse('2026-12-31 23:59', 'Asia/Kolkata')));
        $this->assertSame('retail', $rules->value('sale_event', on: CarbonImmutable::parse('2026-12-31 18:30', 'UTC')));

        $change = AuditLog::where('action', 'target_rule.saved')->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $change->actor_id);
        $this->assertSame('booking', $change->before_json['value']);
        $this->assertSame('retail', $change->after_json['value']);
        $this->assertSame('2027-01-01', $change->after_json['effective_from']);
    }

    public function test_an_override_applies_to_one_salesperson_and_can_be_removed(): void
    {
        $this->authenticate($this->staff());
        $first = $this->staff(StaffRole::Salesperson, '+919000000002');
        $second = $this->staff(StaffRole::Salesperson, '+919000000003');
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Kolkata'));
        $this->patchJson(self::URL.'/monthly-sales', ['monthly_sales_target' => 4, 'starts_on' => '2026-12'])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));

        // The value for everyone is already in force, so an override also waits for next month.
        $override = ['monthly_sales_target' => 6, 'salesperson_id' => $first->id];
        $this->patchJson(self::URL.'/monthly-sales', $override + ['starts_on' => '2026-12'])->assertUnprocessable();
        $this->patchJson(self::URL.'/monthly-sales', $override + ['starts_on' => '2027-01'])->assertOk();
        $this->patchJson(self::URL.'/monthly-sales', ['monthly_sales_target' => null, 'salesperson_id' => $first->id, 'starts_on' => '2027-02'])->assertOk();

        $rules = app(TargetRules::class);
        $january = CarbonImmutable::parse('2027-01-15', 'Asia/Kolkata');
        $this->assertSame(4, $rules->value('monthly_sales_target', $first->id));
        $this->assertSame(6, $rules->value('monthly_sales_target', $first->id, $january));
        $this->assertSame(4, $rules->value('monthly_sales_target', $second->id, $january));
        $this->assertSame(4, $rules->value('monthly_sales_target', $first->id, $january->addMonth()));

        $this->patchJson(self::URL.'/sale-event', ['sale_event' => 'booking', 'starts_on' => '2027-01', 'salesperson_id' => $first->id])
            ->assertUnprocessable()->assertJsonValidationErrors('salesperson_id');
    }

    public function test_managers_view_but_cannot_change_and_other_roles_are_refused(): void
    {
        $manager = $this->staff(StaffRole::Manager, '+919000000004');
        $own = $this->staff(StaffRole::Salesperson, '+919000000002');
        $own->update(['manager_id' => $manager->id]);
        $other = $this->staff(StaffRole::Salesperson, '+919000000003');

        $this->authenticate($manager);
        $this->getJson(self::URL)->assertOk();
        $this->getJson(self::URL.'?salesperson_id='.$own->id)->assertOk()->assertJsonMissingPath('data.groups.travel');
        $this->getJson(self::URL.'?salesperson_id='.$other->id)->assertNotFound();
        $this->patchJson(self::URL.'/monthly-sales', ['monthly_sales_target' => 4, 'starts_on' => '2027-01'])->assertForbidden();
        $this->actingAs($manager, 'web')->get('/admin/settings/targets')->assertOk()
            ->assertSee('Monthly sales target')->assertDontSee('Change Monthly sales target');
        $this->actingAs($manager, 'web')->patch('/admin/settings/targets/monthly-sales', ['monthly_sales_target' => 4, 'starts_on' => '2027-01'])->assertForbidden();
        $this->assertSame(0, TargetRule::count());

        $this->authenticate($own);
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_travel_claims_support_today_or_future_start_dates_and_distances_apply_immediately(): void
    {
        $this->authenticate($this->staff());
        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.groups.travel.earliest_start', '2026-12-24');

        // Past dates and month-only strings are rejected so historical trip rates stay unchanged.
        $this->patchJson(self::URL.'/travel', [
            'claim_rate_per_km' => '3.5', 'km_method' => 'entered', 'claim_work_types' => ['field_work'],
            'claim_vehicle_types' => 'Two-wheeler', 'claim_approver' => 'manager', 'starts_on' => '2026-12-23',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_on');

        $this->patchJson(self::URL.'/travel', [
            'claim_rate_per_km' => '3.5', 'km_method' => 'entered', 'claim_work_types' => ['field_work'],
            'claim_vehicle_types' => 'Two-wheeler', 'claim_approver' => 'manager', 'starts_on' => '2027-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_on');

        // Incomplete travel rules are still rejected.
        $this->patchJson(self::URL.'/travel', ['claim_rate_per_km' => '3.5', 'starts_on' => '2026-12-24'])
            ->assertUnprocessable()->assertJsonValidationErrors(['km_method', 'claim_work_types', 'claim_vehicle_types', 'claim_approver']);

        // Starting today (2026-12-24) applies immediately.
        $this->patchJson(self::URL.'/travel', [
            'claim_rate_per_km' => '3.5', 'km_method' => 'entered', 'claim_work_types' => ['test_drive', 'field_work'],
            'claim_vehicle_types' => 'Two-wheeler, Car', 'claim_approver' => 'manager', 'starts_on' => '2026-12-24',
        ])->assertOk()
            ->assertJsonPath('data.groups.travel.values.claim_rate_per_km.value', '3.50')
            ->assertJsonPath('data.groups.travel.values.claim_work_types.value', ['field_work', 'test_drive'])
            ->assertJsonPath('data.groups.travel.values.claim_vehicle_types.value', ['Two-wheeler', 'Car']);

        // Scheduling a custom future date preserves today's active rate and takes effect on that exact date.
        $this->patchJson(self::URL.'/travel', [
            'claim_rate_per_km' => '4.25', 'km_method' => 'entered', 'claim_work_types' => ['test_drive', 'field_work'],
            'claim_vehicle_types' => 'Two-wheeler, Car', 'claim_approver' => 'manager', 'starts_on' => '2027-01-15',
        ])->assertOk()
            ->assertJsonPath('data.groups.travel.values.claim_rate_per_km.value', '3.50')
            ->assertJsonPath('data.groups.travel.values.claim_rate_per_km.scheduled.0', ['starts_on' => '2027-01-15', 'value' => '4.25']);

        $rules = app(TargetRules::class);
        $this->assertSame('3.50', $rules->value('claim_rate_per_km', on: CarbonImmutable::parse('2027-01-14', 'Asia/Kolkata')));
        $this->assertSame('4.25', $rules->value('claim_rate_per_km', on: CarbonImmutable::parse('2027-01-15', 'Asia/Kolkata')));
        $this->assertNull($rules->value('claim_rate_per_km', on: CarbonImmutable::parse('2026-12-23', 'Asia/Kolkata')));

        foreach ([150, 200] as $metres) {
            $this->patchJson(self::URL.'/distances', ['attendance_radius_metres' => $metres])->assertOk()
                ->assertJsonPath('data.groups.distances.values.attendance_radius_metres.value', $metres);
        }
        $this->patchJson(self::URL.'/unknown', [])->assertNotFound();
    }

    public function test_visit_location_recording_defaults_off_and_blocks_requiring_location_while_off(): void
    {
        $this->authenticate($this->staff());
        $this->assertFalse(app(TargetRules::class)->visitLocationEnabled());

        $this->patchJson(self::URL.'/visits', ['visit_requires_location' => true, 'starts_on' => '2027-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('visit_requires_location');

        $this->patchJson(self::URL.'/distances', ['visit_gps_enabled' => true])->assertOk()
            ->assertJsonPath('data.groups.distances.values.visit_gps_enabled.value', true);
        $this->assertTrue(app(TargetRules::class)->visitLocationEnabled());

        $this->patchJson(self::URL.'/visits', ['visit_requires_location' => true, 'starts_on' => '2027-01'])->assertOk();
        $this->patchJson(self::URL.'/distances', ['visit_gps_enabled' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('visit_gps_enabled');

        $this->patchJson(self::URL.'/visits', ['visit_requires_location' => false, 'starts_on' => '2027-01'])->assertOk();
        $this->patchJson(self::URL.'/distances', ['visit_gps_enabled' => false])->assertOk();
        $this->assertFalse(app(TargetRules::class)->visitLocationEnabled());
    }

    public function test_admin_page_saves_a_form_shows_history_and_keeps_errors_on_the_submitted_group(): void
    {
        $admin = $this->staff();
        $page = '/admin/settings/targets';
        $this->actingAs($admin, 'web')->get('/admin/settings')->assertOk()->assertSee('Targets &amp; rules', false);

        $this->from($page)->patch("$page/reporting", ['group' => 'reporting', 'coverage_figures' => ['allocated_today', 'sales']])
            ->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertSame(['allocated_today', 'sales'], app(TargetRules::class)->value('coverage_figures'));
        $this->get($page)->assertOk()->assertSee('Allocated for the day, Sales this month');
        $this->from($page)->patch("$page/reporting", ['group' => 'reporting', 'coverage_figures' => ''])
            ->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertNull(app(TargetRules::class)->value('coverage_figures'));

        // Stand count basis is a counting rule and must start on the first of a future month.
        $this->from($page)->patch("$page/stand-classification", ['group' => 'stand-classification', 'stand_count_basis' => 'customers', 'starts_on' => '2026-12'])
            ->assertRedirect($page)->assertSessionHasErrors('starts_on');
        $this->from($page)->patch("$page/stand-classification", ['group' => 'stand-classification', 'stand_count_basis' => 'customers', 'starts_on' => '2027-01'])
            ->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertNull(app(TargetRules::class)->value('stand_count_basis'));
        $this->assertSame('customers', app(TargetRules::class)->value('stand_count_basis', on: CarbonImmutable::parse('2027-01-01', 'Asia/Kolkata')));
        $this->get($page)->assertOk()->assertSee('Customer count')->assertSee($admin->name)->assertSee('24 Dec 2026');

        $this->from($page)->followingRedirects()
            ->patch("$page/daily-targets", ['group' => 'daily-targets', 'daily_visit_target' => 0, 'starts_on' => '2027-01'])
            ->assertOk()->assertSee('daily_visit_target-error')->assertSee('Review the highlighted fields.');

        $this->get($page)->assertOk()
            ->assertSee('id="travel-starts-on" name="starts_on" type="date"', false);
        $this->from($page)->patch("$page/travel", [
            'group' => 'travel',
            'km_method' => 'entered',
            'claim_rate_per_km' => '6.00',
            'claim_work_types' => ['field_work'],
            'claim_vehicle_types' => 'Two-wheeler',
            'claim_approver' => 'admin',
            'starts_on' => '2026-12-24',
        ])->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertSame('6.00', app(TargetRules::class)->value('claim_rate_per_km'));
    }

    public function test_monthly_groups_show_date_pickers_and_require_the_first_day_of_a_future_month(): void
    {
        $page = '/admin/settings/targets';
        $this->actingAs($this->staff(), 'web');

        $response = $this->get($page)->assertOk()->assertDontSee('type="month"', false);
        foreach (['allocation', 'monthly-sales', 'daily-targets', 'sale-event', 'visits', 'stand-classification'] as $group) {
            $response->assertSee('id="'.$group.'-starts-on" name="starts_on" type="date"', false);
        }

        $input = ['group' => 'allocation', 'monthly_allocation_limit' => 17];
        $this->from($page)->patch("$page/allocation", $input + ['starts_on' => '2027-01-15'])
            ->assertRedirect($page)->assertSessionHasErrors(['starts_on' => 'Choose the first day of a future month.']);
        $this->assertDatabaseCount('target_rules', 0);
        $this->get($page)->assertOk()->assertSee('id="allocation-starts-on-error"', false);

        $this->from($page)->patch("$page/allocation", $input + ['starts_on' => '2027-02-01'])
            ->assertRedirect($page)->assertSessionHasNoErrors();

        $rules = app(TargetRules::class);
        $this->assertNull($rules->value('monthly_allocation_limit', on: CarbonImmutable::parse('2027-01-31', 'Asia/Kolkata')));
        $this->assertSame(17, $rules->value('monthly_allocation_limit', on: CarbonImmutable::parse('2027-02-01', 'Asia/Kolkata')));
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
