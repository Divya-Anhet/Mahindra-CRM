<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\StaffAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductionPasswordAuthTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG_PASSWORD = 'MahindraUdo2027!';

    private const NEW_STRONG_PASSWORD = 'CaiMahindraProd99!';

    private function enableProductionPasswordMode(?int $tokenExpiryDays = 30): void
    {
        app()->instance('env', 'production');
        config([
            'app.debug' => false,
            'udo.auth_mode' => StaffAuthentication::MODE_PASSWORD,
            'udo.mobile_token_expiry_days' => $tokenExpiryDays,
            'services.fcm.enabled' => false,
        ]);
    }

    private function createStaff(StaffRole $role, string $mobile, string $password = self::STRONG_PASSWORD, bool $active = true, ?int $managerId = null): User
    {
        return User::create([
            'name' => 'Prod '.$role->value,
            'mobile' => $mobile,
            'role' => $role,
            'password' => $password,
            'active' => $active,
            'manager_id' => $managerId,
        ]);
    }

    public function test_production_password_mode_allows_admin_and_manager_web_sign_in_with_session_regeneration_and_rbac(): void
    {
        $this->enableProductionPasswordMode();

        $admin = $this->createStaff(StaffRole::Admin, '+919444400001');
        $manager = $this->createStaff(StaffRole::Manager, '+919444400002');

        $this->get('/login')->assertOk()
            ->assertSee('Sign in with your mobile number and password.')
            ->assertDontSee('Sign-in is pending configuration.');

        // Admin cannot sign in through the salesperson mobile API.
        $this->postJson('/api/v1/auth/login', [
            'mobile' => $admin->mobile,
            'password' => self::STRONG_PASSWORD,
        ])->assertForbidden()->assertJson(['message' => StaffAuthentication::INVALID_CREDENTIALS_MESSAGE]);
        $this->assertFalse($admin->tokens()->exists());

        // Manager cannot sign in through the salesperson mobile API.
        $this->postJson('/api/v1/auth/login', [
            'mobile' => $manager->mobile,
            'password' => self::STRONG_PASSWORD,
        ])->assertForbidden()->assertJson(['message' => StaffAuthentication::INVALID_CREDENTIALS_MESSAGE]);
        $this->assertFalse($manager->tokens()->exists());

        // Admin web sign-in enforces CSRF in production, regenerates session ID (anti-session-fixation), and sets no-store.
        $this->get('/admin/users')->assertRedirect('/login');
        $this->post('/login', [
            'mobile' => '9444400001',
            'password' => self::STRONG_PASSWORD,
        ])->assertStatus(419);

        $this->get('/login')->assertOk();
        $guestSessionId = session()->getId();

        $this->post('/login', [
            '_token' => session()->token(),
            'mobile' => '9444400001',
            'password' => self::STRONG_PASSWORD,
        ])->assertRedirect('/admin/users');

        $this->assertAuthenticatedAs($admin, 'web');
        $this->assertNotSame($guestSessionId, session()->getId());
        $this->assertSame(StaffAuthentication::MODE_PASSWORD, session('staff_auth_mode'));

        $usersResponse = $this->get('/admin/users')->assertOk();
        $this->assertStringContainsString('no-store', (string) $usersResponse->headers->get('Cache-Control'));

        // Logout invalidates session and blocks subsequent access.
        $authedSessionId = session()->getId();
        $this->post('/logout', ['_token' => session()->token()])->assertRedirect('/login');
        $this->assertGuest('web');
        $this->assertNotSame($authedSessionId, session()->getId());
        $this->get('/admin/users')->assertRedirect('/login');

        // Manager web sign-in works for dashboard/team routes but is blocked (403) from Admin-only master routes.
        session()->flush();
        $this->get('/login')->assertOk();
        $this->post('/login', [
            '_token' => session()->token(),
            'mobile' => '9444400002',
            'password' => self::STRONG_PASSWORD,
        ])->assertRedirect('/');
        $this->assertAuthenticatedAs($manager, 'web');
        $this->get('/')->assertOk();
        $this->get('/admin/users')->assertForbidden();
        $this->get('/admin/settings/message-templates')->assertForbidden();
    }

    public function test_production_password_mode_allows_salesperson_mobile_api_with_finite_token_expiry_and_revocation(): void
    {
        $this->enableProductionPasswordMode(tokenExpiryDays: 7);

        $seller = $this->createStaff(StaffRole::Salesperson, '+919444400003');

        // Salesperson cannot sign into the web portal; password is never flashed back into session.
        $this->get('/login')->assertOk();
        $this->from('/login')->post('/login', [
            '_token' => session()->token(),
            'mobile' => $seller->mobile,
            'password' => self::STRONG_PASSWORD,
        ])->assertRedirect('/login')
            ->assertSessionHasErrors(['mobile' => StaffAuthentication::INVALID_CREDENTIALS_MESSAGE])
            ->assertSessionMissing('_old_input.password');
        $this->assertGuest('web');

        // Salesperson signs in via mobile API and gets finite-expiry production Bearer token.
        $login = $this->postJson('/api/v1/auth/login', [
            'mobile' => '9444400003',
            'password' => self::STRONG_PASSWORD,
        ])->assertOk()
            ->assertJsonPath('data.user.role', 'salesperson')
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonMissingPath('data.user.password');

        $this->assertStringContainsString('no-store', (string) $login->headers->get('Cache-Control'));
        $expiresAt = $login->json('data.expires_at');
        $this->assertNotNull($expiresAt);

        $storedToken = $seller->tokens()->sole();
        $this->assertSame(StaffAuthentication::MOBILE_PRODUCTION_PASSWORD_TOKEN, $storedToken->name);
        $this->assertNotNull($storedToken->expires_at);
        $this->assertTrue($storedToken->expires_at->between(now('UTC')->addDays(6)->addHours(23), now('UTC')->addDays(7)->addMinute()));

        $token = $login->json('data.token');
        $this->withToken($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $seller->id);
        $this->withToken($token)->getJson('/api/v1/dashboard')->assertOk();
        $this->withToken($token)->getJson('/api/v1/admin/users')->assertForbidden();

        // Logout immediately revokes token.
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertFalse($seller->tokens()->exists());
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();

        // Misconfigured non-positive expiry falls back safely to 30 days (never non-expiring in production).
        config(['udo.mobile_token_expiry_days' => 0]);
        $secondLogin = $this->postJson('/api/v1/auth/login', [
            'mobile' => $seller->mobile,
            'password' => self::STRONG_PASSWORD,
        ])->assertOk();
        $secondToken = $secondLogin->json('data.token');
        $this->assertNotNull($secondLogin->json('data.expires_at'));

        // After 31 days, expired token is denied (401).
        $this->travel(31)->days();
        Auth::forgetGuards();
        $this->withToken($secondToken)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_production_mode_rejects_local_password_mode_local_tokens_untagged_sessions_and_dev_bypasses(): void
    {
        $admin = $this->createStaff(StaffRole::Admin, '+919444400011');
        $seller = $this->createStaff(StaffRole::Salesperson, '+919444400012');

        // 1. local-password mode MUST remain blocked in production.
        app()->instance('env', 'production');
        config(['app.debug' => false, 'udo.auth_mode' => StaffAuthentication::MODE_LOCAL_PASSWORD]);
        $this->get('/login')->assertOk()->assertSee('Sign-in is pending configuration.');
        $this->post('/login', ['_token' => session()->token(), 'mobile' => $admin->mobile, 'password' => self::STRONG_PASSWORD])->assertStatus(503);
        $this->postJson('/api/v1/auth/login', ['mobile' => $seller->mobile, 'password' => self::STRONG_PASSWORD])->assertStatus(503);

        // 2. disabled mode MUST remain blocked in production.
        config(['udo.auth_mode' => 'disabled']);
        $this->postJson('/api/v1/auth/login', ['mobile' => $seller->mobile, 'password' => self::STRONG_PASSWORD])->assertStatus(503);

        // 3. In production password mode, legacy local ('phase-one') and OTP ('staff-otp') tokens are denied & deleted.
        $this->enableProductionPasswordMode();
        $localToken = $seller->createToken(StaffAuthentication::MOBILE_PASSWORD_TOKEN)->plainTextToken;
        $otpToken = $seller->createToken(StaffAuthentication::MOBILE_OTP_TOKEN)->plainTextToken;

        $this->withToken($localToken)->getJson('/api/v1/me')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($otpToken)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertSame(0, $seller->tokens()->count());

        // 4. Web sessions tagged local-password or untagged (null) are denied in production.
        $this->actingAs($admin, 'web')
            ->withSession(['staff_auth_mode' => StaffAuthentication::MODE_LOCAL_PASSWORD])
            ->get('/admin/users')
            ->assertRedirect('/login');
        $this->assertGuest('web');

        $this->actingAs($admin, 'web')
            ->get('/admin/users')
            ->assertRedirect('/login');
        $this->assertGuest('web');

        // 5. Optional OTP endpoints stay disabled (503) and optional FCM registration stays disabled (404).
        $this->postJson('/api/v1/auth/otp/request', ['mobile' => $seller->mobile])->assertStatus(503);
        $this->get('/login')->assertOk();
        $this->post('/login/otp/request', ['_token' => session()->token(), 'mobile' => $admin->mobile])->assertStatus(503);

        $this->flushHeaders();
        Auth::forgetGuards();
        $prodToken = $this->postJson('/api/v1/auth/login', [
            'mobile' => $seller->mobile,
            'password' => self::STRONG_PASSWORD,
        ])->assertOk()->json('data.token');
        Auth::forgetGuards();
        $this->withToken($prodToken)->putJson('/api/v1/notifications/device', [
            'installation_id' => 'AbCdEfGhIjKlMnOpQrStUv',
        ])->assertNotFound();

        // 6. Staging-only CLI commands fail safely in production.
        $this->artisan('udo:reset-staging-qr-lead', ['number' => '9444400099', '--confirm-staging' => true])->assertFailed();
        $this->artisan('udo:reenroll-staging-lead', ['lead-id' => 1, '--consent-reference' => 'ref-1', '--confirm-staging' => true])->assertFailed();
    }

    public function test_production_password_provisioning_enforces_strong_policy_and_revokes_sessions_on_reset(): void
    {
        $this->enableProductionPasswordMode();

        // Bootstrap rejects weak 8-digit PIN in production password mode.
        $this->artisan('udo:bootstrap-admin', ['--name' => 'Prod Admin', '--mobile' => '9444400021'])
            ->expectsQuestion('Password (at least 12 characters with uppercase, lowercase, and a number)', '01234567')
            ->assertFailed();
        $this->assertSame(0, User::count());

        // Bootstrap succeeds with a strong password and blocks second bootstrap.
        $this->artisan('udo:bootstrap-admin', ['--name' => 'Prod Admin', '--mobile' => '9444400021'])
            ->expectsQuestion('Password (at least 12 characters with uppercase, lowercase, and a number)', self::STRONG_PASSWORD)
            ->assertSuccessful();
        $this->artisan('udo:bootstrap-admin')->assertFailed();

        $admin = User::where('mobile', '+919444400021')->firstOrFail();
        $this->assertTrue(Hash::check(self::STRONG_PASSWORD, $admin->password));

        // Admin signs in and creates a salesperson; weak passwords are rejected.
        $this->get('/login')->assertOk();
        $this->post('/login', ['_token' => session()->token(), 'mobile' => $admin->mobile, 'password' => self::STRONG_PASSWORD])->assertRedirect('/');
        $this->from('/admin/users/create')->post('/admin/users', [
            '_token' => session()->token(),
            'name' => 'Weak Seller',
            'mobile' => '9444400022',
            'role' => 'salesperson',
            'active' => '1',
            'password' => '01234567',
            'password_confirmation' => '01234567',
        ])->assertRedirect('/admin/users/create')->assertSessionHasErrors('password');

        $this->post('/admin/users', [
            '_token' => session()->token(),
            'name' => 'Strong Seller',
            'mobile' => '9444400022',
            'role' => 'salesperson',
            'active' => '1',
            'password' => self::STRONG_PASSWORD,
            'password_confirmation' => self::STRONG_PASSWORD,
        ])->assertRedirect('/admin/users');

        $seller = User::where('mobile', '+919444400022')->firstOrFail();
        $sellerToken = $this->postJson('/api/v1/auth/login', [
            'mobile' => $seller->mobile,
            'password' => self::STRONG_PASSWORD,
        ])->assertOk()->json('data.token');

        // Admin resets seller password via Web -> existing seller API token is revoked immediately.
        $this->patch("/admin/users/{$seller->id}", [
            '_token' => session()->token(),
            'name' => $seller->name,
            'mobile' => $seller->mobile,
            'role' => 'salesperson',
            'active' => '1',
            'password' => self::NEW_STRONG_PASSWORD,
            'password_confirmation' => self::NEW_STRONG_PASSWORD,
        ])->assertRedirect('/admin/users');

        Auth::forgetGuards();
        $this->withToken($sellerToken)->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['mobile' => $seller->mobile, 'password' => self::STRONG_PASSWORD])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['mobile' => $seller->mobile, 'password' => self::NEW_STRONG_PASSWORD])->assertOk();

        // Break-glass CLI reset rejects weak passwords, updates hash, revokes DB sessions & tokens, and omits raw password from audit.
        DB::table('sessions')->insert([
            'id' => 'prod-admin-sess-1',
            'user_id' => $admin->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => time(),
        ]);

        $this->artisan('udo:reset-staff-password', ['--mobile' => '9444400021'])
            ->expectsQuestion('New password (at least 12 characters with uppercase, lowercase, and a number)', 'weak1234')
            ->expectsQuestion('Confirm new password', 'weak1234')
            ->assertFailed();

        $this->artisan('udo:reset-staff-password', ['--mobile' => '9444400021'])
            ->expectsQuestion('New password (at least 12 characters with uppercase, lowercase, and a number)', self::NEW_STRONG_PASSWORD)
            ->expectsQuestion('Confirm new password', self::NEW_STRONG_PASSWORD)
            ->assertSuccessful();

        $this->assertFalse(DB::table('sessions')->where('user_id', $admin->id)->exists());
        $audit = AuditLog::where('record_type', 'users')->where('record_id', $admin->id)->latest('id')->firstOrFail();
        $this->assertSame('password_reset', $audit->action);
        $this->assertTrue((bool) ($audit->after_json['password_changed'] ?? false));
        $this->assertStringNotContainsString(self::NEW_STRONG_PASSWORD, json_encode($audit->after_json));

        // Break-glass CLI reset also succeeds for a salesperson whose assigned manager was later deactivated.
        $inactiveManager = $this->createStaff(StaffRole::Manager, '+919444400023', active: false);
        $seller->forceFill(['manager_id' => $inactiveManager->id])->save();
        $staleToken = $this->postJson('/api/v1/auth/login', [
            'mobile' => $seller->mobile,
            'password' => self::NEW_STRONG_PASSWORD,
        ])->assertOk()->json('data.token');

        $this->artisan('udo:reset-staff-password', ['--mobile' => $seller->mobile])
            ->expectsQuestion('New password (at least 12 characters with uppercase, lowercase, and a number)', self::STRONG_PASSWORD)
            ->expectsQuestion('Confirm new password', self::STRONG_PASSWORD)
            ->assertSuccessful();

        Auth::forgetGuards();
        $this->withToken($staleToken)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertSame(0, $seller->tokens()->count());
    }

    public function test_production_brute_force_throttling_and_disabled_account_rejection(): void
    {
        $this->enableProductionPasswordMode();

        $seller = $this->createStaff(StaffRole::Salesperson, '+919444400031');
        $token = $this->postJson('/api/v1/auth/login', [
            'mobile' => $seller->mobile,
            'password' => self::STRONG_PASSWORD,
        ])->assertOk()->json('data.token');

        // Deactivating an account immediately revokes active Bearer token and blocks login.
        $seller->update(['active' => false]);
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertSame(0, $seller->tokens()->count());

        $this->postJson('/api/v1/auth/login', [
            'mobile' => $seller->mobile,
            'password' => self::STRONG_PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors('mobile');

        // Verify cross-channel account brute-force throttling (5 attempts/min across normalized mobile formats).
        $this->flushHeaders();
        Auth::forgetGuards();
        $freshSeller = $this->createStaff(StaffRole::Salesperson, '+919444400032');
        $formats = ['9444400032', '+919444400032', '09444400032', '94444 00032', '+91-94444-00032'];
        foreach ($formats as $format) {
            $this->postJson('/api/v1/auth/login', ['mobile' => $format, 'password' => 'WrongPassword1!'])->assertUnprocessable();
        }
        $this->get('/login')->assertOk();
        $this->postJson('/login', [
            '_token' => session()->token(),
            'mobile' => $freshSeller->mobile,
            'password' => 'WrongPassword1!',
        ])->assertTooManyRequests();
    }
}
