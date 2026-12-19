<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class TemplateRegistry
{
    public const FIRST_CONTACT = 'first_contact';

    public const FIRST_CONTACT_REFERRAL = 'first_contact_referral';

    public const FIRST_CONTACT_SESSION = 'first_contact_session';

    public const CATALOG = 'catalog';

    public const CATALOG_PDF = 'catalog_pdf';

    public const CATALOG_IMAGE = 'catalog_image';

    public const TEST_DRIVE_QUESTION = 'test_drive_question';

    public const PURCHASE_INTEREST = 'purchase_interest';

    public const PURCHASE_INTEREST_THANKS = 'purchase_interest_thanks';

    public const FINANCE_ASSISTANCE = 'finance_assistance';

    public const TEST_DRIVE_FEEDBACK = 'test_drive_feedback';

    public const PURCHASE_UPDATE = 'purchase_update';

    public const TEST_DRIVE_SLOT_CHOICE = 'test_drive_slot_choice';

    public const TEST_DRIVE_CONFIRMATION = 'test_drive_confirmation';

    public const DECLINE_THANKS = 'decline_thanks';

    public const BOOKING_REFERRAL = 'booking_referral';

    public const REFERRAL_ACCEPTED = 'referral_accepted';

    public const BONUS_ATTENDANCE = 'bonus_attendance';

    public const BONUS_PURCHASE = 'bonus_purchase';

    public const BONUS_PAYOUT_UPDATE = 'bonus_payout_update';

    public const APPROVAL_PENDING = 'template_approval_pending';

    public function managesFirstContactApproval(): bool
    {
        return config('udo.whatsapp_driver') === 'cloud' && ctype_digit((string) config('udo.whatsapp_waba_id'));
    }

    public function templateApproved(array $template, bool $refresh = false, bool $checkOnCacheMiss = false): bool
    {
        $account = (string) config('udo.whatsapp_waba_id');
        $version = (string) config('udo.whatsapp_graph_version');
        $token = (string) config('udo.whatsapp_access_token');
        if (! $this->managesFirstContactApproval() || ! preg_match('/\Av[1-9]\d*\.\d+\z/', $version) || $token === '') {
            return false;
        }

        $key = 'udo:template-approval:'.hash('sha256', json_encode([$account, $version, $token, $template['name'], $template['language']], JSON_THROW_ON_ERROR));
        if (! $refresh) {
            $cachedApproval = Cache::get($key);
            if ($cachedApproval !== null || ! $checkOnCacheMiss) {
                return $cachedApproval === true;
            }
        }

        try {
            $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->get("https://graph.facebook.com/{$version}/{$account}/message_templates", [
                    'name' => $template['name'],
                    'language' => $template['language'],
                    'fields' => 'name,language,status',
                ]);
            $approved = $response->successful() && collect($response->json('data', []))->contains(
                fn (array $entry): bool => ($entry['name'] ?? null) === $template['name']
                    && ($entry['language'] ?? null) === $template['language']
                    && ($entry['status'] ?? null) === 'APPROVED',
            );
        } catch (ConnectionException) {
            $approved = false;
        }

        Cache::put($key, $approved, now()->addMinutes(2));

        return $approved;
    }

    /**
     * @return list<string>
     */
    public static function logicalNames(): array
    {
        return [
            self::FIRST_CONTACT,
            self::FIRST_CONTACT_REFERRAL,
            self::CATALOG,
            self::CATALOG_PDF,
            self::CATALOG_IMAGE,
            self::TEST_DRIVE_QUESTION,
            self::PURCHASE_INTEREST,
            self::FINANCE_ASSISTANCE,
            self::TEST_DRIVE_FEEDBACK,
            self::PURCHASE_UPDATE,
            self::TEST_DRIVE_CONFIRMATION,
            self::DECLINE_THANKS,
            self::BOOKING_REFERRAL,
            self::REFERRAL_ACCEPTED,
            self::BONUS_ATTENDANCE,
            self::BONUS_PURCHASE,
            self::BONUS_PAYOUT_UPDATE,
            'purchase_interest_question',
            self::PURCHASE_INTEREST_THANKS,
            'finance_question',
            'test_drive_feedback_question',
            'vehicle_booking_question',
            'advance_payment_received',
            'order_confirmed',
            'vehicle_purchased',
            'bulk_campaign',
        ];
    }

    /**
     * @param  array<string, scalar|null>  $placeholders
     * @return array<string, scalar|null>
     */
    public static function orderedBody(string $logicalName, array $placeholders): array
    {
        // MySQL JSON objects may return keys in a different order than they were stored.
        $order = match ($logicalName) {
            self::FIRST_CONTACT => ['driver_name', 'stand_name'],
            self::FIRST_CONTACT_REFERRAL => ['driver_name', 'referrer_name'],
            self::CATALOG, self::TEST_DRIVE_QUESTION => ['driver_name', 'model_name'],
            self::TEST_DRIVE_CONFIRMATION => ['driver_name', 'date', 'time_slot', 'showroom_name', 'showroom_address'],
            self::DECLINE_THANKS, self::BOOKING_REFERRAL => ['driver_name', 'referral_url'],
            self::REFERRAL_ACCEPTED, self::BONUS_ATTENDANCE, self::BONUS_PURCHASE => ['referred_name'],
            self::BONUS_PAYOUT_UPDATE => ['bonus_type', 'bonus_status'],
            default => array_keys($placeholders),
        };

        $body = [];
        foreach ($order as $name) {
            if (array_key_exists($name, $placeholders)) {
                $body[$name] = $placeholders[$name];
            }
        }

        return $body;
    }

    /**
     * @return array{logical_name: string, name: string, language: string}|null
     */
    public function resolve(string $logicalName, ?string $preferredLanguage = 'en', ?string $fileType = null): ?array
    {
        $fallbackLanguage = is_string($preferredLanguage) && trim($preferredLanguage) !== ''
            ? trim($preferredLanguage)
            : 'en';
        $settings = AppSetting::singleton();
        $map = $settings->template_map ?? [];
        $variant = $logicalName === self::CATALOG ? match ($fileType) {
            'pdf' => self::CATALOG_PDF,
            'image' => self::CATALOG_IMAGE,
            default => null,
        } : null;
        $entry = ($variant === null ? null : ($map[$variant] ?? null)) ?? ($map[$logicalName] ?? null);

        if (! is_array($entry)) {
            return null;
        }

        $name = isset($entry['name']) && is_string($entry['name']) ? trim($entry['name']) : '';
        if ($name === '') {
            return null;
        }

        $language = isset($entry['language']) && is_string($entry['language']) && trim($entry['language']) !== ''
            ? trim($entry['language'])
            : $fallbackLanguage;

        return [
            'logical_name' => $logicalName,
            'name' => $name,
            'language' => $language,
        ];
    }
}
