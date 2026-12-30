<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\Attendance;
use App\Models\AutoStand;
use App\Models\Customer;
use App\Models\Showroom;
use App\Models\User;
use App\Models\WorkActivity;
use App\Services\MapGeocoder;
use App\Services\TargetRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
        // Standalone field_work must never capture staff GPS coordinates (only attendance, customer visits, and test drives).
        $post(['type' => 'field_work', 'lat' => 11.1, 'lng' => 77])->assertUnprocessable()->assertJsonValidationErrors('lat');
        $post(['type' => 'field_work', 'km_entered' => 2500.50])->assertCreated();
        $showroomActivity = $post(['type' => 'showroom', 'transport' => 'Bus'])->assertCreated()->json('data');
        $this->assertNull($showroomActivity['lat']);
        $this->assertNull($showroomActivity['lng']);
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

        // Exact Haversine boundary: 100.3 m (previously rounded to 100) and 101 m are refused; 99.997 m (<= 100 m) is accepted.
        $showroom->update(['active' => true]);
        Auth::forgetGuards();
        $this->postJson('/api/v1/attendance', ['lat' => 11.0009020, 'lng' => 77.0])->assertUnprocessable()
            ->assertJsonPath('errors.location.0', 'You are 101 m from Fixture Showroom. Attendance needs you within 100 m. Move closer and try again.');
        $this->postJson('/api/v1/attendance', ['lat' => 11.0009083, 'lng' => 77.0])->assertUnprocessable()
            ->assertJsonPath('errors.location.0', 'You are 101 m from Fixture Showroom. Attendance needs you within 100 m. Move closer and try again.');
        $this->postJson('/api/v1/attendance', ['lat' => 11.0008993, 'lng' => 77.0])->assertCreated()
            ->assertJsonPath('data.distance_metres', 100);
    }

    public function test_admin_geofence_map_picker_and_targets_readiness_views(): void
    {
        $showroom = $this->seller->showroom;
        $stand = AutoStand::create([
            'name' => 'Central Stand',
            'locality' => 'Market',
            'auto_count' => 10,
            'lat' => 11.0168,
            'lng' => 76.9558,
            'active' => true,
        ]);

        // Before distances are saved, showrooms list indicates pin is set with radius off.
        $this->actingAs($this->admin, 'web')->get('/admin/showrooms')->assertOk()
            ->assertSee('Pin set · Radius off');
        $this->actingAs($this->admin, 'web')->get("/admin/showrooms/{$showroom->id}/edit")->assertOk()
            ->assertSee('data-geofence-picker', false)
            ->assertSee('Attendance geofence: Not set');

        // Save attendance and Near me distances immediately.
        app(TargetRules::class)->save(
            TargetRuleGroup::Distances,
            ['attendance_radius_metres' => 150, 'near_me_radius_km' => 2.5],
            CarbonImmutable::today('Asia/Kolkata'),
            null,
            $this->admin,
        );

        $this->actingAs($this->admin, 'web')->get('/admin/showrooms')->assertOk()
            ->assertSee('Pin set · 150 m');
        $this->actingAs($this->admin, 'web')->get("/admin/showrooms/{$showroom->id}/edit")->assertOk()
            ->assertSee('data-radius-metres="150"', false)
            ->assertSee('Attendance geofence: 150 m');
        $this->actingAs($this->admin, 'web')->get("/admin/stands/{$stand->id}/edit")->assertOk()
            ->assertSee('data-geofence-picker', false)
            ->assertSee('data-radius-metres="2500"', false)
            ->assertSee('Near me filter radius: 2.5 km');
        $this->actingAs($this->admin, 'web')->get('/admin/settings/targets')->assertOk()
            ->assertSee('Showroom attendance geofence checklist')
            ->assertSee('Radius: 150 m')
            ->assertSee('Showrooms pinned: 1 / 1')
            ->assertSee('Salespeople assigned to a pinned showroom: 1 / 1')
            ->assertSee('Set showroom map pin')
            ->assertSee('Assign showrooms');

        // Manager views team-scoped readiness checklist read-only and cannot mutate showrooms, stands or rules.
        $manager = $this->staff(StaffRole::Manager, '+919000000009');
        $teamSeller = $this->staff(StaffRole::Salesperson, '+919000000010');
        $teamSeller->update(['manager_id' => $manager->id, 'showroom_id' => null]);
        $this->actingAs($manager, 'web')->get('/admin/settings/targets')->assertOk()
            ->assertSee('Showroom attendance geofence checklist')
            ->assertSee('Team salespeople assigned to a pinned showroom: 0 / 1')
            ->assertDontSee('Set showroom map pin')
            ->assertDontSee('Assign showrooms');
        $this->actingAs($manager, 'web')->get("/admin/showrooms/{$showroom->id}/edit")->assertForbidden();
        $this->actingAs($manager, 'web')->patch("/admin/showrooms/{$showroom->id}", ['lat' => 11.5, 'lng' => 77.5])->assertForbidden();
        $this->actingAs($manager, 'web')->patch("/admin/stands/{$stand->id}", ['lat' => 11.5, 'lng' => 77.5])->assertForbidden();
        $this->actingAs($manager, 'web')->patch('/admin/settings/targets/distances', ['attendance_radius_metres' => 200])->assertForbidden();

        // Salesperson is redirected away from the web portal and forbidden on admin APIs.
        $this->actingAs($this->seller, 'web')->get('/admin/showrooms')->assertRedirect('/login');
        $this->actingAs($this->seller, 'web')->get('/admin/settings/targets')->assertRedirect('/login');
        $this->authenticate($this->seller);
        $this->getJson('/api/v1/admin/showrooms')->assertForbidden();
        $this->getJson('/api/v1/admin/settings/targets')->assertForbidden();

        // Clearing coordinates updates showrooms list badge to Pin not set.
        $showroom->update(['lat' => null, 'lng' => null]);
        $this->actingAs($this->admin, 'web')->get('/admin/showrooms')->assertOk()
            ->assertSee('Pin not set');
    }

    public function test_admin_map_geocoder_enforces_shared_cache_global_rate_limit_privacy_and_config_toggle(): void
    {
        Cache::flush();
        Http::fake([
            'https://nominatim.openstreetmap.org/search*' => Http::sequence()
                ->push([
                    [
                        'lat' => '11.0168420',
                        'lon' => '76.9558140',
                        'display_name' => 'CAI Mahindra Coimbatore, Tamil Nadu, India',
                    ],
                    [
                        'lat' => '999.0',
                        'lon' => '76.0',
                        'display_name' => 'Invalid Coordinate Row',
                    ],
                ], 200)
                ->push('Unavailable', 503),
        ]);

        // Only admins may call the geocoding proxy.
        $manager = $this->staff(StaffRole::Manager, '+919000000011');
        $this->actingAs($manager, 'web')->getJson('/admin/map/geocode?q=Coimbatore')->assertForbidden();
        $this->actingAs($this->seller, 'web')->get('/admin/map/geocode?q=Coimbatore')->assertRedirect('/login');

        // Personal phone numbers and emails are rejected before any outbound request is made.
        $this->actingAs($this->admin, 'web')->getJson('/admin/map/geocode?q=Coimbatore+9876543210')
            ->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->actingAs($this->admin, 'web')->getJson('/admin/map/geocode?q=driver@example.com')
            ->assertUnprocessable()->assertJsonValidationErrors('q');
        Http::assertNothingSent();

        // First search calls configured geocoder with identifying User-Agent and filters invalid rows.
        $this->actingAs($this->admin, 'web')->getJson('/admin/map/geocode?q=CAI+Mahindra+Coimbatore')
            ->assertOk()
            ->assertJsonPath('cached', false)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lat', 11.016842)
            ->assertJsonPath('data.0.lon', 76.955814);

        Http::assertSent(function (Request $request): bool {
            return str_starts_with($request->url(), 'https://nominatim.openstreetmap.org/search')
                && str_contains($request->header('User-Agent')[0] ?? '', 'CAI-Mahindra-UDO-CRM');
        });

        // A second admin searching the same normalized query hits shared cache (no second upstream call).
        $adminTwo = $this->staff(StaffRole::Admin, '+919000000012');
        $this->actingAs($adminTwo, 'web')->getJson('/admin/map/geocode?q=++cai+mahindra+coimbatore++')
            ->assertOk()
            ->assertJsonPath('cached', true)
            ->assertJsonCount(1, 'data');
        Http::assertSentCount(1);

        // A different uncached query from another admin within the global window is rate-limited (429).
        $this->actingAs($adminTwo, 'web')->getJson('/admin/map/geocode?q=Avinashi+Road+Coimbatore')
            ->assertTooManyRequests();
        Http::assertSentCount(1);

        // Once the global rate slot expires, upstream failure returns 503 and is not cached.
        Cache::forget(MapGeocoder::GLOBAL_RATE_SLOT_KEY);
        $this->actingAs($this->admin, 'web')->getJson('/admin/map/geocode?q=Salem+Showroom')
            ->assertServiceUnavailable();

        // Disabling the geocoder or tiles via server config requires no rebuild and preserves fallbacks.
        $showroom = $this->seller->showroom;
        config(['udo.map.geocoder_enabled' => false]);
        $this->actingAs($this->admin, 'web')->getJson('/admin/map/geocode?q=Coimbatore')
            ->assertServiceUnavailable();
        $this->actingAs($this->admin, 'web')->get("/admin/showrooms/{$showroom->id}/edit")
            ->assertOk()
            ->assertDontSee('data-geo-search-input', false)
            ->assertSee('data-geo-paste-input', false)
            ->assertSee('data-geo-map', false);

        config(['udo.map.tile_url' => '']);
        $this->actingAs($this->admin, 'web')->get("/admin/showrooms/{$showroom->id}/edit")
            ->assertOk()
            ->assertDontSee('data-geo-map', false)
            ->assertSee('data-geo-paste-input', false);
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
