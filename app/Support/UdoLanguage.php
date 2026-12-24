<?php

namespace App\Support;

final class UdoLanguage
{
    public const SELECTABLE = ['en' => 'English', 'ta' => 'தமிழ்'];

    public const NAMES = ['en' => 'English', 'ta' => 'தமிழ்', 'kn' => 'ಕನ್ನಡ', 'hi' => 'हिन्दी'];

    public static function base(?string $locale): string
    {
        return strtolower(explode('_', str_replace('-', '_', $locale ?: 'en'))[0]);
    }

    public static function text(?string $locale, string $english): string
    {
        $code = self::base($locale);

        return $code === 'en' || ! isset(self::NAMES[$code]) ? $english : __($english, [], $code);
    }
}
