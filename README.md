# CAI Mahindra UDO

Phase 1 establishes the standalone Laravel web and REST application, its MySQL schema, and the Android-first Flutter app in `mobile/`.

## Local setup

1. Use PHP 8.2+ with `pdo_mysql`, Composer, MySQL 8, and Flutter with its Android toolchain. Run `composer install` from the repository root.
2. Create dedicated MySQL schemas `cai_mahindra_udo_dev` and `cai_mahindra_udo_test`. Grant `udo_dev` access to the development schema and `udo_test` access to the test schema. Give each account a distinct password and schema-scoped privileges only. This workspace's verification instance listens on loopback port 33317 and uses the ignored `.local/mysql` data directory.
3. Copy `.env.example` to `.env` and `.env.testing.example` to `.env.testing`. Supply each schema's connection details. For local sign-in, set `APP_ENV=local` and `UDO_AUTH_MODE=local-password` in `.env`. Set `SESSION_SECURE_COOKIE=false` only when using plain HTTP locally.
4. Generate separate keys with `php artisan key:generate` and `php artisan key:generate --env=testing`. Run `php artisan migrate --seed` against the dedicated development database. The seed creates an empty threshold record and leaves staff and operational master data to the operator.
5. Run `php artisan udo:bootstrap-admin` and supply the local admin's name, E.164 mobile number, and a password of exactly 8 digits or at least 12 characters. Run `php artisan serve --host=127.0.0.1 --port=8000` and open `http://127.0.0.1:8000/login`.

To restart the existing workspace-local MySQL on Windows from the repository root:

```powershell
$udoData = (Resolve-Path '.local/mysql').Path
mysqld --no-defaults "--datadir=$udoData" --bind-address=127.0.0.1 --port=33317 --mysqlx=OFF --console
```

## Verification and Android

```text
composer test
php vendor/bin/pint --test
cd mobile
flutter pub get
flutter analyze
flutter test
flutter build apk --debug --dart-define=UDO_API_BASE_URL=http://10.0.2.2:8000
```

PHP tests refresh the dedicated test schema and check its identity before migrations. The Android emulator reaches a host-local Laravel server at `10.0.2.2`. The APK is written to `mobile/build/app/outputs/flutter-apk/app-debug.apk`. The mobile app uses the local sign-in contract and stores its bearer token in encrypted device storage. It validates the saved session when reopened and clears it on sign-out or server rejection.

## Phase 1 REST contracts

Routes below use the `/api/v1` prefix. Send JSON bodies and use `Authorization: Bearer <token>` for authenticated requests. Responses wrap a record in `data`. List responses include `data`, `links`, and `meta`. Signed-out or invalid-token requests return 401, prohibited roles return 403, unavailable records return 404, and validation failures return 422 with field errors.

| Method and path | Access and payload |
| --- | --- |
| `POST /auth/login` | Salesperson mobile sign-in in local/test only. Admin and showroom staff sign in on the web. Send `mobile` (10-digit Indian number normalized to `+91`, or E.164) and `password`. Returns a persistent bearer token, `expires_at: null`, and staff profile. Sign-in is rate-limited and returns 503 while production authentication is pending. |
| `GET /me`, `POST /auth/logout` | Authenticated staff profile and token revocation. Logout returns 204. |
| `GET /stands`, `GET /stands/{id}` | Administrators and salespeople can read active stands. The list supports `query` (`search` alias) by name/locality, `category` (`weak`, `hot`, plus `warm` when `UDO_WARM_CATEGORY_ENABLED=true`), and `page`. |
| `GET /admin/users`, `GET /admin/users/{id}`, `POST /admin/users`, `PATCH /admin/users/{id}` | Admin only. Fields include `name`, `mobile` (normalized to E.164), `role`, optional `showroom_id`, and `active`. Local/test password provisioning also accepts `password` and `password_confirmation`. |
| `GET /admin/showrooms`, `GET /admin/showrooms/{id}`, `POST /admin/showrooms`, `PATCH /admin/showrooms/{id}` | Admin only. Fields include `name`, `address`, optional `lat`/`lng`, optional `hours_json`, and `active`. |
| `GET /admin/stands`, `GET /admin/stands/{id}`, `POST /admin/stands`, `PATCH /admin/stands/{id}` | Admin only. Fields include `name`, `locality`, optional `lat`/`lng`, `auto_count`, optional `notes`, and `active`. Returns calculated `category` or `null`. |
| `GET /admin/settings/stand-thresholds`, `PATCH /admin/settings/stand-thresholds` | Admin only. Submit both `weak_max` and `hot_min` together; `warm_max` requires `UDO_WARM_CATEGORY_ENABLED=true`. Counts outside the configured ranges have a null category. |

