<?php

namespace App\Contracts;

use App\Services\WhatsApp\WhatsAppSendResult;
use Closure;

interface WhatsAppGateway
{
    /**
     * @param  array<string, scalar|null>  $placeholders
     * @param  array{file_type: string, disk: string, storage_key: string, filename: string}|null  $media
     * @param  list<string>  $quickReplies
     */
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
    ): WhatsAppSendResult;

    /**
     * @param  list<array{title: string, rows: list<array{id: string, title: string, description?: string}>}>  $sections
     */
    public function sendInteractiveList(
        string $to,
        string $body,
        string $buttonText,
        array $sections,
    ): WhatsAppSendResult;

    /**
     * @param  list<array{id: string, title: string}>  $buttons
     */
    public function sendReplyButtons(
        string $to,
        string $body,
        array $buttons,
    ): WhatsAppSendResult;

    public function sendText(string $to, string $body): WhatsAppSendResult;

    public function sendUrlButton(string $to, string $body, string $label, string $url): WhatsAppSendResult;

    public function sendDocument(
        string $to,
        string $disk,
        string $storageKey,
        string $filename,
        ?string $caption = null,
        ?Closure $authorizeDispatch = null,
        ?Closure $clearAuthorization = null,
    ): WhatsAppSendResult;

    public function sendImage(
        string $to,
        string $disk,
        string $storageKey,
        ?string $caption = null,
        ?Closure $authorizeDispatch = null,
        ?Closure $clearAuthorization = null,
    ): WhatsAppSendResult;
}
