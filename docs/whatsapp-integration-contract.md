# WhatsApp Cloud API integration

Laravel runs the Phase 3 QR, catalog, and test-drive journey through `WhatsAppGateway`. The default `fake` driver records test sends locally. The `cloud` driver uses Meta's Graph API for messages and private catalog uploads.

## Staging setup

1. Use a Meta test sender or a dedicated staging sender and registered test recipients. Add the phone number ID, bearer access token, exact supported Graph version (for example, `v24.0`), Meta app secret, and an independent webhook verify token to the staging environment. The phone number ID is a Graph resource ID. The WABA identifier in admin settings records the Business Account.
2. Set `UDO_WHATSAPP_PHONE_NUMBER_ID`, `UDO_WHATSAPP_ACCESS_TOKEN`, `UDO_WHATSAPP_GRAPH_VERSION`, `UDO_WHATSAPP_APP_SECRET`, and `UDO_WHATSAPP_VERIFY_TOKEN` on the server. Expose `/api/v1/webhooks/whatsapp` on HTTPS, verify the callback and subscribe the app to the WABA's `messages` webhook field.
3. Apply Laravel migrations. Use the existing database queue with a running Laravel queue worker and a shared cache that supports locks. Keep the worker timeout below the queue's retry interval (defaults 60 and 90 seconds). Restart workers when changing cached configuration.
4. Load the approved consent text and English catalog for active model code `UDO`. Map exact template names and language codes in admin WhatsApp settings. Confirm the template components below against the approved versions. Set `UDO_WHATSAPP_DRIVER=cloud` in staging once these prerequisites are in place.
5. To hold business-initiated sends until Meta approves their mapped templates, set `UDO_WHATSAPP_WABA_ID` to the connected account and run `php artisan schedule:run` every minute. The access token needs template read permission. The scheduler queues eligible new QR leads after approval and resumes messages waiting for a mapped template, including a test-drive confirmation after a slot is assigned. Open-session messages can send through the queue without waiting for template review. Consent, opt-out, and duplicate-send checks still apply.
6. For WhatsApp-only referrals, configure `UDO_WHATSAPP_REFERRAL_NUMBER` with the sender number in international digits. A decline in the service window includes a signed click-to-chat link. The referred driver supplies their name and sends the prefilled consent wording from their own WhatsApp number. The webhook records the active consent version and first referrer, then queues the UDO menu in that conversation. The server rejects edited consent, self-referrals, duplicates, and suppressed numbers. The link uses the current consent version and stops being valid when that version changes.

