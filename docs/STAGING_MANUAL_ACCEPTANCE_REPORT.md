# Mahindra CRM — EC2 Staging Manual Acceptance Report

Target environment: `https://13.204.201.20` (EC2 instance `i-0768efb8735b21ab0` in `ap-south-1`, database `cai_mahindra_udo_dev`)
Deployed Git checkpoint: `d027b64` (`Anees-Crm`, stabilized post-merge integration over `90e601a`)
Staging configuration: `UDO_WHATSAPP_DRIVER=fake`, `UDO_WHATSAPP_DOCUMENTED_JOURNEY=false`, `UDO_CLIENT_WHATSAPP_JOURNEY=false`, `UDO_WHATSAPP_BULK_ENABLED=false`, `UDO_SLOT_STRATEGY=driver_picked`, `UDO_AUTH_MODE=local-password`, `UDO_LEAD_NUMBER_VISIBILITY=masked`.

## Scenario 1 (Checkpoint `7d8808e`): Physical Android APK Installation & Salesperson Authentication

- **Result**: PASS
- **Verified**: APK installed, salesperson signed in, dashboard and profile loaded, and session persisted across app reopen.

## Scenario 1R (Checkpoint `d027b64`): Updated Android APK Verification & Restored API Endpoints

- **Result**: PASS
- **User verification**:
  - Updated APK (`mobile/build/app/outputs/flutter-apk/app-debug.apk`, SHA-256 `860dca9fe2ed5b6fb0e0d93269f15df1f15c46a577ca5ea2e7defe4125cd126e`) installed/upgraded on physical device.
  - Salesperson sign-in succeeded; Dashboard loaded; **Tasks** (`/api/v1/tasks`) and **WhatsApp Follow-ups** (`/api/v1/whatsapp-follow-ups`) opened cleanly; **General QR** button rendered; **Leads** masked phone numbers; session persisted across reopen.
- **Backend & log verification (read-only on EC2 `10:58:35 UTC`)**:
  - Sanctum session token verified in `personal_access_tokens`: `id=38`, `tokenable_id=2` (`Suresh`, `salesperson`), `name="phase-one"`, `last_used_at="2026-12-15 10:58:24"` (UTC), `expires_at="2026-12-15 16:15:36"` (UTC).
  - Effective runtime config verified: `whatsapp_driver="fake"`, `whatsapp_documented_journey=false`, `client_whatsapp_journey=false`, `whatsapp_bulk.enabled=false`, `lead_number_visibility="masked"` (sample lead number `+91********03`).
  - Logs checked: zero errors in `storage/logs/laravel.log` after checkpoint `d027b64` deployment (`10:50:05 UTC`); `/var/log/nginx/error.log` empty.
  - Outbound safety verified: `outbound_since_deploy=0`, `queued_out=0`; zero live WhatsApp messages sent.

## Scenario 2 (`d027b64`): Stand Selection, Visit Check-in, QR Issuance & Public QR Capture (Fake Transport)

- **Result**: PASS
- **Verified on EC2 (`11:13–11:20 UTC`)**:
  - Salesperson `Suresh` (`id=2`) checked in at **Avinashi** (`stand_id=3`) creating `visit` `#9` (`started_at="2026-12-15T11:13:45Z"`), and issued Visit QR `#40` (`public_id="01M9WPH4BWNEGK5FVN34K12RBP"`).
  - Public registration page loaded over HTTPS and submitted Lead `#17` (`John`, `+91********80`, `stand_id=3`, `visit_id=9`, `qr_code_id=40`), logging fake-transport welcome `wamid.fake.01m9wppr1ap550v1nhs73dazwx` without sending a live WhatsApp message.
  - Lead `#17` was archived via `udo:reset-staging-qr-lead 8080811780 --confirm-staging` (`status="lost"`, `wa_number=null`, `Consent #20` withdrawn).

## Stage B (Authorized Live Cloud API Core Flow, Journey Flags `false`)

