# Mahindra UDO CRM — Final Independent End-to-End Compliance, Scope & Acceptance Audit

## 1. Executive Audit Verdict

- **Audit Date**: 2026-12-16
- **Workspace & Branch**: `Anees-Crm`
- **Audited Code Checkpoint**: **`6c14b9cb65570772fb35c1e11d390945b4ab2938`** (`6c14b9c` — integrates `origin/main` `d01e873..e50358e` plus provider-independent VAHAN readiness and VAHAN/WhatsApp end-to-end tests; excludes Laravel Boost/AI scaffolding and local secrets)
- **Live Staging Environment**: AWS EC2 `i-0768efb8735b21ab0` (`ap-south-1`, `https://13.204.201.20`), backed up at `/var/backups/mahindra-6c14b9c.N9Co5Slg`, running checkpoint `6c14b9c` cleanly (`HTTPS_LOGIN=200`, `jobs=0`, `leads_count=22`).
- **Authorized Baseline Documents**:
  1. `UDO_Mahindra_Final_Change_Requirements_Development_Team.pdf` (5-page Client Change Requirements & Handover, §§1–17)
  2. [UDO_Mahindra_Implementation_Plan.md](file:///C:/Users/shaik/Desktop/Anhet%20WorkSpace/Project%20Documentation/UDO_Mahindra_Implementation_Plan.md) (§§1–9)
  3. [CAI_Mahindra_UDO_Dev_Requirements.pdf](file:///C:/Users/shaik/Desktop/Anhet%20WorkSpace/Project%20Documentation/CAI_Mahindra_UDO_Dev_Requirements.pdf) (18-page baseline specification)
  4. Approved repository contracts: [AGENTS.md](../AGENTS.md), [REQUIREMENTS_TRACEABILITY_MATRIX.md](REQUIREMENTS_TRACEABILITY_MATRIX.md), [FINAL_PROJECT_REQUIREMENTS_COMPLIANCE_REPORT.md](FINAL_PROJECT_REQUIREMENTS_COMPLIANCE_REPORT.md), [STAGING_MANUAL_ACCEPTANCE_REPORT.md](STAGING_MANUAL_ACCEPTANCE_REPORT.md), [dashboard-metrics.md](dashboard-metrics.md), and [whatsapp-integration-contract.md](whatsapp-integration-contract.md).

### Summary Compliance Posture

- **Documented Mandatory Scope**: **`80 / 80` (`100.0%`)** implemented and verified in automated regression (`173 tests, 2,418 assertions` PHPUnit + `25 / 25` Flutter widget tests) and core staging/emulator checks.
- **Documented PDF Scope (excluding unapproved Plan §6#13 vernacular/offline)**: **`87 / 90` (`96.67%`)** fully implemented (`AUD-QR-07` provider-independent readiness implemented while external VAHAN API contract remains blocked on Clarification #1; `AUD-LM-07` backward-edit policy awaits Clarification #7; `AUD-DB-08` metric dictionary awaits Clarification #12 sign-off).
- **All 92 Matrix Requirements (`AUD-*`)**: **`87 / 92` (`94.57%`)** fully implemented (`88 / 92` counting `AUD-QR-07` application-side readiness).
- **Reverse Scope Audit Verdict**: **`100%` Scope-Compliant**. Zero unapproved business modules were fabricated or left active. Baseline optional features (FAQ/AI helper, OTP login, FCM push, Showroom Staff, Warm Stand Category, Visit GPS, Observed Auto Count, and VAHAN Gateway) remain strictly disabled behind explicit configuration flags (`false` / `local-password`).
- **Physical / Live UAT Completion Verdict**: **STAGING DEPLOYED (`6c14b9c`), PARTIAL PHYSICAL UAT REMAINING**. Automated, emulator UI, and live Meta template verification (`15 / 15` `APPROVED`, `18` mapped keys) are complete; live physical phone WhatsApp C3b (`No` x3 + referral) -> C3c (`STOP`) on `+918080811780`, physical phone camera vehicle plate photo test, and physical outdoor GPS capture remain for final hands-on sign-off.
- **Production Go-Live Verdict**: **NOT READY** until physical UAT (`C3b`, `C3c`, camera OCR, outdoor GPS), Section 16 client confirmations (`#1–#14`), production TLS/domain/credentials, and production-scale database backup/migration rehearsal are signed off.

---

## 2. Forward Scope Audit (5-Page Client PDF §§1–17 + Baseline)

Every section of `UDO_Mahindra_Final_Change_Requirements_Development_Team.pdf` was audited against the live implementation:

| Section | Documented Requirement | Implementation & Staging Evidence | Status |
| --- | --- | --- | --- |
| **§1** | Lead classification (`E / T / B / R`), Admin-only edit (pending backward rules), transition history | `LeadClassification` enum (`E`, `T`, `B`, `R`), `LeadStateMachine` (`E->T`, `->R`), `LeadClassificationController` gated by `view-all-leads-reports` (Admin-only; `Manager` excluded pending §16#7), `AuditLog` history rendered in `master/leads/show.blade.php` (expanded `lead-detail__actions` layout verified in `e50358e` on EC2) | **Implemented** (`AUD-LM-07` conditional policy §16#7) |
| **§2** | General & Stand QR, optional Stand dropdown/policy, Camera Plate OCR, VAHAN readiness | `QrTokenService`, `GeneralQrController`, `VisitQrController`, `PublicQrLeadController`, `QrPlateScanController` (`tesseract 5.3.4` `--psm 11` + bounded `--psm 6` fallback, `>1` ambiguity rejection), `qr-form.blade.php` (`Select an Auto Stand (optional)` via `e50358e`), `NullVahanLookupGateway` + `VahanLookupService` (`UDO_VAHAN_ENABLED=false`) | **Implemented** (`AUD-QR-07` external VAHAN API §16#1) |
| **§3** | Driver & existing vehicle fields, configurable brand dropdown + `Other (specify)`, exchange auto-flag | `LeadIntakeFields`, `AppSetting.vehicle_brands` (`UDO_VEHICLE_BRANDS`), Web QR + API + Flutter `ManualLeadScreen`, `exchange_follow_up` auto-derived | **Implemented** |
| **§4** | Mobile APK manual lead capture & phone follow-up update, dashboard KPI drilldown | `ManualLeadScreen`, `Api\LeadController` (`dashboard_filter=today\|today_drives\|upcoming_drives\|referrals` added in `e50358e`, verified live on Emulator `Pixel_10a` APK `716B37ECC...`) | **Implemented** |
| **§5** | Test drives, slot strategies, `Test Drive` & `WhatsApp Follow-ups` tasks, mandatory remarks, D+1/D+2 rules | `TestDriveService`, `TestDriveController` (all 6 filters), `FollowUpTasks` Option A across `follow_up_tasks` & `whatsapp_follow_up_tasks`, `FollowUpTaskRequest`, `routes/console.php` D+1/D+2 scheduler (disabled pending §16#4) | **Implemented** (D+1/D+2 gated §16#4) |
| **§6** | Manual task assignment from Lead Detail | `FollowUpTaskController::store`, Web Lead Detail task assignment & team authorization | **Implemented** |
| **§7** | Post-test-drive WhatsApp journey (Interest -> Test Drive -> Finance -> Referral, Feedback, Booking/Advance/Order/Purchase) | `WhatsAppJourney` (Consent-scoped) + reconciled `WhatsAppCustomerJourney`, `InboundMessageHandler`, `OutboundMessageService`, `PurchaseService` (`DEF-01` dedupe), `TestDriveFeedback` (canonical rating resolution), **15/15** Meta templates `APPROVED` (`18` keys mapped) | **Implemented** (`booking_response` prompt under `UDO_CLIENT_WHATSAPP_JOURNEY=true` verified in suite) |
| **§8** | Preservation of original 18-page baseline features | Catalog PDF/Image upload + auto-detection (`e50358e`), Auto Stands/Showrooms/Visits, DPDP `LeadDataRights`, plus gated optional baseline flags (`UDO_WHATSAPP_FAQ_ENABLED`, `UDO_AUTH_MODE`, `UDO_FCM_ENABLED`, `UDO_SHOWROOM_STAFF_ENABLED`, `UDO_WARM_CATEGORY_ENABLED`, `UDO_VISIT_GPS_ENABLED`) all preserved cleanly | **Implemented & Preserved** |
| **§9** | Dedicated `Manager` role with team scoping & alert routing | `StaffRole::Manager`, `users.manager_id`, strict team scoping across dashboard/leads/analytics/tasks, D+2 & low-rating alerts; live EC2 verified `mgr_dash=200`, `mgr_admin_users=403`, `mgr_mobile_allowed=false` | **Implemented** |
| **§10** | Referral capture (Public & consent-safe Admin Portal), tree & duplicate/self-referral protection | `ReferralCaptureService`, `PublicReferralController`, `ReportingController::storeReferral` (`/admin/referrals/tree` `"without granting WhatsApp consent"`), deduplicated referral CTA | **Implemented** |
| **§11** | Referral bonus workflow with non-fabricated INR settings | `ReferralRewardService`, `AppSetting` blank bonus amounts blocking settlement until §16#3 configured | **Implemented** (INR amounts gated §16#3) |
| **§12** | WhatsApp `Hi` + Interactive Website Chatbot (Sales / Service), no AI fabrication, no auto-consent | `ChatbotFlowService`, `ChatbotWebhook`, `PublicAssistanceController` (`/p/assistance` interactive widget + fail-closed `404`/`503` unconfigured Sales/Service routing), zero AI/LLM invocation | **Implemented** (copy/contacts gated §16#6/#14) |
| **§13** | Browser GPS coordinates capture with denial/unavailable manual fallback | `lead-intake.js` (`Use my location`), `Api\LeadController::updateLocation`, `location_description`; live Chrome emulator verified permission prompt & safe fallback UI | **Implemented** (outdoor physical GPS UAT pending) |
| **§14** | Reports, Stand-wise conversion analytics, 8 lead filters + CSV exports | `OperationsReport`, `OperationsReportRequest` (`from`, `to`, `stand_id`, `salesperson_id`, `classification`, `source`, `referral`, `purchase_interest`, `test_drive_status`), `Master\ReportingController`, CSV exports, `DashboardController` KPIs | **Implemented** (`AUD-DB-08` sign-off pending §16#12) |
| **§15** | Strict `STOP` opt-out, global outbound suppression, DPDP data rights | `Suppression` (`wa_suppress` enforcement at `OutboundMessageService` / `SendWhatsAppMessageJob` / `BulkWhatsAppService`), `LeadDataRightsController` export/anonymize | **Implemented** |
| **§16** | Open Client Clarifications & Configurable Staging Settings | Tracked explicitly in Section 7 below; zero fabricated rules, INR amounts, day counts, VAHAN endpoints, or contacts | **Preserved Un-fabricated** |
| **§17** | Unified Data Model, Security, Migrations & Delivery Gates | 38/38 MySQL migrations cleanly run & verified (`migrate:fresh` + EC2 incremental), `udo:preflight-whatsapp-rollback`, encrypted tokens, masked phones, RBAC, atomic transactions & audit logs | **Implemented** |

---

## 3. Complete Reverse Scope Audit (Every Route, Service, Model, Migration, Config & Screen)

Every component currently present in the codebase was inspected and classified into one of four strict categories:
1. **Documented Scope** (5-page Client PDF §§1–17, Plan §§1–5, or mandatory 18-page Baseline)
2. **Supporting Reliability / Security Infrastructure** (non-functional safeguards required by `AGENTS.md`, Plan §4.9, or MySQL/queue correctness)
3. **Gated Optional Baseline Feature** (explicitly present in 18-page baseline / Plan §6 / §16, disabled by default)
4. **Excluded Unauthorized Scope** (confirmed ABSENT from active codebase)

### 3A. Web Routes (`routes/web.php`)

| Route Group / Path | Controller / Handler | Classification | Justification |
| --- | --- | --- | --- |
| `/`, `/admin/notifications*` | `DashboardController`, `NotificationController` | **Documented Scope** | PDF §§1, 5, 7, 9, 14 (Overview KPIs, Ratings, Performance, Notifications) |
| `/login`, `/logout`, `/login/otp*` | `AuthController` | **Documented + Gated Optional (`otp`)** | `AUTH` / `DEC-002`; staging/default uses `local-password`, `otp` disabled unless configured |
| `/p/q/{token}`, `/p/q/{token}/plate`, `/p/q/{token}/plate-check`, `/p/r/{token}` | `PublicQrLeadController`, `QrPlateScanController`, `PublicReferralController` | **Documented + Supporting (`plate-check`, `VAHAN` disabled)** | PDF §§2, 3, 10, 13; `plate-check` satisfies Plan §4.1/§7 Risk #8 (`AUD-LM-04`); `QrPlateScanController` safely returns `vahan_status=disabled` until §16#1 configured |
| `/p/assistance`, `/p/assistance/chat`, `/p/assistance/widget.js`, `/p/assistance/sales`, `/p/assistance/service` | `PublicAssistanceController` | **Documented Scope** | PDF §12 / Plan §4.7 (`DEF-06` interactive website chatbot & Sales/Service callbacks; fails closed when unconfigured) |
| `/admin/stands*`, `/admin/showrooms*`, `/admin/models*`, `/admin/catalog-assets*` | `AutoStandController`, `ShowroomController`, `VehicleModelController`, `CatalogAssetController` | **Documented Scope** | Original Baseline + PDF §§2, 8 (incl. `e50358e` catalog auto-image detection) |
| `/admin/users*`, `/admin/settings*` | `UserController`, `AppSettingsController` | **Documented Scope** | PDF §§9, 11, 16; Plan §4.9 (Admin-only user/team & settings management) |
| `/admin/leads*`, `/admin/leads/{lead}/classify`, `/admin/leads/{lead}/order-status`, `/admin/leads/{lead}/data-rights*`, `/admin/tasks*`, `/admin/test-drives*`, `/admin/referrals*`, `/admin/analytics*`, `/admin/reports*`, `/admin/audit-logs*` | `ReportingController`, `AdminLeadController`, `LeadClassificationController`, `LeadOrderStatusController`, `LeadDataRightsController`, `FollowUpTaskController`, `TestDriveController` | **Documented Scope** | PDF §§1, 5, 6, 7, 10, 11, 14, 15, 17; `data-rights` satisfies Plan §1.2#14 / §4.9 DPDP compliance |
| `/admin/bulk-whatsapp*`, `/admin/whatsapp-campaigns*`, `/admin/test-drive-feedback*` | `BulkWhatsAppController` | **Documented Scope (Bulk gated `false`)** | Plan §4.6 (`DEF-04` read-only campaign history/status; live bulk dispatch stays `false` until §16#9) |
| `/health` | Closure healthcheck | **Supporting Reliability** | Standard infrastructure probe (returns HTTP status only; zero secrets) |

### 3B. REST API & Console Routes (`routes/api.php`, `routes/console.php`)

| Endpoint / Schedule | Handler / Command | Classification | Justification |
| --- | --- | --- | --- |
| `POST /api/v1/webhooks/whatsapp`, `GET` verify | `WhatsAppWebhookController` | **Documented Scope** | PDF §§7, 12, 15; HMAC-SHA256 `X-Hub-Signature-256` verification & deduplication |
| `POST /api/v1/auth/request-otp`, `verify-otp`, `login`, `logout`, `POST /api/v1/device-token` | `AuthController` (`Api`) | **Documented + Gated Optional (`otp`, `device-token`)** | Mobile auth + `StaffPushDevice` registration (`UDO_FCM_ENABLED=false`) |
| `/api/v1/dashboard`, `/api/v1/stands`, `/api/v1/visits*`, `/api/v1/qr/general`, `/api/v1/leads*`, `/api/v1/tasks*`, `/api/v1/notifications*`, `/api/v1/referrals*` | API Controllers | **Documented Scope** | PDF §§2, 3, 4, 5, 6, 10; `e50358e` `dashboard_filter` added strictly within existing `/api/v1/leads` endpoint |
| `udo:whatsapp-dispatch-pending`, `udo:preflight-whatsapp-rollback`, `udo:whatsapp-sync-templates`, `udo-follow-up-escalations` | `routes/console.php`, `app/Console/Commands/*` | **Documented + Supporting Reliability** | Template approval recovery (`PendingWhatsappStatus`), non-destructive rollback protection (`WhatsAppJourneySchema`), and D+1/D+2 scheduled escalations (gated off when unset) |

### 3C. Services, Models, Migrations, Jobs & Mobile Screens

| Layer | Component | Classification & Notes |
| --- | --- | --- |
| **VAHAN Services** | `VahanLookupGateway`, `VahanLookupResult`, `NullVahanLookupGateway`, `VahanLookupService` | **Gated Optional / Provider-Independent Prep** (`UDO_VAHAN_ENABLED=false`, `UDO_VAHAN_DRIVER=disabled`; strips non-documented/PII keys; no fabricated endpoints or credentials) |
| **WhatsApp Journeys** | `WhatsAppJourney`, `WhatsAppCustomerJourney`, `InboundMessageHandler`, `OutboundMessageService`, `ChatbotFlowService`, `TemplateRegistry`, `WhatsAppCloudClient` | **Documented Scope** (Coordinated `DEF-01`/`DEF-03` consent-scoped dedupe, `DEF-06` non-AI chatbot, strict `STOP` suppression, webhook/timestamp integrity) |
| **FAQ Service** | `WhatsApp/FaqKnowledge`, `WhatsApp/FaqAnswer` | **Gated Optional Baseline** (Original 18-page PDF §08 p. 9; `UDO_WHATSAPP_FAQ_ENABLED=false` by default; zero OpenAI calls unless explicitly configured) |
| **Tasks & Feedback** | `FollowUpTasks`, `TestDriveFeedback`, `TestDriveService`, `PurchaseService`, `OperationsNotifications`, `FcmPush` | **Documented Scope** (`Option A` Option across both task tables, canonical `TestDriveFeedback` single-drive timestamp evidence, `PurchaseService` transition guards; `FcmPush` gated `false`) |
| **Lead Capture & Support** | `LeadCaptureService`, `ReferralCaptureService`, `ReferralRewardService`, `LeadStateMachine`, `LeadDataRights`, `QrTokenService`, `PhoneNumber`, `MobileNumber`, `LeadIntakeFields` | **Documented Scope** (Transactional locking, masked phone helpers, SHA-256 QR tokens, DPDP rights) |
| **Database Schema** | `database/migrations/*` (38 migrations) | **Documented + Supporting** (Additive consent/journey recovery migrations with `WhatsAppJourneySchema` rollback guards; zero destructive data deletion) |
| **Flutter APK (`mobile/`)** | `HomeShell`, `VisitQrScreen`, `ManualLeadScreen`, `LeadDetailScreen`, `TasksScreen`, `WhatsAppFollowUpScreen`, `NotificationsScreen`, `ReferralTreeScreen`, `LoginScreen`, `UdoApi` | **Documented Scope** (Stand check-in, General & Visit QR, Manual Lead capture + vehicle brands + duplicate plate check, Dashboard KPI drilldown, Tasks & WhatsApp follow-ups with mandatory remarks, Referrals, Masked phones) |

### 3D. Confirmed Absence of Unauthorized Scope

Inspection of routes, controllers, services, views, `.env.example`, and `mobile/` confirms **none** of the following exist or are enabled:
- No speculative AI/LLM prompt chains in the Section 12 Website/WhatsApp chatbot.
- No speculative inventory/stock management module.
- No vernacular multi-language translation files (`AUD-QR-11` cleanly omitted).
- No offline SQLite/Hive queue sync in `mobile/` (`AUD-QR-12` cleanly omitted).
- No hardcoded INR referral payout values, hardcoded D+1/D+2 calendar days, hardcoded dealer/service contact numbers, or scraped/fabricated VAHAN endpoints.
- No arbitrary backward classification transitions (`T->E`, `R->E`) or Manager classification edit (`AUD-LM-07` safely held).

---

## 4. Remaining Requirements & Provider-Independent VAHAN Resolution

| Req ID | Source & Class | Previous State | Current Resolution in `6c14b9c` | Honest Disposition |
| --- | --- | --- | --- | --- |
| **`AUD-QR-08`** | PDF §2, §16#2 (Conditional) | General QR kept `stand_id=null` + `location_description` | `e50358e` (`origin/main`) added optional, non-preselected `Select an Auto Stand (optional)` dropdown on General QR (`PublicQrLeadController`, `LeadCaptureService`, `qr-form.blade.php`), preserving `stand_id=null` when unselected and `location_description`/GPS fallback | **FULLY IMPLEMENTED** (configurable optional selector live; geo-suggest/policy sign-off tracked under Clarification #2) |
| **`AUD-QR-07`** | PDF §2, §16#1 (Conditional / External) | Missing (`Null`/manual only) | Implemented provider-independent VAHAN readiness: `VahanLookupGateway` contract, `VahanLookupResult` DTO, `NullVahanLookupGateway` (`disabled`), `VahanLookupService` (plate regex normalization, IP-hashed rate limit, strict whitelist `brand`/`fuel_type`/`usage`/`vehicle_age` stripping PII, fail-safe exception guard, non-PII `vahan.lookup` audit log), `QrPlateScanController` + JS non-blocking editable prefill | **Application Prep READY / External Integration PENDING Clarification #1** (honestly NOT counted as live VAHAN integrated until official API contract & credentials arrive) |
| **`AUD-LM-07`** | PDF §1, §16#7 (Conditional) | Partial | Preserved `E->T`/`->R` promotion and Admin-only `E/T/B/R` edits; withheld arbitrary backward transitions & Manager classification edits | **PARTIALLY IMPLEMENTED** (awaiting Clarification #7) |
| **`AUD-DB-08`** | Plan §4.8, §6#12 (Conditional Sign-Off) | Sign-off pending | `docs/dashboard-metrics.md` and live Overview KPIs (`2` rated drives, `3.5` avg on EC2) match cleanly | **Implemented / Awaiting Client Sign-Off** (Clarification #12) |
| **`AUD-QR-11`** | Plan §6#13 only (Conditional) | Missing | English-only (`language='en'`); absent from 5-page PDF | **Cleanly Omitted / Pending Clarification #13** |
| **`AUD-QR-12`** | Plan §6#13 only (Conditional) | Missing | Online HTTPS API with encrypted bearer token; absent from 5-page PDF | **Cleanly Omitted / Pending Clarification #13** |

---

## 5. Independent Verification Metrics (Reported Separately Without Inflation)

| Metric Dimension | Observed Result | Exact Scope & Explanation |
| --- | --- | --- |
| **1. Mandatory Implementation Completeness** | **`80 / 80` (`100.0%`)** | Every mandatory requirement across §§4.1–4.9 implemented & verified in automated/staging checks |
| **2. Documented Scope Implementation Completeness** | **`87 / 90` (`96.67%`)** | All PDF-scoped mandatory & conditional items (`92` minus Plan-only `AUD-QR-11`/`12`); remaining `3` are `AUD-QR-07` (prep ready, live API external §16#1), `AUD-LM-07` (§16#7), and `AUD-DB-08` (§16#12) |
| **3. Full 92-Item Matrix Implementation Rate** | **`87 / 92` (`94.57%`)** | `88 / 92` counting `AUD-QR-07` application-side readiness; `AUD-QR-11`/`12` intentionally not built |
| **4. Reverse Scope Compliance** | **`100%`** | Zero unapproved active features; all optional 18-page baseline items gated off by default |
| **5. Automated Verification Pass Rate** | **`100%` (`173` Laravel / `2,418` assertions; `25 / 25` Flutter)** | Run after final edit on isolated MySQL `8.0.45` (`127.0.0.1:33337`) + `pint --test`, `php -l`, `git diff --check`, `udo:preflight-whatsapp-rollback`, `migrate:fresh` (`38/38`), `dart format`, `flutter analyze`, APK build `716B37ECC...` |
| **6. Staging / Emulator Acceptance Completeness** | **Staging Deployed & Verified; Physical Hardware Pending** | Verified live on EC2 `6c14b9c` + Emulator `Pixel_10a` (`Today's leads` drilldown, HTTPS QR optional stand & Chrome GPS permission/fallback UI, `--psm 6` OCR `TN09CD5678`, `Vahan disabled` `200`, `422` invalid/blank, `15/15` Meta templates `APPROVED`, RBAC boundaries). Remaining unavoidable phone UAT: C3b + C3c (`+918080811780`), physical camera plate, physical outdoor GPS |
| **7. Production Readiness** | **NOT READY** | Blocked on remaining physical UAT, Section 16 client sign-offs (`#1–#14`), production-scale DB migration rehearsal, and production domain/TLS/credentials |

---

## 6. Executed Verification Evidence After Final Code Edit (`6c14b9c`)

### 6A. Local Isolated Verification
- `composer test` (`127.0.0.1:33337`, MySQL `8.0.45`, `cai_mahindra_udo_test`): **`OK (173 tests, 2418 assertions)`** — zero failures, zero errors, zero skips (includes new `test_provider_independent_vahan_lookup_prepares_sanitized_fields_audits_and_falls_back_safely` and `test_end_to_end_whatsapp_booking_advance_order_purchase_and_chatbot_workflows` in `DocumentedGapClosureTest`).
- `php vendor/bin/pint --test`: **`passed`**.
- `php -l` (`app/`, `config/`, `database/`, `routes/`, `tests/`): **`PHP lint OK`**.
- `git diff --check`: **Exit code `0`**.
- `php artisan --env=testing udo:preflight-whatsapp-rollback`: **Exit code `0`**.
- `php artisan --env=testing migrate:fresh --no-interaction`: **`38/38` Ran**.
- `dart format lib test`: **`Formatted 18 files (0 changed)`**.
- `flutter analyze --no-pub`: **`No issues found!`**.
- `flutter test --no-pub`: **`25 / 25` passed**.
- Staging APK (`mobile/build/app/outputs/flutter-apk/app-debug.apk`): **`183,565,443` bytes**, SHA-256 `716B37ECCFEBD6336E38A7C4D158645EE4A7347240BED8B56E29CC6CD620A8C0`.

### 6B. Live EC2 Staging (`i-0768efb8735b21ab0` — `6c14b9c`) & Emulator (`Pixel_10a`) Verification
- **Tarball & Backup**: `/var/backups/mahindra-6c14b9c.N9Co5Slg`; `release-6c14b9c.tar.gz` SHA-256 `e3514efa39648b7033f267cc578a9b1411807c9b6de9445040df631a7ab384c6`; `nginx`, `php8.3-fpm`, `mahindra-udo-worker`, `mahindra-udo-scheduler.timer` active; `HTTPS_LOGIN=200`.
- **Live HTTPS OCR & VAHAN Flag Safety**: `POST /p/q/{token}/plate` on EC2 returned `200` `{"data":{"registration_number":"KA01AB1234","vahan_status":"disabled","vehicle":[]}}` (white PNG `--psm 11`), `200` `{"data":{"registration_number":"TN09CD5678","vahan_status":"disabled","vehicle":[]}}` (yellow bordered JPEG `--psm 6` fallback), and `422` for both blank JPEG and invalid `.txt` upload.
- **Live General QR Rendering**: Returned `HAS_OPTIONAL_STAND=1` (`Select an Auto Stand (optional)`) and `HAS_GPS_BTN=1` (`Use my location`).
- **Live RBAC, Lead Detail `e50358e` & Preserved State**: SSM check `ec5770c5-b0b3-465b-9af6-5c5356ec2994` confirmed `seller_web_admin_status=302`, `admin_dash_status=200`, `admin_lead_detail_v2_status=200`, `admin_lead_detail_has_new_layout=true` (`lead-detail__actions`), `mgr_mobile_allowed=false`, `mgr_dash_status=200`, `mgr_admin_users_status=403`, `leads_count=22`, `td10_rating=5`, `td11_rating=2`, `dashboard_rating_count=2`, `dashboard_rating_avg=3.5`, `template_keys=18` (`15/15` Meta-approved), `jobs=0`, `failed_jobs=1` (historical), `vahan_enabled=false`, `bulk_enabled=false`, `driver="cloud"`, `doc_journey=true`, `client_journey=false`, `chatbot_enabled=false`, `auth_mode="local-password"`, `active_8080=false`.
- **Live Android Emulator (`Pixel_10a`, `emulator-5554`)**:
  - Installed APK `716B37ECC...`, signed in as `Kavi` against live EC2 `https://13.204.201.20`, tapped **Today's Leads** KPI card -> opened **My leads** with active **`Today's leads x`** filter chip showing Kavi's 2 leads from today.
  - Opened live EC2 QR form in Chrome (`com.android.chrome`), tapped **Use my location** -> rendered native Android Chrome location permission modal (`Precise` / `Allow while visiting the site` / `Allow this time` / `Never allow`) -> granted `Allow this time` -> verified graceful manual fallback UI (`"Location could not be captured. You can enter a location description."`).

---

## 7. Remaining Genuine Unavoidable Physical & External Blockers

1. **Physical Phone WhatsApp UAT (`+918080811780`)**:
   - **Scenario C3b**: Register via active Avinashi Visit QR `#9` (`https://13.204.201.20/p/q/g-mJxZYP18Mja3zt1p1q_sktBYEbTHFZtkjzJVJrsnE`), reply `No` -> `No` -> `No`, verify single referral invite deduplication + referral lead capture.
   - **Scenario C3c**: Reply `STOP`, verify opt-out confirmation + strict suppression against follow-up/journey/bulk dispatches.
2. **Physical Device Hardware Verification**:
   - Real smartphone camera photo of a real painted vehicle registration plate on the live EC2 QR form (confirming `AUD-QR-06` real-world OCR accuracy beyond synthetic emulator images).
   - Real outdoor mobile browser GPS capture with active satellite/network fix (confirming latitude/longitude auto-fill beyond emulator Chrome permission & fallback).
3. **Section 16 Client Confirmations & Production Credentials (`#1–#14`)**:
   - Supply authorized VAHAN API contract/credentials/permitted fields (`#1`), finalize General QR Stand rule (`#2`), INR referral reward amounts (`#3`), D+1/D+2 calendar/channels (`#4`), final production WhatsApp wording (`#5`), Sales/Service callback contacts & website placement (`#6`, `#14`), classification backward rules (`#7`), DMS/manual booking source (`#8`), bulk attachments/consent/pacing (`#9`), low-rating threshold comparator (`#10`), STOP wording (`#11`), dashboard metric sign-off (`#12`), vernacular/offline scope (`#13`), plus Firebase/SMS OTP/production TLS & production-scale migration rehearsal.
