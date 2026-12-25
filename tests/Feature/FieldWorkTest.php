<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\Attendance;
use App\Models\Customer;
use App\Models\Showroom;
use App\Models\User;
use App\Models\WorkActivity;
use App\Services\TargetRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class FieldWorkTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 09:30', 'Asia/Kolkata'));
        $this->admin = $this->staff();
        $showroom = Showroom::create(['name' => 'Fixture Showroom', 'address' => 'Test', 'lat' => 11.0, 'lng' => 77.0, 'active' => true]);
        $this->seller = $this->staff(StaffRole::Salesperson, '+919000000002');
        $this->seller->update(['showroom_id' => $showroom->id]);
        $this->authenticate($this->seller);
    }

    public function test_attendance_fails_from_home_explains_why_and_succeeds_at_the_showroom(): void
    {
        $this->postJson('/api/v1/attendance', ['lat' => 11.0, 'lng' => 77.0])->assertUnprocessable()
            ->assertJsonPath('errors.location.0', 'Showroom attendance has not been set up yet. Ask your admin.');
        app(TargetRules::class)->save(TargetRuleGroup::Distances, ['attendance_radius_metres' => 100], CarbonImmutable::today('Asia/Kolkata'), null, $this->admin);

        $this->postJson('/api/v1/attendance', ['lat' => 11.05, 'lng' => 77.0])->assertUnprocessable()
            ->assertJsonPath('errors.location.0', 'You are 5.6 km from Fixture Showroom. Attendance needs you within 100 m. Move closer and try again.');
        $this->assertSame(0, Attendance::count());
        $this->getJson('/api/v1/field-setup')->assertOk()
            ->assertJsonPath('data.attendance', null)
            ->assertJsonPath('data.attendance_blocker', null)
            ->assertJsonPath('data.showroom.lat', 11)
            ->assertJsonPath('data.showroom.lng', 77)
            ->assertJsonPath('data.attendance_radius_metres', 100);

        $this->postJson('/api/v1/attendance', ['lat' => 11.0005, 'lng' => 77.0])->assertCreated()->assertJsonPath('data.distance_metres', 56);
        $this->postJson('/api/v1/attendance', ['lat' => 11.0005, 'lng' => 77.0])->assertOk();
        $this->assertSame(1, Attendance::count());
        $this->travelTo(CarbonImmutable::parse('2026-12-25 09:30', 'Asia/Kolkata'));
        $this->postJson('/api/v1/attendance', ['lat' => 11.0, 'lng' => 77.0])->assertCreated();

        $this->actingAs($this->admin, 'web')->get('/admin/field-work?date=2026-12-24')->assertOk()->assertSee('56 m from the showroom');
    }

    public function test_work_type_asks_for_transport_and_records_location_only_where_allowed(): void
    {
        $post = fn (array $input) => $this->postJson('/api/v1/work-activities', $input + ['submission_key' => (string) Str::uuid()]);

        // Visit location capture defaults to off until an admin enables it in Targets & rules.
        $this->getJson('/api/v1/field-setup')->assertOk()->assertJsonPath('data.location_enabled', false);
        $post(['type' => 'field_work', 'lat' => 11.1, 'lng' => 77])->assertUnprocessable()->assertJsonValidationErrors('lat');

        app(TargetRules::class)->save(TargetRuleGroup::Distances, ['visit_gps_enabled' => true], CarbonImmutable::today('Asia/Kolkata'), null, $this->admin);
        $this->getJson('/api/v1/field-setup')->assertOk()->assertJsonPath('data.location_enabled', true);

        $post(['type' => 'showroom'])->assertUnprocessable()->assertJsonValidationErrors('transport');
        $post(['type' => 'test_drive'])->assertUnprocessable()->assertJsonValidationErrors('transport');
        $post(['type' => 'office'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $post(['type' => 'other', 'lat' => 11, 'lng' => 77])->assertUnprocessable()->assertJsonValidationErrors('lat');
        $post(['type' => 'field_work'])->assertCreated();
        $post(['type' => 'showroom', 'transport' => 'Bus'])->assertCreated();
        $key = (string) Str::uuid();
        $post(['type' => 'test_drive', 'transport' => 'Car', 'lat' => 11.1, 'lng' => 77, 'submission_key' => $key])->assertCreated();
        $post(['type' => 'test_drive', 'transport' => 'Car', 'lat' => 11.1, 'lng' => 77, 'submission_key' => $key])->assertOk();
        $this->assertSame(3, WorkActivity::count());

        $other = Customer::create(['name' => 'Not mine', 'mobile' => '+919876500009', 'source' => 'import']);
        $post(['type' => 'field_work', 'customer_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
    }

    public function test_a_customer_visit_also_appears_as_field_work(): void
    {
        $customer = Customer::create(['name' => 'Mine', 'mobile' => '+919876500001', 'source' => 'import', 'salesperson_id' => $this->seller->id]);
        $this->postJson("/api/v1/customers/{$customer->id}/visits", ['submission_key' => (string) Str::uuid(), 'transport' => 'Car', 'km_entered' => 12.5])->assertCreated();
        $activity = WorkActivity::sole();
        $this->assertSame('field_work', $activity->type);
        $this->assertSame($customer->id, $activity->customer_id);
        $this->assertSame(12.5, $activity->km_entered);
    }

    public function test_managers_see_only_their_team(): void
    {
        $manager = $this->staff(StaffRole::Manager, '+919000000004');
        $this->seller->update(['name' => 'Hidden Seller']);
        $own = $this->staff(StaffRole::Salesperson, '+919000000003');
        $own->update(['manager_id' => $manager->id, 'name' => 'Team Seller']);
        $this->actingAs($manager, 'web')->get('/admin/field-work')->assertOk()->assertSee('Team Seller')->assertDontSee('Hidden Seller');
        $this->authenticate($manager);
        $this->postJson('/api/v1/attendance', ['lat' => 11, 'lng' => 77])->assertForbidden();
        $this->authenticate($this->admin);
        $this->postJson('/api/v1/attendance', ['lat' => 11, 'lng' => 77])->assertForbidden();
    }

    public function test_server_geofence_enforces_exact_boundary_and_blocks_inactive_or_unconfigured_showroom(): void
    {
        app(TargetRules::class)->save(TargetRuleGroup::Distances, ['attendance_radius_metres' => 100], CarbonImmutable::today('Asia/Kolkata'), null, $this->admin);
        $showroom = $this->seller->showroom;

        // Invalid manipulated coordinates cannot bypass validation.
        $this->postJson('/api/v1/attendance', ['lat' => 95, 'lng' => 77])->assertUnprocessable()->assertJsonValidationErrors('lat');
        $this->postJson('/api/v1/attendance', ['lat' => 11, 'lng' => 185])->assertUnprocessable()->assertJsonValidationErrors('lng');
        $this->postJson('/api/v1/attendance', [])->assertUnprocessable()->assertJsonValidationErrors(['lat', 'lng']);

        // Missing showroom coordinates block attendance even if a client posts coordinates directly.
        $showroom->update(['lat' => null, 'lng' => null]);
        Auth::forgetGuards();
        $this->getJson('/api/v1/field-setup')->assertOk()
            ->assertJsonPath('data.showroom.lat', null)
            ->assertJsonPath('data.attendance_blocker', 'The location of Fixture Showroom has not been saved. Ask your admin.');
        $this->postJson('/api/v1/attendance', ['lat' => 11.0, 'lng' => 77.0])->assertUnprocessable()->assertJsonValidationErrors('location');

        // Inactive showroom hides coordinates in setup and blocks attendance on the server.
        $showroom->update(['lat' => 11.0, 'lng' => 77.0, 'active' => false]);
        Auth::forgetGuards();
        $this->getJson('/api/v1/field-setup')->assertOk()
            ->assertJsonPath('data.showroom.lat', null)
            ->assertJsonPath('data.attendance_blocker', 'You are not assigned to an active showroom. Ask your admin.');
        $this->postJson('/api/v1/attendance', ['lat' => 11.0, 'lng' => 77.0])->assertUnprocessable()->assertJsonValidationErrors('location');

        // Exact boundary: 101 m is refused, 100 m is accepted.
        $showroom->update(['active' => true]);
        Auth::forgetGuards();
        $this->postJson('/api/v1/attendance', ['lat' => 11.0009083, 'lng' => 77.0])->assertUnprocessable()
            ->assertJsonPath('errors.location.0', 'You are 101 m from Fixture Showroom. Attendance needs you within 100 m. Move closer and try again.');
        $this->postJson('/api/v1/attendance', ['lat' => 11.0008993, 'lng' => 77.0])->assertCreated()
            ->assertJsonPath('data.distance_metres', 100);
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
