<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicQrLeadRequest;
use App\Models\AutoStand;
use App\Services\LeadCaptureService;
use App\Services\QrTokenService;
use App\Services\TemplateRegistry;
use App\Services\Vahan\VahanLookupService;
use App\Support\LeadIntakeFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PublicQrLeadController extends Controller
{
    public function lookupVehicle(Request $request, string $token, QrTokenService $tokens, VahanLookupService $lookup): JsonResponse
    {
        $qrCode = $tokens->resolve($token);
        abort_if($qrCode === null, 410, 'This QR link is no longer valid.');

        $input = $request->validate([
            'registration_number' => ['required', 'string', 'max:20', 'regex:/\A[A-Za-z0-9 -]+\z/'],
            'vehicle_lookup_consent' => ['required', 'accepted'],
        ]);
        $result = $lookup->lookupForQr($input['registration_number'], $qrCode, $request->ip(), true);

        return response()->json(['data' => [
            'registration_number' => LeadIntakeFields::normalizeRegistrationNumber($input['registration_number']),
            'vahan_status' => $result->status,
            'vehicle' => $result->vehicleFields,
        ]]);
    }

    public function show(string $token, QrTokenService $qrTokens, LeadCaptureService $capture): Response
    {
        $qrCode = $qrTokens->resolve($token);
        if ($qrCode === null) {
            return response()->view('public.qr-invalid', [], 410);
        }

        $consentNotices = $capture->publicConsentNotices();
        $locale = old('language', 'en');
        $consentText = (is_string($locale) ? $consentNotices[$locale] ?? null : null) ?? $consentNotices['en'] ?? null;
        if ($consentText === null) {
            return response()->view('public.qr-unavailable', [], 503);
        }

        $lookupProvider = match (config('udo.vahan.driver')) {
            'cashfree' => 'Cashfree',
            'stampmitra' => app()->environment('local', 'testing') ? 'StampMitra' : null,
            default => null,
        };

        return response()->view('public.qr-form', [
            'token' => $token,
            'stand' => $qrCode->stand,
            'stands' => $qrCode->stand === null
                ? AutoStand::where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'locality'])
                : collect(),
            'consentText' => $consentText,
            'consentNotices' => $consentNotices,
            'submissionKey' => (string) Str::uuid(),
            'lookupProvider' => $lookupProvider,
        ]);
    }

    public function checkPlate(Request $request, string $token, QrTokenService $qrTokens): JsonResponse
    {
        abort_if($qrTokens->resolve($token) === null, 410, 'This QR link is no longer valid.');
        $validated = $request->validate([
            'registration_number' => ['nullable', 'string', 'max:20', 'regex:/\A[A-Za-z0-9 -]+\z/'],
        ]);

        return response()->json([
            'data' => [
                'duplicate' => LeadIntakeFields::hasDuplicateRegistrationNumber($validated['registration_number'] ?? null),
            ],
        ]);
    }

    public function store(PublicQrLeadRequest $request, string $token, LeadCaptureService $capture): Response|JsonResponse
    {
        try {
            $result = $capture->captureFromQr($token, $request->validated());
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                throw $exception;
            }

            return response()->view('public.qr-error', [
                'token' => $token,
                'message' => $exception->validator->errors()->first() ?: 'The submission could not be processed.',
            ], 422);
        }

        $message = 'A WhatsApp message will arrive shortly.';
        $templates = app(TemplateRegistry::class);
        if (isset($result['lead']) && $templates->managesFirstContactApproval()) {
            $welcome = $templates->resolve(TemplateRegistry::FIRST_CONTACT, $result['lead']->language);
            if ($welcome === null || ! $templates->templateApproved($welcome)) {
                $message = 'Your WhatsApp updates will start when messaging is available.';
            }
        }

        return match ($result['outcome']) {
            'invalid_token' => $request->expectsJson()
                ? response()->json(['message' => 'This QR link is no longer valid.'], 410)
                : response()->view('public.qr-invalid', [], 410),
            'consent_unavailable' => $request->expectsJson()
                ? response()->json(['message' => 'Lead capture is temporarily unavailable.'], 503)
                : response()->view('public.qr-unavailable', [], 503),
            'duplicate_or_suppressed' => $request->expectsJson()
                ? response()->json(['message' => 'This number is already registered with CAI Mahindra.'], 409)
                : response()->view('public.qr-already-registered', [], 409),
            'replay' => $request->expectsJson()
                ? response()->json(['message' => 'Thank you. '.$message], 200)
                : response()->view('public.qr-success', [
                    'standName' => $result['lead']->stand?->name,
                    'message' => $message,
                ], 200),
            'created' => $request->expectsJson()
                ? response()->json(['message' => 'Thank you. '.$message], 201)
                : response()->view('public.qr-success', [
                    'standName' => $result['lead']->stand?->name,
                    'message' => $message,
                ], 201),
        };
    }
}
