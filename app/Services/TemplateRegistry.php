<?php

namespace App\Services;

use App\Models\AppSetting;

class TemplateRegistry
{
    public const FIRST_CONTACT = 'first_contact';

    public const CATALOG = 'catalog';

    public const CATALOG_PDF = 'catalog_pdf';

    public const CATALOG_IMAGE = 'catalog_image';

    public const TEST_DRIVE_QUESTION = 'test_drive_question';

    public const TEST_DRIVE_CONFIRMATION = 'test_drive_confirmation';

    public const DECLINE_THANKS = 'decline_thanks';

    /**
     * @return list<string>
     */
    public static function logicalNames(): array
    {
        return [
            self::FIRST_CONTACT,
            self::CATALOG,
            self::CATALOG_PDF,
            self::CATALOG_IMAGE,
            self::TEST_DRIVE_QUESTION,
            self::TEST_DRIVE_CONFIRMATION,
            self::DECLINE_THANKS,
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
            self::CATALOG, self::TEST_DRIVE_QUESTION => ['driver_name', 'model_name'],
            self::TEST_DRIVE_CONFIRMATION => ['driver_name', 'date', 'time_slot', 'showroom_name', 'showroom_address'],
            self::DECLINE_THANKS => ['driver_name'],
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
    public function resolve(string $logicalName, string $preferredLanguage = 'en', ?string $fileType = null): ?array
    {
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
            : $preferredLanguage;

        return [
            'logical_name' => $logicalName,
            'name' => $name,
            'language' => $language,
        ];
    }
}
