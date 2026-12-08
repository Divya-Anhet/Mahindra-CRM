<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicReferralRequest;
use App\Models\Lead;
use App\Services\LeadCaptureService;
use App\Services\ReferralCaptureService;
use App\Support\MobileNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PublicReferralController extends Controller
{
    public function show(Request $request, Lead $referrer, ReferralCaptureService $referrals, LeadCaptureService $capture)
    {
        if (! $request->hasValidSignature(false) || ! $referrals->canRefer($referrer)) {
            return response()->view('public.referral-result', ['success' => false, 'message' => 'This referral link is no longer active.'], 410);
        }
        $consent = $capture->activeConsentText();
        if ($consent === null) {
            return response()->view('public.referral-result', ['success' => false, 'message' => 'Referral capture is temporarily unavailable.'], 503);
        }

        return view('public.referral-form', [
            'firstName' => Str::before(trim($referrer->name), ' '),
            'consentText' => $consent,
            'submissionKey' => (string) Str::uuid(),
            'formAction' => $request->getRequestUri(),
        ]);
    }

    public function store(PublicReferralRequest $request, Lead $referrer, ReferralCaptureService $referrals, LeadCaptureService $capture)
    {
        if (! $request->hasValidSignature(false)) {
            return response()->view('public.referral-result', ['success' => false, 'message' => 'This referral link is no longer active.'], 410);
        }
        $payload = $request->validated();
        $number = MobileNumber::normalizeDriver($payload['wa_number']);
        if ($number === null) {
            throw ValidationException::withMessages(['wa_number' => 'Enter a valid Indian WhatsApp mobile number.']);
        }
        $consent = $capture->activeConsentText();
        if ($consent === null || $consent->id !== (int) $payload['consent_text_id']) {
            return response()->view('public.referral-result', ['success' => false, 'message' => 'The consent wording changed. Open your original referral link again.'], 409);
        }

        $validateOnly = $request->header('X-UDO-Referral-Check') === '1';
        $outcome = $referrals->capture(
            $referrer,
            $consent,
            $number,
            trim($payload['name']),
            $payload['submission_key'],
            validateOnly: $validateOnly,
        );

        if ($validateOnly) {
            return match ($outcome) {
                'eligible', 'replay' => response()->noContent(),
                'ineligible' => response()->json(['message' => 'This number could not be registered for this referral.'], 409),
                default => response()->json(['message' => 'This referral link is no longer active.'], 410),
            };
        }
        $success = in_array($outcome, ['created', 'replay'], true);

        return response()->view('public.referral-result', [
            'success' => $success,
            'message' => match ($outcome) {
                'created', 'replay' => 'Thank you. We received your WhatsApp enquiry.',
                'ineligible' => 'This number could not be registered for this referral.',
                default => 'This referral link is no longer active.',
            },
        ], match ($outcome) {
            'created' => 201,
            'replay' => 200,
            'ineligible' => 409,
            default => 410,
        });
    }
}
