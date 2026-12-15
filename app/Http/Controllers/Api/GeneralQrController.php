<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\QrTokenService;
use App\Support\DisplayTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeneralQrController extends Controller
{
    public function store(Request $request, QrTokenService $qrTokens): JsonResponse
    {
        $issued = $qrTokens->issueGeneral($request->user());
        $code = $issued['qr_code'];

        return response()->json(['data' => [
            'qr_url' => $issued['qr_url'],
            'public_id' => $code->public_id,
            'issued_at' => $code->issued_at->toIso8601String(),
            'expires_at' => $code->expires_at->toIso8601String(),
            'issued_at_ist' => DisplayTime::format($code->issued_at),
            'expires_at_ist' => DisplayTime::format($code->expires_at),
        ]], 201);
    }

    public function revoke(Request $request, QrTokenService $qrTokens): JsonResponse
    {
        return response()->json(['data' => ['revoked_count' => $qrTokens->revokeGeneral($request->user())]]);
    }
}
