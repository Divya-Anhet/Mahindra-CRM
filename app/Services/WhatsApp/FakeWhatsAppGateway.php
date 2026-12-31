<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppGateway;
use App\Support\MobileNumber;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FakeWhatsAppGateway implements WhatsAppGateway
{
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var list<WhatsAppSendResult> */
    private array $queuedOutcomes = [];

    public function failNextTransient(string $code = 'rate_limit', string $message = 'Temporary upstream error.'): void
    {
        $this->queuedOutcomes[] = WhatsAppSendResult::transientFailure($code, $message);
    }

    public function failNextPermanent(string $code = 'invalid_recipient', string $message = 'Recipient cannot receive WhatsApp messages.'): void
    {
        $this->queuedOutcomes[] = WhatsAppSendResult::permanentFailure($code, $message);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    public function reset(): void
    {
        $this->sent = [];
        $this->queuedOutcomes = [];
    }

    public function sendTemplate(
        string $to,
        string $templateName,
        string $language,
        array $placeholders = [],
        ?array $media = null,
        array $quickReplies = [],
        bool $namedParameters = false,
        ?Closure $authorizeDispatch = null,
        ?Closure $clearAuthorization = null,
    ): WhatsAppSendResult {
        return $authorizeDispatch?->__invoke() ?? $this->record('template', $to, [
            'template_name' => $templateName,
            'language' => $language,
            'placeholders' => $placeholders,
            'media' => $media,
            'quick_replies' => $quickReplies,
            'named_parameters' => $namedParameters,
        ]);
    }

    public function sendInteractiveList(
        string $to,
        string $body,
        string $buttonText,
        array $sections,
    ): WhatsAppSendResult {
        return $this->record('interactive_list', $to, [
            'body' => $body,
            'button_text' => $buttonText,
            'sections' => $sections,
        ]);
    }

    public function sendReplyButtons(
        string $to,
        string $body,
        array $buttons,
    ): WhatsAppSendResult {
        return $this->record('reply_buttons', $to, [
            'body' => $body,
            'buttons' => $buttons,
        ]);
    }

    public function sendText(string $to, string $body): WhatsAppSendResult
    {
        return $this->record('text', $to, ['body' => $body]);
    }

    public function sendUrlButton(string $to, string $body, string $label, string $url): WhatsAppSendResult
    {
        return $this->record('url_button', $to, ['body' => $body, 'label' => $label, 'url' => $url]);
    }

    public function sendDocument(
        string $to,
        string $disk,
        string $storageKey,
        string $filename,
        ?string $caption = null,
        ?Closure $authorizeDispatch = null,
        ?Closure $clearAuthorization = null,
    ): WhatsAppSendResult {
        return $authorizeDispatch?->__invoke() ?? $this->record('document', $to, [
            'disk' => $disk,
            'storage_key' => $storageKey,
            'filename' => $filename,
            'caption' => $caption,
        ]);
    }

    public function sendImage(
        string $to,
        string $disk,
        string $storageKey,
        ?string $caption = null,
        ?Closure $authorizeDispatch = null,
        ?Closure $clearAuthorization = null,
    ): WhatsAppSendResult {
        return $authorizeDispatch?->__invoke() ?? $this->record('image', $to, [
            'disk' => $disk,
            'storage_key' => $storageKey,
            'caption' => $caption,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(string $method, string $to, array $payload): WhatsAppSendResult
    {
        if ($this->queuedOutcomes !== []) {
            $outcome = array_shift($this->queuedOutcomes);
            if (! $outcome->accepted) {
                Log::warning('whatsapp.fake.failed', [
                    'method' => $method,
                    'to' => MobileNumber::mask($to),
                    'failure_type' => $outcome->failureType,
                    'error_code' => $outcome->errorCode,
                ]);

                return $outcome;
            }
        }

        $providerId = 'wamid.fake.'.strtolower((string) Str::ulid());

        $this->sent[] = [
            'provider_id' => $providerId,
            'method' => $method,
            'to' => $to,
            'payload' => $payload,
        ];

        Log::info('whatsapp.fake.sent', [
            'provider_id' => $providerId,
            'method' => $method,
            'to' => MobileNumber::mask($to),
        ]);

        return WhatsAppSendResult::accepted($providerId);
    }
}
