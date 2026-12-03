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
     * Strictly normalize and validate an Indian driver mobile (10-digit starting 6-9 or +91 form).
     */
    public static function normalizeDriver(?string $value): ?string
    {
        $normalized = self::normalize($value);

        if ($normalized === null || preg_match('/\A\+91[6-9][0-9]{9}\z/', $normalized) !== 1) {
            return null;
        }

        return $normalized;
    }

    public static function isValidDriver(?string $value): bool
    {
        return self::normalizeDriver($value) !== null;
    }

    /**
     * Compute HMAC-SHA256 hash of a normalized E.164 number using UDO_HASH_KEY (never APP_KEY).
     */
    public static function hashForSuppression(string $e164): string
    {
        $key = (string) config('udo.hash_key');
        if ($key === '') {
            throw new \RuntimeException('UDO_HASH_KEY must be configured.');
        }

        return hash_hmac('sha256', $e164, $key);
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
