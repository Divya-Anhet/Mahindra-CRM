<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Jobs\SendSalespersonPush;
use App\Models\Lead;
use App\Models\StaffNotification;
use App\Models\StaffPushDevice;
use App\Models\User;
use App\Services\FcmPush;
use App\Services\OperationsNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalespersonPushTest extends TestCase
{
    use RefreshDatabase;

    public function test_optional_push_targets_only_the_signed_in_salesperson_and_stops_on_logout(): void
    {
        $seller = User::create([
            'name' => 'Seller', 'mobile' => '+919000000021', 'role' => StaffRole::Salesperson, 'active' => true,
        ]);
        $other = User::create([
            'name' => 'Other', 'mobile' => '+919000000022', 'role' => StaffRole::Salesperson, 'active' => true,
        ]);
        $sellerToken = $seller->createToken('phase-one', ['*'], now()->addHour())->plainTextToken;
        $otherToken = $other->createToken('phase-one', ['*'], now()->addHour())->plainTextToken;
        $fid = 'c123456789012345678901';
        $otherFid = 'd123456789012345678901';
        $url = '/api/v1/notifications/device';
        $this->withToken($sellerToken)->putJson($url, ['installation_id' => $fid])->assertNotFound();
        config(['services.fcm.enabled' => true, 'services.fcm.project_id' => 'test-firebase']);
        $this->putJson($url, ['installation_id' => $fid])->assertNoContent();
        Auth::forgetGuards();
        $this->withToken($otherToken)->putJson($url, ['installation_id' => $otherFid])->assertNoContent();
        $device = StaffPushDevice::forSalesperson($seller->id)->sole();
        $otherDevice = StaffPushDevice::forSalesperson($other->id)->sole();
        $this->assertNotSame($fid, $device->getRawOriginal('installation_id'));

        Queue::fake();
        $lead = Lead::create([
            'name' => 'Private driver', 'wa_number' => '+919000000023', 'source' => 'qr',
            'salesperson_id' => $seller->id, 'submission_key' => Str::uuid()->toString(), 'last_activity_at' => now(),
        ]);
        $notifications = app(OperationsNotifications::class);
        $notifications->leadCaptured($lead);
        $notifications->leadCaptured($lead);
        $notice = StaffNotification::where('lead_id', $lead->id)->sole();
        Queue::assertPushed(SendSalespersonPush::class, 1);
        Queue::assertPushed(SendSalespersonPush::class, fn (SendSalespersonPush $job) => $job->deviceId === $device->id);

        Cache::put('udo.fcm.access_token.test-firebase', 'test-access-token', 60);
        Http::preventStrayRequests();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'fake-message'])]);
        $push = app(FcmPush::class);
        (new SendSalespersonPush($notice->id, $device->id))->handle($push);
        (new SendSalespersonPush($notice->id, $otherDevice->id))->handle($push);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['message']['fid'] === $fid
            && $request['message']['notification']['body'] === 'A new lead is in your inbox.'
            && ! str_contains($request->body(), $lead->wa_number)
            && ! str_contains($request->body(), $lead->name)
        );

        Auth::forgetGuards();
        $this->withToken($sellerToken)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertDatabaseMissing('staff_push_devices', ['id' => $device->id]);
        (new SendSalespersonPush($notice->id, $device->id))->handle($push);
        Http::assertSentCount(1);
    }
}
