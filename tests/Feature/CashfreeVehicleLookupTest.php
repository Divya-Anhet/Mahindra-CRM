<?php

namespace Tests\Feature;

use App\Contracts\VahanLookupGateway;
use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\ConsentText;
use App\Models\User;
use App\Services\QrTokenService;
use App\Services\Vahan\CashfreeVahanLookupGateway;
use App\Services\Vahan\VahanLookupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CashfreeVehicleLookupTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://sandbox.cashfree.com/verification/vehicle-rc';

    private const PLATE = 'TN99ZZ0001';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'udo.vahan.enabled' => true,
            'udo.vahan.driver' => 'cashfree',
            'udo.vahan.cashfree.environment' => 'sandbox',
            'udo.vahan.cashfree.client_id' => 'synthetic-client',
            'udo.vahan.cashfree.client_secret' => 'synthetic-secret',
            'udo.vahan.cashfree.sandbox_registrations' => [self::PLATE],
            'udo.vahan.cashfree.live_authorized' => false,
        ]);
    }

    public function test_authorized_qr_lookup_prefills_only_vehicle_fields_and_audits_consent(): void
    {
        $this->travelTo(now('Asia/Kolkata')->setDate(2026, 12, 18));
        $seller = $this->seller();
        ConsentText::create(['version' => 'test-rc', 'purpose' => 'Enquiry', 'controller_name' => 'CAI', 'body' => 'Test consent.', 'active' => true]);
        $issued = app(QrTokenService::class)->issueGeneral($seller);
        $url = '/p/q/'.$issued['token'];
        $this->get($url)->assertOk()->assertSee('Sandbox testing only')->assertSee('Look up vehicle details');
        Http::fake([self::URL => function () {
            $this->assertTrue(AuditLog::where('action', 'vahan.lookup_requested')->exists());

            return Http::response($this->vehicle());
        }]);

        $this->postJson($url.'/vehicle-lookup', ['registration_number' => self::PLATE])
            ->assertUnprocessable()->assertJsonValidationErrors('vehicle_lookup_consent');
        Http::assertNothingSent();

        $input = ['registration_number' => 'tn99 zz 0001', 'vehicle_lookup_consent' => true];
        $this->postJson($url.'/vehicle-lookup', $input)->assertOk()->assertExactJson(['data' => [
            'registration_number' => self::PLATE, 'vahan_status' => 'sandbox_found',
            'vehicle' => ['brand' => 'Synthetic Manufacturer', 'fuel_type' => 'petrol_cng', 'usage' => 'passenger', 'vehicle_age' => 4],
        ]]);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL && $request->method() === 'POST'
            && $request->hasHeader('x-client-id', 'synthetic-client') && $request->hasHeader('x-client-secret', 'synthetic-secret')
            && $request['vehicle_number'] === self::PLATE && strlen($request['verification_id']) === 36
            && count($request->data()) === 2);
        $audit = AuditLog::where('action', 'vahan.lookup')->sole();
        $this->assertTrue($audit->after_json['lookup_consent']);
        $this->assertSame('sandbox_found', $audit->after_json['status']);
        foreach ([self::PLATE, 'Synthetic Owner', 'synthetic-secret'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($audit->after_json));
        }

        app(QrTokenService::class)->revokeGeneral($seller);
        $this->postJson($url.'/vehicle-lookup', $input)->assertStatus(410);
        Http::assertSentCount(1);
    }

    public function test_ocr_never_calls_provider_without_explicit_permission_and_preserves_manual_fallback(): void
    {
        $url = '/p/q/'.app(QrTokenService::class)->issueGeneral($this->seller())['token'].'/plate';
        config(['udo.plate_ocr_executable' => 'test-tesseract']);
        Process::fake(fn () => Process::result(output: "TN 99 ZZ 0001\n"));
        Http::fake([self::URL => Http::response($this->vehicle())]);
        $file = fn () => UploadedFile::fake()->createWithContent('plate.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII='
        ));
        $this->post($url, ['photo' => $file()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.registration_number', self::PLATE)
            ->assertJsonPath('data.vahan_status', 'consent_required')->assertJsonPath('data.vehicle', []);
        Http::assertNothingSent();
        $this->post($url, ['photo' => $file(), 'vehicle_lookup_consent' => '1'], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.vahan_status', 'sandbox_found')->assertJsonPath('data.vehicle.brand', 'Synthetic Manufacturer');
        Http::assertSentCount(1);
    }

    #[TestWith(['INVALID', 'not_found'])]
    #[TestWith(['PENDING', 'unavailable'])]
    public function test_unsuccessful_provider_status_never_returns_prefill(string $status, string $expected): void
    {
        Http::fake([self::URL => Http::response([...$this->vehicle(), 'status' => $status])]);
        $result = app(VahanLookupGateway::class)->lookup(self::PLATE, 5);
        $this->assertSame($expected, $result->status);
        $this->assertSame([], $result->vehicleFields);
    }

    #[TestWith([401, 'authentication_failed'])]
    #[TestWith([403, 'authentication_failed'])]
    #[TestWith([400, 'unavailable'])]
    #[TestWith([302, 'unavailable'])]
    public function test_provider_rejections_return_safe_results(int $httpStatus, string $expected): void
    {
        Http::fake([self::URL => Http::response(['message' => 'Sensitive provider response'], $httpStatus)]);
        $result = app(VahanLookupGateway::class)->lookup(self::PLATE, 5);
        $this->assertSame($expected, $result->status);
        $this->assertSame([], $result->vehicleFields);
        Http::assertSentCount(1);
    }

    public function test_temporary_provider_outage_is_reconciled_with_same_reference_and_no_duplicate_post(): void
    {
        $reference = null;
        Http::fake(function (Request $request) use (&$reference) {
            if ($request->method() === 'POST') {
                $reference = $request['verification_id'];

                return Http::response(['message' => 'Source unavailable'], 502);
            }
            $this->assertSame(self::URL.'?verification_id='.$reference, $request->url());

            return Http::response([...$this->vehicle(), 'verification_id' => $reference]);
        });
        $this->assertSame('sandbox_found', app(VahanLookupGateway::class)->lookup(self::PLATE, 5)->status);
        Http::assertSentCount(2);
    }

    public function test_connection_failures_do_not_replay_post(): void
    {
        Http::fakeSequence(self::URL.'*')->pushFailedConnection()->pushFailedConnection();
        $this->assertSame('unavailable', app(VahanLookupGateway::class)->lookup(self::PLATE, 5)->status);
    }

    public function test_provider_rate_limit_blocks_additional_calls_during_cooldown(): void
    {
        Http::fake([self::URL => Http::response([], 429, ['Retry-After' => '120'])]);
        $gateway = new CashfreeVahanLookupGateway;
        $this->assertSame('rate_limited', $gateway->lookup(self::PLATE, 5)->status);
        $this->assertSame('rate_limited', $gateway->lookup(self::PLATE, 5)->status);
        Http::assertSentCount(1);
    }

    public function test_mismatched_registration_cannot_prefill_fields(): void
    {
        Http::fake([self::URL => Http::response([...$this->vehicle(), 'reg_no' => 'TN99ZZ0002'])]);
        $result = app(VahanLookupGateway::class)->lookup(self::PLATE, 5);
        $this->assertSame('unavailable', $result->status);
        $this->assertSame([], $result->vehicleFields);
    }

    public function test_ambiguous_vehicle_attributes_are_left_for_manual_entry(): void
    {
        Http::fake([self::URL => Http::response([
            ...$this->vehicle(), 'type' => 'THREE WHEELER', 'class' => 'PASSENGER AND GOODS',
            'vehicle_manufacturing_month_year' => '2099-01',
        ])]);
        $result = app(VahanLookupGateway::class)->lookup(self::PLATE, 5);
        $this->assertSame('sandbox_found', $result->status);
        $this->assertSame(['brand' => 'Synthetic Manufacturer'], $result->vehicleFields);
    }

    public function test_sandbox_is_blocked_in_production_environment(): void
    {
        $this->app->instance('env', 'production');
        Http::fake();
        $this->assertSame('disabled', app(VahanLookupGateway::class)->lookup(self::PLATE, 5)->status);
        Http::assertNothingSent();
    }

    public function test_global_quota_limited_without_releasing_a_customer_record(): void
    {
        config(['udo.vahan.global_rate_per_minute' => 1]);
        $qr = app(QrTokenService::class)->issueGeneral($this->seller())['qr_code'];
        $lookup = app(VahanLookupService::class);
        Http::fake([self::URL => Http::response($this->vehicle())]);
        $this->assertSame('sandbox_found', $lookup->lookupForQr(self::PLATE, $qr, '192.0.2.1', true)->status);
        $this->assertSame('rate_limited', $lookup->lookupForQr(self::PLATE, $qr, '192.0.2.2', true)->status);
        Http::assertSentCount(1);
        RateLimiter::clear('vahan-lookup:global');
    }

    public function test_lookup_rejects_invalid_unapproved_and_unconfigured_registrations_without_network_access(): void
    {
        $gateway = app(VahanLookupGateway::class);
        Http::fake();
        $this->assertSame('invalid_plate', $gateway->lookup('garbage', 5)->status);
        $this->assertSame('disabled', $gateway->lookup('TN99ZZ0002', 5)->status);
        config(['udo.vahan.cashfree.client_secret' => null]);
        $this->assertSame('authentication_failed', $gateway->lookup(self::PLATE, 5)->status);
        config(['udo.vahan.cashfree.environment' => 'production']);
        $this->assertSame('disabled', $gateway->lookup(self::PLATE, 5)->status);
        Http::assertNothingSent();
    }

    private function seller(): User
    {
        return User::create(['name' => 'Synthetic Sales', 'mobile' => '+919876549921', 'role' => StaffRole::Salesperson, 'active' => true]);
    }

    private function vehicle(): array
    {
        // Synthetic fixture shaped by Cashfree's published RC schema. No real identity or vehicle record.
        return [
            'status' => 'SUCCESS',
            'reg_no' => self::PLATE,
            'vehicle_manufacturer_name' => 'Synthetic Manufacturer',
            'type' => 'PETROL/CNG',
            'class' => 'THREE WHEELER (PASSENGER)',
            'vehicle_manufacturing_month_year' => '11/2022',
            'owner' => 'Synthetic Owner',
            'present_address' => 'Synthetic Address',
            'chassis' => 'SYNTHETIC-CHASSIS',
        ];
    }
}
