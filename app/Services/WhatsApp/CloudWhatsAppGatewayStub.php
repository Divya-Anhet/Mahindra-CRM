<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppGateway;
use LogicException;

class CloudWhatsAppGatewayStub implements WhatsAppGateway
{
    public function sendTemplate(
        string $to,
        string $templateName,
        string $language,
        array $placeholders = [],
        ?array $media = null,
    ): WhatsAppSendResult {
        throw $this->notImplemented();
    }

    public function sendInteractiveList(
        string $to,
        string $body,
        string $buttonText,
        array $sections,
    ): WhatsAppSendResult {
        throw $this->notImplemented();
    }

    public function sendReplyButtons(
        string $to,
        string $body,
        array $buttons,
    ): WhatsAppSendResult {
        throw $this->notImplemented();
    }

    public function sendDocument(
        string $to,
        string $disk,
        string $storageKey,
        string $filename,
        ?string $caption = null,
    ): WhatsAppSendResult {
        throw $this->notImplemented();
    }

    public function sendImage(
        string $to,
        string $disk,
        string $storageKey,
        ?string $caption = null,
    ): WhatsAppSendResult {
        throw $this->notImplemented();
    }

    private function notImplemented(): LogicException
    {
        return new LogicException('NotImplemented: Real Meta Cloud API WhatsApp driver is outside Phase 3 scope. Set UDO_WHATSAPP_DRIVER=fake or bind a Cloud implementation.');
    }
}
