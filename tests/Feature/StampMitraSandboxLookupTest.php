<?php

namespace Tests\Feature;

use App\Contracts\VahanLookupGateway;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\AutoStand;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\User;
use App\Services\QrTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StampMitraSandboxLookupTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api-b2b.stampmitra.in/v1/verify/rc';

    private const PLATE = 'SB00SA0001';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'udo.vahan.enabled' => true,
            'udo.vahan.driver' => 'stampmitra',
            'udo.vahan.stampmitra.api_key' => 'sk_test_synthetic',
            'udo.vahan.stampmitra.sandbox_registrations' => [self::PLATE],
        ]);
    }

    public function test_qr_lookup_returns_only_documented_available_fields_after_consent(): void
    {
        $seller = User::create(['name' => 'Synthetic Staff', 'mobile' => '+919876549921', 'role' => StaffRole::Salesperson, 'active' => true]);
        ConsentText::create(['version' => 'stampmitra-test', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Test consent', 'active' => true]);
        $issued = app(QrTokenService::class)->issueGeneral($seller);
        $url = '/p/q/'.$issued['token'];
        $this->get($url)->assertOk()->assertSee('StampMitra')->assertSee('Sandbox testing only');
        Http::fake([self::URL => Http::response($this->response())]);

        $this->postJson($url.'/vehicle-lookup', ['registration_number' => self::PLATE])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson($url.'/vehicle-lookup', [
            'registration_number' => 'sb00 sa 0001', 'vehicle_lookup_consent' => true,
        ])->assertOk()->assertExactJson(['data' => [
            'registration_number' => self::PLATE,
            'vahan_status' => 'sandbox_found',
            'vehicle' => ['brand' => 'Synthetic manufacturer', 'usage' => 'cargo'],
        ]]);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL
            && $request->hasHeader('Authorization', 'Bearer sk_test_synthetic')
            && $request->hasHeader('Idempotency-Key')
            && $request->data() === ['vehicleNumber' => self::PLATE]);
        $audit = AuditLog::where('action', 'vahan.lookup')->sole();
        $this->assertSame('stampmitra', $audit->after_json['provider']);
        $this->assertSame(['brand', 'usage'], $audit->after_json['populated_fields']);
        $this->assertStringNotContainsString('Synthetic Owner', json_encode($audit->after_json));

        app(QrTokenService::class)->revokeGeneral($seller);
        $this->postJson($url.'/vehicle-lookup', ['registration_number' => self::PLATE, 'vehicle_lookup_consent' => true])->assertStatus(410);
        Http::assertSentCount(1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_both_qr_paths_save_editable_vehicle_details_in_lead_management(bool $standSpecific): void
    {
        $seller = User::create(['name' => 'QR test seller', 'mobile' => '+919876549921', 'role' => StaffRole::Salesperson, 'active' => true]);
        ConsentText::create(['version' => 'stampmitra-intake', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Test consent', 'active' => true]);
        Sanctum::actingAs($seller);
        $standId = $visitId = null;
        if ($standSpecific) {
            $standId = AutoStand::create(['name' => 'Synthetic Stand', 'locality' => 'Test City', 'auto_count' => 1, 'active' => true])->id;
            $visitId = $this->postJson("/api/v1/stands/{$standId}/visits")->assertCreated()->json('data.id');
            $url = $this->postJson("/api/v1/visits/{$visitId}/qr")->assertCreated()->json('data.qr_url');
        } else {
            $url = $this->postJson('/api/v1/qr/general')->assertCreated()->json('data.qr_url');
        }

        config([
            'udo.plate_ocr_executable' => 'test-tesseract',
            'udo.vahan.global_rate_per_minute' => 1,
            'udo.vahan.stampmitra.sandbox_registrations' => [self::PLATE, 'TN99ZZ0001'],
        ]);
        $this->get($url)->assertOk()->assertSee('StampMitra')
            ->assertSee($standSpecific ? 'Synthetic Stand' : 'Select an Auto Stand (optional)');
        Http::fake([self::URL => $standSpecific ? Http::response('', 502) : Http::response($this->response())]);
        $this->postJson($url.'/vehicle-lookup', [
            'registration_number' => 'TN99ZZ0001', 'vehicle_lookup_consent' => true,
        ])->assertOk()->assertJsonPath('data.vahan_status', 'disabled');
        Http::assertNothingSent();

        if ($standSpecific) {
            $lookup = $this->postJson($url.'/vehicle-lookup', [
                'registration_number' => self::PLATE, 'vehicle_lookup_consent' => true,
            ])->assertOk()->assertJsonPath('data.vahan_status', 'unavailable');
        } else {
            Process::fake(fn () => Process::result(output: "SB 00 SA 0001\n"));
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII=');
            $lookup = $this->post($url.'/plate', [
                'photo' => UploadedFile::fake()->createWithContent('plate.png', $png),
                'vehicle_lookup_consent' => '1',
            ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.vahan_status', 'sandbox_found');
        }
        $lookup->assertJsonPath('data.registration_number', self::PLATE)
            ->assertJsonPath('data.vehicle', $standSpecific ? [] : ['brand' => 'Synthetic manufacturer', 'usage' => 'cargo']);
        Http::assertSentCount(1);

        $this->postJson($url.'/leads', [
            'name' => 'Synthetic QR driver',
            'wa_number' => '9876549922',
            'consent' => true,
            'submission_key' => (string) Str::uuid(),
            'driver_vehicle_details' => [
                'driver_age' => 41, 'registration_number' => 'sb 00 sa 0002', 'brand' => 'Edited synthetic brand',
                'fuel_type' => 'diesel', 'vehicle_age' => 7, 'usage' => 'passenger',
            ],
        ])->assertCreated();
        $lead = Lead::where('wa_number', '+919876549922')->sole();
        $this->assertSame($standSpecific ? 'qr' : 'general_qr', $lead->source);
        $this->assertSame($standId, $lead->stand_id);
        $this->assertSame($visitId, $lead->visit_id);
        $admin = User::create(['name' => 'QR test admin', 'mobile' => '+919876549923', 'role' => StaffRole::Admin, 'active' => true]);
        $this->actingAs($admin, 'web')->get(route('admin.leads.show', $lead))
            ->assertOk()->assertSee('Synthetic QR driver')->assertSee('SB00SA0002')
            ->assertSee('Edited synthetic brand')->assertSee('Diesel')->assertSee('Passenger');
    }

    #[TestWith([['sandbox' => false], 'unavailable'])]
    #[TestWith([['regNo' => 'SB00SA0002'], 'unavailable'])]
    #[TestWith([['found' => false], 'not_found'])]
    #[TestWith([['registrationStatus' => 'INVALID'], 'not_found'])]
    #[TestWith([['registrationStatus' => 'PENDING'], 'unavailable'])]
    public function test_unverified_responses_never_prefill(array $changes, string $status): void
    {
        Http::fake([self::URL => Http::response([...$this->response(), ...$changes])]);
        $result = app(VahanLookupGateway::class)->lookup(self::PLATE, 5);
        $this->assertSame($status, $result->status);
        $this->assertSame([], $result->vehicleFields);
    }

    #[TestWith([401, 'authentication_failed'])]
    #[TestWith([403, 'authentication_failed'])]
    #[TestWith([502, 'unavailable'])]
    #[TestWith([402, 'unavailable'])]
    public function test_provider_errors_fall_back_safely(int $code, string $status): void
    {
        Http::fake([self::URL => Http::response(['error' => ['code' => 'TEST']], $code)]);
        $result = app(VahanLookupGateway::class)->lookup(self::PLATE, 5);
        $this->assertSame($status, $result->status);
        $this->assertSame([], $result->vehicleFields);
        Http::assertSentCount(1);
    }

    public function test_provider_rate_limit_prevents_followup_requests_until_cooldown_expires(): void
    {
        Http::fake([self::URL => Http::response([], 429, ['Retry-After' => '60'])]);
        $gateway = app(VahanLookupGateway::class);
        $this->assertSame('rate_limited', $gateway->lookup(self::PLATE, 5)->status);
        $this->assertSame('rate_limited', $gateway->lookup(self::PLATE, 5)->status);
        Http::assertSentCount(1);
    }

    public function test_provider_bad_request_reports_invalid_registration(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['code' => 'BAD_REQUEST']], 400)]);
        $this->assertSame('invalid_plate', app(VahanLookupGateway::class)->lookup(self::PLATE, 5)->status);
        Http::assertSentCount(1);
    }

    public function test_sandbox_gateway_blocks_real_plate_inputs_live_credentials_and_production(): void
    {
        Http::fake();
        $gateway = app(VahanLookupGateway::class);
        $this->assertSame('invalid_plate', $gateway->lookup('bad', 5)->status);
        $this->assertSame('disabled', $gateway->lookup('TN99ZZ0001', 5)->status);
        config(['udo.vahan.stampmitra.api_key' => 'sk_live_synthetic']);
        $this->assertSame('authentication_failed', $gateway->lookup(self::PLATE, 5)->status);
        config(['udo.vahan.stampmitra.api_key' => 'sk_test_synthetic']);
        $this->app->instance('env', 'production');
        $this->assertSame('disabled', $gateway->lookup(self::PLATE, 5)->status);
        Http::assertNothingSent();
    }

    private function response(): array
    {
        return [
            'sandbox' => true,
            'regNo' => self::PLATE,
            'registrationStatus' => 'VALID',
            'rcStatus' => 'ACTIVE',
            'vehicleManufacturerName' => 'Synthetic manufacturer',
            'vehicleClass' => 'THREE WHEELER GOODS',
            'registrationDate' => '2019-05-14',
            'ownerName' => 'Synthetic Owner',
        ];
    }
}
