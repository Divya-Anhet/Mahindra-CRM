<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\StaffAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class StaffAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const MOBILE = '+919000000001';

    private const PASSWORD = 'phase-one-fixture';

    public function test_staff_can_sign_in_read_profile_and_revoke_a_bearer_token(): void
    {
        $user = $this->staff();
        $login = $this->postJson('/api/v1/auth/login', [
            'mobile' => self::MOBILE,
            'password' => self::PASSWORD,
        ])->assertOk()
            ->assertJsonPath('data.user.role', 'salesperson')
            ->assertJsonMissingPath('data.user.password')
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.expires_at', null);

        $token = $login->json('data.token');
        $this->assertStringContainsString('no-store', $login->headers->get('Cache-Control'));
        $storedToken = $user->tokens()->sole();
        $this->assertNotSame($token, $storedToken->token);
        $this->assertNull($storedToken->expires_at);

        $this->travel(30)->days();
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')
            ->assertOk()->assertJsonPath('data.id', $user->id);
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertFalse($user->tokens()->exists());

        Auth::forgetGuards();
        $this->get('/api/v1/me')->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_ten_digit_indian_mobile_normalizes_for_creation_login_throttling_and_cli(): void
    {
        $admin = $this->staff(StaffRole::Admin, '+919000000002');
        $this->actingAs($admin);

        $this->post('/admin/users', [
            'name' => 'Normalized Field Staff',
            'mobile' => '9876543210',
            'role' => 'salesperson',
            'active' => '1',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect('/admin/users');

        $created = User::where('mobile', '+919876543210')->firstOrFail();
        $this->assertSame('+919876543210', $created->mobile);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/users', [
                'name' => 'Duplicate Format',
                'mobile' => '09876543210',
                'role' => 'salesperson',
                'active' => true,
            ])->assertUnprocessable()->assertJsonValidationErrors('mobile');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/users', [
                'name' => 'Invalid Indian Prefix',
                'mobile' => '1234567890',
                'role' => 'salesperson',
                'active' => true,
            ])->assertUnprocessable()->assertJsonValidationErrors('mobile');

        $this->postJson('/api/v1/auth/login', [
            'mobile' => '98765 43210',
            'password' => self::PASSWORD,
        ])->assertOk()->assertJsonPath('data.user.mobile', '+919876543210');

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $input = $attempt % 2 === 0 ? '9876543210' : '+919876543210';
            $this->postJson('/api/v1/auth/login', ['mobile' => $input, 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson('/api/v1/auth/login', ['mobile' => '+919876543210', 'password' => 'wrong'])
            ->assertTooManyRequests();
    }

    public function test_production_authentication_stays_pending_and_existing_local_tokens_are_denied(): void
    {
        $user = $this->staff();
        $token = $user->createToken('fixture')->plainTextToken;
        app()->instance('env', 'production');

        $this->get('/login')->assertOk()->assertSee('Sign-in is pending configuration.');
        $this->postJson('/api/v1/auth/login', [
            'mobile' => self::MOBILE,
            'password' => self::PASSWORD,
        ])->assertStatus(503);
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_existing_mobile_sessions_are_extended_only_if_still_valid(): void
    {
        $seller = $this->staff();
        $admin = $this->staff(StaffRole::Admin, '+919000000002');
        $expiresAt = now()->addHour();
        $password = $seller->createToken(StaffAuthentication::MOBILE_PASSWORD_TOKEN, ['*'], $expiresAt);
        $otp = $seller->createToken(StaffAuthentication::MOBILE_OTP_TOKEN, ['*'], $expiresAt);
        $expired = $seller->createToken(StaffAuthentication::MOBILE_PASSWORD_TOKEN, ['*'], now()->subMinute());
        $other = $seller->createToken('unrelated', ['*'], $expiresAt);
        $adminToken = $admin->createToken(StaffAuthentication::MOBILE_PASSWORD_TOKEN, ['*'], $expiresAt);

        $migration = require database_path('migrations/2026_12_17_000100_keep_salesperson_mobile_sessions_signed_in.php');
        $migration->up();

        $this->assertNull($password->accessToken->fresh()->expires_at);
        $this->assertNull($otp->accessToken->fresh()->expires_at);
        $this->assertTrue($expired->accessToken->fresh()->expires_at->isPast());
        $this->assertNotNull($other->accessToken->fresh()->expires_at);
        $this->assertNotNull($adminToken->accessToken->fresh()->expires_at);

        $this->travel(30)->days();
        $this->withToken($password->plainTextToken)->getJson('/api/v1/me')->assertOk();
        Auth::forgetGuards();
        $this->withToken($expired->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_expired_tokens_and_inactive_staff_are_denied(): void
    {
        $user = $this->staff();
        $expired = $user->createToken('expired', ['*'], now()->subMinute())->plainTextToken;
        $this->withToken($expired)->getJson('/api/v1/me')->assertUnauthorized();

        $valid = $user->createToken('valid', ['*'], now()->addMinute())->plainTextToken;
        $user->update(['active' => false]);
        $this->withToken($valid)->getJson('/api/v1/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', [
            'mobile' => self::MOBILE,
            'password' => self::PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors('mobile');
    }

    public function test_sign_in_is_throttled_by_account_across_api_and_web(): void
    {
        $this->staff();
        $credentials = ['mobile' => self::MOBILE, 'password' => 'wrong'];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', $credentials)->assertUnprocessable();
        }

        $this->postJson('/login', $credentials)->assertTooManyRequests();
    }

    public function test_browser_sign_in_regenerates_the_session_and_sign_out_removes_access(): void
    {
        $admin = $this->staff(StaffRole::Admin);

        $this->postJson('/api/v1/auth/login', ['mobile' => self::MOBILE, 'password' => self::PASSWORD])
            ->assertForbidden()
            ->assertJson(['message' => StaffAuthentication::INVALID_CREDENTIALS_MESSAGE]);
        $this->assertFalse($admin->tokens()->exists());

        foreach ([StaffAuthentication::MOBILE_PASSWORD_TOKEN, StaffAuthentication::MOBILE_OTP_TOKEN] as $name) {
            $oldToken = $admin->createToken($name)->plainTextToken;
            $this->withToken($oldToken)->getJson('/api/v1/me')->assertUnauthorized();
            Auth::forgetGuards();
        }
        $this->assertFalse($admin->tokens()->exists());
        $this->flushHeaders();

        $this->get('/admin/users')->assertRedirect('/login');
        $this->get('/login')->assertOk()
            ->assertSee('<h1 id="login-heading">Sign-in</h1>', false)
            ->assertSee('Sign in with your mobile number and password.')
            ->assertSee('Mobile number')
            ->assertDontSee('Staff sign-in');

        $guestSessionId = session()->getId();
        $this->post('/login', [
            'mobile' => self::MOBILE,
            'password' => self::PASSWORD,
        ])->assertRedirect('/admin/users');
        $this->assertAuthenticated('web');
        $this->assertNotSame($guestSessionId, session()->getId());
        $authenticatedSession = session()->getId();
        $this->get('/admin/users')
            ->assertOk()
            ->assertSee('<h1>Users</h1>', false)
            ->assertSee('<span class="workspace-label">Admin</span>', false)
            ->assertDontSee('Staff users');
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest('web');
        $this->assertNotSame($authenticatedSession, session()->getId());
        $this->get('/admin/users')->assertRedirect('/login');
    }

    public function test_admin_dashboard_displays_its_title(): void
    {
        $this->actingAs($this->staff(StaffRole::Admin), 'web')->get('/')
            ->assertOk()->assertSee('<h1>Admin Dashboard</h1>', false);
    }

    public function test_salesperson_uses_mobile_sign_in_and_cannot_open_the_web_dashboard(): void
    {
        $salesperson = $this->staff();
        $credentials = ['mobile' => self::MOBILE, 'password' => self::PASSWORD];

        $this->from('/login')->post('/login', $credentials)
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['mobile' => 'Invalid mobile number or password.']);
        $this->get('/login')->assertOk()
            ->assertSee('Invalid mobile number or password.')
            ->assertDontSee('Sign-in unsuccessful.')
            ->assertDontSee('Review the highlighted fields.')
            ->assertDontSee('Salespeople sign in through the mobile app.');

        $this->from('/login')->post('/login', [...$credentials, 'password' => 'wrong-password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['mobile' => 'Invalid mobile number or password.']);
        $this->assertGuest('web');

        $this->actingAs($salesperson, 'web')->get('/')
            ->assertRedirect('/login');
        $this->assertGuest('web');

        $this->postJson('/api/v1/auth/login', $credentials)
            ->assertOk()
            ->assertJsonPath('data.user.role', 'salesperson');
    }

    public function test_local_bootstrap_creates_one_administrator_with_no_seeded_password(): void
    {
        $password = '01234567';

        $this->artisan('udo:bootstrap-admin', ['--name' => 'Local Admin', '--mobile' => '9000000001'])
            ->expectsQuestion('Local password (8 digits or at least 12 characters)', $password)
            ->assertSuccessful();
        $this->artisan('udo:bootstrap-admin')->assertFailed();

        $user = User::where('mobile', self::MOBILE)->firstOrFail();
        $this->assertSame(StaffRole::Admin, $user->role);
        $this->assertNotSame($password, $user->password);
        $audit = AuditLog::where('record_type', 'users')->where('record_id', $user->id)->firstOrFail();
        $this->assertNull($audit->ip);
        $this->post('/login', ['mobile' => self::MOBILE, 'password' => $password])->assertRedirect('/');
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_requests_correlate_with_request_id_and_structured_logs_redact_secrets(): void
    {
        $logPath = storage_path('logs/test-structured-'.uniqid('', true).'.log');
        config([
            'logging.default' => 'single',
            'logging.channels.single.path' => $logPath,
            'logging.channels.single.level' => 'debug',
        ]);
        Log::forgetChannel('single');

        $user = $this->staff();
        $requestId = 'req-phase1-correlation-01';

        $login = $this->withHeader('X-Request-Id', $requestId)
            ->postJson('/api/v1/auth/login', [
                'mobile' => self::MOBILE,
                'password' => self::PASSWORD,
            ])->assertOk();

        $this->assertSame($requestId, $login->headers->get('X-Request-Id'));
        $token = $login->json('data.token');

        $invalidHeaderResponse = $this->withHeader('X-Request-Id', 'bad id!')
            ->withToken($token)
            ->getJson('/api/v1/me')
            ->assertOk();
        $generatedId = $invalidHeaderResponse->headers->get('X-Request-Id');
        $this->assertNotSame('bad id!', $generatedId);
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9._-]{8,64}\z/', (string) $generatedId);

        $this->withHeader('X-Request-Id', $requestId)
            ->postJson('/api/v1/auth/login', [
                'mobile' => self::MOBILE,
                'password' => 'wrong-secret-value',
            ])->assertUnprocessable();

        Log::info('redaction.probe', [
            'password' => self::PASSWORD,
            'token' => $token,
            'mobile' => self::MOBILE,
            'header' => 'Bearer '.$token,
        ]);

        try {
            $this->assertFileExists($logPath);
            $raw = (string) file_get_contents($logPath);
            $lines = array_values(array_filter(explode("\n", trim($raw))));
            $this->assertNotEmpty($lines);

            $decoded = array_map(fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines);
            $this->assertTrue(collect($decoded)->contains(
                fn (array $entry): bool => ($entry['context']['request_id'] ?? $entry['extra']['request_id'] ?? null) === $requestId
            ));

            $this->assertStringNotContainsString(self::PASSWORD, $raw);
            $this->assertStringNotContainsString('wrong-secret-value', $raw);
            $this->assertStringNotContainsString($token, $raw);
            $this->assertStringNotContainsString(self::MOBILE, $raw);
        } finally {
            Log::forgetChannel('single');
            @unlink($logPath);
        }
    }

    private function staff(StaffRole $role = StaffRole::Salesperson, string $mobile = self::MOBILE): User
    {
        return User::create([
            'name' => 'Test Staff',
            'mobile' => $mobile,
            'role' => $role,
            'password' => self::PASSWORD,
            'active' => true,
        ]);
    }
}
