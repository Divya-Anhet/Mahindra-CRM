<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Enums\StaffRole;
use App\Enums\TargetRuleGroup;
use App\Models\AutoStand;
use App\Models\Customer;
use App\Models\CustomerImport;
use App\Models\CustomerImportRow;
use App\Models\CustomerVisit;
use App\Models\Lead;
use App\Models\User;
use App\Services\CustomerAllocations;
use App\Services\LeadDataRights;
use App\Services\TargetRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));
    }

    public function test_import_links_leads_and_holds_every_row_for_review_before_saving(): void
    {
        $admin = $this->staff();
        $seller = $this->staff(StaffRole::Salesperson, '+919000000002');
        $market = AutoStand::create(['name' => 'Market Stand', 'locality' => 'Market', 'auto_count' => 5, 'active' => true]);
        $lead = $this->lead($seller, '+919876500001', 'Known Driver');
        $csv = "\xEF\xBB\xBFCustomer Name,Mobile Number,Address,Auto Stand\n"
            ."Different Spelling,98765 00001,Old Street,market  stand\n"
            ."New Driver,09876500002,New Street,Unknown Stand\n"
            ."Repeat Driver,+919876500002,,\n"
            ."Bad Number,12345,,\n"
            ."Excel Number,9.88E+09,,\n";

        $this->actingAs($admin, 'web')->post('/admin/customer-imports', ['file' => UploadedFile::fake()->createWithContent('customers.csv', $csv)])
            ->assertSessionHasNoErrors()->assertRedirect();
        $import = CustomerImport::sole();
        $this->assertSame(1, Customer::count(), 'Only the customer created with the lead exists before the review is saved.');
        $this->assertSame(['linked', 'new', 'duplicate', 'invalid', 'invalid'], $import->rows()->orderBy('row_number')->pluck('state')->all());
        $this->get("/admin/customer-imports/{$import->id}")->assertOk()
            ->assertSee('Unknown Stand')->assertSee('Same mobile number as row 3.')->assertSee('Excel shortened this mobile number');

        $this->patch("/admin/customer-imports/{$import->id}", ['stand_matches' => [hash('sha256', 'Unknown Stand') => $market->id]])
            ->assertRedirect('/admin/customers');
        $this->assertSame(2, Customer::count());
        $this->assertSame(1, Lead::count());
        $linked = Customer::where('mobile', '+919876500001')->sole();
        $this->assertSame($lead->id, $linked->lead_id);
        $this->assertSame('Known Driver', $linked->name);
        $this->assertSame('Old Street', $linked->address);
        $this->assertSame($market->id, $linked->stand_id);
        $this->assertSame($market->id, Customer::where('mobile', '+919876500002')->sole()->stand_id);
        $this->assertEquals(['created' => 1, 'linked' => 1, 'existing' => 0, 'skipped' => 3], $import->fresh()->summary);
        $this->assertSame(0, CustomerImportRow::count());
        $this->patch("/admin/customer-imports/{$import->id}")->assertConflict();
    }

    public function test_import_rejects_missing_columns_and_can_be_discarded(): void
    {
        $this->actingAs($this->staff(), 'web');
        $upload = fn (string $csv) => $this->post('/admin/customer-imports', ['file' => UploadedFile::fake()->createWithContent('customers.csv', $csv)]);
        $upload("Person,Number\nA,9876500001\n")->assertSessionHasErrors('file');
        $this->assertSame(0, CustomerImport::count());

        $upload("name;mobile\nA Driver;9876500001\n")->assertSessionHasNoErrors();
        $this->delete('/admin/customer-imports/'.CustomerImport::sole()->id)->assertRedirect('/admin/customer-imports');
        $this->assertSame(0, Customer::count());
        $this->assertSame(0, CustomerImportRow::count());
    }

    public function test_a_later_enquiry_links_to_an_imported_customer_without_moving_it(): void
    {
        $admin = $this->staff();
        $holder = $this->staff(StaffRole::Salesperson, '+919000000002');
        $other = $this->staff(StaffRole::Salesperson, '+919000000003');
        $customer = $this->customer('+919876500001');
        $this->allocate([$customer], $holder, $admin);

        $lead = $this->lead($other, '+919876500001');
        $customer->refresh();
        $this->assertSame($lead->id, $customer->lead_id);
        $this->assertSame($holder->id, $customer->salesperson_id);
        $this->assertSame(1, Customer::count());
    }

    public function test_a_blocking_limit_refuses_one_over_while_new_enquiries_still_save(): void
    {
        $admin = $this->staff();
        $seller = $this->staff(StaffRole::Salesperson, '+919000000002');
        $this->rule(TargetRuleGroup::Allocation, ['monthly_allocation_limit' => 2, 'allocation_limit_action' => 'block'], $admin);
        $customers = collect(range(1, 4))->map(fn (int $n) => $this->customer('+91987650000'.$n));

        $this->actingAs($admin, 'web');
        $form = ['to_salesperson_id' => $seller->id, 'allocated_for' => '2026-12-24'];
        $this->post('/admin/customers/allocate', $form + ['customer_ids' => $customers->take(3)->pluck('id')->all()])->assertSessionHasErrors('customer_ids');
        $this->assertSame(0, Customer::whereNotNull('salesperson_id')->count());
        $this->post('/admin/customers/allocate', $form + ['next_count' => 2])->assertSessionHasNoErrors();
        $this->assertSame(2, Customer::where('salesperson_id', $seller->id)->count());
        $this->post('/admin/customers/allocate', $form + ['next_count' => 1])->assertSessionHasErrors('customer_ids');
        // The next month has its own limit.
        $this->post('/admin/customers/allocate', ['allocated_for' => '2027-01-01', 'next_count' => 1] + $form)->assertSessionHasNoErrors();

        $this->lead($seller, '+919876599999');
        $this->assertSame($seller->id, Customer::where('mobile', '+919876599999')->sole()->salesperson_id);
        $this->assertSame(2, app(CustomerAllocations::class)->monthTotal($seller->id, CarbonImmutable::today('Asia/Kolkata')));
    }

    public function test_the_limit_can_warn_and_can_count_own_enquiries(): void
    {
        $admin = $this->staff();
        $seller = $this->staff(StaffRole::Salesperson, '+919000000002');
        $this->rule(TargetRuleGroup::Allocation, ['monthly_allocation_limit' => 1, 'allocation_counts_own_enquiries' => true], $admin);
        $this->lead($seller, '+919876599999');

        $result = $this->allocate([$this->customer('+919876500001')], $seller, $admin);
        $this->assertSame(2, $result['total']);
        $this->assertStringContainsString('The limit is 1', $result['warning']);
    }

    public function test_moving_a_customer_keeps_earlier_visits_and_past_months_with_the_first_salesperson(): void
    {
        $admin = $this->staff();
        $this->rule(TargetRuleGroup::Distances, ['visit_gps_enabled' => true], $admin);
        $first = $this->staff(StaffRole::Salesperson, '+919000000002');
        $second = $this->staff(StaffRole::Salesperson, '+919000000003');
        $lead = $this->lead($first, '+919876500001');
        $customer = $lead->customer;
        $this->allocate([$customer], $first, $admin);

        $url = "/api/v1/customers/{$customer->id}/visits";
        $visit = ['submission_key' => (string) Str::uuid(), 'lat' => 11.01, 'lng' => 76.95, 'notes' => 'Met at stand'];
        $this->authenticate($second);
        $this->postJson($url, $visit)->assertNotFound();
        $this->authenticate($first);
        $this->postJson($url, $visit)->assertCreated()->assertJsonPath('data.lat', 11.01);
        $this->postJson($url, $visit)->assertOk();
        $this->assertSame(1, CustomerVisit::count());

        $this->actingAs($admin, 'web')->patch("/admin/customers/{$customer->id}", ['address' => 'New address', 'lat' => 12.5, 'lng' => 77.5])->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00', 'Asia/Kolkata'));
        $this->allocate([$customer], $second, $admin);

        // Linked lead ownership moves in the same transaction while past visits stay with the first salesperson.
        $this->assertSame($second->id, $lead->fresh()->salesperson_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'lead.reallocated', 'record_type' => 'leads', 'record_id' => $lead->id]);

        $recorded = CustomerVisit::sole();
        $this->assertSame($first->id, $recorded->salesperson_id);
        $this->assertSame([11.01, 76.95], [$recorded->lat, $recorded->lng]);
        $december = CarbonImmutable::parse('2026-12-15', 'Asia/Kolkata');
        $allocations = app(CustomerAllocations::class);
        $this->assertSame(1, $allocations->monthTotal($first->id, $december));
        $this->assertSame(0, $allocations->monthTotal($second->id, $december));
        $this->assertSame(1, $allocations->monthTotal($second->id, $december->addMonth()));

        $this->authenticate($second);
        $this->getJson("/api/v1/customers/{$customer->id}")->assertOk()->assertJsonCount(0, 'data.visits');
        $this->authenticate($first);
        $this->getJson("/api/v1/customers/{$customer->id}")->assertNotFound();
        $this->getJson('/api/v1/customer-visits')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'web')->get('/admin/customer-visits')->assertOk()->assertSee('mlat=11.01', false);
    }

    public function test_mobile_filters_return_only_matching_customers_and_dates_work_without_a_position(): void
    {
        $admin = $this->staff();
        $seller = $this->staff(StaffRole::Salesperson, '+919000000002');
        $stand = AutoStand::create(['name' => 'Near Stand', 'locality' => 'Market', 'auto_count' => 5, 'active' => true, 'lat' => 11.0010, 'lng' => 76.9500]);
        $near = $this->customer('+919876500001', ['name' => 'Near', 'stand_id' => $stand->id]);
        $far = $this->customer('+919876500002', ['name' => 'Far', 'lat' => 11.5, 'lng' => 76.95]);
        $unknown = $this->customer('+919876500003', ['name' => 'Unknown']);
        $this->allocate([$near, $unknown], $seller, $admin);
        $this->allocate([$far], $seller, $admin, '2026-12-26');

        $this->authenticate($seller);
        $this->getJson('/api/v1/customers?from=2026-12-24&to=2026-12-24')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.name', 'Near')->assertJsonPath('near_me_radius_km', null);
        $this->getJson('/api/v1/customers?lat=11.0&lng=76.95')->assertUnprocessable();
        $this->rule(TargetRuleGroup::Distances, ['near_me_radius_km' => '2'], $admin);
        $this->getJson('/api/v1/customers?lat=11.0&lng=76.95')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $near->id)->assertJsonPath('data.0.distance_km', 0.11);
        $this->getJson('/api/v1/customers?search=Far')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_managers_see_only_their_team_and_cannot_change_customers(): void
    {
        $admin = $this->staff();
        $manager = $this->staff(StaffRole::Manager, '+919000000004');
        $own = $this->staff(StaffRole::Salesperson, '+919000000002');
        $own->update(['manager_id' => $manager->id]);
        $other = $this->staff(StaffRole::Salesperson, '+919000000003');
        $mine = $this->customer('+919876500001', ['name' => 'Team Customer']);
        $theirs = $this->customer('+919876500002', ['name' => 'Other Customer']);
        $this->allocate([$mine], $own, $admin);
        $this->allocate([$theirs], $other, $admin);

        $this->actingAs($manager, 'web')->get('/admin/customers')->assertOk()->assertSee('Team Customer')->assertDontSee('Other Customer');
        $this->get("/admin/customers/{$theirs->id}")->assertNotFound();
        $this->get("/admin/customers/{$mine->id}")->assertOk();
        $this->post('/admin/customers/allocate', ['to_salesperson_id' => $own->id, 'allocated_for' => '2026-12-24', 'customer_ids' => [$mine->id]])->assertForbidden();
        $this->get('/admin/customer-imports')->assertForbidden();

        // A visit and earlier allocation recorded by another team's salesperson before the customer moved must stay hidden.
        $other->update(['name' => 'Previous Team Seller']);
        $own->update(['name' => 'Current Team Seller']);
        $moved = $this->customer('+919876500009', ['name' => 'Moved Customer']);
        $this->allocate([$moved], $other, $admin, '2026-12-23');
        CustomerVisit::create([
            'customer_id' => $moved->id, 'salesperson_id' => $other->id,
            'visited_at' => CarbonImmutable::parse('2026-12-23 11:15', 'Asia/Kolkata')->utc(),
            'notes' => 'Other team confidential visit', 'submission_key' => (string) Str::uuid(),
        ]);
        $this->allocate([$moved], $own, $admin, '2026-12-24');

        // Manager cannot see previous team's visit timestamp on customer index or previous salesperson in allocation history.
        $this->actingAs($manager, 'web')->get('/admin/customers')->assertOk()
            ->assertSee('Moved Customer')
            ->assertDontSee('23 Dec 2026');
        $this->actingAs($manager, 'web')->get("/admin/customers/{$moved->id}")->assertOk()
            ->assertSee('Current Team Seller')
            ->assertDontSee('Previous Team Seller')
            ->assertDontSee('Other team confidential visit')
            ->assertDontSee('23 Dec 2026');

        // New salesperson cannot see previous team's visit timestamp via API index or detail.
        $this->authenticate($own);
        $this->getJson('/api/v1/customers?search=Moved')->assertOk()
            ->assertJsonPath('data.0.id', $moved->id)
            ->assertJsonPath('data.0.last_visit_at', null);
        $this->getJson("/api/v1/customers/{$moved->id}")->assertOk()
            ->assertJsonPath('data.last_visit_at', null)
            ->assertJsonCount(0, 'data.visits');

        // Admin retains full historical visibility across teams.
        $this->actingAs($admin, 'web')->get("/admin/customers/{$moved->id}")->assertOk()
            ->assertSee('Previous Team Seller')
            ->assertSee('Other team confidential visit');
    }

    public function test_erasing_a_lead_also_clears_the_customer_and_visit_locations(): void
    {
        $admin = $this->staff();
        $seller = $this->staff(StaffRole::Salesperson, '+919000000002');
        $lead = $this->lead($seller, '+919876500001');
        $customer = $lead->customer;
        CustomerVisit::create(['customer_id' => $customer->id, 'salesperson_id' => $seller->id, 'visited_at' => now(),
            'lat' => 11, 'lng' => 76, 'notes' => 'Private', 'submission_key' => (string) Str::uuid()]);

        app(LeadDataRights::class)->anonymize($lead, $admin);
        $this->assertNull($customer->refresh()->mobile);
        $this->assertSame('Anonymized driver', $customer->name);
        $visit = CustomerVisit::sole();
        $this->assertNull($visit->lat);
        $this->assertNull($visit->notes);
    }

    private function rule(TargetRuleGroup $group, array $values, User $admin): void
    {
        $now = CarbonImmutable::now('Asia/Kolkata');
        $today = $now->startOfDay();
        $start = $group->startsMonthly() ? $today->startOfMonth() : $today;
        if ($group->startsMonthly() && $start->lt(app(TargetRules::class)->earliestStart($group))) {
            $this->travelTo($start->subDay());
            app(TargetRules::class)->save($group, $values, $start, null, $admin);
            $this->travelTo($now);

            return;
        }
        app(TargetRules::class)->save($group, $values, $start, null, $admin);
    }

    private function allocate(array $customers, User $salesperson, User $admin, ?string $date = null): array
    {
        $day = $date === null ? CarbonImmutable::today('Asia/Kolkata') : CarbonImmutable::parse($date, 'Asia/Kolkata');

        return app(CustomerAllocations::class)->allocate(array_map(fn (Customer $customer): int => $customer->id, $customers), $salesperson, $day, $admin);
    }

    private function customer(string $mobile, array $attributes = []): Customer
    {
        return Customer::create($attributes + ['name' => 'Customer '.substr($mobile, -2), 'mobile' => $mobile, 'source' => 'import']);
    }

    private function lead(User $seller, string $number, string $name = 'Test Driver'): Lead
    {
        return Lead::create(['name' => $name, 'wa_number' => $number, 'source' => 'manual', 'salesperson_id' => $seller->id,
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
