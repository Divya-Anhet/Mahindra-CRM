# Mahindra UDO requirements traceability

Reviewed runtime `1863025`, 17 December 2026. This inventory retains stable AUD identifiers. PDF references denote the five-page final change request unless marked Baseline. Plan references denote the authorized implementation plan. Paths without directories are repository class or file names.

## Counting method

Each row represents one implementation control. Receipt of a client signature and the undecided language and offline options are tracked outside the implementation denominator. D+1/D+2, negative-feedback escalation and commercial notifications are mandatory application paths even though the client configures their operational values. Geographic analysis is counted separately from collection of coordinates. An implemented row earns one point, a partial or external row earns zero. These are control counts across the implementation inventory, not a count of PDF bullet points or physical acceptance passes.

| ID | Source | Requirement | Class | Implementation or remaining action | Evidence location |
| --- | --- | --- | --- | --- | --- |
| AUD-LM-01 | Plan §4.1, PDF §17 | Centralized Lead record across QR, General QR, Manual, Website, WhatsApp Chatbot, Referral | Mandatory | Implemented | `app/Models/Lead.php`, `app/Services/LeadCaptureService.php`, `app/Services/ReferralCaptureService.php` |
| AUD-LM-02 | Plan §4.1 | Lead CRUD & viewing across Web Portal and Mobile API | Mandatory | Implemented | `app/Http/Controllers/Master/ReportingController.php`, `AdminLeadController.php`, `Api/LeadController.php` |
| AUD-LM-03 | Plan §4.1 | Duplicate detection on driver mobile number preventing duplicate leads | Mandatory | Implemented | `app/Services/LeadCaptureService.php`, `ReferralCaptureService.php` |
| AUD-LM-04 | Plan §4.1 | Duplicate registration number review / handling | Mandatory | Implemented | `LeadIntakeFields.php`, `PublicQrLeadController.php`, `Api/LeadController.php`, `mobile/lib/screens/manual_lead_screen.dart` |
| AUD-LM-05 | PDF §1, Plan §4.1 | Lead classification (`E / T / B / R`) using `LeadClassification` enum | Mandatory | Implemented | `app/Enums/LeadClassification.php`, `app/Models/Lead.php` |
| AUD-LM-06 | PDF §7, §17 | Separate `purchase_interest`, `test_drive_response`, `finance_assistance`, `booking_response` fields | Mandatory | Implemented | `app/Models/Lead.php`, `WhatsAppJourney.php`, `WhatsAppCustomerJourney.php` |
| AUD-LM-07 | PDF §1, §16#7 | Configurable classification transition rules (`E→T`, `→R`) | Conditional | Implemented — `UDO_CLASSIFICATION_BACKWARD_TRANSITIONS` accepts comma-separated exact `SOURCE:TARGET` stage pairs. The default permits no reversals. Admin authorization still applies. Client approval is required for live pairs and any delegation. | `app/Services/LeadStateMachine.php`, `LeadClassificationController.php` |
| AUD-LM-08 | PDF §1, §16#7 | Role-based classification editing permissions | Mandatory | Implemented | `app/Http/Requests/LeadClassificationRequest.php`, `routes/web.php` |
| AUD-LM-09 | PDF §1, §17 | Classification & status history recorded and displayed | Mandatory | Implemented | `app/Models/Lead.php`, `LeadStateMachine.php`, `resources/views/master/leads/show.blade.php` |
| AUD-LM-10 | PDF §3 | Driver details (`driver_age`, `owner_or_driver`, name, mobile) across web, API & APK | Mandatory | Implemented | `app/Support/LeadIntakeFields.php`, `resources/views/public/qr-form.blade.php`, `mobile/lib/screens/manual_lead_screen.dart` |
| AUD-LM-11 | PDF §3 | Existing vehicle details (reg no, brand, fuel, age, usage, condition, purchase & payment pref) | Mandatory | Implemented | `app/Support/LeadIntakeFields.php`, `mobile/lib/screens/manual_lead_screen.dart` |
| AUD-LM-12 | PDF §3, Plan §4.1 | Configurable dropdown master data (static option enums + configurable vehicle brand dropdown with Other/historical fallback) | Mandatory | Implemented | `app/Support/LeadIntakeFields.php`, `AppSettingsController.php`, `SalespersonDashboardController.php`, `qr-form.blade.php`, `mobile/lib/screens/manual_lead_screen.dart` |
| AUD-LM-13 | PDF §4 | Manual lead entry and phone follow-up update in Android APK | Mandatory | Implemented | `mobile/lib/screens/manual_lead_screen.dart`, `app/Services/LeadCaptureService.php` |
| AUD-LM-14 | PDF §17 | Accurate source attribution (`qr`, `general_qr`, `manual`, `website`, `whatsapp`, `referral`) | Mandatory | Implemented | `app/Models/Lead.php`, `LeadCaptureService.php`, `OperationsReportRequest.php` |
| AUD-LM-15 | PDF §2, §17 | Salesperson & Auto Stand binding on capture/updates | Mandatory | Implemented | `app/Services/LeadCaptureService.php`, `ManualLeadRequest.php` |
| AUD-LM-16 | PDF §3 | Exchange preference automatically sets `exchange_follow_up` flag | Mandatory | Implemented | `app/Support/LeadIntakeFields.php`, `app/Models/Lead.php` |
| AUD-LM-17 | PDF §3, Plan §4.1 | Auto-assign Exchange follow-up task (`FollowUpTrigger::Exchange`) | Conditional | Implemented | `app/Services/FollowUpTasks.php`, `LeadCaptureService.php` |
| AUD-LM-18 | Plan §4.1 | Lead filters (date IST, Auto Stand, salesperson, classification, source, referral, interest, TD stage) | Mandatory | Implemented | `app/Services/OperationsReport.php`, `OperationsReportRequest.php`, `resources/views/master/reports/filters.blade.php` |
| AUD-QR-01 | PDF §2 | General QR generation (`All Auto Stands`) with salesperson attribution | Mandatory | Implemented | `mobile/lib/screens/home_shell.dart`, `GeneralQrController.php` |
| AUD-QR-02 | PDF §2 | Stand-specific QR bound to salesperson, stand, and active visit | Mandatory | Implemented | `app/Services/QrTokenService.php`, `VisitQrController.php` |
| AUD-QR-03 | PDF §2, Plan §4.2 | Opaque SHA-256 hashed tokens with expiry and revocation (`410`) | Mandatory | Implemented | `app/Services/QrTokenService.php`, `PublicQrLeadController.php` |
| AUD-QR-04 | PDF §2 | Responsive public registration webpage (`/p/q/{token}`) | Mandatory | Implemented | `resources/views/public/qr-form.blade.php`, `PublicQrLeadController.php` |
| AUD-QR-05 | Plan §4.2, §4.9 | Explicit consent capture tied to versioned `ConsentText` | Mandatory | Implemented | `app/Http/Requests/PublicQrLeadRequest.php`, `LeadCaptureService.php` |
| AUD-QR-06 | PDF §2 | Camera vehicle registration plate scan & OCR with editable field | Mandatory | Implemented | `QrPlateScanController.php`, `QrPlateScanRequest.php`, `public/js/lead-intake.js`, `qr-form.blade.php` |
| AUD-QR-07 | PDF §2, §16#1 | Optional VAHAN API vehicle details prefill | Conditional | External — authorized VAHAN endpoint, credentials, fields and limits required | `app/Contracts/VahanLookupGateway.php`, `app/Services/Vahan/VahanLookupService.php`, `QrPlateScanController.php`, `lead-intake.js` |
| AUD-QR-08 | PDF §2, §16#2 | General QR Auto Stand assignment policy | Conditional | Implemented | `PublicQrLeadController.php`, `LeadCaptureService.php`, `qr-form.blade.php` |
| AUD-QR-09 | PDF §2, §13 | Browser GPS coordinates capture with denial fallback | Mandatory | Implemented | `public/js/lead-intake.js`, `app/Support/LeadIntakeFields.php`, `qr-form.blade.php` |
| AUD-QR-10 | PDF §13 | Manual stand/location fallback on QR form & APK | Mandatory | Implemented | `qr-form.blade.php`, `mobile/lib/screens/manual_lead_screen.dart`, `Api/LeadController.php` |
| AUD-QR-11 | Plan §6#13 | Vernacular multi-language registration / APK support | Undecided option | Outside approved build. Confirm languages or offline scope first | `app/Services/LeadCaptureService.php`, `qr-form.blade.php` |
| AUD-QR-12 | Plan §6#13 | APK offline queue mode | Undecided option | Outside approved build. Confirm languages or offline scope first | `mobile/lib/api/udo_api.dart` |
| AUD-TD-01 | PDF §5 | Test-drive request, slot locking, confirmation, attendance, no-show reschedule | Mandatory | Implemented | `app/Services/TestDriveService.php`, `app/Models/TestDrive.php` |
| AUD-TD-02 | PDF §5, §14 | Slot strategies (`staff_assigned`, `fixed_next_day`, `driver_picked`) + filters | Mandatory | Implemented | `app/Http/Controllers/Master/TestDriveController.php`, `TestDriveService.php` |
| AUD-TD-03 | Plan §4.3 | Event-triggered follow-up tasks (`new_lead`, `interest`, `test_drive`, `exchange`, `finance`) | Conditional | Implemented | `app/Services/FollowUpTasks.php`, `app/Enums/FollowUpTrigger.php` |
| AUD-TD-04 | PDF §5–6, §17 | Unified task visibility & deduplication across `follow_up_tasks` and `whatsapp_follow_up_tasks` | Mandatory | Implemented | `app/Services/FollowUpTasks.php`, `FollowUpTaskController.php`, `WhatsAppFollowUpTask.php`, `resources/views/master/tasks/index.blade.php` |
| AUD-TD-05 | PDF §6 | Manual task assignment from Lead detail (subject, IST due, drive, manager) | Mandatory | Implemented | `app/Http/Controllers/FollowUpTaskController.php`, `FollowUpTasks.php` |
| AUD-TD-06 | PDF §5–6 | Task statuses (`pending`, `delayed`, `completed`) & UTC `completed_at` | Mandatory | Implemented | `app/Models/FollowUpTask.php`, `FollowUpTasks.php` |
| AUD-TD-07 | PDF §5 | Mandatory remarks when kept pending, marked delayed, or escalated | Mandatory | Implemented | `app/Http/Requests/FollowUpTaskRequest.php`, `mobile/lib/screens/tasks_screen.dart` |
| AUD-TD-08 | PDF §5, §16#4 | D+1 salesperson reminder & D+2 escalation to salesperson's assigned manager | Mandatory | Implemented | `routes/console.php`, `app/Services/FollowUpTasks.php` |
| AUD-TD-09 | PDF §6 | Dedicated Android Task screen (`Due today`, `Pending`, `Completed`, `Escalated`) + WhatsApp Follow-ups | Mandatory | Implemented | `mobile/lib/screens/tasks_screen.dart`, `whatsapp_follow_up_screen.dart` |
| AUD-TD-10 | PDF §6 | Admin & Manager Web Portal task views (salesperson, status, overdue, escalations) | Mandatory | Implemented | `app/Http/Controllers/FollowUpTaskController.php`, `resources/views/master/tasks/index.blade.php` |
| AUD-WA-01 | PDF §7–9 | Official Meta Cloud API & HMAC-SHA256 webhook verification | Mandatory | Implemented | `WhatsAppWebhookController.php`, `CloudWhatsAppGateway.php` |
| AUD-WA-02 | PDF §7, §16#5 | Approved templates mapped in `app_settings` with approval gate | Mandatory | Implemented | `app/Services/TemplateRegistry.php`, `SendWhatsAppMessageJob.php`, `OutboundMessageService.php` |
| AUD-WA-03 | Plan §4.4 | 24h customer session window vs fallback templates & delivery receipts | Mandatory | Implemented | `OutboundMessageService.php`, `DeliveryStatuses.php`, `SendWhatsAppMessageJob.php` |
| AUD-WA-04 | PDF §7 | Purchase Interest → Test Drive → Finance separate Yes/No state machine | Mandatory | Implemented | `WhatsAppJourney.php`, `WhatsAppCustomerJourney.php`, `InboundMessageHandler.php` |
| AUD-WA-05 | PDF §7 | Acknowledge purchase Yes once per active consent, notify the assigned salesperson and create the applicable follow-up | Mandatory | Implemented | `OperationsNotifications.php`, `WhatsAppJourney.php`, `WhatsAppCustomerJourney.php`, `FollowUpTasks.php`, `Api/WhatsAppFollowUpTaskController.php`, `Api/LeadController.php` |
| AUD-WA-06 | PDF §7 | No response sends referral message once per lead (deduplicated) | Mandatory | Implemented | `OutboundMessageService.php`, `WhatsAppJourney.php`, `WhatsAppCustomerJourney.php` |
| AUD-WA-07 | Baseline §08 | Vehicle menu & private approved catalog PDF/image dispatch | Mandatory | Implemented | `SendWhatsAppMessageJob.php`, `CloudWhatsAppGateway.php` |
| AUD-WA-08 | PDF §5, §7 | Slot selection (`driver_picked`), lock-safe assignment & confirmation | Mandatory | Implemented | `InboundMessageHandler.php`, `TestDriveService.php` |
| AUD-WA-09 | PDF §8 | Post-test-drive rating (1–5) & optional feedback text + timestamp recovery | Mandatory | Implemented | `app/Services/TestDriveFeedback.php`, `WhatsAppJourney.php`, `WhatsAppCustomerJourney.php` |
| AUD-WA-10 | PDF §8, Plan §6#10 | Low-rating & negative-feedback alerts to salesperson's manager & admins | Mandatory | Implemented | `OperationsNotifications.php`, `WhatsAppJourney.php`, `WhatsAppCustomerJourney.php` |
| AUD-WA-11 | PDF §9, §16#8 | Booking, advance payment, order & purchase notifications (deduplicated) | Mandatory | Implemented | `PurchaseService.php`, `LeadStateMachine.php`, `LeadOrderStatusController.php`, `LeadClassificationController.php` |
| AUD-WA-12 | PDF §15, Plan §6#11 | STOP opt-out & global outbound suppression (leads + unknown callers + bulk) | Mandatory | Implemented | `InboundMessageHandler.php`, `ChatbotFlowService.php`, `ConsentWithdrawalService.php`, `OutboundMessageService.php` |
| AUD-WA-13 | PDF §17 | Message logging, webhook dedupe, retries & pending receipt reconciliation | Mandatory | Implemented | `InboundMessageHandler.php`, `SendWhatsAppMessageJob.php`, `DeliveryStatuses.php` |
| AUD-WA-14 | Plan §4.4 | Dual feature-flag safety across all 4 `(documented x client)` flag combinations | Mandatory | Implemented | `tests/Feature/PostMergeIntegrationTest.php`, `WhatsAppJourneyConcurrencyTest.php` |
| AUD-RF-01 | PDF §10 | Referral capture via WhatsApp `wa.me` & signed web form (`/p/r/{referrer}`) | Mandatory | Implemented | `WhatsAppReferralService.php`, `PublicReferralController.php` |
| AUD-RF-02 | PDF §10 | Auto-tag `source='referral'` & link `referrer_lead_id` / `Referral` row | Mandatory | Implemented | `app/Services/ReferralCaptureService.php` |
| AUD-RF-03 | PDF §10 | Self-referral, duplicate mobile & suppressed-number guards | Mandatory | Implemented | `app/Services/ReferralCaptureService.php` |
| AUD-RF-04 | Plan §4.5, PDF §10 | Referral sharing & capture from Admin Portal | Mandatory | Implemented | `AdminReferralRequest.php`, `ReferralCaptureService.php`, `ReportingController.php`, `resources/views/master/reports/referrals.blade.php` |
| AUD-RF-05 | PDF §10 | Reward eligibility created on test-drive attendance & verified purchase | Mandatory | Implemented | `LeadStateMachine.php`, `BonusService.php` |
| AUD-RF-06 | PDF §10, §16#3 | Reward approval (`Pending → Approved/Hold/Rejected → Paid`) + reversals | Mandatory | Implemented | `BonusService.php`, `BonusController.php` |
| AUD-RF-07 | PDF §10, §14 | Referral connections tree, bonus approvals & dashboard referral KPIs | Mandatory | Implemented | `ReportingController.php`, `DashboardController.php`, `referrals.blade.php` |
| AUD-BK-01 | PDF §11 | Multi-select leads from filtered Lead Management table (max 100/batch) | Mandatory | Implemented | `resources/views/master/reports/leads.blade.php`, `BulkWhatsAppRequest.php` |
| AUD-BK-02 | PDF §11, §16#9 | Approved bulk template OR 24h session free-text + private PDF/image attachment | Mandatory | Implemented | `BulkWhatsAppController.php`, `BulkWhatsAppRequest.php` |
| AUD-BK-03 | PDF §11 | Consent purpose filtering & STOP suppression check at send time | Mandatory | Implemented | `OutboundMessageService.php`, `SendWhatsAppMessageJob.php` |
| AUD-BK-04 | PDF §11 | Configurable bulk-only queue rate limiter | Mandatory | Implemented | `AppServiceProvider.php`, `SendWhatsAppMessageJob.php`, `config/udo.php` |
| AUD-BK-05 | PDF §11 | Read-only Admin Campaign History & per-recipient delivery/failure status | Mandatory | Implemented | `BulkWhatsAppController.php`, `WhatsAppCampaign.php`, `resources/views/master/campaigns/` |
| AUD-BK-06 | PDF §11 | Admin-only RBAC for bulk campaign submission and history | Mandatory | Implemented | `BulkWhatsAppRequest.php`, `BulkWhatsAppController.php`, `routes/web.php` |
| AUD-CB-01 | PDF §12 | WhatsApp `Hi` welcome (`Welcome to Mahindra! How can we assist you today?`) + `Sales`/`Service` buttons incl. unknown callers without auto-consent | Mandatory | Implemented | `app/Services/ChatbotFlowService.php`, `InboundMessageHandler.php`, `WhatsAppCustomerJourney.php` |
| AUD-CB-02 | PDF §12 | WhatsApp `Sales` info, enquiry capture, centralized lead creation & dedupe without auto-consent | Mandatory | Implemented | `app/Services/ChatbotFlowService.php`, `LeadCaptureService.php` |
| AUD-CB-03 | PDF §12, §16#6 | WhatsApp `Service` contact & configurable callback request without fabricated numbers | Mandatory | Implemented | `app/Services/ChatbotFlowService.php`, `OperationsNotifications.php`, `SendWhatsAppMessageJob.php` |
| AUD-CB-04 | PDF §12, Plan §6#14 | Interactive Website Chatbot sharing backend Sales & Service flow | Mandatory | Implemented | `PublicAssistanceController.php`, `ChatbotFlowService.php`, `resources/views/public/assistance.blade.php`, `public/js/chatbot.js` |
| AUD-CB-05 | Plan §4.7 | Configuration-driven chatbot copy, contacts & assignees (no unapproved AI) | Mandatory | Implemented | `config/udo.php`, `ChatbotFlowService.php`, `PublicAssistanceController.php` |
| AUD-DB-01 | PDF §14 | Overview KPIs: Enquiries, Today's Leads, TD Requests/Confirmed/Scheduled, Bookings, Retail | Mandatory | Implemented | `app/Http/Controllers/DashboardController.php`, `resources/views/dashboard.blade.php` |
| AUD-DB-02 | PDF §14 | Task & Referral KPIs: Pending Tasks, D+1, D+2, Referrals, Successful Conversions | Mandatory | Implemented | `app/Http/Controllers/DashboardController.php`, `resources/views/dashboard.blade.php` |
| AUD-DB-03 | PDF §8, §14 | Customer Ratings & Feedback summary, average & timestamp accuracy | Mandatory | Implemented | `app/Services/TestDriveFeedback.php`, `dashboard.blade.php` |
| AUD-DB-04 | PDF §14 | Dashboard & Analytics filters: Date, Auto Stand, Salesperson, Classification | Mandatory | Implemented | `DashboardController.php`, `ReportingController.php` |
| AUD-DB-05 | PDF §14 | Salesperson-wise performance metrics | Mandatory | Implemented | `DashboardController.php`, `OperationsReport.php`, `performance.blade.php` |
| AUD-DB-06 | PDF §14 | Stand-wise statistics breakdown (`Visits`, `Leads`, `Test Drives`, `Attended`, `Purchased`, `Referrals`) | Mandatory | Implemented | `OperationsReport.php`, `ReportingController.php`, `stand_performance.blade.php` |
| AUD-DB-07 | Baseline §09, Plan §4.8 | Audited CSV exports (`leads.csv`, `salesperson-performance.csv`) | Mandatory | Implemented | `app/Http/Controllers/Master/ReportExportController.php` |
| AUD-DB-08 | PDF §14, §16, Plan §6#12 | Formal client sign-off on Dashboard metric dictionary | Acceptance decision | Awaiting client approval of metric definitions | `docs/dashboard-metrics.md` |
| AUD-SC-01 | PDF §5–6, §17 | Distinct RBAC roles: Salesperson (own), Manager (team via `manager_id`), Admin (all/config) | Mandatory | Implemented | `StaffRole.php`, `User.php`, `AppServiceProvider.php`, `FollowUpTasks.php`, `DashboardController.php`, `ReportingController.php`, `AdminLeadController.php` |
| AUD-SC-02 | Baseline | Staff auth, HTTP-only sessions, Sanctum expiry (`480m`) & revocation | Mandatory | Implemented | `StaffAuthentication.php`, `EnsureActiveStaff.php`, `StaffTokenController.php` |
| AUD-SC-03 | Baseline | OTP mobile authentication when `UDO_AUTH_MODE=otp` | Conditional | Implemented | `app/Services/StaffOtp.php`, `StaffOtpController.php` |
| AUD-SC-04 | PDF §17 | Server-side auth & ownership enforcement before every read/write | Mandatory | Implemented | `bootstrap/app.php`, `routes/api.php`, `routes/web.php` |
| AUD-SC-05 | Plan §4.9 | Consent text versioning, grants & withdrawals | Mandatory | Implemented | `Consent.php`, `ConsentWithdrawalService.php` |
| AUD-SC-06 | Plan §4.9 | Customer mobile masking in lists, campaign logs & logs | Mandatory | Implemented | `Lead.php`, `MobileNumber.php`, `BulkWhatsAppController.php`, `RedactSensitiveLogProcessor.php` |
| AUD-SC-07 | Plan §4.9 | HTTPS + HSTS security headers | Mandatory | Implemented | `SecureTransportHeaders.php`, `mobile/lib/api/udo_api.dart` |
| AUD-SC-08 | PDF §17 | Transactional audit logging for status, classification, tasks, escalations, exports, callbacks | Mandatory | Implemented | `app/Models/AuditLog.php` |
| AUD-SC-09 | Plan §4.9 | Private catalog & campaign attachment storage (`storage/app/private`) | Mandatory | Implemented | `config/filesystems.php`, `CatalogAssetController.php` |
| AUD-SC-10 | Plan §1.2#14, §4.9 | Customer data rights: export, correction, anonymization & retention CLI | Mandatory | Implemented | `LeadDataRights.php`, `ReviewLeadRetention.php` |
| AUD-SC-11 | Plan §4.9 | Webhook HMAC verification, rate limits & Form Request validation | Mandatory | Implemented | `WhatsAppWebhookController.php`, `AppServiceProvider.php` |
| AUD-SC-12 | AGENTS.md | Resumable MySQL DDL migrations, FK index safety & rollback protection | Mandatory | Implemented | `WhatsAppJourneySchema.php`, `database/migrations/2026_12_14..16_*` |
| AUD-GEO-01 | PDF §13 | Analyze intake source by rounded GPS, manual location or unknown location, including unassigned General QR leads | Mandatory | Implemented | `OperationsReport::geography`, `master/reports/analytics.blade.php` |

## AUD-QR-07 provider evidence

The repository, local environment and authorized project resources contain no provider contract or credentials. EC2 reports the VAHAN driver as disabled. The focused regression passed for the disabled path, allowlisted response fields, provider failure, rate limiting and manual fallback. The prefilled controls remain editable. The test gateway verifies application behavior only.

To close this requirement, obtain provider authorization for registration lookups from the QR intake workflow and an official sandbox contract. It must cover the endpoint and request format, authentication and required scopes, permitted response fields and their formats, timeout and error semantics, quota and retry rules, allowed test registrations, and privacy and retention terms. Provision sandbox credentials through secure configuration and confirm any network allowlisting. Verify authenticated lookup, field mapping and manual fallback against that sandbox before enabling the adapter in staging.

Physical and live WhatsApp acceptance are deferred until implementation closure.

## Historical cross-reference

The detailed original 18-page field, API, acceptance and phase inventory remains retrievable with `git show 45a95c2:docs/REQUIREMENTS_TRACEABILITY_MATRIX.md`. Its phase-era statuses are archival. Sources for baseline architecture, roles, workflows, screens, messaging, storage, API, QR, referrals, payouts, notifications and safeguards are baseline §§3–16. Baseline §§17–18 cover decisions and acceptance.