- **Configuration applied (`11:20 UTC`)**: Switched EC2 staging to `UDO_WHATSAPP_DRIVER=cloud` with `UDO_WHATSAPP_DOCUMENTED_JOURNEY=false`, `UDO_CLIENT_WHATSAPP_JOURNEY=false`, `UDO_SLOT_STRATEGY=driver_picked`, and `UDO_STAGING_QR_TEST_NUMBER=+918080811780`.
- **Meta template approvals verified**: `first_contact`, `catalog_pdf`, `test_drive_question`, `first_contact_referral`, and `test_drive_confirmation` all refreshed `true`.
- **Core Live Legacy Flow Result (`11:22–11:30 UTC`)**: **PASS**
  - **Lead `#18`** (`John staging`, `+91********80`) captured -> `mahindra_udo_staging_first_contact` delivered (`wamid.HBg...`, `status=read`, `provider_delivered_at=1797333776`).
  - Interactive model menu (`first_contact_session`) -> **Mahindra UDO** PDF catalog (`mahindra_udo_staging_catalog_pdf`) -> test-drive prompt (`mahindra_udo_staging_test_drive_question`) -> `driver_picked` slot list (`test_drive_slot_choice_session`) -> confirmed booking (`mahindra_udo_staging_booking_confirmation`, `status=read`).
  - Verified `TestDrive #9` (`showroom_id=1`, `2026-12-16 14:00`, `Slot #4` bound) marked `attendance=attended` by staff, and 6 `staff_notifications` (`lead_created` `#36–38`, `test_drive_scheduled` `#39–41`) persisted cleanly.
  - Lead `#18` archived via `udo:reset-staging-qr-lead 8080811780 --confirm-staging` (`11:32 UTC`, `active_lead_8080811780=null`), preserving all historical records.

## Meta WABA `2526638381145363` Staging Template Inventory (`11:32 UTC`)

- **Reused `APPROVED` templates (already mapped in `app_settings.template_map`)**:
  - `mahindra_udo_staging_first_contact` (`1156597773996391`, `en_US`, `MARKETING`, **APPROVED**) -> `first_contact`
  - `mahindra_udo_staging_referral_welcome` (`1708060364064069`, `en_US`, `MARKETING`, **APPROVED**) -> `first_contact_referral`
  - `mahindra_udo_staging_catalog_pdf` (`1167291262415634`, `en_US`, `MARKETING`, **APPROVED**) -> `catalog_pdf`
  - `mahindra_udo_staging_test_drive_question` (`1747416233479872`, `en_US`, `MARKETING`, **APPROVED**) -> `test_drive_question`
  - `mahindra_udo_staging_booking_confirmation` (`1120275240993731`, `en_US`, `UTILITY`, **APPROVED**) -> `test_drive_confirmation`
- **Newly submitted templates (left unmapped in `template_map` until Meta confirms `APPROVED`)**:
  - `mahindra_udo_staging_purchase_interest` (`1518473857085069`, `en_US`, `MARKETING`, **PENDING**) — for `purchase_interest` & `purchase_interest_question`
  - `mahindra_udo_staging_finance_assistance` (`1172533798844725`, `en_US`, `UTILITY`, **PENDING**) — for `finance_assistance` & `finance_question`
  - `mahindra_udo_staging_test_drive_feedback` (`1019748524014279`, `en_US`, `UTILITY`, **PENDING**) — for `test_drive_feedback`
  - `mahindra_udo_staging_decline_thanks` (`29845349035059974`, `en_US`, `MARKETING`, **PENDING**) — for `decline_thanks`
  - `mahindra_udo_staging_purchase_update` (`1497767495694140`, `en_US`, `UTILITY`, **PENDING**) — for `purchase_update` & `vehicle_purchased`
  - `mahindra_udo_staging_purchase_thanks` (`1166295276184451`, `en_US`, `UTILITY`, **PENDING**) — for `purchase_interest_thanks`
  - `mahindra_udo_staging_client_feedback` (`2392504688247617`, `en_US`, `UTILITY`, **PENDING**) — for `test_drive_feedback_question`
  - `mahindra_udo_staging_booking_question` (`1751942240000489`, `en_US`, `UTILITY`, **PENDING**) — for `vehicle_booking_question`
  - `mahindra_udo_staging_advance_received` (`1475955898070140`, `en_US`, `UTILITY`, **PENDING**) — for `advance_payment_received`
  - `mahindra_udo_staging_order_confirmed` (`1201930725725979`, `en_US`, `UTILITY`, **PENDING**) — for `order_confirmed`

