<?php

namespace App\Services\WhatsApp;

use App\Contracts\WhatsAppGateway;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;

class CloudWhatsAppGateway implements WhatsAppGateway
{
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
        $components = [];

        if ($placeholders !== []) {
            $parameters = [];
            foreach ($placeholders as $name => $value) {
                $parameter = ['type' => 'text', 'text' => (string) $value];
                if ($namedParameters) {
                    $parameter['parameter_name'] = $name;
                }
                $parameters[] = $parameter;
            }

            $components[] = ['type' => 'body', 'parameters' => $parameters];
        }

        foreach ($quickReplies as $index => $payload) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'quick_reply',
                'index' => (string) $index,
                'parameters' => [['type' => 'payload', 'payload' => $payload]],
            ];
        }

        $send = function (?string $mediaId = null) use ($to, $templateName, $language, $components, $media): WhatsAppSendResult {
            if ($mediaId !== null && $media !== null) {
                $type = $media['file_type'] === 'pdf' ? 'document' : 'image';
                $attachment = ['id' => $mediaId];
                if ($type === 'document') {
                    $attachment['filename'] = $media['filename'];
                }

                array_unshift($components, [
                    'type' => 'header',
                    'parameters' => [['type' => $type, $type => $attachment]],
                ]);
            }

            return $this->sendMessage($to, 'template', [
                'name' => $templateName,
                'language' => ['code' => $language],
                ...($components === [] ? [] : ['components' => $components]),
            ]);
        };

        return $media === null
            ? $send()
            : $this->withMedia($media['disk'], $media['storage_key'], $media['filename'], $media['file_type'], $send, $authorizeDispatch, $clearAuthorization);
    }

    public function sendInteractiveList(string $to, string $body, string $buttonText, array $sections): WhatsAppSendResult
    {
        return $this->sendMessage($to, 'interactive', [
            'type' => 'list',
            'body' => ['text' => $body],
            'action' => ['button' => $buttonText, 'sections' => $sections],
        ]);
    }

    public function sendReplyButtons(string $to, string $body, array $buttons): WhatsAppSendResult
    {
        return $this->sendMessage($to, 'interactive', [
            'type' => 'button',
            'body' => ['text' => $body],
            'action' => [
                'buttons' => array_map(fn (array $button): array => ['type' => 'reply', 'reply' => $button], $buttons),
            ],
        ]);
    }

    public function sendText(string $to, string $body): WhatsAppSendResult
    {
        return $this->sendMessage($to, 'text', ['body' => $body]);
    }

    public function sendUrlButton(string $to, string $body, string $label, string $url): WhatsAppSendResult
    {
        return $this->sendMessage($to, 'interactive', [
            'type' => 'cta_url',
            'body' => ['text' => $body],
            'action' => [
                'name' => 'cta_url',
                'parameters' => ['display_text' => $label, 'url' => $url],
            ],
        ]);
    }

    public function sendDocument(string $to, string $disk, string $storageKey, string $filename, ?string $caption = null, ?Closure $authorizeDispatch = null, ?Closure $clearAuthorization = null): WhatsAppSendResult
    {
        return $this->withMedia($disk, $storageKey, $filename, 'pdf', fn (string $id): WhatsAppSendResult => $this->sendMessage($to, 'document', array_filter([
            'id' => $id,
            'filename' => $filename,
            'caption' => $caption,
        ], fn ($value): bool => $value !== null)), $authorizeDispatch, $clearAuthorization);
    }

    public function sendImage(string $to, string $disk, string $storageKey, ?string $caption = null, ?Closure $authorizeDispatch = null, ?Closure $clearAuthorization = null): WhatsAppSendResult
    {
        return $this->withMedia($disk, $storageKey, basename($storageKey), 'image', fn (string $id): WhatsAppSendResult => $this->sendMessage($to, 'image', array_filter([
            'id' => $id,
            'caption' => $caption,
        ], fn ($value): bool => $value !== null)), $authorizeDispatch, $clearAuthorization);
    }

    private function withMedia(string $disk, string $storageKey, string $filename, string $fileType, Closure $send, ?Closure $authorizeDispatch, ?Closure $clearAuthorization = null): WhatsAppSendResult
    {
        $filesystem = Storage::disk($disk);
        try {
            $mimeType = $filesystem->mimeType($storageKey);
            $allowedTypes = match ($fileType) {
                'pdf' => ['application/pdf'],
                'image' => ['image/jpeg', 'image/png'],
                default => [],
            };
            if (! in_array($mimeType, $allowedTypes, true)) {
                return WhatsAppSendResult::permanentFailure('media_type_unsupported', 'The approved catalog file has an unsupported media type.');
            }

            $fileMtime = $filesystem->lastModified($storageKey);
            $fileSize = $filesystem->size($storageKey);
        } catch (FilesystemException) {
            return WhatsAppSendResult::permanentFailure('media_unavailable', 'The approved catalog file could not be read.');
        }

        $cacheKey = $this->mediaCacheKey($disk, $storageKey, $filename, $mimeType, $fileMtime, $fileSize);
        $cacheTtlMinutes = max(0, (int) config('udo.whatsapp_media_cache_ttl_minutes', 28800));
        $cachedMediaId = $cacheKey !== null && $cacheTtlMinutes > 0 ? Cache::get($cacheKey) : null;

        if (is_string($cachedMediaId) && trim($cachedMediaId) !== '') {
            if ($authorizeDispatch !== null) {
                $blocked = $authorizeDispatch();
                if ($blocked !== null) {
                    return $blocked;
                }
            }

            $result = $send($cachedMediaId);
            if ($result->accepted || ! in_array($result->errorCode, ['131052', '131053'], true)) {
                return $result;
            }

            Cache::forget($cacheKey);
            $clearAuthorization?->__invoke();
            $reupload = $this->uploadMedia($filesystem, $storageKey, $filename, $mimeType);
            if (! $reupload->accepted) {
                return $reupload;
            }
            if ($authorizeDispatch !== null) {
                $blockedAfterReupload = $authorizeDispatch();
                if ($blockedAfterReupload !== null) {
                    return $blockedAfterReupload;
                }
            }
            if ($cacheTtlMinutes > 0) {
                Cache::put($cacheKey, $reupload->providerId, now()->addMinutes($cacheTtlMinutes));
            }

            return $send($reupload->providerId);
        }

        $upload = $this->uploadMedia($filesystem, $storageKey, $filename, $mimeType);
        if (! $upload->accepted) {
            return $upload;
        }

        if ($authorizeDispatch !== null) {
            $blocked = $authorizeDispatch();
            if ($blocked !== null) {
                return $blocked;
            }
        }

        if ($cacheKey !== null && $cacheTtlMinutes > 0) {
            Cache::put($cacheKey, $upload->providerId, now()->addMinutes($cacheTtlMinutes));
        }

        return $send($upload->providerId);
    }

    private function uploadMedia(Filesystem $filesystem, string $storageKey, string $filename, string $mimeType): WhatsAppSendResult
    {
        try {
            $stream = $filesystem->readStream($storageKey);
        } catch (FilesystemException) {
            $stream = null;
        }

        if (! is_resource($stream)) {
            return WhatsAppSendResult::permanentFailure('media_unavailable', 'The approved catalog file could not be read.');
        }

        try {
            $upload = $this->request(fn (PendingRequest $request): Response => $request
                ->attach('file', $stream, $filename, ['Content-Type' => $mimeType])
                ->post('media', ['messaging_product' => 'whatsapp', 'type' => $mimeType]), 'id');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (! $upload->accepted) {
            // Uploading a file cannot deliver a message. Retrying preparation is safe.
            if ($upload->outcomeUncertain || $upload->errorCode === 'cloud_receipt_missing') {
                return WhatsAppSendResult::transientFailure('media_upload_unconfirmed', 'Media upload could not be confirmed.');
            }

            return $upload;
        }

        return $upload;
    }

    private function mediaCacheKey(string $disk, string $storageKey, string $filename, string $mimeType, int $mtime, int $size): ?string
    {
        $phoneNumberId = (string) config('udo.whatsapp_phone_number_id');
        if (! ctype_digit($phoneNumberId)) {
            return null;
        }

        return 'udo:whatsapp-media:v1:'.hash('sha256', json_encode([
            $phoneNumberId,
            $disk,
            $storageKey,
            $filename,
            $mimeType,
            $mtime,
            $size,
        ], JSON_THROW_ON_ERROR));
    }

    private function sendMessage(string $to, string $type, array $message): WhatsAppSendResult
    {
        return $this->request(fn (PendingRequest $request): Response => $request->post('messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => ltrim($to, '+'),
            'type' => $type,
            $type => $message,
        ]), 'messages.0.id');
    }

    private function request(Closure $send, string $idPath): WhatsAppSendResult
    {
        $version = (string) config('udo.whatsapp_graph_version');
        $phoneNumberId = (string) config('udo.whatsapp_phone_number_id');
        $token = (string) config('udo.whatsapp_access_token');

        if (! preg_match('/\Av[1-9]\d*\.\d+\z/', $version) || ! ctype_digit($phoneNumberId) || trim($token) === '') {
            return WhatsAppSendResult::permanentFailure('cloud_not_configured', 'WhatsApp Cloud API credentials or Graph API version are missing or invalid.');
        }

        try {
            $response = $send(Http::baseUrl("https://graph.facebook.com/{$version}/{$phoneNumberId}/")
                ->withToken($token)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(12));
        } catch (ConnectionException) {
            return WhatsAppSendResult::transientFailure('cloud_connection_failed', 'Could not reach the WhatsApp Cloud API.', outcomeUncertain: true);
        }

        $id = $response->json($idPath);
        if ($response->successful() && is_string($id) && trim($id) !== '') {
            return WhatsAppSendResult::accepted($id);
        }

        $providerCode = $response->json('error.code');
        $numericCode = is_numeric($providerCode) ? (int) $providerCode : null;
        $code = $numericCode === null ? 'cloud_http_'.$response->status() : (string) $numericCode;

        if ($response->successful()) {
            return WhatsAppSendResult::permanentFailure('cloud_receipt_missing', 'WhatsApp returned a successful HTTP response without a receipt ID.');
        }

        if ($response->serverError()
            || in_array($response->status(), [408, 429], true)
            || $response->json('error.is_transient') === true
            || in_array($numericCode, [4, 80007, 130429, 131000, 131016, 131056], true)) {
            return WhatsAppSendResult::transientFailure($code, 'WhatsApp Cloud API returned a temporary error.',
                outcomeUncertain: $response->serverError() || $response->status() === 408);
        }

        return WhatsAppSendResult::permanentFailure($code, 'WhatsApp Cloud API rejected the request.');
    }
}
