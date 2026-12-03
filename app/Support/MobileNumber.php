<?php

namespace App\Support;

class MobileNumber
{
    /**
     * Normalize 10-digit Indian mobile inputs to E.164 (+91) and strip spacing/punctuation.
     */
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $cleaned = preg_replace('/[\s\-()]+/', '', trim($value)) ?? '';
        if ($cleaned === '') {
            return null;
        }

        if (preg_match('/\A(?:0|91)?([6-9][0-9]{9})\z/', $cleaned, $matches)) {
            return '+91'.$matches[1];
        }

        return $cleaned;
    }

    /**
     * Mask a phone number so operational logs never emit complete staff or driver numbers.
     */
    public static function mask(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $cleaned = preg_replace('/\s+/', '', trim($value)) ?? '';
        if ($cleaned === '') {
            return null;
        }

        $length = strlen($cleaned);
        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        $prefix = str_starts_with($cleaned, '+91') && $length > 7 ? '+91' : '';
        $tail = substr($cleaned, -2);
        $maskedCount = max(2, $length - strlen($prefix) - 2);

        return $prefix.str_repeat('*', $maskedCount).$tail;
    }
}
