<?php

namespace App\Support;

use Carbon\CarbonInterface;

class DisplayTime
{
    /**
     * Format a stored UTC timestamp for display in the configured operational timezone (Asia/Kolkata).
     */
    public static function format(?CarbonInterface $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value
            ->copy()
            ->timezone((string) config('udo.display_timezone', 'Asia/Kolkata'))
            ->format('d M Y, h:i A T');
    }
}
