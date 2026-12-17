<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AppSetting;
use App\Models\AutoStand;
use App\Models\ConsentText;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class PhaseCRegistrationAndMasterDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'udo.auth_mode' => 'local-password',
            'udo.public_url' => 'https://udo.test',
            'udo.whatsapp_driver' => 'fake',
            'udo.vehicle_brands' => [],
        ]);
    }

    public function test_vehicle_brand_master_list_is_configurable_consistent_and_preserves_unlisted_brands(): void
    {
        $admin = $this->staff(StaffRole::Admin, '9876580001', 'Settings Admin');
        $seller = $this->staff(StaffRole::Salesperson, '9876580002', 'Brand Seller');
        $stand = AutoStand::create(['name' => 'Brand Stand', 'locality' => 'North', 'auto_count' => 15, 'active' => true]);
        ConsentText::create(['version' => 'brand-v1', 'purpose' => 'Enquiry follow-up', 'controller_name' => 'CAI', 'body' => 'Consent body.', 'active' => true]);

        // Unconfigured brand list exposes empty array without inventing unapproved hardcoded options.
        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.vehicle_brands', []);

        // Admin configures brands in Workspace Settings cleanly.
        $this->actingAs($admin, 'web')
            ->patch(route('admin.settings.update'), ['vehicle_brands' => 'Bajaj, Piaggio, Bajaj'])
            ->assertRedirect(route('admin.settings.show'));

        $this->assertSame(['Bajaj', 'Piaggio'], AppSetting::singleton()->fresh()->vehicle_brands);

        // Mobile API dashboard serves the configured brands list.
        Sanctum::actingAs($seller);
        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.vehicle_brands', ['Bajaj', 'Piaggio']);

        // Public QR form renders dropdown with configured brands and Other option.
        $visitId = $this->postJson("/api/v1/stands/{$stand->id}/visits")->assertCreated()->json('data.id');
        $qrUrl = $this->postJson("/api/v1/visits/{$visitId}/qr")->assertCreated()->json('data.qr_url');

        $this->get($qrUrl)
            ->assertOk()
            ->assertSee('data-brand-select', false)
            ->assertSee('Bajaj')
            ->assertSee('Other (specify)');

        // Submitting a configured dropdown brand persists cleanly.
        $this->post($qrUrl.'/leads', [
            'name' => 'Dropdown Brand Driver',
            'wa_number' => '9876580011',
            'consent' => 1,
            'submission_key' => (string) Str::uuid(),
            'driver_vehicle_details' => ['brand' => 'Piaggio'],
        ])->assertRedirect();

        $first = Lead::where('wa_number', '+919876580011')->sole();
        $this->assertSame('Piaggio', $first->driver_vehicle_details['brand']);

        // Selecting Other (__other__) resolves brand_other into driver_vehicle_details.brand without storing extra keys.
        $this->post($qrUrl.'/leads', [
            'name' => 'Other Brand Driver',
            'wa_number' => '9876580012',
            'consent' => 1,
            'submission_key' => (string) Str::uuid(),
            'driver_vehicle_details' => ['brand' => '__other__', 'brand_other' => 'TVS King'],
        ])->assertRedirect();

        $second = Lead::where('wa_number', '+919876580012')->sole();
        $this->assertSame(['brand' => 'TVS King'], $second->driver_vehicle_details);

        // Android manual lead capture supports both listed and historical/unlisted brand values without rejection.
        $manualId = $this->postJson('/api/v1/leads', [
            'name' => 'Unlisted Manual Brand',
            'wa_number' => '9876580013',
            'submission_key' => (string) Str::uuid(),
            'stand_id' => $stand->id,
            'driver_vehicle_details' => ['brand' => 'Legacy Auto Model'],
        ])->assertCreated()->json('data.id');

        $this->assertSame('Legacy Auto Model', Lead::findOrFail($manualId)->driver_vehicle_details['brand']);
    }

    public function test_general_vs_stand_qr_works_without_vahan_and_preserves_gps_fallback_and_plate_scan(): void
    {
        $seller = $this->staff(StaffRole::Salesperson, '9876580021', 'QR Seller');
        $stand = AutoStand::create(['name' => 'Peelamedu Stand', 'locality' => 'Coimbatore', 'auto_count' => 20, 'active' => true]);
        ConsentText::create(['version' => 'qr-v1', 'purpose' => 'Enquiry follow-up', 'controller_name' => 'CAI', 'body' => 'Consent terms.', 'active' => true]);

        Sanctum::actingAs($seller);
        $generalUrl = $this->postJson('/api/v1/qr/general')->assertCreated()->json('data.qr_url');

        // General QR must not preselect a stand on the public registration page.
        $this->get($generalUrl)
            ->assertOk()
            ->assertSee('Peelamedu Stand')
            ->assertDontSee('value="'.$stand->id.'" selected', false)
            ->assertSee('Select an Auto Stand (optional)')
            ->assertSee('Auto stand or locality (optional)');

        // Plate OCR works when configured, and public registration completes cleanly when VAHAN is unavailable (GPS denied fallback).
        config(['udo.plate_ocr_executable' => 'test-tesseract']);
        Process::fake(fn () => Process::result(output: "TN 38 AB 5678\n"));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jrWQAAAAASUVORK5CYII=');

        $plate = $this->post($generalUrl.'/plate', [
            'photo' => UploadedFile::fake()->createWithContent('plate.png', $png),
        ], ['Accept' => 'application/json'])->assertOk()->json('data.registration_number');
        $this->assertSame('TN38AB5678', $plate);

        $this->postJson($generalUrl.'/leads', [
            'name' => 'General Fallback Driver',
            'wa_number' => '9876580022',
            'consent' => 1,
            'submission_key' => (string) Str::uuid(),
            'location_description' => 'Near Gandhipuram Bus Stand',
            'driver_vehicle_details' => [
                'registration_number' => 'tn 38 ab 5678',
                'brand' => 'Atul Shakti',
                'fuel_type' => 'diesel',
                'usage' => 'cargo',
                'condition' => 'stock',
                'purchase_preference' => 'buy_new',
                'payment_preference' => 'cash',
            ],
        ])->assertCreated();

        $generalLead = Lead::where('wa_number', '+919876580022')->sole();
        $this->assertSame('general_qr', $generalLead->source);
        $this->assertNull($generalLead->stand_id);
        $this->assertNull($generalLead->visit_id);
        $this->assertSame('Near Gandhipuram Bus Stand', $generalLead->location_description);
        $this->assertSame('TN38AB5678', $generalLead->driver_vehicle_details['registration_number']);

        // Stand-specific QR associates the selected Auto Stand and Visit.
        $visitId = $this->postJson("/api/v1/stands/{$stand->id}/visits")->assertCreated()->json('data.id');
        $standUrl = $this->postJson("/api/v1/visits/{$visitId}/qr")->assertCreated()->json('data.qr_url');
        $this->get($standUrl)->assertOk()->assertSee('Peelamedu Stand');

        $this->postJson($standUrl.'/leads', [
            'name' => 'Stand Driver',
            'wa_number' => '9876580023',
            'consent' => 1,
            'submission_key' => (string) Str::uuid(),
            'latitude' => 11.0234,
            'longitude' => 77.0123,
        ])->assertCreated();

        $standLead = Lead::where('wa_number', '+919876580023')->sole();
        $this->assertSame('qr', $standLead->source);
        $this->assertSame($stand->id, $standLead->stand_id);
        $this->assertSame($visitId, $standLead->visit_id);
    }

    public function test_vehicle_brands_migration_blocks_rollback_when_populated_and_resumes_safely(): void
    {
        AppSetting::singleton()->update(['vehicle_brands' => ['Bajaj']]);

        try {
            Artisan::call('migrate:rollback', ['--step' => 1]);
            $this->fail('Populated app_settings.vehicle_brands must block rollback.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('vehicle_brands', $e->getMessage());
        }

        AppSetting::singleton()->update(['vehicle_brands' => null]);
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => 1]));
        $this->assertSame(0, Artisan::call('migrate'));
        $this->assertSame(0, Artisan::call('migrate'));
    }

    private function staff(StaffRole $role, string $number, string $name): User
    {
        return User::create([
            'name' => $name,
            'mobile' => '+91'.$number,
            'role' => $role,
            'active' => true,
        ]);
    }
}