[Meta WhatsApp Business Platform](https://developers.facebook.com/documentation/business-messaging/whatsapp/overview/) · [Meta webhook setup](https://developers.facebook.com/docs/graph-api/webhooks/getting-started/)

## Template components

Use positional body parameters in the listed order. Booking confirmation uses named body parameters. The first-contact and fallback Yes/No templates require quick-reply buttons in the listed order. Client-approved customer messages include an opt-out line. The UDO catalog may be an approved PDF, JPEG, or PNG. Match the fallback template header to the asset type.

| Settings key | Body order | Additional components |
| --- | --- | --- |
| `first_contact` | Driver name, stand name | Index 0 **Mahindra UDO**. With approval monitoring enabled, `open_udo_menu` sends the single-model session list after the reply. Existing deployments use `model_select:UDO`. |
| `catalog_pdf` or `catalog_image` | Driver name, model name | DOCUMENT or IMAGE header, respectively. The legacy `catalog` mapping is used when a type-specific entry is absent. |
| `test_drive_question` | Driver name, model name | Index 0 **Yes**, payload `test_drive_yes`. Index 1 **No**, payload `test_drive_no`. |
| `test_drive_confirmation` | `driver_name`, `date`, `time_slot`, `showroom_name`, `showroom_address` | Set template parameter format to Named. |
| `decline_thanks` | Driver name | Phase 3 thank-you copy. The unique referral link is part of Phase 4. |

Catalog and question sends use session media or buttons when the latest inbound message is less than 24 hours old. A fallback mapping is optional for those session sends. For sends outside the window, or when Meta reports a closed window, configure the corresponding approved fallback template. Catalog files stay on the private disk. The gateway uploads them via Meta's media endpoint and attaches the returned ID. On 7 December 2026, staging used the user-approved English brochure from Mahindra's UDO product page and received Meta read receipts for the catalog and the Yes/No prompt. [Mahindra UDO product page](https://mahindralastmilemobility.com/udo)

## Optional approved-source FAQs

The original requirements invite customer questions after the catalog (§08, p. 9). The FAQ feature is an approved addition to Phase 3. English questions can receive an informational reply after catalog delivery. Laravel still handles model selection, Yes/No, booking, and opt-out. Replies use session text, require active consent and an open 24-hour window, and carry the STOP line. An expired FAQ reply is dropped.

1. Prepare a reviewed English knowledge file at `storage/app/private/udo-faq.json`. Give each entry an ID, a source reference, sample phrasings, and customer-facing passages. Put the shortest standalone answer first. Use only approved business content. Change the version when replacing a reviewed revision. The sample schema below is synthetic and should only be used for testing.
2. Enable `UDO_WHATSAPP_FAQ_ENABLED=true` in the test environment. Add the approved OpenAI model in `UDO_FAQ_OPENAI_MODEL` and its server-side key in `UDO_FAQ_OPENAI_API_KEY` to test AI-assisted composition. With those settings empty, Laravel returns the first approved passage for a matched FAQ. Reload config and restart the worker after changes.
3. After receiving the catalog as a test driver, send a supported question with different wording, then ask a question outside the approved file. Confirm the first reply uses approved passages and the second directs the driver to staff. Send **Yes** and verify it still creates one request. Send **STOP** last and verify further FAQ replies are suppressed.

```json
{
  "version": "synthetic-v1",
  "entries": [
    {
      "id": "test_drive_checklist",
      "source": "Synthetic test fixture",
      "questions": ["What paperwork should I bring?", "Which documents are required?"],
      "passages": [
        "Check the test-drive checklist with the test team.",
        "The test team can clarify the checklist."
      ]
    }
  ]
}
```

Laravel looks for a sufficiently strong, unambiguous match across the approved phrasings. It queues the matched entry and file revision. The optional OpenAI call receives the matching approved phrasing and passages, with `store: false`. The model returns passage indices, which Laravel validates before assembling the reply. Customer text, names, phone numbers, and chat history stay out of that call. A provider failure falls back to the first approved passage. A missing, ambiguous, or replaced source gets a reply directing the driver to staff. [OpenAI Responses API](https://developers.openai.com/api/reference/resources/responses/methods/create) · [Structured output guide](https://developers.openai.com/api/docs/guides/structured-outputs)

Activate for customers after approval of the FAQ content, processing configuration, and live WhatsApp verification. The deployment flag defaults to off.

## Callbacks, retries and staging evidence

- Verify callbacks with HMAC-SHA256 over the raw webhook request. Cloud mode processes payloads for the configured sender. Inbound Meta message IDs are deduplicated, and Meta timestamps determine when the 24-hour window applies.
- Outbound records distinguish Meta acceptance (`sent`) from `delivered`, `read`, and `failed` callbacks. The queue retries transient failures with 30, 120 and 300 second backoff. Consent, suppression, and catalog approval are checked again before each queue attempt. Cloud API timeouts can leave the provider outcome uncertain. A retry may duplicate a send if Meta accepted the original request and the response never reached Laravel.
- Staff slot assignment stores the slot and queues its WhatsApp confirmation. The current confirmation advances the lead to `test_drive_scheduled` after provider acceptance. Staff can see the latest confirmation status on the test-drive list and API.
- Capture staging evidence for QR consent and attribution, the UDO reply, private media and Yes/No, confirmation, STOP, a callback retry, and both sides of the 24-hour boundary. Verify staff permissions and review screenshots with synthetic data before signing off Phase 3. Live account details, approved copy and assets, staging delivery and production activation are pending.
