<?php

namespace App\Services\Vahan;

class VahanLookupResult
{
    public const STATUS_DISABLED = 'disabled';

    public const STATUS_INVALID_PLATE = 'invalid_plate';

    public const STATUS_RATE_LIMITED = 'rate_limited';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public const STATUS_NOT_FOUND = 'not_found';

    public const STATUS_FOUND = 'found';

    public const STATUS_SANDBOX_FOUND = 'sandbox_found';

    public const STATUS_CONSENT_REQUIRED = 'consent_required';

    public const STATUS_AUTHENTICATION_FAILED = 'authentication_failed';

    /**
     * @param  array<string, int|string>  $vehicleFields
     */
    public function __construct(
        public readonly string $status,
        public readonly array $vehicleFields = [],
    ) {}

    public static function disabled(): self
    {
        return new self(self::STATUS_DISABLED);
    }

    public static function invalidPlate(): self
    {
        return new self(self::STATUS_INVALID_PLATE);
    }

    public static function rateLimited(): self
    {
        return new self(self::STATUS_RATE_LIMITED);
    }

    public static function unavailable(): self
    {
        return new self(self::STATUS_UNAVAILABLE);
    }

    public static function notFound(): self
    {
        return new self(self::STATUS_NOT_FOUND);
    }

    /**
     * @param  array<string, int|string>  $vehicleFields
     */
    public static function found(array $vehicleFields): self
    {
        return new self(self::STATUS_FOUND, $vehicleFields);
    }
}
