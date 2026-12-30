<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\Showroom;
use App\Models\StandThreshold;
use App\Models\User;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_admin_manages_showrooms_and_staff_with_audited_role_changes(): void
    {
        $admin = $this->staff();
        $this->authenticate($admin);

        $showroom = $this->postJson('/api/v1/admin/showrooms', [
            'name' => 'Fixture Showroom',
            'address' => 'Fixture address',
            'active' => true,
        ])->assertCreated()->json('data.id');
        $this->getJson('/api/v1/admin/showrooms')->assertOk()->assertJsonCount(1, 'data');
        $this->patchJson("/api/v1/admin/showrooms/$showroom", ['address' => 'Updated address'])
            ->assertOk()->assertJsonPath('data.address', 'Updated address');

        $payload = [
            'name' => 'Field Staff',
            'mobile' => '+919000000005',
            'role' => 'salesperson',
            'showroom_id' => $showroom,
            'active' => true,
            'password' => 'local-only-password',
            'password_confirmation' => 'local-only-password',
        ];
        $id = $this->postJson('/api/v1/admin/users', $payload)
            ->assertCreated()->assertJsonMissingPath('data.password')->json('data.id');
        $this->postJson('/api/v1/admin/users', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('mobile');
        $this->patchJson("/api/v1/admin/users/$id", ['role' => 'admin'])
            ->assertOk()->assertJsonPath('data.role', 'admin')->assertJsonPath('data.showroom_id', $showroom);
        $this->getJson("/api/v1/admin/users/$id")->assertOk()->assertJsonMissingPath('data.password');

        $audit = AuditLog::where('record_type', 'users')->where('record_id', $id)->latest('id')->firstOrFail();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('salesperson', $audit->before_json['role']);
        $this->assertSame('admin', $audit->after_json['role']);
        $this->assertArrayNotHasKey('password', $audit->after_json);
        $this->assertArrayNotHasKey('mobile', $audit->after_json);
    }

    public function test_stands_reclassify_when_thresholds_change_and_warm_requires_approval(): void
    {
        $admin = $this->staff();
        $this->authenticate($admin);
        $base = '/api/v1/admin';
        $settings = "$base/settings/stand-thresholds";

        $this->getJson($settings)->assertOk()->assertExactJson([
            'data' => ['weak_max' => null, 'warm_max' => null, 'hot_min' => null],
        ]);

        $payload = ['name' => 'Central Stand', 'locality' => 'Market', 'auto_count' => 15, 'active' => true];
        $stand = $this->postJson("$base/stands", $payload)
            ->assertCreated()->assertJsonPath('data.category', null)->json('data.id');

        // Warm classification is blocked until explicitly enabled by approval config.
        $this->patchJson($settings, ['weak_max' => 8, 'warm_max' => 19, 'hot_min' => 20])
            ->assertUnprocessable()->assertJsonValidationErrors('warm_max');
        $this->getJson('/api/v1/stands?category=warm')
            ->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->actingAs($admin, 'web')->get('/admin/settings/stand-thresholds')
            ->assertOk()
            ->assertSee('Warm stand classification is disabled pending client approval.')
            ->assertDontSee('Warm maximum');
        $this->actingAs($admin, 'web')->get('/admin/stands')
            ->assertOk()
            ->assertDontSee('<option value="warm"', false);

        // Once approved/configured, warm thresholds and filtering activate cleanly, preventing unclassified gaps.
        config(['udo.warm_category_enabled' => true]);
        $this->authenticate($admin);
        $this->patchJson($settings, ['weak_max' => 5, 'warm_max' => null, 'hot_min' => 7])
            ->assertUnprocessable()->assertJsonValidationErrors('warm_max');
        $this->patchJson($settings, ['weak_max' => 5, 'warm_max' => 6, 'hot_min' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('warm_max');
        $this->patchJson($settings, ['weak_max' => 8, 'warm_max' => 19, 'hot_min' => 20])->assertOk();
        $this->getJson("/api/v1/stands/$stand")->assertOk()->assertJsonPath('data.category', 'warm');
        $this->getJson('/api/v1/stands?query=Market&category=warm')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'warm');

        $this->patchJson($settings, ['weak_max' => 20, 'hot_min' => 12])
            ->assertUnprocessable()->assertJsonValidationErrors('hot_min');
        $this->patchJson($settings, ['weak_max' => 14, 'hot_min' => 15])->assertOk();
        $this->getJson('/api/v1/stands?query=Market&category=hot')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'hot');
        $this->getJson('/api/v1/stands?search=Market&category=hot')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.category', 'hot');
        $this->getJson('/api/v1/stands?category=warm')->assertOk()->assertJsonCount(0, 'data');

        $this->patchJson("$base/stands/$stand", ['auto_count' => 14])
            ->assertOk()->assertJsonPath('data.category', 'weak');
        $this->patchJson("$base/stands/$stand", ['active' => false])->assertOk();
        $this->getJson("/api/v1/stands/$stand")->assertNotFound();
        $this->getJson("$base/stands/$stand")->assertOk()->assertJsonPath('data.active', false);
        $this->assertDatabaseHas('audit_logs', ['record_type' => 'stand_thresholds', 'record_id' => 1]);
    }

    public function test_utc_storage_and_ist_display_semantics(): void
    {
        $this->assertSame('+00:00', DB::selectOne('SELECT @@session.time_zone AS tz')->tz);

        $admin = $this->staff();
        $this->authenticate($admin);

        $beforeEpoch = now('UTC')->timestamp;
        $standId = $this->postJson('/api/v1/admin/stands', [
            'name' => 'UTC Check Stand',
            'locality' => 'RS Puram',
            'auto_count' => 5,
            'active' => true,
        ])->assertCreated()->json('data.id');
        $afterEpoch = now('UTC')->timestamp;

        $storedEpoch = (int) DB::table('auto_stands')
            ->where('id', $standId)
            ->selectRaw('UNIX_TIMESTAMP(created_at) AS ts')
            ->value('ts');

        $this->assertGreaterThanOrEqual($beforeEpoch - 2, $storedEpoch);
        $this->assertLessThanOrEqual($afterEpoch + 2, $storedEpoch);

        $utcMoment = CarbonImmutable::parse('2026-11-26 04:30:00', 'UTC');
        $this->assertSame('26 Nov 2026, 10:00 AM IST', DisplayTime::format($utcMoment));

        $this->patchJson('/api/v1/admin/settings/stand-thresholds', ['weak_max' => 5, 'hot_min' => 12])->assertOk();
        $thresholds = StandThreshold::findOrFail(StandThreshold::ID);
        $expectedIst = DisplayTime::format($thresholds->updated_at);

        $this->actingAs($admin, 'web')
            ->get('/admin/settings/stand-thresholds')
            ->assertOk()
            ->assertSee($expectedIst);
    }

    public function test_stand_and_showroom_location_and_hours_fields_persist_and_validate(): void
    {
        $admin = $this->staff();
        $this->authenticate($admin);

        $showroomId = $this->postJson('/api/v1/admin/showrooms', [
            'name' => 'Peelamedu Hub',
            'address' => 'Avinashi Road',
            'lat' => 11.0284512,
            'lng' => 77.0247815,
            'hours_json' => ['mon_sat' => '09:30-19:00', 'sun' => 'closed'],
            'active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.lat', 11.0284512)
            ->assertJsonPath('data.lng', 77.0247815)
            ->assertJsonPath('data.hours_json.mon_sat', '09:30-19:00')
            ->json('data.id');

        $this->postJson('/api/v1/admin/showrooms', [
            'name' => 'Bad Showroom',
            'address' => 'Test',
            'lat' => 95,
            'lng' => 77.0,
            'active' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('lat');

        $this->postJson('/api/v1/admin/showrooms', [
            'name' => 'Half Coord Showroom',
            'address' => 'Test',
            'lat' => 11.0,
            'active' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('lng');

        $standId = $this->postJson('/api/v1/admin/stands', [
            'name' => 'Gandhipuram Stand',
            'locality' => 'Gandhipuram',
            'lat' => 11.0168445,
            'lng' => 76.9558321,
            'auto_count' => 18,
            'active' => true,
        ])->assertCreated()
            ->assertJsonPath('data.lat', 11.0168445)
            ->assertJsonPath('data.lng', 76.9558321)
            ->json('data.id');

        $this->getJson("/api/v1/stands/$standId")
            ->assertOk()
            ->assertJsonPath('data.lat', 11.0168445)
            ->assertJsonPath('data.lng', 76.9558321);

        $this->actingAs($admin, 'web');
        $this->post('/admin/showrooms', [
            'name' => 'Invalid JSON Showroom',
            'address' => 'Road 1',
            'hours_json' => '{not-json}',
            'active' => '1',
        ])->assertSessionHasErrors('hours_json');

        $this->patch("/admin/showrooms/$showroomId", [
            'name' => 'Peelamedu Hub',
            'address' => 'Avinashi Road',
            'lat' => '',
            'lng' => '',
            'hours_json' => '{"mon":"09:00-18:00"}',
            'active' => '1',
        ])->assertRedirect('/admin/showrooms');

        $updatedShowroom = Showroom::findOrFail($showroomId);
        $this->assertNull($updatedShowroom->lat);
        $this->assertNull($updatedShowroom->lng);
        $this->assertSame(['mon' => '09:00-18:00'], $updatedShowroom->hours_json);
    }

    public function test_privileged_mutations_record_audit_ip_and_actor_relationship(): void
    {
        $admin = $this->staff();
        $this->authenticate($admin);
        $headers = ['REMOTE_ADDR' => '203.0.113.42'];

        $showroomId = $this->withServerVariables($headers)->postJson('/api/v1/admin/showrooms', [
            'name' => 'Audit Showroom',
            'address' => 'Main Road',
            'active' => true,
        ])->assertCreated()->json('data.id');

        $this->withServerVariables($headers)->patchJson("/api/v1/admin/showrooms/$showroomId", [
            'address' => 'New Main Road',
        ])->assertOk();

        $userId = $this->withServerVariables($headers)->postJson('/api/v1/admin/users', [
            'name' => 'Audit Staff',
            'mobile' => '+919000000010',
            'role' => 'salesperson',
            'active' => true,
        ])->assertCreated()->json('data.id');

        $this->withServerVariables($headers)->patchJson("/api/v1/admin/users/$userId", [
            'active' => false,
        ])->assertOk();

        $standId = $this->withServerVariables($headers)->postJson('/api/v1/admin/stands', [
            'name' => 'Audit Stand',
            'locality' => 'Town Hall',
            'auto_count' => 10,
            'active' => true,
        ])->assertCreated()->json('data.id');

        $this->withServerVariables($headers)->patchJson("/api/v1/admin/stands/$standId", [
            'auto_count' => 25,
        ])->assertOk();

        $this->withServerVariables($headers)->patchJson('/api/v1/admin/settings/stand-thresholds', [
            'weak_max' => 5,
            'hot_min' => 20,
        ])->assertOk();

        $audits = $admin->auditLogs()->orderBy('id')->get();
        $this->assertCount(7, $audits);
        $this->assertTrue($audits->every(fn (AuditLog $log): bool => $log->ip === '203.0.113.42'));
    }

    public function test_salesperson_can_read_active_stands_but_cannot_access_master_management(): void
    {
        $stand = AutoStand::create(['name' => 'Stand', 'locality' => 'Locality', 'auto_count' => 0, 'active' => true]);
        $salesperson = $this->staff(StaffRole::Salesperson);
        $this->authenticate($salesperson);

        $this->getJson('/api/v1/stands')->assertOk()->assertJsonPath('data.0.id', $stand->id);
        $this->getJson('/api/v1/admin/users')->assertForbidden();
        $this->getJson('/api/v1/admin/users/999999')->assertForbidden();
        $this->postJson('/api/v1/admin/showrooms', [])->assertForbidden();
        $this->patchJson("/api/v1/admin/stands/{$stand->id}", ['active' => false])->assertForbidden();
        $this->patchJson('/api/v1/admin/settings/stand-thresholds', [])->assertForbidden();
        $this->actingAs($salesperson, 'web')->get('/admin/stands')->assertRedirect('/login');
    }

    public function test_last_admin_is_retained_and_deactivating_another_user_revokes_access(): void
    {
        $admin = $this->staff();
        $salesperson = $this->staff(StaffRole::Salesperson, '+919000000004');
        $oldToken = $salesperson->createToken('prior')->plainTextToken;
        $this->authenticate($admin);

        $this->patchJson("/api/v1/admin/users/{$admin->id}", ['active' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->patchJson("/api/v1/admin/users/{$salesperson->id}", ['active' => false])
            ->assertOk()->assertJsonPath('data.active', false);
        $this->assertFalse($salesperson->tokens()->exists());
        Auth::forgetGuards();
        $this->withToken($oldToken)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_showroom_role_requires_an_enabled_policy_and_active_showroom(): void
    {
        $this->authenticate($this->staff());
        $payload = [
            'name' => 'Showroom Staff',
            'mobile' => '+919000000006',
            'role' => 'showroom_staff',
            'active' => true,
            'password' => 'local-only-password',
            'password_confirmation' => 'local-only-password',
        ];
        $this->postJson('/api/v1/admin/users', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('role');

        config(['udo.showroom_staff_enabled' => true]);
        $this->postJson('/api/v1/admin/users', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('showroom_id');
        $showroom = Showroom::create(['name' => 'Fixture', 'address' => 'Fixture address', 'active' => true]);
        $id = $this->postJson('/api/v1/admin/users', $payload + ['showroom_id' => $showroom->id])
            ->assertCreated()->json('data.id');

        $showroomUser = User::findOrFail($id);
        $this->authenticate($showroomUser);
        $this->getJson('/api/v1/stands')->assertForbidden();
        $this->getJson('/api/v1/admin/showrooms')->assertForbidden();

        // Showroom staff signs into web profile when enabled and showroom is active.
        Auth::forgetGuards();
        $this->flushHeaders();
        $this->get('/login')->assertOk();
        $this->post('/login', ['mobile' => '+919000000006', 'password' => 'local-only-password'])
            ->assertRedirect('/');
        $this->assertAuthenticated('web');
        $this->get('/')->assertOk()->assertSee('Showroom Staff')->assertSee('Showroom staff');

        // Deactivating their showroom blocks subsequent browser access.
        $showroom->update(['active' => false]);
        Auth::forgetGuards();
        $this->get('/')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_admin_can_submit_master_data_forms_in_the_browser(): void
    {
        $this->actingAs($this->staff());
        $this->get('/admin/users/create')->assertOk()->assertSee('Add user');
        $this->get('/admin/showrooms/create')->assertOk()->assertSee('Add showroom');
        $this->get('/admin/stands/create')->assertOk()->assertSee('Add auto stand');
        $this->get('/admin/settings/stand-thresholds')->assertOk()->assertSee('Hot minimum');

        $this->post('/admin/showrooms', ['name' => 'Web showroom', 'address' => 'Web address', 'active' => '1'])
            ->assertRedirect('/admin/showrooms');
        $this->post('/admin/stands', ['name' => 'Web stand', 'locality' => 'Market', 'auto_count' => '1', 'active' => '1'])
            ->assertRedirect('/admin/stands');
        $this->patch('/admin/settings/stand-thresholds', ['weak_max' => '1', 'hot_min' => '2'])
            ->assertRedirect('/admin/settings/stand-thresholds');
        $this->get('/admin/stands')->assertOk()->assertSee('Web stand')->assertSee('Weak');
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
