<?php

namespace App\Services\WhatsApp;

class WhatsAppSendResult
{
    public function __construct(
        public readonly bool $accepted,
        public readonly ?string $providerId = null,
        public readonly ?string $failureType = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly bool $outcomeUncertain = false,
    ) {}

    public static function accepted(string $providerId): self
    {
        return new self(accepted: true, providerId: $providerId);
    }

    public static function transientFailure(string $errorCode, string $errorMessage, bool $outcomeUncertain = false): self
    {
        return new self(
            accepted: false,
            failureType: 'transient',
            errorCode: $errorCode,
            errorMessage: $errorMessage,
            outcomeUncertain: $outcomeUncertain,
        );
    }

    public static function permanentFailure(string $errorCode, string $errorMessage): self
    {
        return new self(
            accepted: false,
            failureType: 'permanent',
            errorCode: $errorCode,
            errorMessage: $errorMessage,
        );
    }

    public function isTransientFailure(): bool
    {
        return ! $this->accepted && $this->failureType === 'transient';
    }
}
