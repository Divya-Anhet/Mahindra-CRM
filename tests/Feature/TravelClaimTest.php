<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\Attendance;
use App\Models\Showroom;
use App\Models\TravelClaim;
use App\Models\User;
use App\Models\WorkActivity;
use App\Services\FieldWork;
use App\Services\TargetRules;
use App\Services\TravelClaims;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TravelClaimTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private User $admin;

    private User $manager;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(TravelClaims::DISK);
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));
        $this->admin = $this->staff();
        $this->manager = $this->staff(StaffRole::Manager, '+919000000004');
        $this->seller = $this->staff(StaffRole::Salesperson, '+919000000002');
        $this->seller->update(['manager_id' => $this->manager->id]);
    }

    public function test_only_the_eligible_trip_is_accepted_at_the_rate_from_the_trip_date(): void
    {
        $trip = $this->activity('test_drive', 10);
        $this->assertSame('Travel claims were not open on this date.', app(TravelClaims::class)->blocker($trip));
        $this->rules(['claim_rate_per_km' => '4.00', 'claim_proof' => ['odometer_photo']]);
        $this->rules(['claim_rate_per_km' => '9.00', 'claim_proof' => ['odometer_photo']], '2027-01');
        $ineligible = $this->activity('other', 10);

        $this->travelTo(CarbonImmutable::parse('2027-01-03 12:00', 'Asia/Kolkata'));
        $this->authenticate($this->seller);
        $url = "/api/v1/work-activities/{$trip->id}/claim";
        $this->postJson("/api/v1/work-activities/{$ineligible->id}/claim", ['vehicle_type' => 'Car'])->assertUnprocessable()
            ->assertJsonPath('errors.activity.0', 'Other trips are not eligible for a travel claim.');
        $this->postJson($url, ['vehicle_type' => 'Truck'])->assertUnprocessable()->assertJsonValidationErrors('vehicle_type');
        $this->postJson($url, ['vehicle_type' => 'car'])->assertUnprocessable()->assertJsonValidationErrors('odometer_photo');
        $proof = ['vehicle_type' => 'car', 'odometer_photo' => UploadedFile::fake()->image('odometer.jpg')];
        $this->post($url, $proof, ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.rate_per_km', '4.00')->assertJsonPath('data.amount', '40.00')->assertJsonPath('data.vehicle_type', 'Car');
        $this->post($url, $proof, ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertCount(1, Storage::disk(TravelClaims::DISK)->allFiles());

        $claim = TravelClaim::sole();
        $page = "/admin/travel-claims/{$claim->id}";
        $this->actingAs($this->admin, 'web')->patch($page, ['decision' => 'accept', 'reason' => 'Approved'])->assertForbidden();
        $this->actingAs($this->manager, 'web')->get('/admin/travel-claims')->assertOk()->assertSee('₹40.00');
        $this->get("$page/proofs/odometer_photo")->assertOk();
        $this->patch($page, ['decision' => 'reject'])->assertSessionHasErrors('reason');
        $this->patch($page, ['decision' => 'accept'])->assertSessionHasErrors('reason');
        $this->patch($page, ['decision' => 'accept', 'reason' => '   '])->assertSessionHasErrors('reason');
        $this->patch($page, ['decision' => 'reject', 'reason' => 'Photo is unclear'])->assertSessionHasNoErrors();
        $this->patch($page, ['decision' => 'accept', 'reason' => 'Late accept'])->assertConflict();

        $this->authenticate($this->seller);
        // Historical activity exposes the December trip-date policy even in January when the rate changed to 9.00.
        $this->getJson('/api/v1/work-activities')->assertOk()
            ->assertJsonPath('data.1.claim.decision_reason', 'Photo is unclear')
            ->assertJsonPath('data.1.can_claim', true)
            ->assertJsonPath('data.1.claim_policy.rate_per_km', '4.00')
            ->assertJsonPath('data.1.claim_policy.vehicle_types', ['Car', 'Two-wheeler'])
            ->assertJsonPath('data.1.claim_policy.required_proof', ['odometer_photo']);
        $this->post($url, $proof, ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->actingAs($this->manager, 'web')->patch($page, ['decision' => 'accept', 'reason' => 'Clear odometer photo verified'])->assertSessionHasNoErrors();
        $this->assertSame('accepted', $claim->refresh()->status);
        $this->assertSame('Clear odometer photo verified', $claim->decision_reason);
    }

    public function test_proof_storage_failure_blocks_claim_and_preserves_existing_proof_on_failed_resubmission(): void
    {
        $this->rules(['claim_rate_per_km' => '5.00', 'claim_proof' => ['odometer_photo']]);
        $trip = $this->activity('test_drive', 10);
        $validClaim = app(TravelClaims::class)->submit($trip, $this->seller, 'Car', [
            'odometer_photo' => UploadedFile::fake()->image('original.jpg'),
        ]);
        $originalPath = $validClaim->proofs['odometer_photo'];
        $this->assertTrue(Storage::disk(TravelClaims::DISK)->exists($originalPath));
        app(TravelClaims::class)->decide($validClaim, $this->manager, false, 'Retake photo');

        // Simulate filesystem write failure on resubmission: existing claim & original proof must remain intact.
        $failingDisk = \Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('putFileAs')->once()->andReturn(false);
        $failingDisk->shouldReceive('delete')->zeroOrMoreTimes();
        Storage::shouldReceive('disk')->with(TravelClaims::DISK)->andReturn($failingDisk);

        $this->authenticate($this->seller);
        $this->post("/api/v1/work-activities/{$trip->id}/claim", [
            'vehicle_type' => 'Car',
            'odometer_photo' => UploadedFile::fake()->image('retry.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('odometer_photo');

        $this->assertSame('rejected', $validClaim->refresh()->status);
        $this->assertSame($originalPath, $validClaim->proofs['odometer_photo']);
    }

    public function test_the_claim_limit_caps_the_amount_for_the_period(): void
    {
        $this->rules(['claim_rate_per_km' => '5.00', 'claim_limit' => '70.00', 'claim_limit_period' => 'day']);
        $claims = app(TravelClaims::class);
        $this->assertSame('50.00', $claims->submit($this->activity('test_drive', 10), $this->seller, 'Car', [])->amount);
        $second = $claims->submit($this->activity('test_drive', 10), $this->seller, 'Car', []);
        $this->assertSame(['20.00', '50.00'], [$second->amount, $second->calculated_amount]);
        $this->authenticate($this->seller);
        $this->postJson('/api/v1/work-activities/'.$this->activity('test_drive', 10)->id.'/claim', ['vehicle_type' => 'Car'])
            ->assertUnprocessable()->assertJsonPath('errors.activity.0', 'The travel claim limit for this period has been reached.');
    }

    public function test_estimated_kilometres_join_recorded_locations_in_order(): void
    {
        $this->rules(['claim_rate_per_km' => '5.00', 'km_method' => 'estimated']);
        $first = $this->activity('field_work', null, '2026-12-24 08:00', 11.00);
        $this->assertNull(app(FieldWork::class)->kilometres($first));
        $showroom = Showroom::create(['name' => 'Fixture', 'address' => 'Test', 'lat' => 11.10, 'lng' => 77.0, 'active' => true]);
        Attendance::create(['salesperson_id' => $this->seller->id, 'showroom_id' => $showroom->id, 'work_date' => '2026-12-24',
            'marked_at' => CarbonImmutable::parse('2026-12-24 09:00', 'Asia/Kolkata')->utc(), 'lat' => 11.10, 'lng' => 77.0, 'distance_metres' => 0]);
        $second = $this->activity('test_drive', null, '2026-12-24 10:00', 11.20);
        $third = $this->activity('test_drive', null, '2026-12-24 11:00', 11.25);
        $unlocated = $this->activity('test_drive', 99, '2026-12-24 11:30');

        $service = app(FieldWork::class);
        $this->assertEqualsWithDelta(11.12, $service->kilometres($second), 0.01);
        $this->assertEqualsWithDelta(5.56, $service->kilometres($third), 0.01);
        $this->assertNull($service->kilometres($unlocated));
        $this->assertSame('There is no earlier recorded location that day to measure from.', app(TravelClaims::class)->blocker($unlocated));
        // Daily accumulated estimated kilometres sums chronological straight-line segments (08:00 -> 09:00 -> 10:00 -> 11:00 = 27.80 km).
        $this->assertEqualsWithDelta(27.80, $service->dailyKilometres($this->seller->id, CarbonImmutable::parse('2026-12-24', 'Asia/Kolkata')), 0.05);
        $this->actingAs($this->admin, 'web')->get('/admin/field-work?date=2026-12-24')->assertOk()->assertSee('27.80 km');
    }

    public function test_an_admin_decides_when_the_salesperson_has_no_manager_and_others_cannot_see_claims(): void
    {
        $this->rules(['claim_rate_per_km' => '5.00']);
        $claim = app(TravelClaims::class)->submit($this->activity('test_drive', 10), $this->seller, 'Car', []);
        $stranger = $this->staff(StaffRole::Manager, '+919000000005');
        $this->actingAs($stranger, 'web')->patch("/admin/travel-claims/{$claim->id}", ['decision' => 'accept', 'reason' => 'Unauthorized'])->assertNotFound();
        $this->get("/admin/travel-claims/{$claim->id}/proofs/receipt")->assertNotFound();
        $this->seller->update(['manager_id' => null]);
        $this->actingAs($this->admin, 'web')->patch("/admin/travel-claims/{$claim->id}", ['decision' => 'accept', 'reason' => 'Admin fallback approval'])->assertSessionHasNoErrors();
        $this->assertSame($this->admin->id, $claim->refresh()->decided_by);
        $this->assertSame('Admin fallback approval', $claim->decision_reason);
    }

    private function rules(array $values, string $month = '2026-12'): void
    {
        $start = CarbonImmutable::parse($month.'-01', 'Asia/Kolkata');
        $payload = $values + [
            'km_method' => 'entered', 'claim_work_types' => ['field_work', 'test_drive'], 'claim_vehicle_types' => ['Car', 'Two-wheeler'], 'claim_approver' => 'manager',
        ];
        if ($start->lt(app(TargetRules::class)->earliestStart(TargetRuleGroup::Travel))) {
            $now = CarbonImmutable::now('Asia/Kolkata');
            $this->travelTo($start->subDay());
            app(TargetRules::class)->save(TargetRuleGroup::Travel, $payload, $start, null, $this->admin);
            $this->travelTo($now);

            return;
        }
        app(TargetRules::class)->save(TargetRuleGroup::Travel, $payload, $start, null, $this->admin);
    }

    private function activity(string $type, ?float $km, string $at = '2026-12-24 10:00', ?float $lat = null): WorkActivity
    {
        return WorkActivity::create(['salesperson_id' => $this->seller->id, 'type' => $type, 'transport' => 'Car', 'km_entered' => $km,
            'happened_at' => CarbonImmutable::parse($at, 'Asia/Kolkata')->utc(), 'lat' => $lat, 'lng' => $lat === null ? null : 77.0,
            'submission_key' => (string) Str::uuid()]);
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
