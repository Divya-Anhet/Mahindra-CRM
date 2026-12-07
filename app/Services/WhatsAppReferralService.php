<?php

namespace App\Services;

use App\Models\ConsentText;
use App\Models\Lead;
use App\Support\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class WhatsAppReferralService
{
    private const NAME_PROMPT = '[type your full name]';

    public function __construct(
        private readonly LeadCaptureService $capture,
        private readonly ReferralCaptureService $referrals,
    ) {}

    public function link(Lead $lead): ?string
    {
        $consent = $this->capture->activeConsentText();
        if (! config('app.key') || $consent === null || ! $this->referrals->canRefer($lead)) {
            return null;
        }

        $expiry = now('UTC')->startOfDay()->addDays(max(2, (int) config('udo.referral_link_days', 7)));
        if (config('udo.referral_intake') === 'web') {
            $base = rtrim((string) (config('udo.public_url') ?: config('app.url')), '/');

            return $base.URL::temporarySignedRoute('public.referral.show', $expiry, ['referrer' => $lead], absolute: false);
        }

        $number = (string) config('udo.whatsapp_referral_number');
        if (! preg_match('/\A[1-9][0-9]{7,14}\z/', $number)) {
            return null;
        }

        $url = 'https://wa.me/'.$number.'?text='.rawurlencode($this->prefix($lead->id, $consent, $expiry->timestamp).self::NAME_PROMPT);

        return strlen($url) <= 1800 ? $url : null;
    }

    public function accept(string $number, string $text, string $providerId, ?CarbonImmutable $receivedAt): bool
    {
        $number = MobileNumber::normalizeDriver($number);
        $now = now('UTC');
        if (! config('app.key') || ! config('udo.whatsapp_referral_number') || $number === null || $receivedAt === null
            || $receivedAt->lte($now->copy()->subHours(24)) || $receivedAt->gt($now)
            || ! preg_match('/\AMahindra UDO referral ([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})\.([0-9]{10})\.[a-f0-9]{64}\n/', $text, $parts)
            || (int) $parts[3] <= $now->timestamp) {
            return false;
        }

        $consent = $this->capture->activeConsentText();
        $referrer = Lead::find((int) $parts[1]);
        if ($consent === null || $referrer === null) {
            return false;
        }

        $prefix = $this->prefix($referrer->id, $consent, (int) $parts[3]);
        $name = trim(substr($text, strlen($prefix)));
        if (! hash_equals($prefix, substr($text, 0, strlen($prefix)))
            || $name === self::NAME_PROMPT || ! preg_match('/\A[^\r\n]{1,150}\z/u', $name)) {
            return false;
        }

        return $this->referrals->capture($referrer, $consent, $number, $name, (string) Str::uuid(), $providerId, $receivedAt) === 'created';
    }

    private function prefix(int $leadId, ConsentText $consent, int $expiry): string
    {
        $code = $leadId.'.'.$consent->id.'.'.$expiry;
        $signature = hash_hmac('sha256', 'mahindra-udo-referral:'.$code, (string) config('app.key'));

        return "Mahindra UDO referral {$code}.{$signature}\n{$consent->controller_name}: {$consent->purpose}\n{$consent->body}\nBy sending this message, I agree to receive these WhatsApp updates.\nMy name: ";
    }
}
