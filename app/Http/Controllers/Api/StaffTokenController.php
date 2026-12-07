<?php

namespace App\Http\Controllers\Api;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\StaffLoginRequest;
use App\Http\Resources\StaffResource;
use App\Models\User;
use App\Services\StaffAuthentication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class StaffTokenController extends Controller
{
    public function store(StaffLoginRequest $request, StaffAuthentication $authentication): JsonResponse
    {
        $user = $authentication->verify($request->validated());

        return $this->issue($user, 'phase-one');
    }

    public function issue(User $user, string $name): JsonResponse
    {
        if ($user->role === StaffRole::ShowroomStaff) {
            abort(403, 'Showroom staff sign in through the staff website.');
        }

        $expiresAt = now()->addMinutes(config('udo.token_lifetime_minutes'));
        $token = $user->createToken($name, ['*'], $expiresAt);

        return response()->json([
            'data' => [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt->toISOString(),
                'user' => new StaffResource($user),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request): StaffResource
    {
        return new StaffResource($request->user());
    }

    public function destroy(Request $request): Response
    {
        $actorId = $request->user()->id;
        $request->user()->currentAccessToken()->delete();
        Log::info('auth.logout', ['actor_id' => $actorId, 'channel' => 'api']);

        return response()->noContent();
    }
}
