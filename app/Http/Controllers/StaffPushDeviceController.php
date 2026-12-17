<?php

namespace App\Http\Controllers;

use App\Models\StaffPushDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class StaffPushDeviceController extends Controller
{
    public function store(Request $request): Response
    {
        abort_unless(config('services.fcm.enabled'), 404);

        $user = $request->user();
        $token = $user->currentAccessToken();
        abort_unless($user->role->supportsMobileSignIn() && $token instanceof PersonalAccessToken, 403);

        $installationId = $request->validate([
            'installation_id' => ['required', 'string', 'size:22', 'regex:/\A[A-Za-z0-9_-]+\z/'],
        ])['installation_id'];

        DB::transaction(function () use ($token, $installationId): void {
            $session = PersonalAccessToken::lockForUpdate()->find($token->id);
            abort_unless($session && ($session->expires_at === null || $session->expires_at->isFuture()), 401);

            $device = StaffPushDevice::updateOrCreate(
                ['installation_hash' => hash('sha256', $installationId)],
                ['personal_access_token_id' => $session->id, 'installation_id' => $installationId],
            );

            StaffPushDevice::where('personal_access_token_id', $session->id)
                ->whereKeyNot($device->id)->delete();
        }, 3);

        return response()->noContent();
    }
}