## Stage C — Documented WhatsApp Journey (`UDO_WHATSAPP_DOCUMENTED_JOURNEY=true`)

- **Configuration applied (`11:32 UTC`)**: `UDO_WHATSAPP_DRIVER=cloud`, `UDO_WHATSAPP_DOCUMENTED_JOURNEY=true`, `UDO_WHATSAPP_FEEDBACK_ALERT_BELOW=3` (alerts active admins when `feedback_rating < 3`, i.e., `1` or `2`), `UDO_CLIENT_WHATSAPP_JOURNEY=false`, `UDO_SLOT_STRATEGY=driver_picked`, `UDO_WHATSAPP_BULK_ENABLED=false`.
- **Scenario C1 (`11:37–11:42 UTC`, Lead `#19` `John stage`, `+91********80`)**: **PASS**
  - QR `#41` lead capture (`AuditLog #322`) -> `mahindra_udo_staging_first_contact` (`MessageLog #142`, `read`) -> `open_udo_menu` -> `first_contact_session` (`#144`) -> **Mahindra UDO** PDF catalog (`mahindra_udo_staging_catalog_pdf`, `#146`, `read`) -> `purchase_interest_session` (`#147`, `read`) -> replied **Yes** (`#148`, `purchase_interest=true`).
  - `mahindra_udo_staging_test_drive_question` (`#149`, `read`) -> replied **Yes** (`#150`, `test_drive_response=true`, `lead.classification="T"`, `AuditLog #327`) -> received both `finance_assistance_session` (`#151`, `read`) and `test_drive_slot_choice_session` (`#152`, `read`).
  - Replied **Yes** to finance (`#153`, `finance_assistance=true`) and selected `Slot #2` (`#154`) -> `TestDrive #10` scheduled (`2026-12-16 10:00`, `showroom_id=1`, `AuditLog #330`) and `mahindra_udo_staging_booking_confirmation` (`#155`, `read`) delivered on WhatsApp.
  - Verified 3 consent-scoped `whatsapp_follow_up_tasks` created (`#1` `purchase_interest`, `#2` `test_drive_response`, `#3` `finance_assistance`, all `status="pending"`, `journey_scope=0`) and `staff_notifications` `#42–51` persisted (`lead_created`, `whatsapp_follow_up`, `test_drive_scheduled`, `task_assigned`).
- **Scenario C2a (`11:43–11:44 UTC`, TestDrive `#10` Attendance & `FEEDBACK 5`)**: **PASS**
  - Staff marked `TestDrive #10` `attendance="attended"` (`AuditLog #333–334`, `lead.status="test_drive_completed"`) -> `test_drive_feedback_session` (`MessageLog #156`, `read`) delivered at `11:43:38Z` (`5:13 pm` IST).
  - Unformatted reply `5` (`MessageLog #157`, `11:44:04Z`) was ignored as expected (pattern requires `FEEDBACK <1-5> [comment]`).
  - Formatted reply `FEEDBACK 5` (`MessageLog #158`, `11:44:49Z`) persisted `test_drives.feedback_rating=5` (`feedback_text=null`) on `TestDrive #10`; zero low-rating admin alert sent (`5 >= UDO_WHATSAPP_FEEDBACK_ALERT_BELOW=3`). By design, `WhatsAppJourney::feedback()` records the feedback in the CRM database without sending an extra outbound WhatsApp thank-you reply; zero errors occurred in `storage/logs/laravel.log` during Stage C.
