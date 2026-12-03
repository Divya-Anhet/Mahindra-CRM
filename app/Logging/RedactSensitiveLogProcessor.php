<?php

namespace App\Logging;

use App\Support\MobileNumber;
use Illuminate\Support\Facades\Context;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class RedactSensitiveLogProcessor implements ProcessorInterface
{
    private const SENSITIVE_KEY_PATTERN = '/(password|passphrase|secret|token|authorization|cookie|otp|credential)/i';

    private const PHONE_KEY_PATTERN = '/^(mobile|phone|wa_number|whatsapp_number|referred_number)$/i';

    public function __invoke(LogRecord $record): LogRecord
    {
        $extra = $this->scrubArray($record->extra);
        $requestId = Context::get('request_id');

        if (is_string($requestId) && $requestId !== '' && ! isset($extra['request_id'])) {
            $extra['request_id'] = $requestId;
        }

        return $record->with(
            message: $this->scrubString($record->message),
            context: $this->scrubArray($record->context),
            extra: $extra,
        );
    }

    private function scrubArray(array $values): array
    {
        $scrubbed = [];

        foreach ($values as $key => $value) {
            $keyName = is_string($key) ? $key : '';

            if ($keyName !== '' && preg_match(self::SENSITIVE_KEY_PATTERN, $keyName) === 1) {
                $scrubbed[$key] = '[REDACTED]';

                continue;
            }

            if ($keyName !== '' && preg_match(self::PHONE_KEY_PATTERN, $keyName) === 1 && is_string($value)) {
                $scrubbed[$key] = MobileNumber::mask($value);

                continue;
            }

            $scrubbed[$key] = $this->scrubValue($value);
        }

        return $scrubbed;
    }

    private function scrubValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return $this->scrubArray($value);
        }

        if (is_string($value)) {
            return $this->scrubString($value);
        }

        return $value;
    }

    private function scrubString(string $value): string
    {
        $value = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [REDACTED]', $value) ?? $value;
        $value = preg_replace('/\b\d+\|[A-Za-z0-9]{20,}\b/', '[REDACTED_TOKEN]', $value) ?? $value;

        return preg_replace_callback(
            '/(?<![A-Za-z0-9_])(\+[1-9][0-9]{7,14}|[6-9][0-9]{9})(?![A-Za-z0-9_])/',
            fn (array $matches): string => MobileNumber::mask($matches[1]) ?? '[REDACTED]',
            $value,
        ) ?? $value;
    }
}
