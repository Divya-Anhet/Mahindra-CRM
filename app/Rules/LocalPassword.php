<?php

namespace App\Rules;

use App\Services\StaffAuthentication;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class LocalPassword implements ValidationRule
{
    public function __construct(private readonly bool $forProvisioning = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || strlen($value) > 72 || str_contains($value, chr(0))) {
            $fail('Use a password of at most 72 bytes without null characters.');

            return;
        }

        if (! $this->forProvisioning) {
            return;
        }

        if (StaffAuthentication::productionPasswordsEnabled()) {
            if (mb_strlen($value) < 12
                || ! preg_match('/[A-Z]/', $value)
                || ! preg_match('/[a-z]/', $value)
                || ! preg_match('/[0-9]/', $value)) {
                $fail('Use at least 12 characters including uppercase, lowercase, and a number.');
            }

            return;
        }

        if (mb_strlen($value) < 12 && ! preg_match('/\A[0-9]{8}\z/', $value)) {
            $fail('Use exactly 8 digits or at least 12 characters.');
        }
    }
}
