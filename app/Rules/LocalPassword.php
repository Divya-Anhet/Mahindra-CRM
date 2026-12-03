<?php

namespace App\Rules;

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

        if ($this->forProvisioning && mb_strlen($value) < 12 && ! preg_match('/\A[0-9]{8}\z/', $value)) {
            $fail('Use exactly 8 digits or at least 12 characters.');
        }
    }
}
