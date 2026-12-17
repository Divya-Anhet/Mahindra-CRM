# Mahindra UDO CRM — Final Independent End-to-End Compliance, Scope & Acceptance Audit

## Independent review follow-up

Review of `054d87e..64314df` found stale task access after reassignment, purchase follow-ups skipped in the alternate journey when timing was unset, inconsistent salesperson filters, and missing date filters on test-drive drilldowns. `68d572c` corrects those defects. The reviewed changes implement existing §§5–7 and 14 requirements. No additional business feature was introduced. Full isolated MySQL regression passed 186 tests and 2,599 assertions. Flutter analysis and 25 widget tests passed, and the rebuilt APK launched in the emulator. PHP lint, Pint, JavaScript syntax and diff checks passed. No separate physical or human acceptance was recorded.

## 17 December 2026 code and verification update

The current verdict is in the [section-level compliance report](FINAL_PROJECT_REQUIREMENTS_COMPLIANCE_REPORT.md). Earlier aggregate percentages are historical. Five implementation checkpoints (`ab77d9d`, `eef6b98`, `f03bfe8`, `68ffd8e`, `64314df`) passed focused regression and code review in the implementation session. No separate human review was recorded.

- Mandatory gaps closed for unified tasks, purchase acknowledgement, negative-feedback alerts, geographic analysis and Dashboard metrics.
- Isolated tests cover commercial events, referral rewards, finance routing, chatbots, bulk controls and classification. The existing out-of-window purchase acknowledgement template was verified approved in Meta. VAHAN remains externally blocked. Staging chatbot HTTP 404 follows its disabled flag.
- FAQ/OpenAI retains its separately approved gate. OTP, FCM and showroom roles retain existing baseline gates. Reset and re-enrollment and Laravel Boost remain tooling. Both WhatsApp modes enforce consent and STOP.
- Isolated MySQL passed 184 tests and 2,560 assertions without failures, errors or skips. Flutter analysis and all 25 widget tests passed. The staging APK launched in the emulator. The migration, backup and restore rehearsal preserved seeded historical task completion and remarks.
- Staging deployment and authenticated API checks passed. Physical camera, editing, outdoor GPS and live C3b then C3c are still pending. Production-scale recovery still requires rehearsal. See the [acceptance report](STAGING_MANUAL_ACCEPTANCE_REPORT.md).


## 1. Executive Audit Verdict

- **Audit Date**: 2026-12-17
- **Workspace & Branch**: `Anees-Crm`
- **Audited Code Checkpoints**:
  - **`b70bd65bc60e333a250bbfeb33a5cb3127d2b5f2`** (`b70bd65`): Removed duplicate Lead Details cards, restored `.lead-detail__profile` grid, preserved Manager `view-team-leads-reports` task access & task list.
  - **`a0c9cb18b5b5d224253f07f9098d60f789e5b0f9`** (`a0c9cb1`): Resolved physical-phone OCR failure (Nginx `16m` body size, PHP `16M`/`256M` limits, `php8.3-gd` EXIF orientation/resize/contrast fallback, `IND` HSRP stripping, browser canvas resize + 413 handling) and physical GPS failure (two-stage high-accuracy -> coarse fallback + explicit permission-denied handling + `lead-intake.js` cache busting); fixed webhook timestamp race in `WhatsAppAndTestDriveTest`.