- **Next / Current Stage C Scenarios**:
  - **Scenario C2b (Resolved & Verified on EC2 Checkpoint `6b80847`)**: **PASS**
    - **Independent Review & Approval**: Final read-only code review returned **APPROVED** across all 5 findings (`TestDriveFeedback`, `TestDrive` cache invalidation, `WhatsAppCustomerJourney` consent/drive isolation, cloud webhook timestamp validation, and O(1) query batching); full Laravel suite passed **141 tests, 1,933 assertions** and focused suites passed **45 tests, 464 assertions** (0 failures, 0 errors, 0 skipped), alongside passing Pint, PHP lint, and `git diff --check`.
    - **Deployment & Verification**: Local checkpoint `6b80847` backed up (`/var/backups/mahindra-feedback.FGymLrwx`) and deployed to EC2 staging (`i-0768efb8735b21ab0`), preserving staging config (`UDO_WHATSAPP_DRIVER=cloud`, `UDO_WHATSAPP_DOCUMENTED_JOURNEY=true`, `UDO_CLIENT_WHATSAPP_JOURNEY=false`, `UDO_WHATSAPP_FEEDBACK_ALERT_BELOW=3`, `UDO_SLOT_STRATEGY=driver_picked`, `UDO_WHATSAPP_BULK_ENABLED=false`) with `outbound_total=85`. Idempotently correlated `TestDrive #10.feedback_at` to `MessageLog #158.sent_at` (`2026-12-15T11:44:48Z`, `feedback_drive_id=10`). Verified `TestDriveFeedback::dashboardRatings()` returns `count=1`, `average=5` in both `range=7d` and `range=all`, Overview displays **`5.0 / 5 from 1 ratings · John stage`**, and `/admin/leads/19` displays **`Customer rating 5 / 5`**.
  - **Scenario C2c (Android WhatsApp Follow-up Task Completion — Pending Backend Evidence)**: **INCOMPLETE / UNVERIFIED**
    - Tester reported completing one `John stage` task and seeing remaining pending tasks on the phone (`2026-12-16 09:52 IST`).
    - Read-only EC2 backend verification against `cai_mahindra_udo_dev` found all 3 `whatsapp_follow_up_tasks` for `Lead #19` (`#1 purchase_interest`, `#2 test_drive_response`, `#3 finance_assistance`, all `assigned_staff_id=2` `Suresh`) still at `status="pending"` (`updated_at=2026-12-15T11:39:00–25Z`), `follow_up_tasks #1` (`Test Drive Update`) still `pending`, zero `follow_up.completed` audit records (`audit_logs` latest remains `#334`), and no Sanctum token creation/usage since `id=38` (`last_used_at="2026-12-15 11:36:37" UTC`, `expires_at="2026-12-15 16:15:36" UTC`).
    - **Next**: Refresh/re-sign in on Suresh's Android APK (`token #38` expired), complete one `John stage` item on **Notifications -> Follow-ups**, and re-verify the persisted `completed` status and `follow_up.completed` audit record before advancing to **Scenario C3**.
  - **Scenario C3 (Queued Behind Verified C2c)**: Archive `+918080811780`, then test **Low-Rating Alert (`FEEDBACK 2`)**, **No / Referral Deduplication**, and **STOP opt-out** blocking one scenario at a time.

## Review Observation Resolution & Deferred Re-enrollment Live Verification

- Fixed locally during feedback stabilization: `WhatsAppCustomerJourney::wasSent()` and `activePrompt()` now scope outbound prompts strictly to the active consent / `staging_reenrollment` renewal (`consent_id`, `staging_consent_id`, `renewed:{id}:*`, and `sent_at >= granted_at`).
- Targeted live acceptance scenario remains scheduled for when `UDO_CLIENT_WHATSAPP_JOURNEY=true` testing is authorized: verify re-enrolled `staging_reenrollment` leads ignore prior-consent prompts (`purchase_interest`, `finance_assistance`, and `test_drive_feedback_question`) and require fresh active-consent prompts.
