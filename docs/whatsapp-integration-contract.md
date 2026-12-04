# CAI Mahindra UDO — WhatsApp Cloud API Integration Contract (Phase 3)

This document defines the boundary between the CAI Mahindra UDO Laravel backend and the Meta WhatsApp Business Cloud API driver to be implemented by the WhatsApp integration developer.

## 1. Driver Binding & Configuration

- `App\Contracts\WhatsAppGateway` is bound as a singleton in [AppServiceProvider.php](../app/Providers/AppServiceProvider.php) based on `config('udo.whatsapp_driver')` (`UDO_WHATSAPP_DRIVER`):
  - `fake` (default): binds `App\Services\WhatsApp\FakeWhatsAppGateway`.
  - `cloud`: currently binds `App\Services\WhatsApp\CloudWhatsAppGatewayStub`, which throws `LogicException` (`NotImplemented`). Replace this binding with the real Meta Cloud API implementation when ready.
- Required environment variables in [.env.example](../.env.example):
  - `UDO_WHATSAPP_DRIVER=fake|cloud`
  - `UDO_WHATSAPP_APP_SECRET` — Meta app secret used to verify `X-Hub-Signature-256` on `POST /api/v1/webhooks/whatsapp`.
  - `UDO_WHATSAPP_VERIFY_TOKEN` — verification token matched on `GET /api/v1/webhooks/whatsapp`.
  - `UDO_CATALOG_DISK=local` — private filesystem disk storing approved PDF/image catalog assets (`storage/app/private`).

## 2. `WhatsAppGateway` Interface

All methods take an E.164 recipient (`+91...`) and must return `App\Services\WhatsApp\WhatsAppSendResult`:

- `WhatsAppSendResult::accepted(string $providerId)` — returns the Meta message ID (`wamid...`).
- `WhatsAppSendResult::transientFailure(string $errorCode, string $errorMessage)` — network timeout, HTTP `429`, HTTP `5xx`, or transient Meta error. `SendWhatsAppMessageJob` retries with backoff `[30s, 120s, 300s]` up to 4 total attempts.
- `WhatsAppSendResult::permanentFailure(string $errorCode, string $errorMessage)` — invalid number, blocked template, policy rejection (`4xx`). `SendWhatsAppMessageJob` marks `message_logs.status = 'failed'` immediately without retrying.

### Methods to Implement

1. `sendTemplate(string $to, string $templateName, string $language, array $placeholders = [], ?array $media = null): WhatsAppSendResult`
   - Sends an approved Meta template (`templateName`, `language`) with ordered/named parameter values from `$placeholders`.
   - When `$media` is non-null (`['file_type' => 'pdf'|'image', 'disk' => string, 'storage_key' => string, 'filename' => string]`), upload/attach the private file via Meta Media API (do NOT expose an unauthenticated public URL).
2. `sendInteractiveList(string $to, string $body, string $buttonText, array $sections): WhatsAppSendResult`
   - Sends an in-session interactive list message (`sections[]`: `title`, `rows[]` with `id`, `title`, optional `description`).
3. `sendReplyButtons(string $to, string $body, array $buttons): WhatsAppSendResult`
   - Sends in-session quick-reply buttons (`buttons[]`: `id`, `title`), used for the test-drive Yes/No prompt (`test_drive_yes`, `test_drive_no`).
4. `sendDocument(string $to, string $disk, string $storageKey, string $filename, ?string $caption = null): WhatsAppSendResult`
   - Reads the approved PDF from private disk `$disk` at `$storageKey`, transfers it via Meta Media API, and sends a session document message.
5. `sendImage(string $to, string $disk, string $storageKey, ?string $caption = null): WhatsAppSendResult`
   - Reads the approved image from private disk `$disk` at `$storageKey`, transfers it via Meta Media API, and sends a session image message.

## 3. Logical Templates & Placeholders

Logical template names are resolved via `app_settings.template_map` in [TemplateRegistry.php](../app/Services/TemplateRegistry.php). If a logical key is unmapped or empty, sending is blocked and logged (`error_code = 'template_unmapped'`).

| Logical name | Trigger | Delivery rule | Placeholders |
| --- | --- | --- | --- |
| `first_contact` | `LeadCaptured` event (after commit) | Always approved Meta template | `driver_name`, `stand_name` |
| `catalog` | Model selected (`whatsapp_sent -> model_selected`) | Session media (`sendDocument` / `sendImage`) if last inbound `< 24h`; else approved template + `$media` | `driver_name`, `model_name` (+ approved `CatalogAsset` media) |
| `test_drive_question` | Catalog accepted (`model_selected -> catalog_sent`) | Session `sendReplyButtons` (`test_drive_yes` / `test_drive_no`) if last inbound `< 24h`; else approved template | `driver_name`, `model_name` |
| `test_drive_confirmation` | Test drive slot assigned / rescheduled (`test_drive_scheduled`) | Approved Meta template | `driver_name`, `date` (`YYYY-MM-DD`), `time_slot`, `showroom_name`, `showroom_address` |
| `decline_thanks` | Test drive declined (`catalog_sent -> test_drive_declined`) | Approved Meta template | `driver_name`, `referral_link` (empty string `""` until Phase 4) |

## 4. `InboundMessageHandler` Contract & Webhook Behavior

`POST /api/v1/webhooks/whatsapp` ([WhatsAppWebhookController.php](../app/Http/Controllers/Api/WhatsAppWebhookController.php)) verifies `X-Hub-Signature-256` using HMAC-SHA256 with `UDO_WHATSAPP_APP_SECRET`, updates `message_logs` for `statuses[]` (`sent`, `delivered`, `read`, `failed`), and delegates each inbound message to `App\Services\InboundMessageHandler::handle(string $providerMessageId, string $waNumber, string $type, array $payload): string`:

- `providerMessageId`: Meta `messages[].id` (`wamid...`). Deduplicated via `UNIQUE(direction, provider_id)` on `message_logs`.
- `waNumber`: Meta `messages[].from` (digits or E.164; normalized via `MobileNumber::normalize()`).
- `type`: `'text' | 'interactive' | 'button'`.
- `payload`: normalized array with keys:
  - `text` / `body` (text body)
  - `list_reply_id`, `list_reply_title` (from `interactive.list_reply`, e.g. `model_select:UDO` or `UDO`)
  - `button_id`, `button_title` (from `interactive.button_reply` or `button`, e.g. `test_drive_yes`, `test_drive_no`)

### Guarantees Enforced by the Backend

- Every inbound message logged refreshes the 24-hour customer-service window (`message_logs.sent_at`).
- `STOP`, `stop`, and `unsubscribe` are handled in **any** status: records `consents.withdrawn_at` + `withdraw_reason`, hashes E.164 into `suppressions`, blocks future sends, and moves lead to `lost` (except `purchased`, which stays `purchased` while still suppressing and auditing).
- `SendWhatsAppMessageJob` re-checks consent, suppression, non-`lost` status, and `catalog_assets.approved` at runtime before calling `WhatsAppGateway`.