- **Live Staging Environment**: AWS EC2 `i-0768efb8735b21ab0` (`ap-south-1`, `https://13.204.201.20`), backed up at `/var/backups/mahindra-b70bd65.cx4guLsB` and `/var/backups/mahindra-a0c9cb1.JmTJlZhP`, running checkpoint `a0c9cb1` cleanly (`HTTPS_LOGIN=200`, `jobs=0`, `leads_count=22`, `client_max_body_size 16m`, `php8.3-gd` + `exif`, `upload_max_filesize=16M`).
- **Authorized Baseline Documents**:
  1. `UDO_Mahindra_Final_Change_Requirements_Development_Team.pdf` (5-page Client Change Requirements & Handover, §§1–17)
  2. [UDO_Mahindra_Implementation_Plan.md](file:///C:/Users/shaik/Desktop/Anhet%20WorkSpace/Project%20Documentation/UDO_Mahindra_Implementation_Plan.md) (§§1–9)
  3. [CAI_Mahindra_UDO_Dev_Requirements.pdf](file:///C:/Users/shaik/Desktop/Anhet%20WorkSpace/Project%20Documentation/CAI_Mahindra_UDO_Dev_Requirements.pdf) (18-page baseline specification)
  4. Approved repository contracts: [AGENTS.md](../AGENTS.md), [REQUIREMENTS_TRACEABILITY_MATRIX.md](REQUIREMENTS_TRACEABILITY_MATRIX.md), [FINAL_PROJECT_REQUIREMENTS_COMPLIANCE_REPORT.md](FINAL_PROJECT_REQUIREMENTS_COMPLIANCE_REPORT.md), [STAGING_MANUAL_ACCEPTANCE_REPORT.md](STAGING_MANUAL_ACCEPTANCE_REPORT.md), [dashboard-metrics.md](dashboard-metrics.md), and [whatsapp-integration-contract.md](whatsapp-integration-contract.md).

### Summary Compliance Posture

- **Documented Mandatory Scope**: **`80 / 80` (`100.0%`)** implemented and verified in automated regression (`174 tests, 2,443 assertions` PHPUnit + `25 / 25` Flutter widget tests) and core staging/emulator checks.
- **Documented PDF Scope (excluding unapproved Plan §6#13 vernacular/offline)**: **`87 / 90` (`96.67%`)** fully implemented (`AUD-QR-07` provider-independent readiness implemented while external VAHAN API contract remains blocked on Clarification #1; `AUD-LM-07` backward-edit policy awaits Clarification #7; `AUD-DB-08` metric dictionary awaits Clarification #12 sign-off).
- **All 92 Matrix Requirements (`AUD-*`)**: **`87 / 92` (`94.57%`)** fully implemented (`88 / 92` counting `AUD-QR-07` application-side readiness).
- **Reverse Scope Audit Verdict**: **`100%` Scope-Compliant**. Zero unapproved business modules were fabricated or left active. Baseline optional features (FAQ/AI helper, OTP login, FCM push, Showroom Staff, Warm Stand Category, Visit GPS, Observed Auto Count, and VAHAN Gateway) remain strictly disabled behind explicit configuration flags (`false` / `local-password`).
- **Physical / Live UAT Completion Verdict**: **STAGING UPDATED (`a0c9cb1`) — PHYSICAL PHONE RETEST REQUIRED (NOT YET 100% ACCEPTED)**. Prior physical Android failures on `AUD-QR-06` (`413 Request Entity Too Large` HTML from Nginx 1MB default on `2.84 MB` photo) and `AUD-QR-09` (single 10s GPS call without Stage-2 coarse fallback) have been fixed, deployed, and verified with live EC2 HTTPS `>2 MB` & EXIF `Orientation=6` uploads + headless Chrome DOM tests; **real physical phone camera OCR retest, real outdoor phone GPS retest, and live WhatsApp C3b (`No` x3 + referral) -> C3c (`STOP`) remain UNVERIFIED on physical hardware until retested**.
- **Production Go-Live Verdict**: **NOT READY** until physical UAT retests (`C3b`, `C3c`, camera OCR, outdoor GPS), Section 16 client confirmations (`#1–#14`), production TLS/domain/credentials, and production-scale database backup/migration rehearsal pass.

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
| **5. Automated Verification Pass Rate** | **`100%` (`174` Laravel / `2,443` assertions; `25 / 25` Flutter)** | Run after final edit (`a0c9cb1`) on isolated MySQL `8.0.45` (`127.0.0.1:33337`) + `pint --test`, `php -l`, `git diff --check`, `udo:preflight-whatsapp-rollback`, `migrate:fresh` (`38/38`), `dart format`, `flutter analyze`, `node --check`, APK build `716B37ECC...` |
| **6. Staging / Physical Acceptance Completeness** | **Staging Deployed (`a0c9cb1`); Physical Retests PENDING** | Verified live on EC2 `a0c9cb1` (`b70bd65` Lead Detail RBAC/layout, Nginx `16m` + `php8.3-gd` `16M` upload, `2.04 MB` `IND KA 01 AB 1234` & `Orientation=6` `TN 09 CD 5678` `HTTP 200`, Chrome live GPS/Stage-2 fallback/Denied/Canvas OCR, `15/15` Meta templates). **Remaining unavoidable physical phone retests**: real phone camera plate OCR, real outdoor GPS coordinate capture, C3b -> C3c (`+918080811780`) |
| **7. Production Readiness** | **NOT READY** | Blocked on physical phone UAT retests (`OCR`, `GPS`, `C3b/C3c`), Section 16 client sign-offs (`#1–#14`), production-scale DB migration rehearsal, and production domain/TLS/credentials |

---

## 6. Executed Verification Evidence After Final Code Edit (`a0c9cb1`)

### 6A. Local Isolated Verification
- `composer test` (`127.0.0.1:33337`, MySQL `8.0.45`, `cai_mahindra_udo_test`): **`OK (174 tests, 2443 assertions)`** — zero failures, zero errors, zero skips (includes `test_hsrp_ind_prefix_preprocessing_and_gps_coordinate_persistence` in `DocumentedGapClosureTest` and Lead Detail single-render Manager/Admin RBAC assertions in `ManagerRoleTest`).
- `php vendor/bin/pint --test`: **`passed`**.
- `php -l`, `node --check public/js/lead-intake.js`, `git diff --check`: **All passed cleanly**.
- `php artisan --env=testing udo:preflight-whatsapp-rollback`: **Exit code `0`**.
- `php artisan --env=testing migrate:fresh --no-interaction`: **`38/38` Ran**.
- `dart format --output=none --set-exit-if-changed lib test`: **Exit code `0` (`18 files, 0 changed`)**.
- `flutter analyze --no-pub`: **`No issues found!`**.
- `flutter test --no-pub`: **`25 / 25` passed**.
- Staging APK (`mobile/build/app/outputs/flutter-apk/app-debug.apk`): **`183,565,443` bytes**, SHA-256 `716B37ECCFEBD6336E38A7C4D158645EE4A7347240BED8B56E29CC6CD620A8C0`.

### 6B. Live EC2 Staging (`i-0768efb8735b21ab0` — `b70bd65` / `a0c9cb1`) & Browser/Emulator Verification
- **Backups & Infrastructure**: `/var/backups/mahindra-b70bd65.cx4guLsB` & `/var/backups/mahindra-a0c9cb1.JmTJlZhP`; `release-a0c9cb1.tar.gz` SHA-256 `ac6f953d59b10a8fbf35133c0ff918720130619b1b4175f2e4876e0b2a848ab`; Nginx `443` updated with `client_max_body_size 16m;`; `php8.3-gd` installed (`exif` + `gd` loaded); PHP-FPM `/etc/php/8.3/fpm/conf.d/99-udo-uploads.ini` (`upload_max_filesize=16M`, `post_max_size=16M`, `memory_limit=256M`); all 5 services active (`mahindra-udo-worker`, `mahindra-udo-scheduler.timer`, `php8.3-fpm`, `nginx`, `mysql`).
- **Live EC2 High-Res & EXIF OCR Check (`qr_id=54`)**:
  - `3200x2400` (`2,037,984` bytes) noisy textured yellow HSRP (`IND KA 01 AB 1234`) -> `200` `{"data":{"registration_number":"KA01AB1234","vahan_status":"disabled","vehicle":[]}}`.
  - EXIF `Orientation=6` rotated portrait JPEG (`TN 09 CD 5678`) -> `200` `{"data":{"registration_number":"TN09CD5678","vahan_status":"disabled","vehicle":[]}}`.
  - Zero leftover `/tmp/udo_ocr_*` files (`LEFT_TMP=0`); cache-busted script (`HAS_CACHEBUST=1`).
- **Live Headless Chrome Against EC2 `https://13.204.201.20`**:
  - Granted geolocation (`11.016845, 76.955832`) -> populated hidden `latitude`/`longitude` and showed `"Location captured."`.
  - Simulated Stage-1 timeout -> Stage-2 coarse fallback (`calls=2`, `11.021234, 76.961234`, `"Location captured."`).
  - Simulated permission denial (`code=1`) -> zero fallback retry (`calls=1`) with clear permission guidance.
  - Live `3200x2400` yellow plate canvas JPEG uploaded from Chrome -> auto-populated `TN09CD5678` (`"Plate read. Please check the registration number."`).
- **Live RBAC & Preserved Data**: `/admin/leads/19` Admin (`assign_count=1`, `referral_data_count=1`, `has_profile_grid=true`, `has_actions_grid=true`, `has_5_of_5=true`), Manager (`assign_count=1`, `referral_data_count=0`, `classify_count=0`), `leads_count=22`, `jobs=0`, `qr54_active=true`.

---

## 7. Remaining Genuine Unavoidable Physical & External Blockers

1. **Physical Phone Camera Plate OCR & Outdoor GPS Retest (`qr_id=54` active until `2026-12-17 23:59:59 IST`)**:
   - Retest real smartphone camera plate upload and real outdoor GPS acquisition on `https://13.204.201.20/p/q/h-YQty0o55n1KN1yFHTFX5hRrdmr515UDuivwxx8OKE` and verify persisted coordinates in MySQL.
2. **Physical Phone WhatsApp UAT (`+918080811780`)**:
   - **Scenario C3b**: Register via active Avinashi Visit QR `#54`, select `Mahindra UDO` catalog, reply `No` -> `No` -> `No`, verify all three `false` decisions in MySQL, single referral CTA deduplication, and referral link accessibility.
   - **Scenario C3c**: Reply `STOP`, verify opt-out confirmation, consent withdrawal, suppression persistence, and blocked outbound dispatches.
   - Supply authorized VAHAN API contract/credentials/permitted fields (`#1`), finalize General QR Stand rule (`#2`), INR referral reward amounts (`#3`), D+1/D+2 calendar/channels (`#4`), final production WhatsApp wording (`#5`), Sales/Service callback contacts & website placement (`#6`, `#14`), classification backward rules (`#7`), DMS/manual booking source (`#8`), bulk attachments/consent/pacing (`#9`), low-rating threshold comparator (`#10`), STOP wording (`#11`), dashboard metric sign-off (`#12`), vernacular/offline scope (`#13`), plus Firebase/SMS OTP/production TLS & production-scale migration rehearsal.
