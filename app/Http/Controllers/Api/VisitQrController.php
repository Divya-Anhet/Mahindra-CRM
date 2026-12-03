<?php

namespace App\Http\Controllers\Api;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\QrCodeMetadataResource;
use App\Models\Visit;
use App\Services\QrTokenService;
use App\Support\DisplayTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VisitQrController extends Controller
{
    public function show(Request $request, Visit $visit): QrCodeMetadataResource
    {
        $this->authorizeVisitScope($request, $visit);

        $qrCode = $visit->latestQrCode;
        abort_if($qrCode === null, 404);

        return new QrCodeMetadataResource($qrCode);
    }

    public function store(Request $request, Visit $visit, QrTokenService $qrTokens): JsonResponse
    {
        $this->authorizeVisitScope($request, $visit);

        $issued = $qrTokens->issue($visit, $request->user());
        $qrCode = $issued['qr_code'];

        return response()->json([
            'data' => [
                'qr_url' => $issued['qr_url'],
                'public_id' => $qrCode->public_id,
                'issued_at' => $qrCode->issued_at->toIso8601String(),
                'expires_at' => $qrCode->expires_at->toIso8601String(),
                'issued_at_ist' => DisplayTime::format($qrCode->issued_at),
                'expires_at_ist' => DisplayTime::format($qrCode->expires_at),
            ],
        ], 201);
    }

    public function revoke(Request $request, Visit $visit, QrTokenService $qrTokens): JsonResponse
    {
        $this->authorizeVisitScope($request, $visit);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:150'],
        ]);

        $revokedCount = $qrTokens->revokeForVisit(
            $visit,
            $request->user(),
            $validated['reason'] ?? 'manual_revoke',
        );

        return response()->json([
            'data' => [
                'revoked_count' => $revokedCount,
            ],
        ]);
    }

    private function authorizeVisitScope(Request $request, Visit $visit): void
    {
        $user = $request->user();

        abort_if($user->role !== StaffRole::Admin && $visit->salesperson_id !== $user->id, 404);
    }
}
