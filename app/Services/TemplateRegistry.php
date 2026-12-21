<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Support\UdoLanguage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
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

    public static function supportsApprovedSession(string $purpose): bool
    {
        return in_array($purpose, [
            self::TEST_DRIVE_CONFIRMATION, self::PURCHASE_UPDATE,
            self::REFERRAL_ACCEPTED, self::BONUS_ATTENDANCE, self::BONUS_PURCHASE, self::BONUS_PAYOUT_UPDATE,
            'vehicle_booking_question', 'advance_payment_received', 'order_confirmed', 'vehicle_purchased',
            'purchase_interest_question', 'finance_question', 'test_drive_feedback_question',
        ], true);
    }

    public function managesFirstContactApproval(): bool
    {
        return config('udo.whatsapp_driver') === 'cloud' && ctype_digit((string) config('udo.whatsapp_waba_id'));
    }

    public function templateApproved(array $template, bool $refresh = false, bool $checkOnCacheMiss = false): bool
    {
        return $this->approvedCopy($template, $refresh, $checkOnCacheMiss) !== null;
    }

    public function canCheckTemplateReview(): bool
    {
        return $this->managesFirstContactApproval()
            && preg_match('/\Av[1-9]\d*\.\d+\z/', (string) config('udo.whatsapp_graph_version')) === 1
            && filled(config('udo.whatsapp_access_token'));
    }

    /**
     * @param  array<string, array{name: string, language: string}>  $templates
     * @return array<string, string>
     */
    public function reviewStatuses(array $templates): array
    {
        if ($templates === [] || ! $this->canCheckTemplateReview()) {
            return [];
        }

        $account = (string) config('udo.whatsapp_waba_id');
        $version = (string) config('udo.whatsapp_graph_version');
        $token = (string) config('udo.whatsapp_access_token');
        $responses = Http::pool(function (Pool $pool) use ($templates, $account, $version, $token): void {
            foreach ($templates as $locale => $template) {
                $pool->as($locale)->withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(4)
                    ->get("https://graph.facebook.com/{$version}/{$account}/message_templates", [
                        'name' => $template['name'],
                        'language' => $template['language'],
                        'fields' => 'name,language,status',
                    ]);
            }
        }, concurrency: 4);

        $statuses = [];
        foreach ($templates as $locale => $template) {
            $response = $responses[$locale] ?? null;
            $entries = $response instanceof Response && $response->successful() ? $response->json('data') : null;
            if (! is_array($entries)) {
                $statuses[$locale] = 'UNAVAILABLE';

                continue;
            }

            $entry = collect($entries)->first(fn ($entry): bool => ($entry['name'] ?? null) === $template['name']
                && ($entry['language'] ?? null) === $template['language']);
            $statuses[$locale] = $entry['status'] ?? ($entry === null ? 'NOT_FOUND' : 'UNAVAILABLE');
        }

        return $statuses;
    }

    /**
     * Null means unapproved. An empty array requires native template delivery.
     *
     * @return array{body: string, buttons: list<string>}|array{}|null
     */
    public function approvedCopy(array $template, bool $refresh = false, bool $checkOnCacheMiss = false): ?array
    {
        $account = (string) config('udo.whatsapp_waba_id');
        $version = (string) config('udo.whatsapp_graph_version');
        $token = (string) config('udo.whatsapp_access_token');
        if (! $this->canCheckTemplateReview()) {
            return null;
        }

        $key = 'udo:template-approval:v2:'.hash('sha256', json_encode([$account, $version, $token, $template['name'], $template['language']], JSON_THROW_ON_ERROR));
        if (! $refresh) {
            $cachedApproval = Cache::get($key);
            if ($cachedApproval !== null || ! $checkOnCacheMiss) {
                return is_array($cachedApproval) ? $cachedApproval : null;
            }
        }

        try {
            $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(10)
                ->get("https://graph.facebook.com/{$version}/{$account}/message_templates", [
                    'name' => $template['name'],
                    'language' => $template['language'],
                    'fields' => 'name,language,status,components',
                ]);
            $approved = $response->successful() ? collect($response->json('data', []))->first(
                fn ($entry): bool => ($entry['name'] ?? null) === $template['name']
                    && ($entry['language'] ?? null) === $template['language']
                    && ($entry['status'] ?? null) === 'APPROVED',
            ) : null;
        } catch (ConnectionException) {
            $approved = null;
        }

        // Never cache the provider's examples, URLs, media or customer values.
        $copy = $approved === null ? null : $this->extractCopy($approved['components'] ?? [], $template['language']);
        Cache::put($key, $copy ?? false, now()->addMinutes(2));

        return $copy;
    }

    private function extractCopy(mixed $components, string $locale): array
    {
        if (! is_array($components)) {
            return [];
        }

        $parts = [];
        foreach ($components as $component) {
            $type = $component['type'] ?? null;
            if (! in_array($type, ['BODY', 'FOOTER', 'BUTTONS'], true) || isset($parts[$type])) {
                return [];
            }
            $parts[$type] = $component;
        }

        $body = $parts['BODY']['text'] ?? null;
        if (! is_string($body) || trim($body) === '') {
            return [];
        }
        if (isset($parts['FOOTER'])) {
            $footer = $parts['FOOTER']['text'] ?? null;
            if (! is_string($footer)) {
                return [];
            }
            $body .= "\n".$footer;
        }

        $buttons = [];
        if (isset($parts['BUTTONS'])) {
            $items = $parts['BUTTONS']['buttons'] ?? null;
            $expected = array_map(fn ($title) => UdoLanguage::text($locale, $title), ['Yes', 'No']);
            if (! is_array($items) || count($items) !== 2 || array_column($items, 'type') !== ['QUICK_REPLY', 'QUICK_REPLY']
                || array_column($items, 'text') !== $expected) {
                return [];
            }
            $buttons = $expected;
        }

        return ['body' => $body, 'buttons' => $buttons];
    }

    /** Render only an exact match for all expected parameters and reply buttons. */
    public static function sessionBody(array $copy, array $parameters, bool $named, array $quickReplies): ?string
    {
        if ($copy === [] || count($copy['buttons']) !== count($quickReplies)) {
            return null;
        }

        $values = [];
        foreach ($parameters as $key => $value) {
            $variable = $named ? $key : count($values) + 1;
            if (! is_scalar($value) || trim((string) $value) === '' || preg_match('/[\r\n\t]/', (string) $value)) {
                return null;
            }
            $values['{{'.$variable.'}}'] = (string) $value;
        }
        preg_match_all('/\{\{[^{}]+\}\}/', $copy['body'], $matches);
        if (array_diff($matches[0], array_keys($values)) || array_diff(array_keys($values), $matches[0])) {
            return null;
        }
        $copyWithoutOptOutLine = preg_replace('/^[ \t]*Reply STOP to opt out\.?[ \t]*(?:\r?\n|\z)/mi', '', $copy['body']);
        $body = rtrim(strtr($copyWithoutOptOutLine ?? $copy['body'], $values));
        if ($body === '' || str_contains($body, '{{') || str_contains($body, '}}') || mb_strlen($body) > ($quickReplies ? 1024 : 4096)) {
            return null;
        }

        return $body;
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
    public function resolve(string $logicalName, ?string $preferredLanguage = 'en', ?string $fileType = null, ?array $map = null): ?array
    {
        $fallbackLanguage = is_string($preferredLanguage) && trim($preferredLanguage) !== ''
            ? trim($preferredLanguage)
            : 'en';
        $map ??= AppSetting::singleton()->template_map ?? [];
        $variant = $logicalName === self::CATALOG ? match ($fileType) {
            'pdf' => self::CATALOG_PDF,
            'image' => self::CATALOG_IMAGE,
            default => null,
        } : null;
        $locale = UdoLanguage::base($fallbackLanguage);
        foreach (array_filter([$variant, $logicalName]) as $purpose) {
            foreach ([$purpose.':'.$locale, $purpose] as $key) {
                $entry = $map[$key] ?? null;
                $name = trim((string) ($entry['name'] ?? ''));
                $language = trim((string) ($entry['language'] ?? '')) ?: 'en';
                if ($name !== '' && UdoLanguage::base($language) === $locale) {
                    return ['logical_name' => $logicalName, 'name' => $name, 'language' => $language];
                }
            }
        }

        return null;
    }
}