Successful creates return 201. To deactivate a master record, patch its `active` field. Deactivation preserves references and audit history. Thresholds recalculate on read. The application stores timestamps in UTC (`+00:00` MySQL session), displays operational timestamps in `Asia/Kolkata`, correlates requests via `X-Request-Id`, and emits structured redacted JSON logs. Showroom staff access is opt-in via `UDO_SHOWROOM_STAFF_ENABLED` and requires an assigned, active showroom. Booking and attendance permissions are future decisions.

## WhatsApp staging

The [WhatsApp Cloud API integration guide](docs/whatsapp-integration-contract.md) covers Meta setup, approved template mappings, the queue worker, webhooks and staging verification.

## Operations settings

- **Staff authentication.** Keep `UDO_AUTH_MODE=local-password` confined to local or test environments. For OTP, set `UDO_AUTH_MODE=otp`, `UDO_OTP_DELIVERY_URL`, and `UDO_OTP_DELIVERY_TOKEN` only after approving the SMS delivery service. Laravel sends an authenticated HTTPS POST with `mobile`, `otp`, and `expires_in`. The service must deliver the code without logging it and return a 2xx response when accepted. Codes expire after five minutes and can only be used once.
- **Referrals.** Set `UDO_REFERRAL_INTAKE=web` to use the expiring public form or `whatsapp` for the signed click-to-chat opt-in. Set `UDO_REFERRAL_LINK_DAYS` for the approved link lifetime. Public referral intake requires its own approved first-contact template. Copy a link from the lead's admin referral view or send it through the WhatsApp decline flow. Referrer notices and the link after a booking require explicit enablement and approved copy.
- **Bookings.** `UDO_SLOT_STRATEGY=staff_assigned` remains the default. For `fixed_next_day`, set the client-approved `UDO_FIXED_BOOKING_SHOWROOM_ID` and add availability in **Test drives → Available slots**. The exact next-day local time is used only when a matching slot is available. `driver_picked` offers configured future slots during an open WhatsApp conversation. Staff assignment remains available when a matching slot cannot be reserved. Booking confirmation still requires an approved template.
- **Payouts.** Enter client-approved INR amounts in **Workspace settings**. Entitlements with no amount remain pending. Staff can record a payment reference after approval. The application records decisions and payment references without moving money.
- **Data rights.** Admins can export a lead's data, correct the lead's name, and anonymize its contact record after verifying a request. Suppression and transaction references are retained. With an approved retention period, run `php artisan udo:review-lead-retention` to preview eligible cases. Applying a reviewed run requires the `--apply` flag and the approving `--admin-id`. Confirm backup and historical-record handling before release.

## Salesperson notifications

The mobile inbox shows new QR leads and confirmed test-drive bookings for the assigned salesperson. The bell shows the unread count. Opening an alert marks it read and opens its lead. Booking alerts appear after the lead reaches `test_drive_scheduled`.

Android push is optional. Use an approved Firebase project with the Android app ID `com.anhet.cai_mahindra_udo`. Apply the database migrations, run the Laravel queue worker, and set `UDO_FCM_ENABLED=true` and `UDO_FCM_PROJECT_ID` on the server. Use Application Default Credentials or set `UDO_FCM_CREDENTIALS` to an approved service-account JSON file stored outside the repository and public directory. Keep the service-account key server-side.

Build the Android app with the project's public Firebase options and the normal API URL.

```text
flutter build apk --release \
  --dart-define=UDO_API_BASE_URL=<API_URL> \
  --dart-define=UDO_FCM_PROJECT_ID=<FIREBASE_PROJECT_ID> \
  --dart-define=UDO_FCM_APP_ID=<FIREBASE_ANDROID_APP_ID> \
  --dart-define=UDO_FCM_SENDER_ID=<FIREBASE_SENDER_ID> \
  --dart-define=UDO_FCM_API_KEY=<FIREBASE_ANDROID_API_KEY>
```

Push registration requires a signed-in salesperson and Android notification permission. Sign-out removes the server-side registration for that session. The phone alert contains generic text. Lead details are available in the authenticated inbox. [Firebase setup](https://firebase.google.com/docs/cloud-messaging/flutter/get-started) · [FCM HTTP v1](https://firebase.google.com/docs/cloud-messaging/send/v1-api)

## Requirements traceability

The [Requirement Traceability Matrix](docs/REQUIREMENTS_TRACEABILITY_MATRIX.md) is the canonical inventory, Phase 1 audit report, and roadmap reconciliation. It links each requirement to its source, phase, implementation, verification evidence, and open decisions. The original UDO requirements govern scope and acceptance. The MVP plan and roadmap govern sequencing.

See the [shared UI design guidelines and Phase 1 screenshots](docs/UI_DESIGN_GUIDELINES.md) for the Laravel and Flutter presentation standards.
