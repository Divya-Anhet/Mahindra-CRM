<?php

namespace App\Services;

use App\Models\AppSetting;

class TemplateRegistry
{
    public const FIRST_CONTACT = 'first_contact';

    public const CATALOG = 'catalog';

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
            self::TEST_DRIVE_QUESTION,
            self::TEST_DRIVE_CONFIRMATION,
            self::DECLINE_THANKS,
        ];
    }

    /**
     * @return array{logical_name: string, name: string, language: string}|null
     */
    public function resolve(string $logicalName, string $preferredLanguage = 'en'): ?array
    {
        $settings = AppSetting::singleton();
        $map = $settings->template_map ?? [];
        $entry = $map[$logicalName] ?? null;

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
