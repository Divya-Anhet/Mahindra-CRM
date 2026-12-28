<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\CatalogAsset;
use App\Models\MessageLog;
use App\Models\User;
use App\Support\UdoLanguage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Self-service CRUD manager for Meta WhatsApp Business message templates.
 *
 * Lets dealership admins create, preview, edit, assign, and safely delete templates
 * directly in the CRM without touching Meta Business Manager or needing developer help.
 */
class MetaTemplateManager
{
    private const LIST_CACHE_TTL_SECONDS = 60;

    public const SELECTABLE_META_LANGUAGES = [
        'en_US' => 'English',
        'ta' => 'தமிழ் (Tamil)',
    ];

    public function __construct(private readonly TemplateRegistry $registry) {}

    public function isConfigured(): bool
    {
        $version = (string) config('udo.whatsapp_graph_version');
        $token = (string) config('udo.whatsapp_access_token');

        return $this->registry->managesFirstContactApproval()
            && preg_match('/\Av[1-9]\d*\.\d+\z/', $version) === 1
            && $token !== '';
    }

    /**
     * Plain-English specification for every CRM journey step so admins can create
     * compliant templates without memorizing Meta placeholder or button rules.
     *
     * @return array<string, array{
     *     label: string,
     *     description: string,
     *     category: string,
     *     parameter_format: string,
     *     header: ?string,
     *     placeholders: list<array{token: string, label: string, example: string}>,
     *     buttons: array<string, list<string>>,
     * }>
     */
    public static function purposeSpecs(): array
    {
        return [
            'bulk_campaign' => [
                'label' => 'Bulk campaign / promotional message',
                'description' => 'Used when sending an announcement or offer to selected leads.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            TemplateRegistry::FIRST_CONTACT => [
                'label' => 'Welcome after QR registration',
                'description' => 'Sent immediately after a driver submits a stand or general QR form.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Driver name', 'example' => 'Raju'],
                    ['token' => '{{2}}', 'label' => 'Auto stand / dealership name', 'example' => 'Demo Auto Stand'],
                ],
                'buttons' => ['en' => ['Mahindra UDO'], 'ta' => ['UDO விவரம்']],
            ],
            TemplateRegistry::FIRST_CONTACT_REFERRAL => [
                'label' => 'Welcome after referral registration',
                'description' => 'Sent when a referred driver submits the referral form.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Driver name', 'example' => 'Asha'],
                    ['token' => '{{2}}', 'label' => 'Referrer name', 'example' => 'Rahul'],
                ],
                'buttons' => ['en' => ['Mahindra UDO'], 'ta' => ['UDO விவரம்']],
            ],
            TemplateRegistry::CATALOG_PDF => [
                'label' => 'Vehicle catalogue (PDF)',
                'description' => 'Sends the approved Mahindra UDO PDF brochure outside the 24-hour window.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => 'DOCUMENT',
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Driver name', 'example' => 'Raju'],
                    ['token' => '{{2}}', 'label' => 'Vehicle model', 'example' => 'Mahindra UDO'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::CATALOG_IMAGE => [
                'label' => 'Vehicle catalogue (image)',
                'description' => 'Sends an approved vehicle image brochure outside the 24-hour window.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => 'IMAGE',
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Driver name', 'example' => 'Raju'],
                    ['token' => '{{2}}', 'label' => 'Vehicle model', 'example' => 'Mahindra UDO'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::CATALOG => [
                'label' => 'Vehicle catalogue (default)',
                'description' => 'Fallback brochure message when no PDF/image-specific template is set.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Driver name', 'example' => 'Raju'],
                    ['token' => '{{2}}', 'label' => 'Vehicle model', 'example' => 'Mahindra UDO'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::PURCHASE_INTEREST => [
                'label' => 'Purchase interest question',
                'description' => 'Asks the customer if they are interested in buying Mahindra UDO.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => ['en' => ['Yes', 'No'], 'ta' => ['ஆம்', 'இல்லை']],
            ],
            'purchase_interest_question' => [
                'label' => 'Purchase interest question (client journey)',
                'description' => 'Alternate journey purchase interest prompt with Yes / No buttons.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => ['en' => ['Yes', 'No'], 'ta' => ['ஆம்', 'இல்லை']],
            ],
            TemplateRegistry::PURCHASE_INTEREST_THANKS => [
                'label' => 'Purchase interest thank-you',
                'description' => 'Acknowledges purchase interest and lets the customer know sales will call.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            TemplateRegistry::TEST_DRIVE_QUESTION => [
                'label' => 'Test drive invitation',
                'description' => 'Asks the customer if they want to book a test drive.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Driver name', 'example' => 'Raju'],
                    ['token' => '{{2}}', 'label' => 'Vehicle model', 'example' => 'Mahindra UDO'],
                ],
                'buttons' => ['en' => ['Yes', 'No'], 'ta' => ['ஆம்', 'இல்லை']],
            ],
            TemplateRegistry::TEST_DRIVE_CONFIRMATION => [
                'label' => 'Test drive booking confirmation',
                'description' => 'Confirms the test drive date, time slot, showroom name, and address.',
                'category' => 'UTILITY',
                'parameter_format' => 'NAMED',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{driver_name}}', 'label' => 'Driver name', 'example' => 'Raju'],
                    ['token' => '{{date}}', 'label' => 'Date', 'example' => '2026-12-30'],
                    ['token' => '{{time_slot}}', 'label' => 'Time slot', 'example' => '10:00 AM IST'],
                    ['token' => '{{showroom_name}}', 'label' => 'Showroom name', 'example' => 'CAI Mahindra Showroom'],
                    ['token' => '{{showroom_address}}', 'label' => 'Showroom address', 'example' => 'Coimbatore, Tamil Nadu'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::FINANCE_ASSISTANCE => [
                'label' => 'Finance assistance question',
                'description' => 'Asks whether the customer needs vehicle loan / finance help.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => ['en' => ['Yes', 'No'], 'ta' => ['ஆம்', 'இல்லை']],
            ],
            'finance_question' => [
                'label' => 'Finance assistance question (client journey)',
                'description' => 'Alternate journey finance prompt with Yes / No buttons.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => ['en' => ['Yes', 'No'], 'ta' => ['ஆம்', 'இல்லை']],
            ],
            TemplateRegistry::DECLINE_THANKS => [
                'label' => 'Thank-you and referral invitation after a decline',
                'description' => 'Thanks the customer and shares their personal referral link.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Driver name', 'example' => 'Raju'],
                    ['token' => '{{2}}', 'label' => 'Referral link', 'example' => 'https://example.com/p/r/1'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::BOOKING_REFERRAL => [
                'label' => 'Referral invitation after booking',
                'description' => 'Shares a referral link after a customer books a test drive or vehicle.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Driver name', 'example' => 'Raju'],
                    ['token' => '{{2}}', 'label' => 'Referral link', 'example' => 'https://example.com/p/r/1'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::TEST_DRIVE_FEEDBACK => [
                'label' => 'Test drive feedback request',
                'description' => 'Requests a 1–5 rating and optional comment after test drive completion.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            'test_drive_feedback_question' => [
                'label' => 'Test drive feedback request (client journey)',
                'description' => 'Alternate journey feedback request after a completed test drive.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            TemplateRegistry::TEST_DRIVE_FEEDBACK_INVITATION => [
                'label' => 'Test drive rating invitation',
                'description' => 'Fallback rating invitation if sent outside the 24-hour window.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            'vehicle_booking_question' => [
                'label' => 'Vehicle booking question',
                'description' => 'Asks whether the customer wants to proceed with booking.',
                'category' => 'MARKETING',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => ['en' => ['Yes', 'No'], 'ta' => ['ஆம்', 'இல்லை']],
            ],
            'advance_payment_received' => [
                'label' => 'Advance payment confirmation',
                'description' => 'Confirms receipt of booking advance payment.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            'order_confirmed' => [
                'label' => 'Vehicle order confirmation',
                'description' => 'Confirms the customer’s Mahindra UDO vehicle order.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            TemplateRegistry::PURCHASE_UPDATE => [
                'label' => 'Purchase update',
                'description' => 'Sends a post-purchase thank-you and showroom support notice.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            'vehicle_purchased' => [
                'label' => 'Vehicle purchase confirmation',
                'description' => 'Confirms vehicle delivery / retail purchase completion.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [],
                'buttons' => [],
            ],
            TemplateRegistry::REFERRAL_ACCEPTED => [
                'label' => 'Referral acceptance notice',
                'description' => 'Notifies a referrer when their referred friend registers.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Referred person name', 'example' => 'Karthik'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::BONUS_ATTENDANCE => [
                'label' => 'Referral reward for test drive attendance',
                'description' => 'Notifies a referrer when a test-drive referral reward is earned.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Referred person name', 'example' => 'Karthik'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::BONUS_PURCHASE => [
                'label' => 'Referral reward for purchase',
                'description' => 'Notifies a referrer when a purchase referral reward is earned.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Referred person name', 'example' => 'Karthik'],
                ],
                'buttons' => [],
            ],
            TemplateRegistry::BONUS_PAYOUT_UPDATE => [
                'label' => 'Referral payout status update',
                'description' => 'Notifies a referrer when their reward payout status changes.',
                'category' => 'UTILITY',
                'parameter_format' => 'POSITIONAL',
                'header' => null,
                'placeholders' => [
                    ['token' => '{{1}}', 'label' => 'Reward type', 'example' => 'Purchase reward'],
                    ['token' => '{{2}}', 'label' => 'Payout status', 'example' => 'Paid'],
                ],
                'buttons' => [],
            ],
        ];
    }

    /**
     * Fetch live templates from Meta WhatsApp Business Account.
     *
     * @return array{templates: list<array<string, mixed>>, error: ?string}
     */
    public function listTemplates(bool $refresh = false): array
    {
        if (! $this->isConfigured()) {
            return ['templates' => [], 'error' => null];
        }

        $cacheKey = $this->listCacheKey();
        if (! $refresh && ($cached = Cache::get($cacheKey)) !== null && is_array($cached)) {
            return ['templates' => $cached, 'error' => null];
        }

        try {
            $templates = [];
            $params = [
                'fields' => 'id,name,language,status,category,parameter_format,rejected_reason,components',
                'limit' => 100,
            ];
            $pages = 0;

            do {
                $response = $this->http()->get($this->templatesEndpoint(), $params);
                if (! $response->successful()) {
                    return [
                        'templates' => [],
                        'error' => $this->metaErrorMessage($response, 'Could not load templates from Meta right now.'),
                    ];
                }

                foreach ($response->json('data', []) as $raw) {
                    if (is_array($raw) && isset($raw['id'], $raw['name'], $raw['language'])) {
                        $templates[] = $this->normalizeTemplate($raw);
                    }
                }

                $after = $response->json('paging.next') ? $response->json('paging.cursors.after') : null;
                if (is_string($after) && $after !== '') {
                    $params['after'] = $after;
                } else {
                    $after = null;
                }
                $pages++;
            } while ($after !== null && $pages < 10);
        } catch (ConnectionException) {
            return [
                'templates' => [],
                'error' => 'Could not reach Meta WhatsApp API. Check your internet connection and try again.',
            ];
        }

        usort($templates, static fn (array $a, array $b): int => [$a['name'], $a['language']] <=> [$b['name'], $b['language']]);
        Cache::put($cacheKey, $templates, now()->addSeconds(self::LIST_CACHE_TTL_SECONDS));

        return ['templates' => $templates, 'error' => null];
    }

    /**
     * Reverse-index template_map by "name:language" so each Meta template shows where it is used.
     *
     * @param  array<string, array{name?: string, language?: string}>  $templateMap
     * @return array<string, list<array{map_key: string, purpose: string, locale: string, label: string}>>
     */
    public function mappedPurposesByTemplate(array $templateMap): array
    {
        $specs = self::purposeSpecs();
        $index = [];

        foreach ($templateMap as $mapKey => $entry) {
            if (! is_array($entry) || ! is_string($entry['name'] ?? null) || trim($entry['name']) === '') {
                continue;
            }
            [$purpose, $locale] = array_pad(explode(':', $mapKey, 2), 2, 'en');
            $metaLang = trim((string) ($entry['language'] ?? $locale)) ?: 'en';
            $lookup = trim($entry['name']).':'.$metaLang;
            $index[$lookup][] = [
                'map_key' => $mapKey,
                'purpose' => $purpose,
                'locale' => $locale,
                'label' => $specs[$purpose]['label'] ?? Str::headline($purpose),
            ];
        }

        return $index;
    }

    /**
     * Create a new template and submit it to Meta for review.
     *
     * @param  array<string, mixed>  $input
     * @return array{id: string, name: string, language: string, status: string, assigned: bool}
     */
    public function createTemplate(array $input, User $actor): array
    {
        $this->ensureConfigured();

        $purpose = $this->normalizedPurpose($input['purpose'] ?? null);
        $spec = $purpose !== null ? (self::purposeSpecs()[$purpose] ?? null) : null;
        $metaLanguage = (string) $input['language'];
        $locale = UdoLanguage::base($metaLanguage);
        $category = $spec['category'] ?? (string) $input['category'];
        $parameterFormat = $spec['parameter_format'] ?? 'POSITIONAL';

        $existing = $this->listTemplates(refresh: true)['templates'];
        $name = $this->uniqueTemplateName((string) ($input['title'] ?? ''), $purpose, $metaLanguage, $existing);

        $components = $this->buildComponents($input, $spec, $locale, $parameterFormat);
        $payload = [
            'name' => $name,
            'language' => $metaLanguage,
            'category' => $category,
            'parameter_format' => $parameterFormat,
            'components' => $components,
        ];

        try {
            $response = $this->http()->post($this->templatesEndpoint(), $payload);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['body' => 'Could not reach Meta WhatsApp API. Please try again.']);
        }

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'body' => $this->metaErrorMessage($response, 'Meta rejected the template submission.'),
            ]);
        }

        $id = (string) $response->json('id', '');
        $status = (string) $response->json('status', 'PENDING');

        $this->forgetCaches($name, $metaLanguage);

        $assigned = false;
        if ($purpose !== null) {
            $mapKey = $locale === 'en' ? $purpose : $purpose.':'.$locale;
            $current = AppSetting::singleton()->template_map[$mapKey] ?? null;
            // Only auto-assign when this journey step has no template mapped yet,
            // so replacing an existing approved template never interrupts live sends.
            if ($current === null || blank($current['name'] ?? null)) {
                $this->assignTemplate($purpose, $locale, $name, $metaLanguage, $actor);
                $assigned = true;
            }
        }

        AuditLog::record(
            actor: $actor,
            record: AppSetting::singleton(),
            before: null,
            after: [
                'meta_template_id' => $id,
                'name' => $name,
                'language' => $metaLanguage,
                'category' => $category,
                'purpose' => $purpose,
                'status' => $status,
                'auto_assigned' => $assigned,
            ],
            action: 'whatsapp_template.created',
        );

        return [
            'id' => $id,
            'name' => $name,
            'language' => $metaLanguage,
            'status' => $status,
            'assigned' => $assigned,
        ];
    }

    /**
     * Edit an existing template in Meta (in-place or as a safe zero-downtime new version).
     *
     * @param  array<string, mixed>  $input
     * @return array{id: string, name: string, language: string, status: string, mode: string}
     */
    public function updateTemplate(string $templateId, array $input, User $actor): array
    {
        $this->ensureConfigured();

        $templates = $this->listTemplates(refresh: true)['templates'];
        $current = collect($templates)->firstWhere('id', $templateId);
        if ($current === null) {
            throw ValidationException::withMessages(['body' => 'Template was not found in Meta. Sync the list and try again.']);
        }

        $mode = (string) ($input['edit_mode'] ?? 'new_version');
        $purpose = $this->normalizedPurpose($input['purpose'] ?? null);
        $spec = $purpose !== null ? (self::purposeSpecs()[$purpose] ?? null) : null;
        $metaLanguage = (string) $current['language'];
        $locale = UdoLanguage::base($metaLanguage);

        if ($mode === 'new_version') {
            $baseTitle = preg_replace('/_v\d+\z/', '', (string) $current['name']) ?: (string) $current['name'];
            $created = $this->createTemplate([
                ...$input,
                'title' => $baseTitle,
                'language' => $metaLanguage,
                'category' => $input['category'] ?? $current['category'],
                'purpose' => $purpose,
            ], $actor);

            return [...$created, 'mode' => 'new_version'];
        }

        $parameterFormat = (string) ($spec['parameter_format'] ?? $current['parameter_format'] ?? 'POSITIONAL');
        $components = $this->buildComponents($input, $spec, $locale, $parameterFormat);

        try {
            $response = $this->http()->post($this->graphBase().'/'.$templateId, [
                'category' => $spec['category'] ?? (string) ($input['category'] ?? $current['category']),
                'components' => $components,
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['body' => 'Could not reach Meta WhatsApp API. Please try again.']);
        }

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'body' => $this->metaErrorMessage($response, 'Meta could not update this template in place. Try saving as a new version instead.'),
            ]);
        }

        $this->forgetCaches((string) $current['name'], $metaLanguage);

        AuditLog::record(
            actor: $actor,
            record: AppSetting::singleton(),
            before: [
                'meta_template_id' => $templateId,
                'name' => $current['name'],
                'language' => $metaLanguage,
                'body' => $current['body'],
            ],
            after: [
                'meta_template_id' => $templateId,
                'name' => $current['name'],
                'language' => $metaLanguage,
                'body' => trim((string) $input['body']),
                'mode' => 'in_place',
            ],
            action: 'whatsapp_template.updated',
        );

        return [
            'id' => $templateId,
            'name' => (string) $current['name'],
            'language' => $metaLanguage,
            'status' => 'PENDING',
            'mode' => 'in_place',
        ];
    }

    /**
     * Assign a Meta template to a CRM journey step or bulk campaign slot.
     */
    public function assignTemplate(string $purpose, string $locale, string $templateName, string $metaLanguage, User $actor): void
    {
        if (! in_array($purpose, TemplateRegistry::logicalNames(), true)) {
            throw ValidationException::withMessages(['purpose' => 'Choose a valid message step.']);
        }
        if (! array_key_exists($locale, UdoLanguage::SELECTABLE)) {
            throw ValidationException::withMessages(['language' => 'Only English and Tamil are enabled.']);
        }
        if (UdoLanguage::base($metaLanguage) !== $locale) {
            throw ValidationException::withMessages(['language' => 'Selected template language does not match the chosen language slot.']);
        }

        $mapKey = $locale === 'en' ? $purpose : $purpose.':'.$locale;
        $cleanName = trim($templateName);
        $cleanLang = trim($metaLanguage);

        DB::transaction(function () use ($mapKey, $cleanName, $cleanLang, $actor): void {
            $settings = AppSetting::lockForUpdate()->firstOrCreate(['id' => AppSetting::ID]);
            $before = ['template_map' => $settings->template_map];
            $map = $settings->template_map ?? [];
            $map[$mapKey] = ['name' => $cleanName, 'language' => $cleanLang];
            $settings->fill(['template_map' => $map, 'updated_by' => $actor->id])->save();

            AuditLog::record(
                actor: $actor,
                record: $settings,
                before: $before,
                after: ['template_map' => $settings->template_map],
                action: 'app_settings.updated',
            );
        }, 3);

        $this->forgetCaches($cleanName, $cleanLang);
    }

    /**
     * Safely delete an unmapped template from Meta.
     * Refuses deletion while actively mapped or while queued messages reference it.
     */
    public function deleteTemplate(string $templateId, string $templateName, string $metaLanguage, User $actor): void
    {
        $this->ensureConfigured();

        $settings = AppSetting::singleton();
        $mapped = $this->mappedPurposesByTemplate($settings->template_map ?? []);
        $lookup = trim($templateName).':'.trim($metaLanguage);
        if (isset($mapped[$lookup]) && $mapped[$lookup] !== []) {
            $labels = implode(', ', array_column($mapped[$lookup], 'label'));

            throw ValidationException::withMessages([
                'template' => "Cannot delete [{$templateName}] while it is active for: {$labels}. Assign another template to that step first.",
            ]);
        }

        $hasQueued = MessageLog::where('direction', 'out')
            ->where('status', 'queued')
            ->where('template_name', $templateName)
            ->exists();
        if ($hasQueued) {
            throw ValidationException::withMessages([
                'template' => "Cannot delete [{$templateName}] because messages using it are still queued to send.",
            ]);
        }

        try {
            $response = $this->http()->delete($this->templatesEndpoint(), [
                'hsm_id' => $templateId,
                'name' => $templateName,
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['template' => 'Could not reach Meta WhatsApp API. Please try again.']);
        }

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'template' => $this->metaErrorMessage($response, 'Meta could not delete this template.'),
            ]);
        }

        $this->forgetCaches($templateName, $metaLanguage);

        AuditLog::record(
            actor: $actor,
            record: $settings,
            before: [
                'meta_template_id' => $templateId,
                'name' => $templateName,
                'language' => $metaLanguage,
            ],
            after: ['deleted' => true],
            action: 'whatsapp_template.deleted',
        );
    }

    public function forgetCaches(?string $templateName = null, ?string $metaLanguage = null): void
    {
        Cache::forget($this->listCacheKey());

        if ($templateName !== null && $metaLanguage !== null) {
            $account = (string) config('udo.whatsapp_waba_id');
            $version = (string) config('udo.whatsapp_graph_version');
            $token = (string) config('udo.whatsapp_access_token');
            $approvalKey = 'udo:template-approval:v2:'.hash('sha256', json_encode([$account, $version, $token, $templateName, $metaLanguage], JSON_THROW_ON_ERROR));
            Cache::forget($approvalKey);
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeTemplate(array $raw): array
    {
        $headerFormat = null;
        $headerText = null;
        $body = '';
        $footer = null;
        $buttons = [];

        foreach ((array) ($raw['components'] ?? []) as $component) {
            if (! is_array($component)) {
                continue;
            }
            $type = $component['type'] ?? '';
            if ($type === 'HEADER') {
                $headerFormat = is_string($component['format'] ?? null) ? $component['format'] : null;
                $headerText = is_string($component['text'] ?? null) ? $component['text'] : null;
            } elseif ($type === 'BODY' && is_string($component['text'] ?? null)) {
                $body = $component['text'];
            } elseif ($type === 'FOOTER' && is_string($component['text'] ?? null)) {
                $footer = $component['text'];
            } elseif ($type === 'BUTTONS' && is_array($component['buttons'] ?? null)) {
                foreach ($component['buttons'] as $button) {
                    if (is_array($button) && is_string($button['text'] ?? null)) {
                        $buttons[] = $button['text'];
                    }
                }
            }
        }

        preg_match_all('/\{\{[^{}]+\}\}/', $body, $matches);
        $rejectedReason = is_string($raw['rejected_reason'] ?? null) && strtoupper($raw['rejected_reason']) !== 'NONE'
            ? $raw['rejected_reason']
            : null;

        return [
            'id' => (string) $raw['id'],
            'name' => (string) $raw['name'],
            'language' => (string) $raw['language'],
            'locale' => UdoLanguage::base((string) $raw['language']),
            'status' => strtoupper((string) ($raw['status'] ?? 'PENDING')),
            'category' => strtoupper((string) ($raw['category'] ?? 'UTILITY')),
            'parameter_format' => strtoupper((string) ($raw['parameter_format'] ?? 'POSITIONAL')),
            'rejected_reason' => $rejectedReason,
            'header_format' => $headerFormat,
            'header_text' => $headerText,
            'body' => $body,
            'footer' => $footer,
            'buttons' => $buttons,
            'placeholders' => array_values(array_unique($matches[0] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $spec
     * @return list<array<string, mixed>>
     */
    private function buildComponents(array $input, ?array $spec, string $locale, string $parameterFormat): array
    {
        $components = [];
        $headerType = (string) ($input['header_type'] ?? 'none');
        if ($spec !== null && ($spec['header'] ?? null) === 'DOCUMENT') {
            $headerType = 'document';
        }

        if ($headerType === 'text' && filled($input['header_text'] ?? null)) {
            $components[] = [
                'type' => 'HEADER',
                'format' => 'TEXT',
                'text' => trim((string) $input['header_text']),
            ];
        } elseif ($headerType === 'document') {
            $handle = $this->uploadApprovedCatalogueSample($locale);
            $components[] = [
                'type' => 'HEADER',
                'format' => 'DOCUMENT',
                'example' => ['header_handle' => [$handle]],
            ];
        }

        $bodyText = trim((string) $input['body']);
        $bodyComponent = ['type' => 'BODY', 'text' => $bodyText];
        $example = $this->buildBodyExample($bodyText, $spec, $parameterFormat);
        if ($example !== null) {
            $bodyComponent['example'] = $example;
        }
        $components[] = $bodyComponent;

        if (filled($input['footer'] ?? null)) {
            $components[] = [
                'type' => 'FOOTER',
                'text' => trim((string) $input['footer']),
            ];
        }

        $buttonTexts = [];
        if ($spec !== null && ($spec['buttons'][$locale] ?? []) !== []) {
            $buttonTexts = $spec['buttons'][$locale];
        } elseif (is_array($input['buttons'] ?? null)) {
            $buttonTexts = array_values(array_filter(array_map(
                static fn ($text): string => is_string($text) ? trim($text) : '',
                $input['buttons'],
            ), static fn (string $text): bool => $text !== ''));
        }

        if ($buttonTexts !== []) {
            $components[] = [
                'type' => 'BUTTONS',
                'buttons' => array_map(
                    static fn (string $text): array => ['type' => 'QUICK_REPLY', 'text' => $text],
                    array_slice($buttonTexts, 0, 3),
                ),
            ];
        }

        return $components;
    }

    /**
     * Automatically build Meta's required example values for every placeholder in the body.
     *
     * @param  array<string, mixed>|null  $spec
     * @return array<string, mixed>|null
     */
    private function buildBodyExample(string $body, ?array $spec, string $parameterFormat): ?array
    {
        preg_match_all('/\{\{([^{}]+)\}\}/', $body, $matches);
        $rawTokens = array_values(array_unique($matches[1] ?? []));
        if ($rawTokens === []) {
            return null;
        }

        $specExamples = [];
        foreach (($spec['placeholders'] ?? []) as $placeholder) {
            $clean = trim($placeholder['token'], '{}');
            $specExamples[$clean] = $placeholder['example'];
        }

        if ($parameterFormat === 'NAMED') {
            return [
                'body_text_named_params' => array_map(
                    static fn (string $name): array => [
                        'param_name' => $name,
                        'example' => $specExamples[$name] ?? 'Sample value',
                    ],
                    $rawTokens,
                ),
            ];
        }

        $ordered = array_map('intval', $rawTokens);
        sort($ordered);

        return [
            'body_text' => [
                array_map(
                    static fn (int $index): string => $specExamples[(string) $index] ?? "Sample {$index}",
                    $ordered,
                ),
            ],
        ];
    }

    /**
     * Upload the approved PDF catalogue as Meta's required sample handle for DOCUMENT headers.
     */
    private function uploadApprovedCatalogueSample(string $locale): string
    {
        $asset = CatalogAsset::where('approved', true)
            ->where('file_type', 'pdf')
            ->where('language', $locale)
            ->latest('approved_at')
            ->first()
            ?? CatalogAsset::where('approved', true)
                ->where('file_type', 'pdf')
                ->latest('approved_at')
                ->first();

        if ($asset === null) {
            throw ValidationException::withMessages([
                'header_type' => 'Upload and approve a PDF catalogue in Models & catalog before creating a PDF brochure template.',
            ]);
        }

        $disk = Storage::disk((string) config('udo.catalog_disk', 'local'));
        if (! $disk->exists($asset->storage_key)) {
            throw ValidationException::withMessages([
                'header_type' => 'The approved PDF brochure file could not be read from storage.',
            ]);
        }

        $bytes = (string) $disk->get($asset->storage_key);
        $appId = $this->resolveMetaAppId();

        try {
            $session = $this->http()->post($this->graphBase()."/{$appId}/uploads", [
                'file_name' => "Mahindra-UDO-{$locale}.pdf",
                'file_length' => strlen($bytes),
                'file_type' => 'application/pdf',
            ]);
            $uploadId = $session->json('id');
            if (! $session->successful() || ! is_string($uploadId) || $uploadId === '') {
                throw ValidationException::withMessages([
                    'header_type' => $this->metaErrorMessage($session, 'Could not start Meta PDF sample upload.'),
                ]);
            }

            $upload = Http::withToken((string) config('udo.whatsapp_access_token'), 'OAuth')
                ->withHeaders(['file_offset' => '0'])
                ->withoutRedirecting()
                ->timeout(30)
                ->withBody($bytes, 'application/pdf')
                ->post($this->graphBase()."/{$uploadId}");
            $handle = $upload->json('h');
            if (! $upload->successful() || ! is_string($handle) || $handle === '') {
                throw ValidationException::withMessages([
                    'header_type' => $this->metaErrorMessage($upload, 'Could not upload PDF sample to Meta.'),
                ]);
            }

            return $handle;
        } catch (ConnectionException) {
            throw ValidationException::withMessages([
                'header_type' => 'Could not reach Meta to upload the PDF brochure sample. Please try again.',
            ]);
        }
    }

    private function resolveMetaAppId(): string
    {
        $cacheKey = 'udo:meta-app-id:'.hash('sha256', (string) config('udo.whatsapp_access_token'));
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && ctype_digit($cached)) {
            return $cached;
        }

        $response = $this->http()->get($this->graphBase().'/app', ['fields' => 'id']);
        $id = $response->json('id');
        if (! $response->successful() || ! is_string($id) || ! ctype_digit($id)) {
            throw ValidationException::withMessages([
                'header_type' => 'Could not identify the Meta App ID for PDF header uploads.',
            ]);
        }

        Cache::put($cacheKey, $id, now()->addDay());

        return $id;
    }

    /**
     * Generate a clean Meta-compliant lowercase slug and auto-increment _vN on collision
     * so non-technical admins never hit Meta duplicate-name or 30-day cooldown errors.
     *
     * @param  list<array<string, mixed>>  $existing
     */
    private function uniqueTemplateName(string $title, ?string $purpose, string $metaLanguage, array $existing): string
    {
        $source = trim($title) !== '' ? $title : ($purpose ?? 'message');
        $slug = Str::of($source)
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', '_')
            ->trim('_')
            ->replaceMatches('/_v\d+\z/', '')
            ->substr(0, 40)
            ->trim('_')
            ->toString();

        if ($slug === '') {
            $slug = 'custom_message';
        }
        if (! str_starts_with($slug, 'mahindra_udo_')) {
            $slug = 'mahindra_udo_'.$slug;
        }
        $slug = rtrim(substr($slug, 0, 50), '_');

        $taken = [];
        foreach ($existing as $tpl) {
            if (($tpl['language'] ?? '') === $metaLanguage) {
                $taken[(string) $tpl['name']] = true;
            }
        }

        for ($version = 1; $version <= 99; $version++) {
            $candidate = "{$slug}_v{$version}";
            if (! isset($taken[$candidate])) {
                return $candidate;
            }
        }

        return $slug.'_'.now()->format('YmdHis');
    }

    private function normalizedPurpose(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $clean = trim($value);
        if ($clean === '' || $clean === 'custom') {
            return null;
        }

        return in_array($clean, TemplateRegistry::logicalNames(), true) ? $clean : null;
    }

    private function ensureConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw ValidationException::withMessages([
                'body' => 'Meta WhatsApp Cloud API is not configured on this server yet.',
            ]);
        }
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) config('udo.whatsapp_access_token'))
            ->acceptJson()
            ->asJson()
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(20);
    }

    private function graphBase(): string
    {
        return 'https://graph.facebook.com/'.config('udo.whatsapp_graph_version');
    }

    private function templatesEndpoint(): string
    {
        return $this->graphBase().'/'.config('udo.whatsapp_waba_id').'/message_templates';
    }

    private function listCacheKey(): string
    {
        return 'udo:meta-template-list:v1:'.hash('sha256', json_encode([
            (string) config('udo.whatsapp_waba_id'),
            (string) config('udo.whatsapp_graph_version'),
            (string) config('udo.whatsapp_access_token'),
        ], JSON_THROW_ON_ERROR));
    }

    private function metaErrorMessage(Response $response, string $fallback): string
    {
        $detail = $response->json('error.error_user_msg')
            ?? $response->json('error.message')
            ?? null;

        return is_string($detail) && trim($detail) !== ''
            ? trim($detail)
            : "{$fallback} (HTTP {$response->status()})";
    }
}
