# CAI Mahindra UDO requirements traceability matrix

## Independent review follow-up

`AUD-TD-04/05/08/09/10` use shared linked-task visibility across web and API. The reassignment regression checks former-team denial, current-manager completion and stale reminder suppression. `AUD-WA-04/05` cover purchase acknowledgement and task creation in both journeys without timing configuration. `AUD-DB` filters now reconcile by task assignee and test-drive event date. The new regression checks the IST midnight boundary and Manager scope. `AUD-QR-07` is still provider-blocked. The current live acceptance dependencies are in the staging report.

## 17 December 2026 verification update

| Requirement | Current evidence |
| --- | --- |
| §§5–6 unified tasks | `ab77d9d` links one CRM task per assigned WhatsApp task without losing historical records. Shared task editing, visibility, status, due dates, remarks and configured escalation are covered. |
| §7 purchase Yes | `eef6b98` covers both journeys, open window, approved fallback, replay and STOP. |
| §8 feedback | `f03bfe8` covers low ratings, high-rated negative text, positive feedback, staff scoping and replay. |
| §13 geography | `68ffd8e` groups lead source by rounded GPS or manual location with existing report access and filters. |
| §14 metrics | `64314df` counts canonical tasks and scopes drilldowns. Confirmed test-drive queries honor current consent. |
| §2 VAHAN | Application safeguards and manual fallback tested. Authorized live provider still unavailable. |
| §§9–12 conditional workflows | Controlled tests cover commercial events, referral rewards, finance routing, chatbots and bulk controls. Live use depends on approved configuration. |

Runtime checkpoint `64314df` passed 184 Laravel tests, 2,560 assertions and 25 Flutter widget tests. Staging has 39 migrations and nine linked WhatsApp tasks. See the [updated compliance report](FINAL_PROJECT_REQUIREMENTS_COMPLIANCE_REPORT.md).


## Final change requirements follow-up

| ID | PDF | Implementation |
| --- | --- | --- |
| AUD-TD-04, AUD-TD-06–10, AUD-DB-02 | §§5–6, 14 | Each assigned WhatsApp follow-up links to one regular task. The regular task drives Web and APK views, due dates, remarks, reminders, escalations, and Overview counts. The legacy endpoint remains compatible and synchronizes completion. Unconfigured due dates stay unset until staff set them. |
| AUD-WA-04, AUD-WA-05 | §7 | Both journeys acknowledge purchase interest once per active consent. The open window uses the documented text. An expired window uses the existing mapped and Meta-approved purchase acknowledgement template. Four focused cases cover both journeys and both window states, including replay and STOP. |
| AUD-WA-09, AUD-WA-10 | §8 | Both feedback paths share the configured negative-text rule. The documented journey alerts the assigned Manager and existing Administrator recipients on either a low rating or negative text. Tests cover high positive and negative ratings, low ratings with and without a comment, replay, and cross-team isolation. |
| AUD-QR-09, AUD-QR-10, AUD-DB-06 | §13 | Analytics groups leads by intake source and approximate captured coordinates or manually entered location. Leads without an assigned stand or location remain visible in the totals. Existing report filters and Manager team restrictions apply. The Auto Stand report remains available. |
| AUD-DB-01–06 | §14 | The Overview counts assigned WhatsApp and CRM work through the same task table. Task drilldowns preserve the selected period, salesperson, stand and classification. Confirmed-drive reporting uses the current consent's Yes response when a lead re-enrolls. Managers can open read-only lead drilldowns under their existing team access. Draft event-date definitions remain in the metric dictionary. |

## WhatsApp automation from the implementation plan

| ID | Source | Coverage | Activation or acceptance dependency |
| --- | --- | --- | --- |
| PLAN-WA-01 | §4.4, sections 7–9 | Purchase interest, test drive, and finance responses are recorded on the lead. Each Yes creates a deduplicated follow-up task and notifies the assigned salesperson. Each No uses the same referral offer per lead. | Apply the migration and enable `UDO_WHATSAPP_DOCUMENTED_JOURNEY` after wording and templates are approved. The new regression covers ordering, duplicate replies, tasks, referral deduplication, and STOP. |
| PLAN-WA-02 | §4.4, post-drive feedback | Attendance triggers a feedback request. The driver can reply with a rating of 1–5 and optional text. Ratings below the configured threshold alert active admins. | Confirm the template, threshold, and manager role with the client. Live delivery and manager acceptance are pending. |
| PLAN-WA-03 | §4.4, status messages | The existing confirmed test-drive message remains in place. A verified purchase can queue a mapped purchase template. Commercial booking, advance, and order notices are pending. | Confirm the status sources and approved templates. |
| PLAN-WA-04 | §4.4, section 15 | Existing inbound STOP, consent checks, suppression, message logs, and delivery webhooks apply to the new messages. | Provider sandbox and live delivery acceptance are pending. |
| PLAN-WA-05 | §4.6–4.7, later phase | Bulk messaging and the Sales/Service chatbot remain pending under the plan's later phase. | Confirm service contact, callback ownership, provider limits, and the associated flows. |

For out-of-window delivery, map the approved `purchase_interest`, `finance_assistance`, `test_drive_feedback`, and `purchase_update` templates. The first two use Yes/No quick replies in that order. The feedback template should instruct the driver to reply with `FEEDBACK`, a rating from 1 to 5, and an optional comment.

Local MySQL verification on 15 December 2026 passed both new journey regressions (19 assertions). The full suite run before the feedback regression was added reported five failures. The unchanged branch baseline reproduced all five.

The salesperson app lists assigned pending tasks under Notifications → Follow-ups and records completion through the authenticated API. EC2 staging routes GET `/api/v1/whatsapp-follow-ups` and POST `/api/v1/whatsapp-follow-ups/{task}/complete` through the existing mobile access filter. The additive migration is applied and both endpoints require staff authentication. The new journey flag remains disabled.

The journey checks the WhatsApp reply timestamp against the prompt and verifies the original message ID when supplied. The scheduler retries previously unmapped feedback requests after the template is configured, preserving the completed drive association. Three focused MySQL regressions passed with 52 assertions, including delayed replies, feedback recovery, and access to follow-ups.

The staging recovery update returns HTTP 503 for replies to an outbound prompt still being saved, allowing webhook redelivery without consuming the inbound ID. Feedback delivery failures eligible for retry get at most two resends, after five and ten minutes, and retain the original drive association. Three focused MySQL regressions passed with 66 assertions. The signed-in staging salesperson API returned HTTP 200 for the follow-up list, and the test session was revoked afterward.

Plain-text replies on webhook replay now use the prompt dispatch timestamp rather than the later database save time. Delivery statuses received before the outbound ID is committed are retained without a recipient number or message body. The worker applies them once the outbound record is saved, and the scheduler reconciles any remaining matches and expires unmatched receipts after seven days. Four focused MySQL cases passed with 107 assertions. The additive migration and updated webhook code are deployed to staging; the journey flag remains disabled.

The subsequent local review replaces dispatch-time checks for unquoted test-drive replies with a strict comparison against Meta's timestamped delivery evidence. The current question is required for buttons and quoted answers. Unquoted replies with missing, tied, or earlier timestamps require a fresh confirmation. The local migration adds nullable provider delivery timestamps to outbound logs and pending receipts. The independent receipt schedule runs with or without the WhatsApp Business Account ID and preserves the seven-day retention policy. Concurrent MySQL workers verified that one test-drive request is created and that an old receipt is applied rather than expired when its outbound record is being attached. The final local suite ran 74 tests and 1,185 assertions with five previously reproduced baseline failures. Flutter analysis and all 18 widget tests passed. This local revision was not deployed or enabled.

The latest local stabilization supersedes the timestamp-only decision rule. Test-drive Yes/No now requires the active question's button or a quoted reply. FAQs bypass the booking guard, and a returning test lead records new answers on its fresh consent grant while retaining previous decisions and work. Confirmed active appointments are preserved. OTP and password sessions are checked against their own modes, the analytics section uses the documented funnel terminology, the default phone policy masks conventional views, and catalog uploads require separate approval as specified by the upload and approval contracts. Audited admin data-rights exports retain full data. The additive consent-scope migration preserved legacy rows on upgrade, rollback and reapplication, and blocks rollback that would discard new history. All 79 Laravel tests passed with 1,279 assertions, including independent MySQL workers. Flutter analysis, 18 widget tests, and a local debug APK build passed. Nothing was deployed or enabled.

Staging configuration and verification on checkpoint `9a80174` (16 December 2026) installed `tesseract-ocr` `5.3.4` (`UDO_PLATE_OCR_EXECUTABLE=/usr/bin/tesseract`, verified HTTPS PNG/JPEG OCR + Chrome UI auto-populate/manual edit + camera denial fallback while noting `--psm 11` bordered/scene limits and pending physical camera UAT for `AUD-QR-06`), confirmed all `15 / 15` Meta staging templates are now `APPROVED` (`5` mapped / `10` pending mapping & §16#5 copy for `AUD-WA-02`), verified `mahindra-certbot-renew.timer` + deploy nginx hook + `certbot renew --dry-run` against TLS expiry `2026-12-20`, verified all Plan §4.1 lead filters (`AUD-LM-18` incl. `source=referral`), `AUD-LM-04` multi-driver plate review, synthetic `UDO_FINANCE_RECIPIENT_ID` + IDOR `404` (`AUD-WA-05`), `Manager` team RBAC + D+1/D+2 + low-rating alerts, temporary synthetic Chatbot Web/Chrome/WhatsApp verification (`AUD-CB-05`, restored to `404`), and recorded `AUD-RF-04` (`Plan §4.5` Admin Portal referral-entry gap) for authorization prior to modifying source code. Physical WhatsApp Scenario C3b (`+918080811780`) remains unrecorded and ready to run.

### Booking integrity and catalog dispatch

| Requirement | Enforcement | Regression evidence |
| --- | --- | --- |
| Test-drive intent | Both journey modes require a Yes/No button with the current outbound message ID or a text reply that quotes that question. The same lead, active consent grant and expected lead state are required. §§5.2 and 8 use 24 hours for session messages versus approved templates. Neither specifies a question expiry. Replies use the provider event time and current booking state. | Legacy and documented journey tests cover malformed or missing timestamps, processing past 24 hours, ambiguous replies, valid quoted and button replies, a flag change, superseded and previous-journey replies, deferred webhook replay and preservation of confirmed appointments. |
| Driver-picked slots | Each outbound list stores its test-drive ID and exact slot IDs. Only a provider-accepted list can supersede an earlier offer. A definitive dispatch rejection leaves the earlier list usable. A failed delivery on a previously accepted list allows a new offer, without reactivating superseded lists. Slot availability is checked under lock when assigning it. | Tests cover wrong references, cross-customer and cross-drive replies, unoffered slots, pending and failed replacements, interrupted dispatch, out-of-order receipts, replay, and staff assignment. Independent MySQL workers exercise slot competition, replacement coalescing and a previous consent's pending reply during re-enrollment. |
| Approved catalog only | The Cloud gateway prepares and uploads the media. Before submitting the customer message, the queue worker locks the asset row used by approval, revocation and deletion, verifies the asset version and recipient eligibility, and records a dispatch authorization. | Fake transport covers PDF, image and media templates. Independent MySQL workers run the real revocation action before authorization and after authorization. Uncertain outcomes and replay are exercised without contacting Meta. |
| Previously stabilized flows | Receipt replay and expiry, OTP, and staging re-enrollment remain covered. | Independent workers also verify single OTP redemption, one fresh consent and welcome, and recovery of an early delivery receipt. The full Laravel run exercises authentication, privacy, reporting, notifications, and data rights. |

The dispatch authorization commits before the final WhatsApp request. Revocation committed before that point prevents dispatch, including during upload. A revocation committed later prevents new dispatch authorizations. A previously authorized external request may still complete, and the application records the provider ID when available. Timeout, a missing receipt, or a worker interrupted after authorization can leave the outcome unknown. Those messages carry `catalog_dispatch_outcome_unknown` and require provider reconciliation before any manual resend. A definitive rejection can retry with a fresh approval decision. Database row locks are released before network calls.

This revision uses existing message metadata and requires no new migration. A historical booking question needs a provider message ID and evidence that it belongs to the active consent. A historical slot offer without an exact manifest needs a fresh offer. An older queued slot job without the request ID cannot produce an assignable offer. For a future rollout, drain the old outbound and webhook workers before switching versions. Reissue any pending legacy slot offers with the updated workers or complete them through the staff assignment flow. Live WhatsApp, physical Android, and production-size migration acceptance remain pending.

An outbound slot list with unknown provider acceptance is recorded as `slot_dispatch_outcome_unknown`. The system leaves the drive in the staff booking queue and holds automated replacement and selection until staff can assign it. An actual appointment date or a slot's capacity can still make a selection unavailable. No separate lifetime has been approved for a booking question or slot offer.

### Journey schema recovery and rollback

The four existing journey migrations validate their columns, indexes and constraints and resume from compatible partial MySQL changes. No migration ledger entries need editing, and the scope column's default of zero preserves existing follow-up tasks under their original consent context. There is no separate data backfill. An incompatible definition stops migration with the object name and the expected definition.

For an interrupted migration, keep the application and workers on a release that is compatible with the current schema, pause journey writers, and take a verified backup. On the intended database, rerun `php artisan migrate` using the same release. Compatible steps that already committed are validated and skipped. If validation reports an incompatible definition, reconcile that object against the expected definition through a reviewed, backed-up schema change before retrying. Leave migration history and business rows intact.

For application rollback, drain the outgoing release's outbound queue workers and webhook processing, retain the additive schema, and switch the application and workers together. The pre-journey application uses the original columns. Journey-aware builds that write the original two-column task key require a compatibility review when scoped tasks exist. Never run the legacy and updated WhatsApp writers together during the changeover.

For schema reversal, first stop all writers and run the read-only `php artisan udo:preflight-whatsapp-rollback`. It reports every blocking field or table. Every journey migration checks that same full scope before its first destructive statement, including original and renewed decisions, tasks, feedback, pending receipts, and provider delivery evidence. Keep the schema when any history is present. A separate schema reversal after archival requires a verified backup, restoration rehearsal, and data-integrity verification. Reapplication only creates schema objects.

Isolated MySQL verification covers all four committed boundaries of the consent-scope migration, compatible partial columns, tables and constraints in the earlier migrations, incompatible definitions, upgrade with historical data, and repeated migration execution. It also covers a clean rollback and reapplication and a mixed-history rollback blocked before DDL. These cases reconstruct the partially committed schemas on MySQL. They do not simulate process loss at production scale.

The local suite passed 113 Laravel tests and 1,583 assertions across booking, migration, and existing CRM coverage, including nine independent-worker cases. Flutter analysis, 18 widget tests, the Android debug build, PHP lint, Pint, and `git diff --check` passed. Live WhatsApp, physical Android testing, and production-scale migration rehearsal remain pending.

## Test audit remediation

| Findings | Requirements | Remediation and evidence |
| --- | --- | --- |
| BUG-001 | FLW-002, API-002, DEC-002 | OTP login remains deferred at the project owner's request; the OTP regression test remains visible. |
| BUG-002 | ROL-001, SEC-014 | Protected API requests with inactive staff or a disallowed authentication mode return 401. Verified by StaffAuthenticationTest on MySQL 8.4. |
| BUG-003–005 | ROL-009, ROL-012, ROL-015–021, ROL-025–026 | Removed the reintroduced permission editor and restored fixed role gates. Purchase verification uses the latest booking's showroom. WhatsAppAndTestDriveTest checks unauthorized actions and the prior-showroom boundary. |
| BUG-006–007 | WEB-003, WEB-013 | Admin lead detail displays test-drive history. Showroom staff receive only their showroom's history. Assigned staff is optional, administered by admins, and stored separately from the attendance recorder. MySQL admin and showroom regressions cover these paths. Apply the additive migration to the dedicated development schema. |
| BUG-008 | PUB-011–012, REF-003 | The referral browser form checks a signed, consent-validated request before submitting. The checks return a generic eligibility response and keep referrer contact data server-side. OperationsCompletionTest covers the HTTP contract; Chrome checked rejection, focus, retry, and successful submission at phone width. |
| BUG-009–010 | MOB-020, MOB-022–023 | Lost and withdrawn leads display disabled contact controls and an explanation. Flutter analysis passed and all 11 widget tests passed, including both contact restrictions. Physical device handoff stays pending. |

## Full-document implementation follow-up

The current workspace adds verified configuration paths for mobile OTP, optional visit observations, referral intake and expiry, referral bonuses, manual payout records and reversals, staff alerts, operations reporting, and lead data-rights actions. The `OperationsCompletionTest` suite covers the new Laravel entry points. Android widget tests and a debug APK build cover the mobile release candidate.

| Requirements | Current implementation and remaining evidence |
| --- | --- |
| FLW-002, DEC-002, SEC-009–010 | OTP delivery via an approved HTTPS SMS gateway is configurable and single-use verification is tested. Staging still uses local-password mode. An actual provider and approved production provisioning are required for live acceptance. |
| FLW-005–008, FLW-015, QR-015–016 | Check-in can store optional count and location when enabled on both clients and server. The Android build includes explicit location permission handling. Visit QR display and 15-second lead refresh are present. Outdoor sunlight/device location acceptance remains open. |
| FLW-020–024, DEC-007–009 | Staff-assigned remains the default. Fixed next-day and driver-picked modes consume configured showroom availability. An optional referral after booking is disabled by default. Approved template delivery and client slot policy still require live acceptance. |
| QR-017–018, REF-001–008, REF-014, ACC-022, ACC-025–028 | Signed expiring links support public self-opt-in and the WhatsApp opt-in path. The database retains acceptance, rejection reason, and first attribution. Live delivery of the branded referred-person welcome and complete physical referral verification remain open. |
| PAY-001–019, ACC-030–036, ACC-049 | A direct referrer earns at most one row per attendance or purchase event. Amounts can be null until configured. The admin can approve, hold, reject, record payment and record a compensating reversal with an audit trail. Actual disbursement is external. Approved client payout policy, amounts and any additional compensation rules are required. |
| NOT-004–011, ACC-038–039 | In-app alerts, filtered admin leads, funnel counts, salesperson performance and referral drill-down are implemented. Opt-in WhatsApp referral and bonus notices require approved mappings. External reminders and push remain configuration decisions. |
| SEC-001–005, SEC-030–038, ACC-043–044 | HTTPS and disk encryption have staging evidence. HSTS is configured in application responses. Admin export, name correction, anonymization and retention preview are implemented. Production retention rules, backup handling, secret-scan evidence and release verification remain open. |

Several older matrix rows below retain phase-specific evidence pending reconciliation. A passing automated path does not establish live Meta approval, approve a client policy, or replace production acceptance.

EC2 staging verification on 7 December 2026 confirmed all six operations migrations, successful rendering for the private leads, funnel, performance, referral, bonuses, slots and notifications pages, and the HSTS header at the public HTTPS edge. The public edge blocks direct admin and unauthenticated inbox access. The Laravel suite passed 59 tests with 867 assertions, and the Flutter suite passed 10 widget tests. The four existing branded Mahindra templates still showed `PENDING` in Meta. Production SMS, retention, and bonus policy settings remain unset.

**Internal development and QA. Audit baseline 26 November 2026.** The original Development Requirements v1.0, pages 1–18, govern scope, behavior and acceptance. The MVP Implementation Plan rev. 2.0, pages 1–4, and the approved six-phase roadmap sequence delivery. The approved stack is Laravel/PHP for the backend and web, Flutter/Dart for Android-first mobile, MySQL, versioned REST, and official Meta WhatsApp Business Cloud API. Pages 1–2 and 18 identify the original as an internal companion. The separate client proposal was unavailable, so scope that explicitly refers to that proposal is recorded as pending evidence.

- [Original CAI Mahindra UDO Development Requirements, v1.0](<C:/Users/shaik/Desktop/Anhet WorkSpace/CAI_Mahindra_UDO_Dev_Requirements.pdf>)
- [CAI Mahindra UDO MVP Implementation Plan, rev. 2.0](<C:/Users/shaik/Downloads/CAI_Mahindra_UDO_MVP_Plan.pdf>)
- Approved roadmap and Phase 1 scope in the project conversation. This file records the reconciled sequence and audit findings for review.

## Phase 3 implementation and audit status

**Phase 3 WhatsApp Cloud integration implemented. Automated verification uses MySQL 8.4, the fake gateway for workflow regressions, and the Cloud gateway with simulated Meta HTTP responses.** The rollout gate still requires approved account configuration, consent and template copy, an approved catalog, live Meta callbacks in staging, and phase approval. The referral journey remains in Phase 4.

## Phase 2 implementation and audit status

**Phase 2 backend and web lead-capture modules implemented and verified on isolated MySQL; Flutter mobile UI and real Meta WhatsApp sending remain separate tracks.** Phase 2 adds stand visits (`open_key` virtual unique constraint), opaque SHA-256 QR token issuance/revocation/resolution, public QR driver intake (`/p/q/{token}`), immutable `consent_texts` + `consents` + `udo:consent-text:create`, E.164 normalization/dedupe, HMAC-SHA256 `suppressions` (`UDO_HASH_KEY`), `LeadStatus` + `LeadStateMachine`, `LeadCaptured` event (after commit), scoped `/api/v1` visits/QR/leads endpoints, and `docs/api/openapi.yaml`.

## Phase 1 audit and remediation report

**Phase 1 remediation implemented; final post-CSS re-run and live Android profile/screenshot re-capture pending.** Phase 1 open technical findings (`DAT-002`, `DAT-005`, `DAT-017`, `DAT-024`, `DAT-025`, `DAT-032`, `DAT-096`–`DAT-098`, `DAT-151`, `API-013`, `WEB-025`, `ROL-004`, `SEC-017`, `SEC-021`, `SEC-022`, `SEC-038`, `SEC-039`, `SEC-041`, `DEC-001`) were remediated in code and verified against isolated MySQL before the final CSS alignment line. Production authentication (`DEC-002`) remains intentionally pending client confirmation. Phase 2 has not started.

| Finding | IDs | Remediation evidence and remaining disposition |
| --- | --- | --- |
| Stored timestamps violate the UTC requirement | DAT-002, DAT-003 | **Remediated.** Pinned `timezone => '+00:00'` on `mysql`/`mariadb` connections in `config/database.php`, guarded `@@session.time_zone === '+00:00'` in `TestCase`, adjusted the 2 prior dev `SYSTEM`-zone rows by `+19800`s, and added `DisplayTime::format()` (`Asia/Kolkata`) across dashboard, threshold, and master edit views. |
| Stand and showroom master data omit original fields | DAT-024, DAT-025; DAT-096, DAT-097; DAT-098; WEB-025 | **Remediated.** Added migration `2026_11_26_000400_add_location_and_hours_fields_to_masters` (`auto_stands.lat/lng`, `showrooms.lat/lng/hours_json`), model casts, Form Request validation, API resources, and web edit/create form fields. Map/GPS activation and production hours remain Phase 2/3 client decisions. |
| Audit and observability foundation is incomplete | DAT-151, DAT-017, SEC-017, SEC-021, SEC-022, SEC-038, SEC-039, SEC-041 | **Remediated.** Added `audit_logs.ip` migration, HTTP IP capture (`null` on CLI), `User::auditLogs()`, `CorrelateRequest` (`X-Request-Id` + `Context`), `StructuredLogTap` (`JsonFormatter`), and `RedactSensitiveLogProcessor` (scrubs passwords/tokens/full mobiles). Reverse-proxy logs remain Phase 6 ops verification. |
| Warm classification can be enabled without dedicated approval control | DAT-032, MOB-007, DEC-001 | **Remediated.** Added `UDO_WARM_CATEGORY_ENABLED=false` (`config('udo.warm_category_enabled')`), enforced 422 rejection of `warm_max` and `category=warm` when disabled, ignored `warm_max` in category calculation/scopes, and hid unapproved warm UI inputs behind a notice. |
| Staff number normalization and stand query differ from the source | DAT-005, API-013 | **Remediated.** Added `MobileNumber::normalize()` (`+91` for 10-digit Indian inputs) across login, staff CRUD, rate limiter, `udo:bootstrap-admin`, and Flutter `UdoApi.normalizeStaffMobile`. Aligned `/api/v1/stands` and web filter to `query` per §10 while preserving `search` as a backward-compatible alias. |
| Local staff auth works and production auth is blocked | DEC-002, MOB-032 | **Open / Partial.** Production auth intentionally returns 503 (`DEC-002`). Local PHPUnit (`17 tests, 230 assertions`), Pint, and 5 Flutter widget tests passed. On the Android emulator (`emulator-5554`), live invalid-credential UI error against the testing server passed, while live profile/sign-out execution and valid Android `screencap` re-captures remain pending due to headless black frames and `BypassSandbox` cancellation. |

### Audit results and evidence

| Evidence | Files or surface | Verification and result |
| --- | --- | --- |
| E-DOC | Original and MVP sources above, approved roadmap, [AGENTS.md](../AGENTS.md), [README.md](../README.md) | Reviewed all 18 original pages and four MVP pages. Checked original diagrams, permission table, screen specifications, field table, all proposed routes, conditional branches and acceptance criteria. Reconciled into six phases. |
| E-SRC | Code and schema in linked implementation references | Direct inspection. An inspected field or route alone does not verify runtime behavior. |
| E-DB | [Database configuration](../config/database.php), [migrations](../database/migrations), [seeder](../database/seeders/DatabaseSeeder.php), [test schema guard](../tests/TestCase.php) | Confirmed workspace-local MySQL 8.0.45 and the `cai_mahindra_udo_dev`/`cai_mahindra_udo_test` schemas, with 13 tables each. Test runs exercised migrations and transactions only on the guarded test schema. Foundation seed initializes a blank threshold record. |
| E-AUTH | [StaffAuthenticationTest](../tests/Feature/StaffAuthenticationTest.php) | Eight cases passed (17 total / 230 assertions with `MasterDataTest`). Covers bearer sign-in/profile/logout and revocation, production denial, expired token/inactive staff, normalized web/API throttling, browser session sign-in/sign-out, local admin bootstrap with 10-digit normalization, and `X-Request-Id` + redacted JSON logs. |
| E-MASTER | [MasterDataTest](../tests/Feature/MasterDataTest.php) | Passed showroom/staff CRUD, `lat`/`lng`/`hours_json` persistence and validation, redacted actor/role audit, `ip` capture on all 7 privileged Phase 1 mutations, and `User::auditLogs()`. |
| E-STD | [MasterDataTest](../tests/Feature/MasterDataTest.php) | Passed stand create/read/partial update with `lat`/`lng`, inactive visibility, threshold validation, default warm rejection + approved warm/hot/weak calculation, `query` + `search` alias filtering, and audit existence. |
| E-ROLE | [MasterDataTest](../tests/Feature/MasterDataTest.php), [route middleware](../bootstrap/app.php) | Salesperson stand-read/admin denial, denied guessed admin ID, last-admin protection and revoked token, and enabled `showroom_staff` web profile + inactive-showroom browser denial passed. |
| E-BLADE | [MasterDataTest](../tests/Feature/MasterDataTest.php), [Blade master views](../resources/views/master) | `test_admin_can_submit_master_data_forms_in_the_browser` and showroom/threshold/warm-gate view assertions passed via Laravel HTTP test client. |
| E-PROBE | [Laravel routes](../routes/api.php), [test schema guard](../tests/TestCase.php) | Prior audit probes verified database session expiry and inverse relations; Phase 1 remediation added automated tests for UTC epochs, IST display, `User::auditLogs()`, and dev-DB migration + retained-row UTC adjustment (`2026-11-26 04:51:11`). |
| E-UTC | [Laravel app config](../config/app.php), [MySQL connection](../config/database.php), [DisplayTime](../app/Support/DisplayTime.php) | Passed `test_utc_storage_and_ist_display_semantics`: `@@session.time_zone === '+00:00'`, `UNIX_TIMESTAMP(created_at)` matches UTC epoch within 2s, and `DisplayTime::format()` renders `Asia/Kolkata` (`IST`) on web views. |
| E-ROUTES | [API routes](../routes/api.php), [web routes](../routes/web.php) | `routes/web.php` explicitly uses `auth:web`; Phase 1 web/API routes exercised by PHPUnit. |
| E-IGNORE | [.gitignore](../.gitignore), [mobile .gitignore](../mobile/.gitignore), [environment template](../.env.example) | Verified standalone Git root (`develop`, no commits yet); `.env`, `.env.testing`, `.local/`, `vendor/`, and `mobile/build/` remain ignored. |
| E-FL | [StaffScreen](../mobile/lib/screens/staff_screen.dart), [UdoApi](../mobile/lib/api/udo_api.dart), [widget tests](../mobile/test/widget_test.dart) | `dart format` clean, `flutter analyze --no-pub` clean, 5 widget tests passed (including `normalizeStaffMobile`), and `flutter build apk --debug --no-pub` succeeded. Live emulator verified error state against testing API; live profile/sign-out and physical device checks remain pending. |
| E-VIS | [VisitAndQrTest](../tests/Feature/VisitAndQrTest.php) | Passed visit check-in, `open_key` virtual unique constraint + race recovery, `GET /stands` `last_visit_at`, `PATCH /visits/{id}` duration/notes & auto-revocation, salesperson vs admin scoping (`404`), `showroom_staff` denial (`403`), `GET /leads` masking & filters, and `LeadStateMachine` transitions + `lead.status` audit. |
| E-QR | [VisitAndQrTest](../tests/Feature/VisitAndQrTest.php), [PublicQrLeadCaptureTest](../tests/Feature/PublicQrLeadCaptureTest.php) | Passed opaque base64url issuance, SHA-256 hash-only storage, reissue revocation, `GET /visits/{id}/qr` metadata-only (no `qr_url`), manual revoke, `end_of_day_ist` & `hours` expiry, raw token absent from DB/logs, and HTTP 410 on expired/revoked/tampered/inactive-staff/inactive-stand/ended-visit QRs. |
| E-PUB | [PublicQrLeadCaptureTest](../tests/Feature/PublicQrLeadCaptureTest.php) | Passed public QR Blade form (`GET/POST /p/q/{token}`), no gov ID, consent required, `udo:consent-text:create`, `ConsentText` immutability, 503 block without active consent text, Indian mobile normalization/validation, 409 dedupe & `UDO_HASH_KEY` suppression, idempotent replay (`200`) vs key conflict (`422`), `LeadCaptured` event, per-IP/per-token 429 rate limits, and audit rows. |
| E-WA | [WhatsAppAndTestDriveTest](../tests/Feature/WhatsAppAndTestDriveTest.php) | Passed full WhatsApp journey with `FakeWhatsAppGateway`, `LeadCaptured` -> `first_contact` -> `whatsapp_sent`, inbound model/catalog/Yes/No handling, 24h window (`session` vs `template`), dedupe, transient backoff retry vs permanent fail, unmapped template block, `STOP`/`unsubscribe` in mid & `purchased` states, runtime consent/suppression checks on queued jobs, signed webhook HMAC verification, and missing Cloud credentials. |
| E-FL-WA | [Flutter lead detail](../mobile/lib/screens/lead_detail_screen.dart), [widget tests](../mobile/test/widget_test.dart), [lead API tests](../tests/Feature/WhatsAppAndTestDriveTest.php) | The scoped lead API retains the latest outbound message after inbound replies and returns the booking confirmation status and consent withdrawal time. Flutter widget tests cover the slot details, periodic delivery refresh, and the opt-out display. Live Meta and device verification remain part of staging. |
| E-CLOUD | [CloudWhatsAppGatewayTest](../tests/Feature/CloudWhatsAppGatewayTest.php), [WhatsAppAndTestDriveTest](../tests/Feature/WhatsAppAndTestDriveTest.php) | HTTP-fake tests cover Graph template and button payloads, private catalog upload by media ID, classified errors, and the QR-to-Cloud booking flow. MySQL tests cover the current-slot acceptance gate, callback sender and timestamp checks, and monotonic message status. Final `composer test` on isolated MySQL 8.4.13 passed 45 tests and 700 assertions. Pint and Dart formatting checks passed. Live Meta and account approval evidence are pending. |
| E-FAQ | [WhatsApp workflow tests](../tests/Feature/WhatsAppAndTestDriveTest.php), [Cloud gateway tests](../tests/Feature/CloudWhatsAppGatewayTest.php) | Verified approved passage retrieval and composition, data minimization, provider and no-match fallbacks, window and STOP checks, and regular booking. `composer test` on isolated MySQL 8.4.13 passed 49 tests and 735 assertions with simulated OpenAI and WhatsApp responses. |
| E-WA-UI | [Desktop booking view](ui-review/phase-3/whatsapp-booking-desktop.png), [Responsive booking view](ui-review/phase-3/whatsapp-booking-responsive.png) | Reviewed the assigned-slot and accepted-confirmation display in Chrome at 1280 and 540 pixels using the existing Blade layout and synthetic test data. |
| E-CAT | [WhatsAppAndTestDriveTest](../tests/Feature/WhatsAppAndTestDriveTest.php) | Passed vehicle model creation, private-disk PDF/image catalog upload, unapproved asset send block, approval/unapproval audit, and `/storage/...` HTTP 403 block. |
| E-TD | [WhatsAppAndTestDriveTest](../tests/Feature/WhatsAppAndTestDriveTest.php) | Passed `TestDrive` creation from inbound Yes, `active_lead_id` single-active-drive constraint, slot assignment/confirmation, explicit `attended`/`no_show` recording, `no_show` -> reschedule preserving history, `showroom_staff` own-showroom scoping (`404`/`403`), and `salesperson` `403` denial. |
| E-PUR | [WhatsAppAndTestDriveTest](../tests/Feature/WhatsAppAndTestDriveTest.php) | Passed `Purchase` creation only from `test_drive_completed` (`422` otherwise, `409` on duplicate), `purchases` persistence, `lead.purchased` audit, `salesperson` `403`, and `showroom_staff` own-showroom scoping (`404` on other showroom). |

`composer test` passed **17 tests and 230 assertions** on isolated MySQL and `php vendor/bin/pint --test` passed after all PHP/Blade edits (one subsequent 1-line CSS grid alignment tweak `.field { align-content: start; }` in `public/css/app.css` was made without a final re-run due to `BypassSandbox` cancellation). No real Meta sends, production-host testing, CRM changes or client policy approvals were part of this remediation.

### Reconciled six-phase roadmap

| Phase | Scope preserved from original and MVP | Verification and handoff |
| --- | --- | --- |
| 1. Foundation | Standalone repo, approved platforms, MySQL, auth, staff access, users, showrooms, stands and thresholds. The original master fields, UTC, audit and observability gaps remain attached to Phase 1. Start approved Meta onboarding preparations early. | Review open findings before authorizing further work. Verify local/production separation and complete missing foundation evidence. Release auth depends on approved method. |
| 2. Lead capture | Salesperson stand list/detail, scoped visits and visit history, QR issue/read/reissue/revoke, mobile scanning, driver form, normalized dedupe, consent and own leads with automatic refresh. Preserve attribution, user-facing errors and API idempotency. | Verify positive and failure paths on MySQL, Android and mobile web, including sunlight, expired/tampered/revoked QR, authorization and concurrency. Optional GPS/map/observed count remain approval-dependent. |
| 3. WhatsApp and test drives | Official integration, catalog approval/version/language, provider webhooks, customer window, STOP/withdrawal, message/audit logs, queue retries, booking/attendance/no-show/verified purchase and lead-state rules. Add booking and message detail to staff clients. | Verify allowed transitions and failures, provider acceptance, old/duplicate replies, template/approval rules, security, showroom isolation and explicit attendance. Last-mile slot rules, permissions and evidence need client approval. |
| 4. Referrals and bonuses | Finish decline-to-referral link, recipient consent and same journey, prior-customer checks, first attribution, suppression, rejection records, direct-only bonus uniqueness, configured INR amounts, manual payout and compensating actions. | Referrals, payout controls, negative and concurrent reward cases, no reward on booking/no-show, preserved history and provider notifications. Resolve payment reference and opt-in before acceptance. |
| 5. Dashboard and operations | Leads and original fields/filters, funnel, stand performance and counts, salesperson reporting, referral tree, operational settings, inbox and dashboard alerts, privacy export/correction/deletion and approved retention. | Reconcile reporting against MySQL, prove scoped notifications and data rights, and confirm filter/retention decisions. Maps/calendar and optional channels remain tracked. |
| 6. QA and release | Full original acceptance, end-to-end environments, Android devices, HTTPS/HSTS, encryption, secrets, scale, queue and scheduler, DB backup/restore, signing, staging/UAT, deployment and handover. | Review every row against the original. Obtain sign-off and verify 100% of mandatory and approved requirements with zero unresolved mandatory rows. |

### Decisions to reconcile before dependent work

- **Phase 2** covers threshold approval and field policy, `search`/proposed `query`, staff and driver number formats, service area, controller/consent text, duplicate QR response and visit notes, and the hash-only current-QR read contract. A raw token must remain unrecoverable from storage. A distinct token issuance or metadata response can be considered only at contract review.
- **Phase 3** covers first-message template versus in-session interactive list, source no-show timing versus staff action, whether verified purchase can be recorded before completed attendance, and the purchased/STOP conflict. Withdrawal and promotion suppression apply regardless of state. Any correction must preserve auditable purchase and reward history.
- **Phase 4** covers recipient independent consent and name capture, payout-reference inconsistency, role and payout rules, and prior-customer interpretation. Original §18 acceptance expects a payment reference on paid. The proposed API and §05.4 do not resolve source wording.
- **Phase 5–6** cover lead filters referenced by the unavailable client proposal, retention and payout history, reporting reconciliation, and production hosting, residency and sign-off.

## Matrix conventions

`M` is mandatory from the original requirements or explicitly approved baseline, `S` is a suggested design or exact route shape, and `C` is client-approval-dependent. Suggested or conditional rows still preserve the associated mandatory business rule through its own ID. **Verified** means the stated requirement has implementation and verification evidence. **Partial**, **Missing**, **Deviation**, **Unverified** and **Blocked** are open findings. **Planned** and **Approval pending** are future work or policy. **Superseded** applies to reference technology alternatives replaced by the approved stack. A dash means there is no relevant existing implementation or no known dependency. **Not run** means no verification has been executed for that row. IDs for related concepts can recur as links between flow, data, contract and acceptance, but each row has its own stable unique ID.

| Scope | Rows | Verified | Partial | Missing | Deviation | Unverified | Blocked | Planned | Approval pending | Superseded |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| All phases | 674 | 339 | 65 | 0 | 0 | 1 | 3 | 172 | 90 | 4 |
| Phase 1 | 133 | 106 | 10 | 0 | 0 | 0 | 3 | 0 | 10 | 4 |
| Phase 1 mandatory | 100 | 90 | 9 | 0 | 0 | 0 | 1 | 0 | 0 | 0 |
| Phase 2 | 155 | 97 | 30 | 0 | 0 | 0 | 0 | 7 | 21 | 0 |
| Phase 2 mandatory | 116 | 84 | 25 | 0 | 0 | 0 | 0 | 7 | 0 | 0 |
| Phase 3 | 183 | 136 | 21 | 0 | 0 | 0 | 0 | 1 | 25 | 0 |
| Phase 3 mandatory | 141 | 119 | 19 | 0 | 0 | 0 | 0 | 1 | 2 | 0 |

Counts include each source claim and acceptance criterion separately. They measure traceability rows, not a feature completion percentage.

### Implementation path references

| Ref | Repository paths |
| --- | --- |
| DOC | [README.md](../README.md), [AGENTS.md](../AGENTS.md), this matrix |
| BE | [composer.json](../composer.json), [Laravel bootstrap](../bootstrap/app.php), [web controllers](../app/Http/Controllers) |
| API, WEB | [routes/api.php](../routes/api.php), [routes/web.php](../routes/web.php), respectively |
| APP-HTTP | [bootstrap/app.php](../bootstrap/app.php), [AppServiceProvider.php](../app/Providers/AppServiceProvider.php), [CorrelateRequest.php](../app/Http/Middleware/CorrelateRequest.php) |
| DB, MIG, SEED | [config/database.php](../config/database.php), [database/migrations](../database/migrations), [DatabaseSeeder.php](../database/seeders/DatabaseSeeder.php), respectively |
| ENV | [.env.example](../.env.example), [.env.testing.example](../.env.testing.example), [app config](../config/app.php), [UDO config](../config/udo.php), [session config](../config/session.php) |
| AUTH | [StaffAuthentication.php](../app/Services/StaffAuthentication.php), [web sessions](../app/Http/Controllers/Auth/StaffSessionController.php), [bearer auth](../app/Http/Controllers/Api/StaffTokenController.php), [login validation](../app/Http/Requests/StaffLoginRequest.php), [bootstrap admin](../app/Console/Commands/BootstrapAdmin.php), [MobileNumber.php](../app/Support/MobileNumber.php), [rate limiter](../app/Providers/AppServiceProvider.php) |
| ACCESS | [EnsureActiveStaff.php](../app/Http/Middleware/EnsureActiveStaff.php), [EnsureStaffAccess.php](../app/Http/Middleware/EnsureStaffAccess.php), [gates](../app/Providers/AppServiceProvider.php), [StaffRole.php](../app/Enums/StaffRole.php) |
| U | [User.php](../app/Models/User.php), [StaffController.php](../app/Http/Controllers/Master/StaffController.php), [StaffRequest.php](../app/Http/Requests/StaffRequest.php), [StaffManagement.php](../app/Services/StaffManagement.php), [staff/showroom migration](../database/migrations/0001_01_01_000000_create_staff_and_showrooms.php) |
| SH | [Showroom.php](../app/Models/Showroom.php), [ShowroomController.php](../app/Http/Controllers/Master/ShowroomController.php), [ShowroomRequest.php](../app/Http/Requests/ShowroomRequest.php), [staff/showroom migration](../database/migrations/0001_01_01_000000_create_staff_and_showrooms.php), [master location/hours migration](../database/migrations/2026_11_26_000400_add_location_and_hours_fields_to_masters.php) |
| ST | [AutoStand.php](../app/Models/AutoStand.php), [StandThreshold.php](../app/Models/StandThreshold.php), [AutoStandController.php](../app/Http/Controllers/Master/AutoStandController.php), [StandThresholdController.php](../app/Http/Controllers/Master/StandThresholdController.php), [StandThresholdRequest.php](../app/Http/Requests/StandThresholdRequest.php), [stand/threshold migration](../database/migrations/2026_11_26_000100_create_auto_stands_and_thresholds.php), [master location/hours migration](../database/migrations/2026_11_26_000400_add_location_and_hours_fields_to_masters.php), [DisplayTime.php](../app/Support/DisplayTime.php) |
| ST-FORM, MASTER-VIEWS | [stand views](../resources/views/master/stands), [master views](../resources/views/master), respectively |
| AUD | [AuditLog.php](../app/Models/AuditLog.php), [MasterData.php](../app/Services/MasterData.php), [StaffManagement.php](../app/Services/StaffManagement.php), [audit migration](../database/migrations/2026_11_26_000200_create_audit_logs.php), [audit IP migration](../database/migrations/2026_11_26_000500_add_ip_to_audit_logs_table.php) |
| LOG, STORAGE | [config/logging.php](../config/logging.php), [StructuredLogTap.php](../app/Logging/StructuredLogTap.php), [RedactSensitiveLogProcessor.php](../app/Logging/RedactSensitiveLogProcessor.php), [config/filesystems.php](../config/filesystems.php) |
| FL, TEST | [mobile/lib](../mobile/lib), [mobile/android](../mobile/android), [mobile tests](../mobile/test), and [Laravel tests](../tests) |
| UI-WEB | [web theme](../public/css/app.css), [web interaction script](../public/js/ui.js), [Blade UI components](../resources/views/components/ui), [staff views](../resources/views) |
| UI-FL | [Flutter theme](../mobile/lib/ui/udo_theme.dart), [notice widget](../mobile/lib/ui/udo_notice.dart), [staff screen](../mobile/lib/screens/staff_screen.dart), [widget tests](../mobile/test/widget_test.dart) |
| UI-DOC | [UI design guidelines](UI_DESIGN_GUIDELINES.md), [Phase 1 screenshots](ui-review/phase-1), [AGENTS.md](../AGENTS.md) |
| VIS | [Visit.php](../app/Models/Visit.php), [VisitController.php](../app/Http/Controllers/Api/VisitController.php), [VisitService.php](../app/Services/VisitService.php), [StoreVisitRequest.php](../app/Http/Requests/StoreVisitRequest.php), [UpdateVisitRequest.php](../app/Http/Requests/UpdateVisitRequest.php), [VisitResource.php](../app/Http/Resources/VisitResource.php), [visits/qr migration](../database/migrations/2026_11_27_000100_create_visits_and_qr_codes_tables.php) |
| QR | [QrCode.php](../app/Models/QrCode.php), [VisitQrController.php](../app/Http/Controllers/Api/VisitQrController.php), [QrTokenService.php](../app/Services/QrTokenService.php), [QrCodeMetadataResource.php](../app/Http/Resources/QrCodeMetadataResource.php), [visits/qr migration](../database/migrations/2026_11_27_000100_create_visits_and_qr_codes_tables.php) |
| LD | [Lead.php](../app/Models/Lead.php), [LeadStatus.php](../app/Enums/LeadStatus.php), [LeadStateMachine.php](../app/Services/LeadStateMachine.php), [LeadCaptured.php](../app/Events/LeadCaptured.php), [LeadController.php](../app/Http/Controllers/Api/LeadController.php), [LeadResource.php](../app/Http/Resources/LeadResource.php), [leads/consents migration](../database/migrations/2026_11_27_000300_create_leads_and_consents_tables.php) |
| CON | [Consent.php](../app/Models/Consent.php), [ConsentText.php](../app/Models/ConsentText.php), [CreateConsentText.php](../app/Console/Commands/CreateConsentText.php), [consent_texts migration](../database/migrations/2026_11_27_000200_create_consent_texts_table.php), [leads/consents migration](../database/migrations/2026_11_27_000300_create_leads_and_consents_tables.php) |
| SUP | [Suppression.php](../app/Models/Suppression.php), [suppressions migration](../database/migrations/2026_11_27_000400_create_suppressions_table.php), [MobileNumber.php](../app/Support/MobileNumber.php) |
| PUB-QR | [PublicQrLeadController.php](../app/Http/Controllers/PublicQrLeadController.php), [PublicQrLeadRequest.php](../app/Http/Requests/PublicQrLeadRequest.php), [LeadCaptureService.php](../app/Services/LeadCaptureService.php), [public views](../resources/views/public), [publicLayout.blade.php](../resources/views/layouts/publicLayout.blade.php) |
| OPENAPI | [Phase 2/3 OpenAPI specification](api/openapi.yaml) |
| WA-FAQ | [FAQ retrieval](../app/Services/WhatsApp/FaqKnowledge.php), [FAQ response composition](../app/Services/WhatsApp/FaqAnswer.php), [configuration](../config/udo.php), [integration guide](whatsapp-integration-contract.md) |
| WA-MOD | [VehicleModel.php](../app/Models/VehicleModel.php), [CatalogAsset.php](../app/Models/CatalogAsset.php), [VehicleModelController.php](../app/Http/Controllers/Master/VehicleModelController.php), [CatalogAssetController.php](../app/Http/Controllers/Master/CatalogAssetController.php), [catalog migration](../database/migrations/2026_11_28_000100_create_vehicle_models_and_catalog_assets_tables.php), [model views](../resources/views/master/models) |
| WA-SET | [AppSetting.php](../app/Models/AppSetting.php), [AppSettingsController.php](../app/Http/Controllers/Master/AppSettingsController.php), [TemplateRegistry.php](../app/Services/TemplateRegistry.php), [settings migration](../database/migrations/2026_11_28_000200_add_model_id_to_leads_and_create_app_settings_table.php), [settings view](../resources/views/master/settings/show.blade.php) |
| WA-GW | [WhatsAppGateway.php](../app/Contracts/WhatsAppGateway.php), [FakeWhatsAppGateway.php](../app/Services/WhatsApp/FakeWhatsAppGateway.php), [CloudWhatsAppGateway.php](../app/Services/WhatsApp/CloudWhatsAppGateway.php), [WhatsAppSendResult.php](../app/Services/WhatsApp/WhatsAppSendResult.php), [integration contract](whatsapp-integration-contract.md) |
| WA-FLOW | [MessageLog.php](../app/Models/MessageLog.php), [OutboundMessageService.php](../app/Services/OutboundMessageService.php), [SendWhatsAppMessageJob.php](../app/Jobs/SendWhatsAppMessageJob.php), [QueueFirstContactWhatsApp.php](../app/Listeners/QueueFirstContactWhatsApp.php), [InboundMessageHandler.php](../app/Services/InboundMessageHandler.php), [WhatsAppWebhookController.php](../app/Http/Controllers/Api/WhatsAppWebhookController.php), [ConsentWithdrawalService.php](../app/Services/ConsentWithdrawalService.php), [message_logs migration](../database/migrations/2026_11_28_000300_create_message_logs_table.php) |
| TD | [confirmation message migration](../database/migrations/2026_12_05_000100_link_test_drives_to_confirmation_messages.php), [TestDrive.php](../app/Models/TestDrive.php), [TestDriveService.php](../app/Services/TestDriveService.php), [TestDriveController.php](../app/Http/Controllers/Master/TestDriveController.php), [test_drives/purchases migration](../database/migrations/2026_11_28_000400_create_test_drives_and_purchases_tables.php), [test-drive views](../resources/views/master/test_drives/index.blade.php) |
| PUR | [Purchase.php](../app/Models/Purchase.php), [PurchaseService.php](../app/Services/PurchaseService.php), [LeadPurchaseController.php](../app/Http/Controllers/Master/LeadPurchaseController.php), [AdminLeadController.php](../app/Http/Controllers/Master/AdminLeadController.php), [lead detail view](../resources/views/master/leads/show.blade.php) |

## Scope and shared architecture

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| SCP-001 | §01 / reading guide, pp. 1–2 | Apply the original requirements and preserve mandatory scope when sequencing phases. | M | 1 | Verified | DOC | E-DOC | Internal companion, p. 1; client proposal referenced there was unavailable. |
| SCP-002 | §01 / reading guide, p. 2 | Keep unconfirmed amounts, showrooms, slot rules, prices and timelines pending or configurable. | M | 1 | Partial | ST, SH, SEED | E-STD, E-DB | Phase 1 seeds no values; extend to booking and payouts. |
| SCP-003 | §02–03, pp. 2–3 | Capture prospective Mahindra UDO drivers at auto stands with an attributable QR workflow. | M | 2 | Partial | VIS, QR, LD, PUB-QR | E-VIS, E-QR, E-PUB | Backend & public web verified; Flutter QR display & physical scan pending mobile dev. |
| SCP-004 | §02–03, pp. 2–3 | Continue the lead journey on WhatsApp. | M | 3 | Partial | WA-GW, WA-FLOW | E-WA | Full journey verified against `FakeWhatsAppGateway`; real Meta Cloud API driver remains separate track. |
| SCP-005 | §02–03, pp. 2–3 | Support referral chains with distinct attendance and purchase rewards. | M | 4 | Planned | — | Not run | REF and PAY rules. |
| SCP-006 | §02–03, pp. 2–3 | Use one shared backend for the authorized web and Flutter clients. | M | 1 | Verified | BE, API, WEB | E-AUTH, E-STD | Reverify as routes expand. |
| SCP-007 | §02–03, pp. 2–3 | Serve privileged clients over HTTPS. | M | 6 | Partial | ENV, APP-HTTP | E-SRC; mobile checks URL scheme | Live HTTPS on the final deployment remains unverified. |
| SCP-008 | §02–03, pp. 2–3 | Use MySQL as system of record for the backend's business records. | M | 1 | Verified | DB, MIG | E-DB; Phase 1 records only | Each later module must prove MySQL persistence. |
| SCP-009 | §02–03, pp. 2–3 | Provide public mobile-friendly QR landing and submission without staff credentials. | M | 2 | Verified | PUB-QR, UI-WEB | E-PUB | Physical-device mobile-browser check remains part of Phase 6/UAT. |
| SCP-010 | §02–03, pp. 2–3 | Provide public mobile-friendly referral entry without staff credentials. | M | 4 | Planned | — | Not run | Referral token and recipient consent. |
| SCP-011 | §02–03, pp. 2–3 | Keep drivers on public forms and WhatsApp without a driver app. | M | 6 | Partial | FL | E-SRC; staff app only | Review delivered driver surfaces in release audit. |
| SCP-012 | §02–03, pp. 2–3 | Launch with Mahindra UDO as the only active selectable model. | M | 3 | Partial | WA-MOD | E-CAT | Admin model management verified with synthetic UDO model; live production model/content awaits `DEC-017`. |
| SCP-013 | §02–03, pp. 2–3 | Allow additional models and catalog assets later without redesigning the journey. | M | 3 | Verified | WA-MOD, WA-FLOW | E-CAT, E-WA | Dynamic `vehicle_models` & `catalog_assets` resolution without hard-coded model logic. |
| SCP-014 | §02–03, pp. 2–3 | Keep approved catalog PDFs and images versioned and private by default. | M | 3 | Verified | WA-MOD, STORAGE | E-CAT | Stored on private `local` disk (`storage/app/private`), `approved=false` default, `/storage/...` returns 403. |
| SCP-015 | §02–03, pp. 2–3 | Deliver approved assets via Meta media transfer or short-lived signed access. | M | 3 | Partial | WA-GW, WA-MOD | E-WA, E-CAT, E-CLOUD | Private media upload and ID-based attachment verified with simulated Cloud API responses. Staging receipt pending. |
| SCP-016 | §02–03, pp. 2–3 | Receive list replies, button replies, delivery receipts and opt-out keywords on the backend. | M | 3 | Verified | WA-FLOW | E-WA | Signed webhook & `InboundMessageHandler` verified for list/button replies, delivery receipts, and STOP keywords. |

## Role and record access

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| ROL-001 | §04, pp. 3–4 | Enforce authentication and roles on every protected API route on the server. | M | 1 | Verified | API, ACCESS | E-AUTH, E-ROLE; Phase 1 route inventory | Repeat for every added route. |
| ROL-002 | §04, pp. 3–4 | Salespeople sign in with an individual account and can view their own profile. | M | 1 | Partial | AUTH, FL | E-AUTH, E-UI-ANDROID; local emulator API path passes | Production sign-in and physical-device verification. |
| ROL-003 | §04, pp. 3–4 | Admin/manager can sign in and view their own profile. | M | 1 | Partial | AUTH, WEB | E-AUTH; local passes | Production sign-in. |
| ROL-004 | §04, pp. 3–4 | Give enabled showroom staff sign-in and own profile behind configuration. | C | 1 | Verified | AUTH, ACCESS, U, SH | E-ROLE covers enabling, assignment, active browser sign-in/dashboard, and inactive-showroom browser denial | Production auth method remains tracked under DEC-002. |
| ROL-005 | §04, pp. 3–4 | Salespeople and admins may view stands, check in and show visit QR. Showroom staff may do none of these. | M | 2 | Partial | API, ACCESS, ST, VIS, QR | E-ROLE, E-VIS, E-QR | Backend stand reads, visit check-in, QR issuance & showroom_staff 403 verified; Flutter UI pending mobile dev. |
| ROL-006 | §04, pp. 3–4 | Salespeople see only leads from their own QR. Admins see all leads and showroom staff have no lead access. | M | 2 | Verified | API, ACCESS, LD | E-VIS | Verified salesperson list/detail 404 scoping, admin all-leads, and showroom_staff 403. |
| ROL-007 | §04, pp. 3–4 | Reserve all-lead view, funnel and performance reporting for admins. | M | 5 | Planned | — | Not run | Negative role coverage for all reporting routes. |
| ROL-008 | §04, pp. 3–4 | Admins can see all test drives. | M | 3 | Verified | TD, ACCESS | E-TD | Verified admin `GET /api/v1/admin/test-drives` & `/admin/test-drives`. |
| ROL-009 | §04, pp. 3–4 | Restrict enabled showroom staff to their own showroom test drives. | C | 3 | Verified | TD, ACCESS | E-TD | Owner-approved gating via `UDO_SHOWROOM_STAFF_ENABLED`; verified 404 on cross-showroom drives. |
| ROL-010 | §04, pp. 3–4 | Salespeople generally cannot access showroom test-drive lists unless specifically assigned. | C | 3 | Verified | TD, ACCESS | E-TD | Verified `salesperson` receives 403 on `/admin/test-drives` while viewing own lead slot via `/leads`. |
| ROL-011 | §04, pp. 3–4 | Permit admin attendance and no-show actions subject to final authorized staff policy. | M | 3 | Verified | TD, ACCESS | E-TD | Verified admin attendance/no-show actions and `attendance` audits. |
| ROL-012 | §04, pp. 3–4 | Allow showroom staff to confirm attendance/no-show for their own showroom only when enabled. | C | 3 | Verified | TD, ACCESS | E-TD | Verified own-showroom attendance allowed and cross-showroom denied (404). |
| ROL-013 | §04, pp. 3–4 | Allow salesperson attendance/no-show actions only if assigned by the client. | C | 3 | Approval pending | TD, ACCESS | E-TD verifies salesperson 403 denial | Excluded per Phase 3 owner approval. |
| ROL-014 | §04, pp. 3–4 | Permit only authorized staff to record verified purchases. Admin capability is in original matrix. | M | 3 | Verified | PUR, ACCESS | E-PUR | Verified admin and enabled own-showroom staff purchase recording + audit. |
| ROL-015 | §04, pp. 3–4 | Allow showroom purchase recording only when explicitly authorized by the client. | C | 3 | Verified | PUR, ACCESS | E-PUR | Owner-approved behind `UDO_SHOWROOM_STAFF_ENABLED`; MySQL regression covers same-showroom purchase and 404 when authorized staff were associated only with a previous booking. |
| ROL-016 | §04, pp. 3–4 | Salespeople cannot mark purchases. | M | 3 | Verified | PUR, ACCESS | E-PUR | Verified 403 Forbidden for `salesperson`. |
| ROL-017 | §04, pp. 3–4 | Restrict bonus approve, hold, reject and pay actions to admins with the approved authority. | M | 4 | Planned | — | Not run | Confirm approver; deny salesperson and showroom staff. |
| ROL-018 | §04, pp. 3–4 | Restrict stand, threshold, showroom and user management to admins. | M | 1 | Verified | API, WEB, ACCESS, U, SH, ST | E-ROLE, E-STD; MySQL role regression verifies salesperson denial of admin routes and confirms the withdrawn permissions editor returns 404. | — |
| ROL-019 | §04, pp. 3–4 | Restrict catalog management to admins. | M | 3 | Verified | WA-MOD, ACCESS | E-CAT | Verified 403 denial for salesperson and showroom staff. |
| ROL-020 | §04, pp. 3–4 | Allow only admins to export personal data on request and audit the export. | M | 5 | Planned | — | Not run | Data rights and retention workflow. |
| ROL-021 | §04, pp. 3–4 | Allow only admins to delete a lead on request and audit the action. | M | 5 | Planned | — | Not run | Retention and reward history preservation. |
| ROL-022 | §04, pp. 3–4 | Accept only valid, unexpired QR tokens for unauthenticated public users. | M | 2 | Verified | QR, PUB-QR | E-QR, E-PUB | Verified GET and POST return 410 for expired, revoked, tampered, inactive staff/stand, and ended visit. |
| ROL-023 | §04, pp. 3–4 | Accept only valid, unexpired referral tokens for unauthenticated public users. | M | 4 | Planned | — | Not run | Check GET and mutations. |
| ROL-024 | §03, pp. 2–3 (Figure 1); §07.1 and §07.3, pp. 7–8; project owner instruction | Restrict salesperson staff sign-in and profile access to the mobile API; deny existing salesperson browser sessions. | M | 1 | Verified | AUTH, ACCESS, WEB, FL | MySQL-backed StaffAuthenticationTest passed mobile password token issuance and browser login/session denial. | OTP behavior is tracked separately under DEC-002. |
| ROL-025 | §04, pp. 3–4; project owner instruction | Standalone permissions matrix in the admin web app. | M | 1 | Withdrawn | — | Removed at the project owner's request. | User role assignment is managed through Users. |
| ROL-026 | §04, p. 4; project owner instruction; ROL-009, ROL-012, ROL-015 | Editable showroom permissions in the admin web app. | M | 3 | Withdrawn | — | Removed at the project owner's request. | Showroom access follows the existing deployment flag and record scope. |
| ROL-027 | §03, pp. 2–3 (Figure 1); §07.1, p. 7; project owner instruction | Restrict mobile sign-in to salespeople and reject previously issued mobile tokens for other roles. Keep admin sign-in on the web. | M | 1 | Verified | [Mobile token controller](../app/Http/Controllers/Api/StaffTokenController.php), [staff middleware](../app/Http/Middleware/EnsureActiveStaff.php), FL | MySQL StaffAuthenticationTest checks admin denial, legacy token revocation, admin web sign-in and salesperson mobile sign-in. Flutter widget test checks refusal of an admin session from an older server. | The deferred OTP session issue remains tracked under DEC-002. |

## End-to-end business flows

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| FLW-001 | §05.1, p. 4 | Provide staff sign-in before field activity. | M | 1 | Partial | AUTH, FL | E-AUTH, E-FL | Confirm production sign-in. |
| FLW-002 | §05.1, p. 4 | Support mobile plus OTP only if that sign-in method is approved. | C | 1 | Approval pending | — | Not run | Decision on method and provider. |
| FLW-003 | §05.1, p. 4 | Open a stand from the field list before check-in. | M | 2 | Partial | ST, API, VIS | E-STD, E-VIS | API stand list/detail & visit start verified; Flutter stand list/detail wiring pending mobile dev. |
| FLW-004 | §05.1, p. 4 | Record visit check-in with salesperson, stand and server start time. | M | 2 | Verified | VIS | E-VIS | Verified `open_key` uniqueness, race recovery, and server UTC timestamp. |
| FLW-005 | §05.1, p. 4 | Record field GPS only if approved and permission is granted. | C | 2 | Approval pending | — | Not run | Mobile permissions and map policy. |
| FLW-006 | §05.1, p. 4 | Allow the optional observed auto count when approved. | C | 2 | Approval pending | — | Not run | Confirm optional field. |
| FLW-007 | §05.1, p. 4 | Obtain a visit QR and display a large high-contrast code. | M | 2 | Partial | QR, OPENAPI | E-QR | Backend QR issuance verified; Flutter high-contrast QR rendering & physical scan pending mobile dev. |
| FLW-008 | §05.1, p. 4 | Bind the displayed QR URL token to salesperson, stand and visit. | M | 2 | Verified | QR | E-QR, E-PUB | Verified opaque token binding and lead attribution. |
| FLW-009 | §05.1, p. 4 | Scan the QR to load a public driver form for name and WhatsApp number. | M | 2 | Verified | PUB-QR | E-PUB | Verified public GET/POST Blade intake without staff auth. |
| FLW-010 | §05.1, p. 4 | Persist a new lead and its consent record after valid capture. | M | 2 | Verified | LD, CON, PUB-QR | E-PUB | Verified single-transaction lead + consent persistence, audits, and `LeadCaptured` event after commit. |
| FLW-011 | §05.1, p. 4 | Record the explicit consent tick with client-approved wording. | C | 2 | Partial | CON, PUB-QR | E-PUB | Explicit checkbox, `udo:consent-text:create`, and 503 gate verified with synthetic text; production wording awaits `DEC-022`. |
| FLW-012 | §05.1, p. 4 | Normalize driver WhatsApp number and deduplicate before creation. | M | 2 | Verified | LD, PUB-QR, SUP | E-PUB | Verified strict Indian E.164 normalization, DB uniqueness, 409 dedupe, and `UDO_HASH_KEY` suppression check. |
| FLW-013 | §05.1, p. 4 | Set newly accepted lead status to new. | M | 2 | Verified | LD, PUB-QR | E-PUB | Verified `LeadStatus::New` persisted on capture. |
| FLW-014 | §05.1, p. 4 | Send the approved first-contact template and update status after provider acceptance. | M | 3 | Partial | WA-FLOW, WA-GW | E-WA, E-CLOUD | Automated tests cover the initial approval wait and recovery when Meta refuses a send and reports the template is back in review. The EC2 scheduler runs every minute. Live verification awaits approval of the staging template. |
| FLW-015 | §05.1, p. 4 | Refresh My Leads automatically within short polling or approved push timing, without manual refresh. | M | 2 | Partial | LD, API, OPENAPI | E-VIS verifies `GET /api/v1/leads?updated_since=` | Flutter polling/auto-refresh UI pending mobile dev. |
| FLW-016 | §05.2, p. 5 | Offer an interactive model choice with Mahindra UDO as the launch option. | M | 3 | Partial | WA-FLOW, WA-MOD | E-WA, E-CLOUD | Automated tests verify that an eligible inbound reply triggers a single UDO model list within the 24-hour window. A live staging send confirmed that Meta can deliver the session list. The business-initiated quick-reply template awaits approval under DEC-032. |
| FLW-017 | §05.2, p. 5 | On selection record the model before sending approved catalog media. | M | 3 | Verified | WA-FLOW, WA-MOD | E-WA, E-CAT | A live staging selection advanced to `model_selected`, and Meta marked the approved staging PDF as read. Tests verify that unapproved assets are blocked. |
| FLW-018 | §05.2, p. 5 | Ask Yes/No about a test drive only after catalog send. | M | 3 | Verified | WA-FLOW | E-WA | Verified the question queues only after catalog acceptance and uses session buttons without a fallback mapping. Meta marked the live staging prompt as read. |
| FLW-019 | §05.2, p. 5 | On Yes move to test drive requested and create the TestDrive record. | M | 3 | Verified | WA-FLOW, TD | E-WA, E-TD | The live staging reply created one request. Automated tests verify duplicate Yes replies and `active_lead_id` prevent a second active record. |
| FLW-020 | §05.2, p. 5 | Send confirmation after showroom, date and time are available and then move to scheduled. | M | 3 | Partial | TD, WA-FLOW | E-TD, E-WA, E-CLOUD | Tests verify the assigned confirmation waits for Meta approval, sends once after approval, and advances only on acceptance. Pending confirmations are closed if consent is withdrawn. Live verification awaits an approved confirmation template and an eligible booking. |
| FLW-021 | §05.2, p. 5 | Keep fixed relative slot, staff-assigned or driver-picked strategies unresolved until the client decides. | C | 3 | Partial | ENV, TD | E-TD | Staff assignment is the owner-approved Phase 3 default and the only implemented strategy. `UDO_SLOT_STRATEGY` reserves the setting for alternatives after client approval. |
| FLW-022 | §05.2, p. 5 | On No set the lead to test drive declined. | M | 3 | Verified | WA-FLOW | E-WA | No moves the lead to `test_drive_declined` and sends the Phase 3 thank-you. The referral link is tracked in FLW-023. |
| FLW-023 | §05.2, p. 5 | On No send a thank-you with a unique referral link. | M | 4 | Partial | WA-FLOW | E-WA, E-CLOUD | With the user-approved WhatsApp-only intake, a session decline sends a signed click-to-chat referral. Tests verify explicit consent, first attribution, and a single welcome. Physical WhatsApp referral redemption remains to be verified. |
| FLW-024 | §05.2, p. 5 | Offer referral after successful Yes booking only if approved, via configuration. | C | 4 | Approval pending | — | Not run | Client decision. |
| FLW-025 | §05.3, p. 5 | Accept another person's WhatsApp number through the referrer's unique link. | M | 4 | Planned | — | Not run | Referral public form. |
| FLW-026 | §05.3, p. 5 | Reject the referrer's own number and existing active leads. | M | 4 | Planned | — | Not run | Normalize before comparison. |
| FLW-027 | §05.3, p. 5 | Use a generic already-registered message without disclosing booking or purchase status. | M | 4 | Planned | — | Not run | Public response privacy. |
| FLW-028 | §05.3, p. 5 | For an eligible new number create a referral-sourced lead and link its Referral record. | M | 4 | Planned | — | Not run | Confirm name timing and opt-in; test first-wins transaction. |
| FLW-029 | §05.3, p. 5 | Identify the referrer and UDO in the referred-recipient introduction and continue the same journey. | M | 4 | Planned | — | Not run | Approved recipient opt-in and Meta template. |
| FLW-030 | §05.3, p. 5 | Support onward referral chains while paying only the direct referrer. | M | 4 | Planned | — | Not run | Multi-hop regression cases. |
| FLW-031 | §05.4, p. 5 | Let authorized staff record attended or no-show only for the scheduled drive. Never infer attendance from booking. | M | 3 | Verified | TD | E-TD | Verified explicit attendance recording only from `test_drive_scheduled` with complete slot. |
| FLW-032 | §05.4, p. 5 | Set the lead to completed on confirmed attendance and to no_show on no-show. | M | 3 | Verified | TD, LD | E-TD | Verified transitions and `attendance` / `lead.status` audit rows. |
| FLW-033 | §05.4, p. 5 | Allow later rescheduling only under the approved policy. | C | 3 | Verified | TD | E-TD | Verified `no_show -> test_drive_scheduled` creates a new active `TestDrive` while preserving `no_show` history. |
| FLW-034 | §05.4, p. 5 | Grant one pending direct-referrer attendance bonus after first confirmed attendance, including qualifying reschedule. | M | 4 | Planned | — | Not run | No bonus on no-show or mere booking. |
| FLW-035 | §05.4, p. 5 | Set purchased only after verification by CAI Mahindra. | M | 3 | Verified | PUR | E-PUR | Verified `PurchaseService` creates `purchases` row and sets `purchased` only from `test_drive_completed`. |
| FLW-036 | §05.4, p. 5 | Grant an additional pending direct-referrer bonus after verified purchase. | M | 4 | Planned | — | Not run | Independent unique purchase entitlement. |
| FLW-037 | §05.4, p. 5 | Provide admin review to approve, hold, reject or mark paid and capture payment reference under the approved rule. | M | 4 | Planned | — | Not run | Resolve §18 reference conflict and preserve reasons. |

## Lead status and transition table

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| STA-001 | §06, pp. 5–6 / fig. 2 | Enforce exactly one primary status per lead. | M | 2 | Verified | LD | E-VIS, E-PUB | `leads.status` column + `LeadStatus` enum + `LeadStateMachine`. |
| STA-002 | §06, pp. 5–6 / fig. 2 | Audit each transition with its timestamp; subsequent phases extend the events. | M | 2 | Verified | LD, AUD | E-VIS, E-PUB | `LeadStateMachine` writes `audit_logs` (`lead.status`) and updates `last_activity_at`; `lead.captured` audited on create. |
| STA-003 | §06, pp. 5–6 / fig. 2 | Set new on accepted QR capture; named next states are whatsapp_sent and lost. | M | 2 | Verified | LD, PUB-QR | E-VIS, E-PUB | Verified `new` on capture and `LeadStateMachine` allowed transitions to `whatsapp_sent`/`lost`. |
| STA-004 | §06, pp. 5–6 / fig. 2 | Set whatsapp_sent on Cloud API acceptance of first approved template; permit model_selected or lost. | M | 3 | Verified | LD, WA-FLOW | E-WA | Verified `LeadStateMachine` transition on gateway acceptance. |
| STA-005 | §06, pp. 5–6 / fig. 2 | Set model_selected on vehicle choice; permit catalog_sent or lost. | M | 3 | Verified | LD, WA-FLOW | E-WA | Verified in `InboundMessageHandler` & `LeadStateMachine`. |
| STA-006 | §06, pp. 5–6 / fig. 2 | Set catalog_sent on provider acceptance of approved catalog; permit requested, declined or lost. | M | 3 | Verified | LD, WA-FLOW | E-WA | Verified transition happens only on gateway acceptance of approved asset. |
| STA-007 | §06, pp. 5–6 / fig. 2 | Set test_drive_declined on No; allow lost and allow the referral action without requiring another status. | M | 3 | Verified | LD, WA-FLOW | E-WA | Verified `catalog_sent -> test_drive_declined`. |
| STA-008 | §06, pp. 5–6 / fig. 2 | Set test_drive_requested on Yes before booking; permit scheduled or lost. | M | 3 | Verified | LD, TD | E-WA, E-TD | Verified `catalog_sent -> test_drive_requested`. |
| STA-009 | §06, pp. 5–6 / fig. 2 | Set test_drive_scheduled after confirmation with date, time and showroom; permit completed, no_show or lost. | M | 3 | Verified | LD, TD | E-TD | Verified `test_drive_requested/no_show -> test_drive_scheduled`. |
| STA-010 | §06, pp. 5–6 / fig. 2 | Set test_drive_completed only on authorized confirmed attendance; permit purchased or lost. | M | 3 | Verified | LD, TD | E-TD | Verified `test_drive_scheduled -> test_drive_completed`. |
| STA-011 | §06, pp. 5–6 / fig. 2 | Set no_show after a missed/recorded slot; allow reschedule to scheduled only where policy permits, or lost. | M | 3 | Verified | LD, TD | E-TD | Staff-recorded no-show (`DEC-010`) and reschedule to `test_drive_scheduled` verified. |
| STA-012 | §06, pp. 5–6 / fig. 2 | Set purchased only on verification; terminal except audited admin correction. | M | 3 | Verified | LD, PUR | E-PUR, E-WA | Verified `test_drive_completed -> purchased` and terminal protection (including STOP preserving `purchased`). |
| STA-013 | §06, pp. 5–6 / fig. 2 | Set lost for opt-out, deletion request or marked not interested; only audited admin reopen may change it. | M | 3 | Verified | LD, WA-FLOW | E-WA | Verified STOP/withdrawal moves non-purchased leads to `lost`; deletion UI lands in Phase 5. |
| STA-014 | §06, pp. 5–6 / fig. 2 | Apply the same machine to referred leads. | M | 4 | Planned | — | Not run | — |
| STA-015 | §06, pp. 5–6 / fig. 2 | Preserve the referrer FK for the lead's lifetime including lost, so historical bonuses remain explainable. | M | 4 | Planned | — | Not run | Retention and data-rights rules still apply. |
| STA-016 | §06, pp. 5–6 / fig. 2 | Retain §06 status identifiers and diagram as the agreed design baseline. | S | 3 | Verified | LD | E-WA, E-TD, E-PUR | All 11 §06 status enum values and transition table enforced by `LeadStateMachine`. |

## Salesperson mobile screens and fields

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| MOB-001 | §07.1, p. 7 | Sign-in shows the staff mobile field and individual credential flow. | M | 1 | Partial | FL, AUTH | E-UI-ANDROID, E-AUTH | Production method and physical-device checks pending. |
| MOB-002 | §07.1, p. 7 | Support OTP field if approved. | C | 1 | Approval pending | — | Not run | DEC authentication decision. |
| MOB-003 | §07.1, p. 7 | Use individual staff credentials with no shared sign-in identity. | M | 1 | Verified | U, AUTH, SEED | E-DB, E-AUTH | Local implementation; production method is a separate item. |
| MOB-004 | §07.1, p. 7 | Today's stands shows name, locality and category. | M | 2 | Partial | ST, API | E-STD tests API, not Flutter | Flutter list UI pending mobile dev. |
| MOB-005 | §07.1, p. 7 | Today's stands shows last visit. | M | 2 | Partial | ST, VIS, API | E-VIS verifies `last_visit_at` on `GET /stands` | Flutter list UI & empty-history display pending mobile dev. |
| MOB-006 | §07.1, p. 7 | Search stands and filter by hot/weak then open a selected stand. | M | 2 | Partial | ST, API | E-STD tests API filtering only | The dashboard selector and stand detail replace the standalone Stands tab. The standalone tab included category filters. |
| MOB-007 | §07.1, p. 7 | Show warm filter only after approval. | C | 2 | Approval pending | ST, ST-FORM | E-STD verifies warm filter and input stay hidden/rejected when `UDO_WARM_CATEGORY_ENABLED=false` | Flutter stand list/filter pending mobile dev; warm remains disabled until approved. |
| MOB-008 | §07.1, p. 7 | Offer stand map with category-colored pins and last visit dates. | S | 2 | Approval pending | — | Not run | Map approval; retain standard stand list. |
| MOB-009 | §07.1, p. 7 | Show current device location only with approval and explicit permission. | C | 2 | Approval pending | — | Not run | GPS approval and permission denial path. |
| MOB-010 | §07.1, p. 7 | Stand detail shows name, locality, auto count, category and notes. | M | 2 | Partial | ST, API | E-STD API only | Flutter detail UI pending mobile dev. |
| MOB-011 | §07.1, p. 7 | Stand detail shows visit history summary. | M | 2 | Partial | VIS, API | E-VIS verifies `GET /api/v1/visits` | Flutter detail visit history UI pending mobile dev. |
| MOB-012 | §07.1, p. 7 | Stand detail offers check-in and show-QR actions. | M | 2 | Partial | VIS, QR, API | E-VIS, E-QR verify `POST /stands/{id}/visits` & `POST /visits/{id}/qr` | Flutter actions pending mobile dev. |
| MOB-013 | §07.1, p. 7 | Check-in shows stand identifier and server time. | M | 2 | Partial | VIS, API | E-VIS verifies `stand_id`, `started_at`, `started_at_ist` | Flutter check-in UI pending mobile dev. |
| MOB-014 | §07.1, p. 7 | Offer observed auto count on check-in when approved. | C | 2 | Approval pending | — | Not run | — |
| MOB-015 | §07.1, p. 7 | Offer GPS on check-in only if approved. | C | 2 | Approval pending | — | Not run | — |
| MOB-016 | §07.1, p. 7 | Allow visit notes on check-in. | M | 2 | Partial | VIS, API | E-VIS verifies `notes` on `POST /stands/{id}/visits` & `PATCH /visits/{id}` | Flutter notes UI pending mobile dev. |
| MOB-017 | §07.1, p. 7 | Show QR full-screen and display stand name, salesperson name, issued time and expiry. | M | 2 | Partial | QR, API, OPENAPI | E-QR verifies `qr_url`, `issued_at_ist`, `expires_at_ist` | Flutter full-screen QR UI pending mobile dev. |
| MOB-018 | §07.1, p. 7 | Offer QR refresh/reissue from the QR screen. | M | 2 | Partial | QR, API | E-QR verifies `POST /visits/{id}/qr` revokes prior token | Flutter reissue button pending mobile dev. |
| MOB-019 | §07.1, p. 7 | My Leads shows name, status, source stand and last activity. | M | 2 | Partial | LD, API | E-VIS verifies `GET /api/v1/leads` payload | Flutter My Leads UI pending mobile dev. |
| MOB-020 | §07.1, p. 7; project owner instruction | Show full WhatsApp numbers in My Leads for the assigned salesperson. Preserve configured admin visibility and lead ownership checks. | C | 2 | Verified | [Lead resource](../app/Http/Resources/LeadResource.php), LD, API, FL | VisitAndQrTest covers full owned list and detail, 404 across salespeople, and the admin visibility setting. | Other DEC-026 decisions remain tracked separately. |
| MOB-021 | §07.1, p. 7 | Show the test-drive slot in My Leads and lead details when available. | M | 3 | Verified | LD, API, OPENAPI, FL | E-FL-WA, E-WA | Flutter shows the existing slot and its WhatsApp confirmation status, with an awaiting-slot message for requests. |
| MOB-022 | §07.1, p. 7 | Offer a call action from My Leads for the authorized number. | M | 2 | Partial | FL, [LeadDetailScreen](../mobile/lib/screens/lead_detail_screen.dart) | Flutter widget tests verify contact is disabled for lost and withdrawn leads. | Verify physical dialer handoff and approved number visibility. |
| MOB-023 | §07.1, p. 7 | Offer an open-WhatsApp action from My Leads according to contact policy. | M | 2 | Partial | FL, [LeadDetailScreen](../mobile/lib/screens/lead_detail_screen.dart) | Flutter widget tests verify contact is disabled for lost and withdrawn leads. | Verify WhatsApp handoff on a physical device. |
| MOB-024 | §07.1, p. 7 | Open each scoped lead detail from the list. | M | 2 | Partial | LD, API | E-VIS verifies `GET /api/v1/leads/{id}` & 404 scoping | Flutter detail UI pending mobile dev. |
| MOB-025 | §07.1, p. 7 | Show direct referrer in lead detail when the referral exists and the viewer is authorized. | M | 4 | Planned | — | Not run | — |
| MOB-026 | §07.1, p. 7 | Show model interest in lead detail. | M | 3 | Partial | LD, API, OPENAPI | E-WA verifies `model` on `/api/v1/leads/{id}` | Flutter UI pending mobile dev. |
| MOB-027 | §07.1, p. 7 | Show consent time in lead detail. | M | 2 | Partial | LD, CON, API | E-PUB verifies `consent_granted_at` & `consent_granted_at_ist` | Flutter detail UI pending mobile dev. |
| MOB-028 | §07.1, p. 7 | Show message status in lead detail. | M | 3 | Verified | LD, API, OPENAPI, FL | E-FL-WA, E-WA | Flutter refreshes message purpose, delivery state, and consent withdrawal while the detail screen is open. |
| MOB-029 | §07.1, p. 7 | Visit history shows date, stand, duration and number of leads captured. | M | 2 | Partial | VIS, API | E-VIS verifies `started_at_ist`, `stand`, `duration_seconds`, `leads_count` | Flutter history UI pending mobile dev. |
| MOB-030 | §07.1, p. 7 | List the salesperson's own QR lead and booking notifications in the app. | M | 5 | Verified | [Mobile inbox](../mobile/lib/screens/notification_screen.dart), [unread badge](../mobile/lib/screens/home_shell.dart) | MySQL end-to-end test verifies both event types and the unread count. Flutter widget test verifies the visible badge and both alerts. | — |
| MOB-031 | §07.1, p. 7 | Allow a notification to open the related lead or visit under authorization. | M | 5 | Verified | [Mobile inbox](../mobile/lib/screens/notification_screen.dart), API | Widget test opens the related lead and marks the alert read. MySQL denies another salesperson's notification and separately verifies lead owner scope. | — |
| MOB-032 | §07.1, p. 7 | Profile shows name and role and supports sign-out. | M | 1 | Partial | FL, AUTH | E-UI-ANDROID confirms profile and API logout on emulator | Production and physical-device integration remain unverified. |
| MOB-033 | §07.1, p. 7 | Offer a profile language preference if later approved. | S | 5 | Approval pending | — | Not run | — |
| MOB-034 | §07.1, p. 7; §15, pp. 14–15; project owner instruction | Restore the mobile login after app restart and clear it on sign-out or server rejection. Preserve server token expiry. | M | 1 | Verified | [Mobile sign-in](../mobile/lib/screens/staff_screen.dart), [API client](../mobile/lib/api/udo_api.dart), AUTH | Flutter regression covers restart, sign-out, transient failures and rejection of a saved token. Storage uses the Android Keystore-backed plugin. | Live sign-in still depends on the configured authentication mode and token lifetime. |
| MOB-035 | Project owner instruction | Use the dashboard for stand details and give My Leads and Visits independent stand dropdowns. Pass the dashboard stand to its My Leads shortcut. Default the bottom My Leads tab to all stands. Open a QR for the stand from a visit row and remove visit-status and end-visit controls from history. | M | 2 | Verified | [Mobile dashboard](../mobile/lib/screens/home_shell.dart), API | Flutter tests passed for each entry path, dropdown filtering, and active or ended visit QR access. VisitAndQrTest passed for stand ID filtering and salesperson scoping. | — |
| MOB-036 | Project owner instruction affecting MOB-019 and MOB-032 | Style Visits, My Leads and Profile with the shared dashboard header and card treatment. | M | 5 | Verified | [Mobile screens](../mobile/lib/screens/home_shell.dart) | Flutter analysis and widget tests passed, including 360 px width and enlarged text. | Local emulator build verified. |

## Public form screens and fields

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| PUB-001 | §07.2, p. 7 | QR landing shows CAI Mahindra identity and short collection purpose. | M | 2 | Verified | PUB-QR, CON | E-PUB | Verified CAI Mahindra branding and `consentText.purpose` on `GET /p/q/{token}`. |
| PUB-002 | §07.2, p. 7 | QR landing requires driver name and WhatsApp number and supports form submission. | M | 2 | Verified | PUB-QR | E-PUB | Verified validation and end-to-end form submission. |
| PUB-003 | §07.2, p. 7 | QR landing shows approved consent text with an explicit consent control. | C | 2 | Partial | PUB-QR, CON | E-PUB | Consent display, explicit checkbox, and 503 block verified with synthetic text; live wording awaits `DEC-022`. |
| PUB-004 | §07.2, p. 7 | Invalid/expired QR displays a user-friendly retry message without a stack trace. | M | 2 | Verified | PUB-QR | E-QR, E-PUB | Verified friendly HTTP 410 page on expired/revoked/tampered QR. |
| PUB-005 | §07.2, p. 7 | QR intake asks for no government ID. | M | 2 | Verified | PUB-QR | E-PUB | Verified form fields exclude government identity fields. |
| PUB-006 | §07.2, p. 7 | QR success thanks the driver for a valid submission. | M | 2 | Verified | PUB-QR | E-PUB | Verified thank-you page (`201` created, `200` idempotent replay). |
| PUB-007 | §07.2, p. 7 | QR success signals that a WhatsApp message will arrive shortly when eligible to send. | M | 3 | Partial | PUB-QR, WA-FLOW | E-PUB, E-WA, E-CLOUD | The success notice and outbound trigger are verified locally, including the real Cloud gateway with simulated Meta responses. Staging send pending. |
| PUB-008 | §07.2, p. 7 | Referral form shows referrer first name derived from the token and cannot edit/spoof that identity. | M | 4 | Planned | — | Not run | — |
| PUB-009 | §07.2, p. 7 | Referral form accepts the referred WhatsApp number and submits the request. | M | 4 | Planned | — | Not run | — |
| PUB-010 | §07.2, p. 7 | Referral form displays the agreed short notice or consent language. | C | 4 | Approval pending | — | Not run | Recipient opt-in must be independently established before messaging. |
| PUB-011 | §07.2, p. 7 | Block self-referrals on the client UI before submit. | M | 4 | Verified | [Public referral form](../resources/views/public/referral-form.blade.php), [UI script](../public/js/ui.js), [controller](../app/Http/Controllers/PublicReferralController.php) | OperationsCompletionTest passed signed validation and final submission paths. Chrome verified that a failed check prevents submission and a corrected check submits once. | — |
| PUB-012 | §07.2, p. 7 | Block self-referrals on the server regardless of client behavior. | M | 4 | Verified | [Referral capture](../app/Services/ReferralCaptureService.php) | OperationsCompletionTest verifies both the pre-submit check and the direct server rejection, with the rejection recorded. | — |
| PUB-013 | §07.2, p. 7 | Referral success shows a generic thank-you and omits any subsequent recipient status. | M | 4 | Planned | — | Not run | — |

## Admin dashboard screens and fields

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| WEB-001 | §07.3, pp. 7–8 | Lead list displays name, number, source (QR/referral), source stand, salesperson, referrer, model, status, created time and last activity. | M | 5 | Planned | — | Not run | — |
| WEB-002 | §07.3, pp. 7–8 | Lead list supports the proposal's filters. | M | 5 | Planned | — | Not run | Proposal referenced in original was unavailable; obtain the agreed filters and retain original listed fields. |
| WEB-003 | §07.3, pp. 7–8 | Lead detail shows consent, messages, test drives and referrals made in addition to list fields. | M | 5 | Partial | [Lead detail](../resources/views/master/leads/show.blade.php), [controller](../app/Http/Controllers/Master/AdminLeadController.php) | MySQL regression verifies rendered test-drive history and showroom scope. | Referrals are available through the linked drill-down. Full detail acceptance across all fields remains pending. |
| WEB-004 | §07.3, pp. 7–8 | Funnel displays counts by lead status and reconciles to source records. | M | 5 | Planned | — | Not run | — |
| WEB-005 | §07.3, pp. 7–8 | Offer funnel date, salesperson and stand filters as specified by the proposed API. | S | 5 | Approval pending | — | Not run | — |
| WEB-006 | §07.3, pp. 7–8 | Stand list shows name, locality, auto count and calculated category. | M | 5 | Partial | ST, ST-FORM | E-STD passes Phase 1 columns | Stand list period measures and optional location map are separate rows. |
| WEB-007 | §07.3, pp. 7–8 | Stand list shows last visit. | M | 5 | Planned | — | Not run | — |
| WEB-008 | §07.3, pp. 7–8 | Stand list shows number of captured leads. | M | 5 | Planned | — | Not run | — |
| WEB-009 | §07.3, pp. 7–8 | Show stand pins on an admin map when map option is approved. | C | 5 | Approval pending | — | Not run | Capture coordinate capability itself is in DAT. |
| WEB-010 | §07.3, pp. 7–8 | Provide admin stand create, read and update plus history-preserving deactivation. | M | 1 | Verified | ST, ST-FORM | E-STD | Active flag meets §09 soft delete. |
| WEB-011 | §07.3, pp. 7–8 | Provide admin stand-threshold settings. | M | 1 | Verified | ST, ST-FORM | E-STD | Warm policy tracked separately. |
| WEB-012 | §07.3, pp. 7–8 | Salesperson performance reports visits, leads, booked, attended, purchased and referrals for a chosen date range. | M | 5 | Planned | — | Not run | — |
| WEB-013 | §07.3, pp. 7–8 | Test-drive list shows lead, showroom, date, time, assigned staff, attendance status and recorder. | M | 3 | Verified | TD, [assignment migration](../database/migrations/2026_12_07_000700_add_assigned_staff_to_test_drives.php) | MySQL regression verifies assignment in the web list and API, separate recorder data, and rejection of a salesperson assignee. | Apply migration to dedicated development schema. |
| WEB-014 | §07.3, pp. 7–8 | Test-drive list supports attendance and no-show actions subject to authorization. | M | 3 | Verified | TD | E-TD | Verified `attended`/`no_show` actions, audits, and role enforcement. |
| WEB-015 | §07.3, pp. 7–8 | Expose approved reschedule action in test-drive management. | C | 3 | Verified | TD | E-TD | Owner-approved reschedule action verified in API & Blade test-drive management. |
| WEB-016 | §07.3, pp. 7–8 | Provide calendar view only if approved. | S | 5 | Approval pending | — | Not run | — |
| WEB-017 | §07.3, pp. 7–8 | Referral tree shows referrer-to-referred links, status and bonus flags as graph or indented list. | M | 5 | Planned | — | Not run | — |
| WEB-018 | §07.3, pp. 7–8 | Payout screens show referrer, type, amount, related lead, status, dates, notes and payment reference. | M | 4 | Planned | — | Not run | — |
| WEB-019 | §07.3, pp. 7–8 | Payout screens support approve, hold, reject and mark paid under approved authority. | M | 4 | Planned | — | Not run | — |
| WEB-020 | §07.3, pp. 7–8 | Catalog management lists model code, display name, active flag and sort order. | M | 3 | Verified | WA-MOD | E-CAT, E-WA | Verified `/admin/models` Blade & `/api/v1/admin/models` API. |
| WEB-021 | §07.3, pp. 7–8 | Catalog management shows file type, language, version and approval flag. | M | 3 | Verified | WA-MOD | E-CAT | Verified asset metadata columns & approval badges/timestamps. |
| WEB-022 | §07.3, pp. 7–8 | Catalog management supports uploading assets and approval changes. | M | 3 | Verified | WA-MOD | E-CAT | Verified private disk upload and audited approve/unapprove transitions. |
| WEB-023 | §07.3, pp. 7–8 | Prevent use of unapproved catalog assets in WhatsApp send. | M | 3 | Verified | WA-MOD, WA-FLOW | E-CAT, E-WA | Verified both pre-queue and runtime job checks block unapproved assets. |
| WEB-024 | §07.3, pp. 7–8 | Provide standard admin user forms. | M | 1 | Verified | U, MASTER-VIEWS | E-MASTER, E-BLADE | Positive cases tested with MySQL. |
| WEB-025 | §07.3, pp. 7–8 | Provide standard admin showroom forms. | M | 1 | Verified | SH, MASTER-VIEWS | E-MASTER, E-BLADE | Includes `name`, `address`, `active`, `lat`, `lng` and `hours_json` capability; production hours await Phase 3. |
| WEB-026 | §07.3, pp. 7–8 | Admin settings allow editing WhatsApp template name mapping. | M | 5 | Planned | — | Not run | Operational mapping foundation in Phase 3. |
| WEB-027 | §07.3, pp. 7–8 | Admin settings allow editing supplied amounts. | M | 5 | Planned | — | Not run | Bonus logic and safe amount defaults in Phase 4. |
| WEB-028 | Project owner instruction affecting WEB-004, WEB-005 and WEB-012 | Combine web funnel and performance in Analytics. Show Visits, Leads, Test Drives, Attended and Purchased in the performance table. | M | 5 | Verified | [Analytics](../resources/views/master/reports/analytics.blade.php), [operations reports](../app/Services/OperationsReport.php) | OperationsCompletionTest covers rendering, admin access and shared filters. | The versioned performance API retains the referral metric. |
| WEB-029 | Project owner instruction affecting WEB-017–019 | Show referral connections and bonus management in one Referrals module. | M | 5 | Verified | [Referrals](../resources/views/master/reports/referrals.blade.php), [bonus approvals](../resources/views/master/bonuses/index.blade.php) | OperationsCompletionTest covers scoped access, rendering and payout decisions. | Existing web entry paths and API endpoints remain available. |
| WEB-030 | Project owner instruction affecting WEB-021 and WEB-028 | Keep table headings and catalog action labels on a single line. | M | 5 | Verified | [Styles](../public/css/app.css), [catalog](../resources/views/master/models/index.blade.php) | Synthetic browser checks and screenshots at 1174px and 496px CSS viewport widths. | — |

## WhatsApp templates, lifecycle and delivery

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| WA-001 | §08, pp. 8–9 | Use only the official Meta WhatsApp Business Cloud API and avoid unofficial clients, browser automation and personal accounts. | M | 3 | Partial | WA-GW | E-WA, E-CLOUD | Official Graph API message and media calls implemented and verified with HTTP fakes. Staging provider acceptance pending. |
| WA-002 | §08, pp. 8–9 | Use a Meta-approved template for first outbound QR contact. | M | 3 | Partial | WA-FLOW, WA-SET | E-WA, E-CLOUD | Mapped `first_contact` template with a single UDO quick reply is implemented and exercised locally. Meta template approval and staging send pending. |
| WA-003 | §08, pp. 8–9 | Use a Meta-approved first template for the referred recipient after their own consent is established. | M | 4 | Planned | — | Not run | — |
| WA-004 | §08, pp. 8–9 | Open or refresh the 24-hour customer-service window on the driver's inbound reply, including supported list/button replies. | M | 3 | Verified | WA-FLOW | E-WA | Verified inbound `MessageLog.sent_at` refreshes 24h window. |
| WA-005 | §08, pp. 8–9 | Use session messages where permitted within the window and only approved templates outside it. | M | 3 | Verified | WA-FLOW | E-WA | Verified `<24h` uses session media/reply buttons and `>=24h` falls back to approved templates. |
| WA-006 | §08, pp. 8–9 | Use approved templates for referrer bonus notices as business-initiated communications. | M | 4 | Planned | — | Not run | — |
| WA-007 | §08, pp. 8–9 | Classify templates for Meta review as utility or marketing according to approved content. | M | 3 | Approval pending | WA-SET | — | Template submission and category approval are external. See DEC-021 and the integration guide. |
| WA-008 | §08, pp. 8–9 | Provide configurable template name mapping so changes need no code deployment. | M | 3 | Verified | WA-SET | E-WA | Verified `app_settings.template_map`, admin UI/API, and `template_unmapped` fail-closed block. |
| WA-009 | §08, pp. 8–9 | Include an opt-out line in customer-facing messages. | M | 3 | Partial | WA-SET, WA-FLOW | E-CLOUD | Session media and Yes/No messages include STOP instructions. Opt-out wording and actual Meta-approved template copy require DEC-021 and DEC-032. |
| WA-010 | §08, pp. 8–9 | Recognize STOP, stop and unsubscribe. | M | 3 | Verified | WA-FLOW | E-WA | Verified case-insensitive `STOP`, `stop`, and `unsubscribe`. |
| WA-011 | §08, pp. 8–9 | Record withdrawal and suppress further marketing and referral prompts immediately on opt-out. | M | 3 | Verified | WA-FLOW, SUP | E-WA | Verified `consents.withdrawn_at`, `suppressions`, and runtime job suppression block. |
| WA-012 | §08, pp. 8–9 | Move an opted-out lead to lost under the required transition. | M | 3 | Verified | WA-FLOW, LD | E-WA | Verified move to `lost`, while preserving `purchased` when already purchased (`DEC-024`). |
| WA-013 | §08, pp. 8–9 | Start first contact only after the number and required consent are stored. | M | 3 | Verified | WA-FLOW | E-WA | Verified pre-queue & runtime consent checks block sends without active consent. |
| WA-014 | §08, pp. 8–9 | Populate message placeholders from live authorized data. | M | 3 | Verified | WA-FLOW | E-WA | Verified live lead, stand, model, and showroom slot placeholders. |
| WA-015 | §08, pp. 8–9 | First QR message thanks the driver and offers interactive Mahindra UDO selection. | M | 3 | Partial | WA-FLOW, WA-SET | E-WA, E-CLOUD | Cloud request includes `model_select:UDO` and the signed template-button webhook selects UDO. Approved Meta format and staging verification pending. |
| WA-016 | §08, pp. 8–9 | Catalog message sends approved UDO PDF or images before the question. Use approved template plus media outside the service window. | M | 3 | Partial | WA-FLOW, WA-GW | E-WA, E-CLOUD | Private upload and media ID payload verified for document and template header. Test drive question follows catalog acceptance. Staging delivery pending. |
| WA-017 | §08, pp. 8–9 | Test-drive question uses interactive Yes/No replies and follows window rules. | M | 3 | Partial | WA-FLOW, WA-GW | E-WA, E-CLOUD | Verified in-window reply buttons and template fallback with the two stable quick-reply payloads. Staging delivery pending. |
| WA-018 | §08, pp. 8–9 | Booking confirmation includes live date, time, showroom name and address. Use an approved template as required. | M | 3 | Partial | TD, WA-FLOW | E-TD, E-WA, E-CLOUD | Named booking details and latest-message pointer implemented. End-to-end simulated Cloud booking and delivery callback covered. Staging delivery pending. |
| WA-019 | §08, pp. 8–9 | Include the driving-licence reminder in booking copy only if approved. | S | 3 | Approval pending | — | Not run | — |
| WA-020 | §08, pp. 8–9 | Use a booking template even in an open session if that recommended approach is approved. | S | 3 | Partial | WA-FLOW | E-TD, E-WA, E-CLOUD | Booking always uses the mapped template. Live send and applicable client approval pending. |
| WA-021 | §08, pp. 8–9 | Include reply-to-change-slot instructions only under the approved reschedule process. | C | 3 | Approval pending | — | Not run | — |
| WA-022 | §08, pp. 8–9 | Decline reply thanks the driver and includes the unique referral URL using session/approved template rules. | M | 4 | Planned | — | Not run | — |
| WA-023 | §08, pp. 8–9 | Referred person gets approved introduction naming the referrer and UDO, then the same model and catalog flow. | M | 4 | Planned | — | Not run | — |
| WA-024 | §08, pp. 8–9 | Notify referrer of pending attendance bonus only after attendance is recorded, with approved template. | M | 4 | Planned | — | Not run | — |
| WA-025 | §08, pp. 8–9 | Notify referrer of pending purchase bonus only after purchase is verified, with approved template. | M | 4 | Planned | — | Not run | Draft copy says booked; verified purchase trigger governs. |
| WA-026 | §08, pp. 8–9 | Persist every inbound message and outbound status with lead, template, direction, provider ID, status, error and timestamps. | M | 3 | Verified | WA-FLOW | E-WA | Verified `message_logs` persistence across inbound/outbound/status/error paths. |
| WA-027 | §08, pp. 8–9 | Track queued, sent, delivered, read and failed message states. | M | 3 | Verified | WA-FLOW | E-WA | Verified all 5 states and monotonic delivery progression via webhook. |
| WA-028 | §08, pp. 8–9 | Retry only transient send failures with backoff. | M | 3 | Verified | WA-FLOW | E-WA | Verified `SendWhatsAppMessageJob` releases with backoff on transient errors and fails without retry on permanent errors. |
| WA-029 | §08, pp. 8–9 | Exclude opted-out leads from retries. | M | 3 | Verified | WA-FLOW | E-WA | Verified job re-checks consent/suppression at runtime and stops without gateway send. |
| WA-030 | §08, pp. 8–9 | Launch with a single configured language. | M | 3 | Verified | LD, WA-MOD, WA-SET | E-WA | `leads.language='en'` default and `en` catalog/template selection verified. |
| WA-031 | §08, pp. 8–9 | Store lead language and select matching approved template and catalog asset. | M | 3 | Verified | LD, WA-MOD, WA-SET | E-WA | Verified `CatalogAsset` & `TemplateRegistry` filter by `lead.language`. |
| WA-032 | §08, pp. 8–9 | Track Kannada, Tamil and Hindi as later language suggestions. | S | 3 | Approval pending | — | Not run | — |
| FAQ-001 | Approved request, 5 December 2026 / §08, p. 9 question context | Retrieve approved English FAQ passages for in-session questions after catalog delivery, with a staff handoff for unsupported questions. | M | 3 | Verified | WA-FAQ, WA-FLOW | E-FAQ | Live WhatsApp staging tracked in FAQ-004. |
| FAQ-002 | Approved request, 5 December 2026 / §15, pp. 14–15 | Compose only from approved sources and keep driver text and identifiers out of generation requests. | M | 3 | Verified | WA-FAQ | E-FAQ | Live generator configuration tracked in FAQ-004. |
| FAQ-003 | Approved request, 5 December 2026 / §§05.2, 08 and 18 | Preserve consent, STOP, 24-hour rules and existing catalog and booking transitions when handling FAQs. | M | 3 | Verified | WA-FAQ, WA-FLOW | E-FAQ, E-WA | Live WhatsApp staging tracked in FAQ-004. |
| FAQ-004 | Approved request, 5 December 2026 / §§08, 15 and 17 | Activate FAQ responses only with approved knowledge content and processing configuration, after staging verification. | C | 3 | Approval pending | WA-FAQ, ENV | E-FAQ (local only) | Approved FAQ source, generation provider configuration, and live WhatsApp staging evidence. |

## Data model fields and relationships

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| DAT-001 | §09, p. 9 | Schema uses UUID primary keys unless the team standard permits another key. | S | 1 | Verified | MIG | E-SRC; existing Anhet numeric IDs and local migrations checked | Integer IDs are permitted by the explicit team-standard exception; public token URLs must hide them. |
| DAT-002 | §09, p. 9 | Timestamps are stored in UTC. | M | 1 | Verified | ENV, DB, MIG, AUD | E-UTC PASSED (`@@session.time_zone === '+00:00'`, UTC epoch check) | Retained dev rows adjusted +19,800s during remediation. |
| DAT-003 | §09, p. 9 | Timestamps display in Asia/Kolkata. | M | 2 | Partial | ST, MASTER-VIEWS, VIS, QR, LD | E-UTC, E-VIS, E-QR, E-PUB | Phase 1 views + Phase 2 visit/QR/consent IST formatting verified; Phase 3 booking & Phase 5 reports remain. |
| DAT-004 | §09, p. 9 | Staff mobile is stored in unique E.164 form. | M | 1 | Verified | U, MIG | E-MASTER, E-AUTH; duplicate and +91 fixture | — |
| DAT-005 | §09, p. 9 | Staff mobile normalizes a valid 10-digit Indian input with +91. | M | 1 | Verified | U, AUTH, FL | E-AUTH, E-FL; normalizes across web, API, throttle, CLI and Flutter before uniqueness/auth | Driver intake normalization lands in Phase 2 (`DAT-006`). |
| DAT-006 | §09, p. 9 | Driver mobile stores E.164 and adds +91 to a 10-digit Indian number. | M | 2 | Verified | LD, PUB-QR, SUP | E-PUB | Verified `MobileNumber::normalizeDriver()` for QR capture & suppression; Phase 4 reuses for referrals. |
| DAT-007 | §09, p. 9 | Staff and stands use active/deleted flag for soft deletion. | M | 1 | Verified | U, ST, MIG | E-STD, E-ROLE | — |
| DAT-008 | §09, p. 9 | Lead records preserve history needed to explain bonuses. | M | 4 | Planned | — | Not run | Reconcile data rights and retention in P5. |
| DAT-009 | §09, p. 9 | User name. | M | 1 | Verified | U, MIG | E-MASTER, E-ROLE | — |
| DAT-010 | §09, p. 9 | User unique mobile. | M | 1 | Verified | U, MIG | E-MASTER, E-ROLE | — |
| DAT-011 | §09, p. 9 | User role (salesperson/showroom_staff/admin). | M | 1 | Verified | U, MIG | E-MASTER, E-ROLE | — |
| DAT-012 | §09, p. 9 | User nullable showroom_id. | M | 1 | Verified | U, MIG | E-MASTER, E-ROLE | — |
| DAT-013 | §09, p. 9 | User active. | M | 1 | Verified | U, MIG | E-MASTER, E-ROLE | — |
| DAT-014 | §09, p. 9 | User created_at timestamp. | M | 1 | Verified | U, MIG | E-PROBE; field populated. UTC deviation tracked separately. | — |
| DAT-015 | §09, p. 9 | User relationship belongs to an optional Showroom. | M | 1 | Verified | U, SH, MIG | E-MASTER; association persisted | — |
| DAT-016 | §09, p. 9 | User relationship has many Visits. | M | 2 | Verified | U, VIS | E-VIS | `User::visits()` declared and exercised via visit queries. |
| DAT-017 | §09, p. 9 | User relationship has many audit actions. | M | 1 | Verified | U, AUD, MIG | E-MASTER verifies `User::auditLogs()` across 7 actor mutations | — |
| DAT-018 | §09, p. 10 | AutoStand name. | M | 1 | Verified | ST, MIG | E-STD | — |
| DAT-019 | §09, p. 10 | AutoStand locality. | M | 1 | Verified | ST, MIG | E-STD | — |
| DAT-020 | §09, p. 10 | AutoStand auto_count. | M | 1 | Verified | ST, MIG | E-STD | — |
| DAT-021 | §09, p. 10 | AutoStand derived category. | M | 1 | Verified | ST, MIG | E-STD | — |
| DAT-022 | §09, p. 10 | AutoStand active. | M | 1 | Verified | ST, MIG | E-STD | — |
| DAT-023 | §09, p. 10 | AutoStand notes. | M | 1 | Verified | ST, MIG | E-PROBE; notes persisted and returned in the admin API | — |
| DAT-024 | §09, p. 10 | AutoStand lat. | M | 1 | Verified | ST, MIG | E-MASTER, E-BLADE; persisted and validated | Map/GPS activation and client coordinates remain Phase 2 approval-dependent. |
| DAT-025 | §09, p. 10 | AutoStand lng. | M | 1 | Verified | ST, MIG | E-MASTER, E-BLADE; persisted and validated | Map/GPS activation and client coordinates remain Phase 2 approval-dependent. |
| DAT-026 | §09, p. 10 | AutoStand photo_url (optional). | S | 2 | Approval pending | — | Not run | Approve use before enabling. |
| DAT-027 | §09, p. 10 | AutoStand closed_until (optional). | S | 2 | Approval pending | — | Not run | Approve use before enabling. |
| DAT-028 | §09, p. 10 | AutoStand relationship has many Visits. | M | 2 | Verified | ST, VIS | E-VIS | `AutoStand::visits()` declared and queried via `withMax`. |
| DAT-029 | §09, p. 10 | AutoStand relationship has many Leads as their source stand. | M | 2 | Verified | ST, LD | E-PUB | `AutoStand::leads()` declared. |
| DAT-030 | §09, p. 10 | StandThresholds weak_max. | M | 1 | Verified | ST, MIG | E-STD | — |
| DAT-031 | §09, p. 10 | StandThresholds hot_min. | M | 1 | Verified | ST, MIG | E-STD | — |
| DAT-032 | §09, p. 10 | StandThresholds warm_max is available only if approved. | C | 1 | Verified | ST, ST-FORM, ENV | E-STD rejects `warm_max` and hides warm UI unless `UDO_WARM_CATEGORY_ENABLED=true` | Client approval required before setting `UDO_WARM_CATEGORY_ENABLED=true`. |
| DAT-033 | §09, p. 10 | StandThresholds updated_by links to User and records editor. | M | 1 | Verified | ST, MIG | E-PROBE; relationship and editor ID verified | — |
| DAT-034 | §09, p. 10 | StandThresholds updated_at records change time. | M | 1 | Verified | ST, MIG | E-PROBE; timestamp populated. UTC deviation tracked separately. | — |
| DAT-035 | §09, p. 10 | StandThresholds singleton or per-territory storage. | M | 1 | Verified | ST, MIG, SEED | E-DB; single row and constant key inspected | Per-territory alternative stays optional. |
| DAT-036 | §09, p. 10 | StandThresholds computes category from auto_count on read. | M | 1 | Verified | ST | E-STD | — |
| DAT-037 | §09, p. 10 | Visit stand_id (belongs to AutoStand). | M | 2 | Verified | VIS | E-VIS | Persisted with `restrictOnDelete` FK & `Visit::stand()`. |
| DAT-038 | §09, p. 10 | Visit salesperson_id (belongs to User). | M | 2 | Verified | VIS | E-VIS | Persisted with `restrictOnDelete` FK & `Visit::salesperson()`. |
| DAT-039 | §09, p. 10 | Visit started_at. | M | 2 | Verified | VIS | E-VIS | Server UTC timestamp stored and indexed. |
| DAT-040 | §09, p. 10 | Visit ended_at. | M | 2 | Verified | VIS | E-VIS | Nullable UTC timestamp; drives `open_key` virtual column. |
| DAT-041 | §09, p. 10 | Visit notes. | M | 2 | Verified | VIS | E-VIS | Persisted and updatable via `PATCH /visits/{id}`. |
| DAT-042 | §09, p. 10 | Visit observed_count. | C | 2 | Approval pending | — | Not run | Client to confirm observed counts and GPS. |
| DAT-043 | §09, p. 10 | Visit lat. | C | 2 | Approval pending | — | Not run | Client to confirm observed counts and GPS. |
| DAT-044 | §09, p. 10 | Visit lng. | C | 2 | Approval pending | — | Not run | Client to confirm observed counts and GPS. |
| DAT-045 | §09, p. 10 | Visit relationship has many QrCodes. | M | 2 | Verified | VIS, QR | E-QR | `Visit::qrCodes()` & `latestQrCode()` verified. |
| DAT-046 | §09, p. 10 | Visit relationship has many Leads. | M | 2 | Verified | VIS, LD | E-VIS | `Visit::leads()` & `withCount('leads')` verified. |
| DAT-047 | §09, p. 10 | QrCode token_hash with no raw secret retained. | M | 2 | Verified | QR | E-QR | Verified SHA-256 `token_hash` only; raw token hidden and never stored. |
| DAT-048 | §09, p. 10 | QrCode public identifier. | M | 2 | Verified | QR | E-QR | 26-char ULID `public_id` unique column verified. |
| DAT-049 | §09, p. 10 | QrCode salesperson_id. | M | 2 | Verified | QR | E-QR | Persisted with `restrictOnDelete` FK & `QrCode::salesperson()`. |
| DAT-050 | §09, p. 10 | QrCode stand_id. | M | 2 | Verified | QR | E-QR | Persisted with `restrictOnDelete` FK & `QrCode::stand()`. |
| DAT-051 | §09, p. 10 | QrCode visit_id (belongs to Visit). | M | 2 | Verified | QR | E-QR | Persisted with `restrictOnDelete` FK & `QrCode::visit()`. |
| DAT-052 | §09, p. 10 | QrCode issued_at. | M | 2 | Verified | QR | E-QR | UTC timestamp stored and formatted in IST. |
| DAT-053 | §09, p. 10 | QrCode expires_at. | M | 2 | Verified | QR | E-QR | UTC timestamp computed via `end_of_day_ist` or `hours` mode. |
| DAT-054 | §09, p. 10 | QrCode revoked_at. | M | 2 | Verified | QR | E-QR | Set on reissue, manual revoke, and visit end. |
| DAT-055 | §09, p. 10 | Lead name. | M | 2 | Verified | LD | E-PUB | Persisted (`string(150)`). |
| DAT-056 | §09, p. 10 | Lead wa_number unique among active leads. | M | 2 | Verified | LD | E-PUB | Unique constraint on `leads.wa_number` + `suppressions` check verified. |
| DAT-057 | §09, p. 10 | Lead language. | M | 2 | Verified | LD | E-PUB | Defaults to `'en'`. |
| DAT-058 | §09, p. 10 | Lead source (qr/referral). | M | 2 | Verified | LD | E-PUB | Stored as `'qr'` on QR capture. |
| DAT-059 | §09, p. 10 | Lead stand_id (belongs to stand). | M | 2 | Verified | LD | E-PUB | Persisted from QR token & `Lead::stand()`. |
| DAT-060 | §09, p. 10 | Lead salesperson_id (belongs to user). | M | 2 | Verified | LD | E-PUB | Persisted from QR token & `Lead::salesperson()`. |
| DAT-061 | §09, p. 10 | Lead visit_id (belongs to visit). | M | 2 | Verified | LD | E-PUB | Persisted from QR token & `Lead::visit()`. |
| DAT-062 | §09, p. 10 | Lead status. | M | 2 | Verified | LD | E-VIS, E-PUB | Cast to `LeadStatus` enum; defaults to `new`. |
| DAT-063 | §09, p. 10 | Lead created_at. | M | 2 | Verified | LD | E-PUB | UTC timestamp persisted. |
| DAT-064 | §09, p. 10 | Lead last_activity_at. | M | 2 | Verified | LD | E-VIS, E-PUB | Set on capture and updated by `LeadStateMachine`. |
| DAT-065 | §09, p. 10 | Lead model_id (belongs to VehicleModel) and model relationship. | M | 3 | Verified | LD, WA-MOD | E-WA | Persisted nullable FK & `Lead::model()` relationship. |
| DAT-066 | §09, p. 10 | Lead referrer_lead_id (self relationship) and direct-referrer attribution. | M | 4 | Planned | — | Not run | — |
| DAT-067 | §09, p. 10 | Lead relationship has Consent. | M | 2 | Verified | LD, CON | E-PUB | `Lead::consents()` & `latestConsent()` verified. |
| DAT-068 | §09, p. 10 | Lead relationship has TestDrives. | M | 3 | Verified | LD, TD | E-TD | `Lead::testDrives()` & `latestTestDrive()` verified. |
| DAT-069 | §09, p. 10 | Lead relationship has MessageLogs. | M | 3 | Verified | LD, WA-FLOW | E-WA | `Lead::messageLogs()` & `latestOutboundMessage()` verified. |
| DAT-070 | §09, p. 10 | Lead relationship has Referrals. | M | 4 | Planned | — | Not run | — |
| DAT-071 | §09, p. 10 | Consent lead_id (belongs to Lead). | M | 2 | Verified | CON | E-PUB | Persisted with `restrictOnDelete` FK & `Consent::lead()`. |
| DAT-072 | §09, p. 10 | Consent purpose. | M | 2 | Verified | CON | E-PUB | Copied from active `ConsentText` at capture. |
| DAT-073 | §09, p. 10 | Consent text_version. | M | 2 | Verified | CON | E-PUB | Copied from active `ConsentText`; referenced versions immutable. |
| DAT-074 | §09, p. 10 | Consent channel (qr_form/referral_form/whatsapp). | M | 2 | Verified | CON | E-PUB | Stored as `'qr_form'` on QR capture. |
| DAT-075 | §09, p. 10 | Consent granted_at. | M | 2 | Verified | CON | E-PUB | UTC timestamp persisted and exposed on lead API. |
| DAT-076 | §09, p. 10 | Consent ip (optional). | S | 2 | Approval pending | — | Not run | Collect only with approved need and retention. |
| DAT-077 | §09, p. 10 | Consent user_agent (optional). | S | 2 | Approval pending | — | Not run | Collect only with approved need and retention. |
| DAT-078 | §09, p. 10 | Consent withdrawn_at. | M | 3 | Verified | CON, WA-FLOW | E-WA | Persisted UTC withdrawal timestamp on STOP & admin withdrawal. |
| DAT-079 | §09, p. 10 | Consent withdraw_reason. | M | 3 | Verified | CON, WA-FLOW | E-WA | Persisted reason on STOP & admin withdrawal. |
| DAT-080 | §09, p. 10 | VehicleModel code including UDO. | M | 3 | Verified | WA-MOD | E-CAT | Unique `code` column & validation verified. |
| DAT-081 | §09, p. 10 | VehicleModel display_name. | M | 3 | Verified | WA-MOD | E-CAT | Persisted & returned in API/Blade. |
| DAT-082 | §09, p. 10 | VehicleModel active. | M | 3 | Verified | WA-MOD | E-CAT, E-WA | Boolean active flag checked during model selection. |
| DAT-083 | §09, p. 10 | VehicleModel sort_order. | M | 3 | Verified | WA-MOD | E-CAT | Persisted & used for ordering. |
| DAT-084 | §09, p. 10 | VehicleModel has many CatalogAssets. | M | 3 | Verified | WA-MOD | E-CAT | `VehicleModel::catalogAssets()` verified. |
| DAT-085 | §09, p. 10 | CatalogAsset model_id (belongs to VehicleModel). | M | 3 | Verified | WA-MOD | E-CAT | `restrictOnDelete` FK & `CatalogAsset::model()`. |
| DAT-086 | §09, p. 10 | CatalogAsset file_type (pdf/image). | M | 3 | Verified | WA-MOD | E-CAT | Validated `pdf`|`image` on upload. |
| DAT-087 | §09, p. 10 | CatalogAsset storage_key. | M | 3 | Verified | WA-MOD | E-CAT | Private disk key stored. |
| DAT-088 | §09, p. 10 | CatalogAsset language. | M | 3 | Verified | WA-MOD | E-CAT, E-WA | Persisted & matched against `lead.language`. |
| DAT-089 | §09, p. 10 | CatalogAsset version. | M | 3 | Verified | WA-MOD | E-CAT | Persisted & displayed in catalog list. |
| DAT-090 | §09, p. 10 | CatalogAsset approved. | M | 3 | Verified | WA-MOD | E-CAT, E-WA | Defaults `false`; unapproved blocked from sending. |
| DAT-091 | §09, p. 10 | CatalogAsset approved_by. | M | 3 | Verified | WA-MOD | E-CAT | Nullable `users` FK set on approval. |
| DAT-092 | §09, p. 10 | CatalogAsset approved_at. | M | 3 | Verified | WA-MOD | E-CAT | UTC timestamp set on approval, displayed in IST. |
| DAT-093 | §09, p. 10 | Showroom name. | M | 1 | Verified | SH, MIG | E-MASTER | — |
| DAT-094 | §09, p. 10 | Showroom address. | M | 1 | Verified | SH, MIG | E-MASTER | — |
| DAT-095 | §09, p. 10 | Showroom active. | M | 1 | Verified | SH, MIG | E-MASTER | — |
| DAT-096 | §09, p. 10 | Showroom lat. | M | 1 | Verified | SH, MIG | E-MASTER; persisted and validated | Using coordinates for a map remains approval-dependent. |
| DAT-097 | §09, p. 10 | Showroom lng. | M | 1 | Verified | SH, MIG | E-MASTER; persisted and validated | Using coordinates for a map remains approval-dependent. |
| DAT-098 | §09, p. 10 | Showroom hours_json capability. | M | 1 | Verified | SH, MIG | E-MASTER, E-BLADE; JSON storage and validation | Confirm supplied hours shape with Phase 3 booking policy. |
| DAT-099 | §09, p. 10 | Showroom relationship has many Users. | M | 1 | Verified | SH, U, MIG | E-PROBE; inverse users relationship returns assigned staff | — |
| DAT-100 | §09, p. 10 | Showroom relationship has many TestDrives. | M | 3 | Verified | SH, TD | E-TD | `Showroom::testDrives()` declared. |
| DAT-101 | §09, p. 10 | TestDrive lead_id (belongs to Lead). | M | 3 | Verified | TD | E-TD | `restrictOnDelete` FK & `active_lead_id` virtual unique constraint. |
| DAT-102 | §09, p. 10 | TestDrive showroom_id (belongs to Showroom). | M | 3 | Verified | TD | E-TD | Nullable `restrictOnDelete` FK & `TestDrive::showroom()`. |
| DAT-103 | §09, p. 10 | TestDrive date. | M | 3 | Verified | TD | E-TD | Persisted as `date`. |
| DAT-104 | §09, p. 10 | TestDrive time_slot. | M | 3 | Verified | TD | E-TD | Persisted & included in confirmation placeholders. |
| DAT-105 | §09, p. 10 | TestDrive booked_at. | M | 3 | Verified | TD | E-TD | UTC timestamp persisted on request. |
| DAT-106 | §09, p. 10 | TestDrive attendance (null/attended/no_show). | M | 3 | Verified | TD | E-TD | Explicit `attended`/`no_show` persisted. |
| DAT-107 | §09, p. 10 | TestDrive attended_at. | M | 3 | Verified | TD | E-TD | UTC timestamp persisted on attendance record. |
| DAT-108 | §09, p. 10 | TestDrive recorded_by (belongs to User). | M | 3 | Verified | TD | E-TD | Nullable `users` FK & `TestDrive::recordedBy()`. |
| DAT-109 | §09, p. 10 | TestDrive notes. | M | 3 | Verified | TD | E-TD | Persisted on slot/attendance updates. |
| DAT-110 | §09, p. 10 | Referral referrer_lead_id (belongs to Lead). | M | 4 | Planned | — | Not run | — |
| DAT-111 | §09, p. 10 | Referral referred_number. | M | 4 | Planned | — | Not run | — |
| DAT-112 | §09, p. 10 | Referral nullable referred_lead_id (belongs to Lead). | M | 4 | Planned | — | Not run | — |
| DAT-113 | §09, p. 10 | Referral status (created/accepted/rejected_duplicate/rejected_self). | M | 4 | Planned | — | Not run | — |
| DAT-114 | §09, p. 10 | Referral created_at. | M | 4 | Planned | — | Not run | — |
| DAT-115 | §09, p. 10 | Bonus referrer_lead_id (belongs to Lead). | M | 4 | Planned | — | Not run | — |
| DAT-116 | §09, p. 10 | Bonus referral_id (belongs to Referral). | M | 4 | Planned | — | Not run | — |
| DAT-117 | §09, p. 10 | Bonus type (test_drive/purchase). | M | 4 | Planned | — | Not run | — |
| DAT-118 | §09, p. 10 | Bonus nullable amount. | M | 4 | Planned | — | Not run | — |
| DAT-119 | §09, p. 10 | Bonus currency (INR). | M | 4 | Planned | — | Not run | — |
| DAT-120 | §09, p. 10 | Bonus status. | M | 4 | Planned | — | Not run | — |
| DAT-121 | §09, p. 10 | Bonus decided_by. | M | 4 | Planned | — | Not run | — |
| DAT-122 | §09, p. 10 | Bonus decided_at. | M | 4 | Planned | — | Not run | — |
| DAT-123 | §09, p. 10 | Bonus paid_at. | M | 4 | Planned | — | Not run | — |
| DAT-124 | §09, p. 10 | Bonus payment_ref. | M | 4 | Planned | — | Not run | — |
| DAT-125 | §09, p. 10 | Bonus notes. | M | 4 | Planned | — | Not run | — |
| DAT-126 | §09, p. 10 | Bonus unique key on (referral_id/type). | M | 4 | Planned | — | Not run | — |
| DAT-127 | §09, p. 10 | MessageLog lead_id (belongs to Lead). | M | 3 | Verified | WA-FLOW | E-WA | `restrictOnDelete` FK & `MessageLog::lead()`. |
| DAT-128 | §09, p. 10 | MessageLog template_name. | M | 3 | Verified | WA-FLOW | E-WA | Persisted & part of dedupe unique index. |
| DAT-129 | §09, p. 10 | MessageLog direction. | M | 3 | Verified | WA-FLOW | E-WA | Stores `in` or `out`. |
| DAT-130 | §09, p. 10 | MessageLog provider_id. | M | 3 | Verified | WA-FLOW | E-WA | Unique per `(direction, provider_id)` where non-null. |
| DAT-131 | §09, p. 10 | MessageLog status. | M | 3 | Verified | WA-FLOW | E-WA | Tracks `queued`, `sent`, `delivered`, `read`, `failed`. |
| DAT-132 | §09, p. 10 | MessageLog error. | M | 3 | Verified | WA-FLOW | E-WA | Stores `error_code` and `error` on failure. |
| DAT-133 | §09, p. 10 | MessageLog payload_redacted. | M | 3 | Verified | WA-FLOW | E-WA | Stores redacted template/placeholders/metadata JSON. |
| DAT-134 | §09, p. 10 | MessageLog sent_at. | M | 3 | Verified | WA-FLOW | E-WA | UTC timestamp used for 24h window & IST display. |
| DAT-135 | §09, p. 10 | MessageLog stores template and placeholders instead of full bodies containing unnecessary PII. | M | 3 | Verified | WA-FLOW | E-WA | Verified `payload_redacted` stores only template/placeholders/reply IDs. |
| DAT-136 | §09, p. 10 | Notification user_id or lead_id. | M | 5 | Planned | — | Not run | — |
| DAT-137 | §09, p. 10 | Notification type. | M | 5 | Planned | — | Not run | — |
| DAT-138 | §09, p. 10 | Notification title. | M | 5 | Planned | — | Not run | — |
| DAT-139 | §09, p. 10 | Notification body. | M | 5 | Planned | — | Not run | — |
| DAT-140 | §09, p. 10 | Notification read_at. | M | 5 | Planned | — | Not run | — |
| DAT-141 | §09, p. 10 | Notification created_at. | M | 5 | Planned | — | Not run | — |
| DAT-142 | §09, p. 10 | Notification supports staff in-app delivery. | M | 5 | Planned | — | Not run | — |
| DAT-143 | §09, p. 10 | Notification supports optional push delivery if approved. | C | 5 | Approval pending | — | Not run | — |
| DAT-144 | §09, p. 10 | AuditLog actor_id. | M | 1 | Verified | AUD, MIG | E-MASTER checks actor, subject, and prior/current role; E-SRC verifies action storage | — |
| DAT-145 | §09, p. 10 | AuditLog action. | M | 1 | Verified | AUD, MIG | E-MASTER checks actor, subject, and prior/current role; E-SRC verifies action storage | — |
| DAT-146 | §09, p. 10 | AuditLog record_type. | M | 1 | Verified | AUD, MIG | E-MASTER checks actor, subject, and prior/current role; E-SRC verifies action storage | — |
| DAT-147 | §09, p. 10 | AuditLog record_id. | M | 1 | Verified | AUD, MIG | E-MASTER checks actor, subject, and prior/current role; E-SRC verifies action storage | — |
| DAT-148 | §09, p. 10 | AuditLog before_json. | M | 1 | Verified | AUD, MIG | E-MASTER checks actor, subject, and prior/current role; E-SRC verifies action storage | — |
| DAT-149 | §09, p. 10 | AuditLog after_json. | M | 1 | Verified | AUD, MIG | E-MASTER checks actor, subject, and prior/current role; E-SRC verifies action storage | — |
| DAT-150 | §09, p. 10 | AuditLog created_at. | M | 1 | Verified | AUD, MIG | E-PROBE; field populated. UTC deviation tracked separately. | — |
| DAT-151 | §09, p. 10 | AuditLog ip for applicable privileged actions. | M | 1 | Verified | AUD, MIG, APP-HTTP | E-MASTER asserts `ip` on 7 HTTP mutations; E-AUTH asserts `null` on CLI bootstrap | Trusted proxies configurable via `TRUSTED_PROXIES`. |
| DAT-152 | §09, p. 10 | AuditLog records user administration. | M | 1 | Verified | AUD, U | E-MASTER, E-ROLE | — |
| DAT-153 | §09, p. 10 | AuditLog records lead status transitions. | M | 2 | Verified | LD, AUD | E-VIS, E-PUB | `lead.captured` and `lead.status` audit entries verified. |
| DAT-154 | §09, p. 10 | AuditLog records attendance. | M | 3 | Verified | TD, AUD | E-TD | Verified `attendance` + `lead.status` audit entries. |
| DAT-155 | §09, p. 10 | AuditLog records verified purchase. | M | 3 | Verified | PUR, AUD | E-PUR | Verified `lead.purchased` + `lead.status` audit entries. |
| DAT-156 | §09, p. 10 | AuditLog records consent withdrawal. | M | 3 | Verified | WA-FLOW, AUD | E-WA | Verified `consent.withdrawn` + `suppression.created` + `lead.status`/`lead.consent_withdrawn` audits. |
| DAT-157 | §09, p. 10 | AuditLog records payout actions. | M | 4 | Planned | — | Not run | — |
| DAT-158 | §09, p. 11 | AppSettings singleton. | M | 3 | Verified | WA-SET, SEED | E-WA | Singleton `app_settings` row (`id=1`) verified. |
| DAT-159 | §09, p. 11 | AppSettings whatsapp_waba_ids. | M | 3 | Verified | WA-SET | E-WA | JSON column persisted & editable via `/admin/settings`. |
| DAT-160 | §09, p. 11 | AppSettings template map. | M | 3 | Verified | WA-SET | E-WA | JSON mapping persisted & read by `TemplateRegistry`. |
| DAT-161 | §09, p. 11 | AppSettings nullable bonus_test_drive_amount. | M | 4 | Planned | — | Not run | Keep amounts null until supplied. |
| DAT-162 | §09, p. 11 | AppSettings nullable bonus_purchase_amount. | M | 4 | Planned | — | Not run | Keep amounts null until supplied. |
| DAT-163 | §09, p. 11 | AppSettings daily_referral_cap (optional). | C | 4 | Approval pending | — | Not run | Confirm cap and fraud policy. |
| DAT-164 | §09, p. 11 | AppSettings retention_days (optional). | C | 5 | Approval pending | — | Not run | Confirm retention policy before choosing storage shape. |

## Versioned REST contract and endpoint inventory

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| API-001 | §10, p. 11 | Expose versioned JSON API under /api/v1. | M | 1 | Verified | API, APP-HTTP | E-ROUTES, E-AUTH, E-STD | — |
| API-002 | §10, p. 11 | Use bearer tokens for mobile and HttpOnly web session cookies; issuance after OTP is conditional. | S | 1 | Partial | AUTH, ENV, API | E-AUTH; local issuance and cookie configuration | Production method and deployed cookie checks. |
| API-003 | §10, p. 11 | Apply a server role/record check on protected routes and declare actual public routes. | M | 1 | Verified | API, ACCESS | E-ROLE, E-ROUTES; Phase 1 only | Repeat when token-gated routes appear. |
| API-004 | §10, p. 11 | Return 409 for lead deduplication conflict. | M | 2 | Verified | PUB-QR, LD, SUP | E-PUB | Verified HTTP 409 generic "already registered" for duplicate and suppressed numbers; Phase 4 extends to referrals. |
| API-005 | §10, p. 11 | Return 403 on role authorization failure. | M | 1 | Verified | API, ACCESS | E-ROLE; existing and guessed admin targets. | — |
| API-006 | §10, p. 11 | Return 422 on failed API validation. | M | 1 | Verified | API, APP-HTTP | E-AUTH, E-STD, E-MASTER | — |
| API-007 | §10, p. 11 | Accept idempotency keys on lead creation and verify replay behavior. | M | 2 | Verified | PUB-QR, LD | E-PUB | Verified `submission_key` UUID: same payload replays success (`200`), different payload returns `422`. |
| API-008 | §10, p. 11 | Accept idempotency keys on bonus creation or its initiating action. Preserve intrinsic uniqueness independently. | M | 4 | Planned | — | Not run | — |
| API-009 | §10, p. 11 | POST /api/v1/auth/otp/request accepts mobile. | C | 1 | Approval pending | — | Not run | Approved auth method and provider. |
| API-010 | §10, p. 11 | POST /api/v1/auth/otp/verify accepts mobile and otp, returns token and user. | C | 1 | Approval pending | — | Not run | Approved auth method and provider. |
| API-011 | §10, p. 11 | POST /api/v1/auth/logout revokes active bearer token. | M | 1 | Verified | API, AUTH | E-AUTH | — |
| API-012 | §10, p. 11 | GET /api/v1/me returns the authenticated user's profile. | M | 1 | Verified | API, AUTH | E-AUTH | — |
| API-013 | §10, p. 11 | GET /api/v1/stands with query and category search, plus lat/lng if approved. | S | 1 | Verified | API, ST | E-STD verifies `query` (canonical) and `search` (alias) plus category | Geo `lat`/`lng` filtering applies only if map/GPS is approved in Phase 2. |
| API-014 | §10, p. 11 | GET /api/v1/stands/:id returns active stand detail to authorized staff. | S | 1 | Verified | API, ST | E-STD, E-ROLE | — |
| API-015 | §10, p. 11 | POST /api/v1/stands/:id/visits accepts notes and optional approved observed_count, lat, lng. | S | 2 | Verified | VIS, API, OPENAPI | E-VIS | `notes` implemented and verified (`201` new / `200` existing open); optional GPS/`observed_count` excluded per Phase 2 scope (`DEC-028`). |
| API-016 | §10, p. 11 | PATCH /api/v1/visits/:id accepts ended_at, notes and approved observed_count. | S | 2 | Verified | VIS, API, OPENAPI | E-VIS | Verified `ended_at` + `notes` updates and auto-revocation of active QRs. |
| API-017 | §10, p. 11 | POST /api/v1/visits/:id/qr issues QR URL and expiry. | S | 2 | Verified | QR, API, OPENAPI | E-QR | Verified issuance (`qr_url`, `public_id`, `issued_at`, `expires_at`) and prior-QR revocation. |
| API-018 | §10, p. 11 | GET /api/v1/visits/:id/qr retrieves existing QR details for authorized user. | S | 2 | Verified | QR, API, OPENAPI | E-QR | Frozen as metadata-only (`public_id`, `issued_at`, `expires_at`, `revoked`); `qr_url` never stored or returned (`DEC-031`). |
| API-019 | §10, p. 11 | GET /api/v1/visits lists scoped visit history. | S | 2 | Verified | VIS, API, OPENAPI | E-VIS | Verified salesperson-scoped list and admin all-visits with duration and `leads_count`. |
| API-020 | §10, p. 11 | GET /api/v1/leads lists caller-scoped leads unless admin. | S | 2 | Verified | LD, API, OPENAPI | E-VIS | Verified salesperson scoping, admin all-leads, `status`/`updated_since` filters, and number masking. |
| API-021 | §10, p. 11 | GET /api/v1/leads/:id enforces record-level access. | S | 2 | Verified | LD, API, OPENAPI | E-VIS, E-PUB | Verified 404 on another salesperson's lead and consent timestamp exposure. |
| API-022 | §10, p. 11 | GET /api/v1/notifications returns authorized notification inbox. | S | 5 | Verified | API, [notification controller](../app/Http/Controllers/StaffNotificationController.php), [OpenAPI](api/openapi.yaml) | MySQL tests verify own inbox and unread count; a second salesperson receives an empty list. | — |
| API-023 | §10, p. 11 | POST /api/v1/notifications/:id/read marks only the caller's notification as read. | S | 5 | Verified | API, [notification controller](../app/Http/Controllers/StaffNotificationController.php), [OpenAPI](api/openapi.yaml) | MySQL tests verify own write and count change, and 404 for another owner's notification. | — |
| API-024 | §10, p. 11 | GET /p/q/:token serves the QR landing or its supporting API. | S | 2 | Verified | PUB-QR, WEB | E-PUB | Verified public mobile-first Blade form, 410 invalid/expired, 503 missing consent text. |
| API-025 | §10, p. 11 | POST /p/q/:token/leads accepts name, wa_number and consent true under the approved flow. | S | 2 | Verified | PUB-QR, WEB | E-PUB | Verified transactional capture, dedupe/suppression 409, idempotency, and rate limits. |
| API-026 | §10, p. 11 | GET /p/r/:token serves the referral landing. | S | 4 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-027 | §10, p. 11 | POST /p/r/:token accepts wa_number and preserves referral authorization and consent gates. | S | 4 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-028 | §10, p. 12 | GET /api/v1/admin/leads lists all authorized lead records and filters. | S | 5 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-029 | §10, p. 12 | GET /api/v1/admin/leads/:id returns admin lead detail. | S | 5 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-030 | §10, p. 12 | GET /api/v1/admin/funnel accepts from, to, salesperson_id and stand_id. | S | 5 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-031 | §10, p. 12 | GET /api/v1/admin/performance accepts from and to. | S | 5 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-032 | §10, p. 12 | GET /api/v1/admin/stands returns admin stand list. | S | 1 | Verified | API, ST | E-PROBE; authenticated list includes inactive records and returns notes | — |
| API-033 | §10, p. 12 | POST /api/v1/admin/stands creates a stand. | S | 1 | Verified | API, ST | E-STD | — |
| API-034 | §10, p. 12 | PATCH /api/v1/admin/stands/:id updates a stand. | S | 1 | Verified | API, ST | E-STD | — |
| API-035 | §10, p. 12 | PATCH /api/v1/admin/settings/stand-thresholds updates thresholds. | S | 1 | Verified | API, ST | E-STD; invalid thresholds rejected | Warm approval gap remains separate. |
| API-036 | §10, p. 12 | GET /api/v1/admin/showrooms lists showrooms. | S | 1 | Verified | API, SH | E-MASTER | — |
| API-037 | §10, p. 12 | POST /api/v1/admin/showrooms creates a showroom. | S | 1 | Verified | API, SH | E-MASTER | Limited to current fields. |
| API-038 | §10, p. 12 | PATCH /api/v1/admin/showrooms/:id updates showroom data. | S | 1 | Verified | API, SH | E-MASTER | Limited to current fields. |
| API-039 | §10, p. 12 | GET /api/v1/admin/users lists staff users. | S | 1 | Verified | API, U | E-PROBE positive admin list; E-ROLE denies unprivileged users | — |
| API-040 | §10, p. 12 | POST /api/v1/admin/users creates a staff user. | S | 1 | Verified | API, U | E-MASTER | — |
| API-041 | §10, p. 12 | PATCH /api/v1/admin/users/:id updates a staff user. | S | 1 | Verified | API, U | E-MASTER, E-ROLE | — |
| API-042 | §10, p. 12 | GET /api/v1/admin/models lists vehicle models. | S | 3 | Verified | WA-MOD, API, OPENAPI | E-CAT, E-WA | Verified admin list & salesperson/showroom_staff 403. |
| API-043 | §10, p. 12 | POST /api/v1/admin/models/:id/assets uploads a versioned asset. | S | 3 | Verified | WA-MOD, API, OPENAPI | E-CAT | Verified private upload, mime/size validation, `approved=false`. |
| API-044 | §10, p. 12 | PATCH /api/v1/admin/assets/:id accepts approved. | S | 3 | Verified | WA-MOD, API, OPENAPI | E-CAT | Verified approval toggle & audit. |
| API-045 | §10, p. 12 | GET /api/v1/admin/test-drives lists test drives. | S | 3 | Verified | TD, API, OPENAPI | E-TD | Verified admin all-drives, `showroom_staff` own-showroom, `salesperson` 403. |
| API-046 | §10, p. 12 | PATCH /api/v1/admin/test-drives/:id accepts date, time_slot and showroom_id. | S | 3 | Verified | TD, API, OPENAPI | E-TD | Verified slot confirm & no-show reschedule (`200`). |
| API-047 | §10, p. 12 | POST /api/v1/admin/test-drives/:id/attendance accepts attendance and optional notes. | S | 3 | Verified | TD, API, OPENAPI | E-TD | Verified `attended`/`no_show`, own-showroom scoping, and audit. |
| API-048 | §10, p. 12 | POST /api/v1/admin/leads/:id/purchase records approved verification. | S | 3 | Verified | PUR, API, OPENAPI | E-PUR | Verified `201` from `test_drive_completed`, `422` otherwise, `409` duplicate. |
| API-049 | §10, p. 12 | GET /api/v1/admin/referrals/tree accepts lead_id. | S | 5 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-050 | §10, p. 12 | GET /api/v1/admin/bonuses filters by status. | S | 4 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-051 | §10, p. 12 | POST /api/v1/admin/bonuses/:id/approve authorizes transition. | S | 4 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-052 | §10, p. 12 | POST /api/v1/admin/bonuses/:id/hold requires reason per §§13 and 18. | S | 4 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-053 | §10, p. 12 | POST /api/v1/admin/bonuses/:id/reject accepts required reason. | S | 4 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-054 | §10, p. 12 | POST /api/v1/admin/bonuses/:id/paid accepts payment_ref under approved rule. | S | 4 | Planned | — | Not run | Reconcile proposed optional reference with §18. |
| API-055 | §10, p. 12 | GET /api/v1/admin/settings reads operational settings. | S | 5 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-056 | §10, p. 12 | PATCH /api/v1/admin/settings updates bonus amounts, approved caps and template mapping. | S | 5 | Planned | — | Not run | Freeze the versioned contract in the assigned phase. |
| API-057 | §10, p. 12 | GET /api/v1/webhooks/whatsapp answers Meta verification challenge. | S | 3 | Verified | WA-FLOW, API, OPENAPI | E-WA | Verified challenge echo (`200`) & invalid token rejection (`403`). |
| API-058 | §10, p. 12 | POST /api/v1/webhooks/whatsapp accepts inbound replies, statuses and errors. | S | 3 | Verified | WA-FLOW, API, OPENAPI | E-WA | Verified inbound messages & delivery statuses (`sent`/`delivered`/`read`/`failed`). |
| API-059 | §10, p. 12 | Verify provider signature on every webhook POST. | M | 3 | Verified | WA-FLOW | E-WA | Verified `X-Hub-Signature-256` HMAC-SHA256 validation (`403` on forged). |
| API-060 | §10, p. 12 | Make inbound handlers idempotent on provider message ID. | M | 3 | Verified | WA-FLOW | E-WA | Verified `UNIQUE(direction, provider_id)` + transaction check ignore duplicates. |
| API-061 | §10, p. 12 | Map list/button reply IDs to model selection or Yes/No, then advance state transactionally. | M | 3 | Verified | WA-FLOW | E-WA | Verified transactional mapping in `InboundMessageHandler`. |

## QR and referral token design

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| QR-001 | §11, pp. 12–13 | Every QR capture attributes the original salesperson and stand. Do not use an unattributed static poster. | M | 2 | Verified | QR, LD | E-QR, E-PUB | Verified salesperson & stand attribution bound on QR and stored on lead. |
| QR-002 | §11, pp. 12–13 | Bind QR to the visit when check-in is used. | M | 2 | Verified | QR, VIS | E-QR, E-PUB | Verified `qr_codes.visit_id` & `leads.visit_id` binding. |
| QR-003 | §11, pp. 12–13 | Encode only an HTTPS URL with an opaque or signed token. Exclude raw database IDs and personal data. | M | 2 | Verified | QR | E-QR | Verified `random_bytes(32)` base64url opaque token with zero IDs or PII. |
| QR-004 | §11, pp. 12–13 | Use https://{public-host}/p/q/{token} as the QR URL shape. | S | 2 | Verified | QR, ENV | E-QR | Verified `UDO_PUBLIC_URL` + `/p/q/{token}` generation. |
| QR-005 | §11, pp. 12–13 | Resolve public host via configuration. Avoid an invented marketing domain. | M | 2 | Verified | QR, ENV | E-QR | Configurable via `UDO_PUBLIC_URL` (`config('udo.public_url')`); Phase 6 confirms production host. |
| QR-006 | §11, pp. 12–13 | Prefer server-issued opaque tokens whose secrets are stored only as hashes. | S | 2 | Verified | QR | E-QR | Verified SHA-256 `token_hash` only; raw token excluded from DB & logs. |
| QR-007 | §11, pp. 12–13 | Check the token against salesperson, stand and visit before accepting the lead. | M | 2 | Verified | QR, PUB-QR | E-QR, E-PUB | Verified active salesperson, active stand, and open visit invariants. |
| QR-008 | §11, pp. 12–13 | Check token issue time, expiry and revocation. | M | 2 | Verified | QR, PUB-QR | E-QR, E-PUB | Verified expiry and revocation checks on GET and POST. |
| QR-009 | §11, pp. 12–13 | Support revocation when a device or code is compromised. | M | 2 | Verified | QR, API | E-QR | Verified `POST /api/v1/visits/{id}/qr/revoke` and audit logging. |
| QR-010 | §11, pp. 12–13 | If switching to signed parameters, use canonical HMAC-SHA256 or equivalent with typ, salesperson ID, stand ID, visit ID, iat and exp. | S | 2 | Approval pending | — | Not applicable to selected opaque design | Conditional alternative only; G/T ownership and expiry protections still apply. |
| QR-011 | §11, pp. 12–13 | For signed parameters reject bad signatures, future iat, expired exp, visit mismatch, inactive salesperson or unsigned IDs alone. | S | 2 | Approval pending | — | Not applicable to selected opaque design | Conditional alternative only. Opaque solution still tests tampering, expiry, binding and inactive staff. |
| QR-012 | §11, pp. 12–13 | Issue fresh token per check-in, with approval/configuration for cutoff such as India end-of-day or a shorter interval. | S | 2 | Verified | QR, ENV | E-QR | Configurable via `UDO_QR_EXPIRY_MODE` (`end_of_day_ist` default, `hours` + `UDO_QR_EXPIRY_HOURS`). |
| QR-013 | §11, pp. 12–13 | Reissuing QR for the same open visit revokes previous tokens. | M | 2 | Verified | QR | E-QR | Verified prior active tokens receive `revoked_at` (`reissued`) and fail resolution. |
| QR-014 | §11, pp. 12–13 | Render a large high-contrast code with a quiet zone. | M | 2 | Planned | — | Not run | — |
| QR-015 | §11, pp. 12–13 | Caption the QR with stand name and CAI Mahindra. | M | 2 | Planned | — | Not run | — |
| QR-016 | §11, pp. 12–13 | Test physical QR scanning in sunlight. | M | 2 | Planned | — | Not run | — |
| QR-017 | §11, pp. 12–13 | Issue a separate referral token type bound to referrer lead ID. | M | 4 | Planned | — | Not run | — |
| QR-018 | §11, pp. 12–13 | Give referral token a longer expiry than QR, using the same signature/hash protections. | M | 4 | Planned | — | Not run | Keep actual lifetimes configurable. |

## Referral eligibility, attribution and fraud

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| REF-001 | §12, p. 13 | The first valid referral creating a new lead wins. | M | 4 | Planned | — | Not run | — |
| REF-002 | §12, p. 13 | Reject later submissions for that number without overwriting attribution. | M | 4 | Planned | — | Not run | — |
| REF-003 | §12, p. 13 | Enforce one active lead per normalized WhatsApp number, including simultaneous submissions. | M | 2 | Verified | LD, PUB-QR | E-PUB | Verified transaction check + MySQL `leads.wa_number` unique constraint. |
| REF-004 | §12, p. 13 | Repeat QR intake for an existing number creates no second lead. | M | 2 | Verified | PUB-QR, LD | E-PUB | Verified 409 generic already-registered response and single lead row. |
| REF-005 | §12, p. 13 | Confirm whether a duplicate QR adds a visit note or only returns an already-registered message. | C | 2 | Approval pending | PUB-QR | E-PUB verifies already-registered-only default | Client decision pending if duplicate visit notes should be added later. |
| REF-006 | §12, p. 13 | Never silently replace original salesperson attribution. | M | 2 | Verified | PUB-QR, LD | E-PUB | Verified repeat scan by another salesperson retains original `salesperson_id`. |
| REF-007 | §12, p. 13 | Reject self-referral after normalization, regardless of number formatting. | M | 4 | Planned | — | Not run | — |
| REF-008 | §12, p. 13 | Reject referral if the number already represents a scheduled, completed, purchased or lost prior customer. | M | 4 | Planned | — | Not run | — |
| REF-009 | §12, p. 13 | Pay direct referrer only and keep multilevel commissions outside release scope. | M | 4 | Planned | — | Not run | — |
| REF-010 | §12, p. 13 | Provide configurable daily accepted-referral cap only if approved. | S | 4 | Approval pending | — | Not run | — |
| REF-011 | §12, p. 13 | If approved, flag unusually fast conversion clusters for a review hold. | S | 4 | Approval pending | — | Not run | — |
| REF-012 | §12, p. 13 | If approved, flag suspicious sequential numbers for review. | S | 4 | Approval pending | — | Not run | — |
| REF-013 | §12, p. 13 | If fraud heuristics are enabled, make them tunable and record a reason for any automatic rejection. | C | 4 | Approval pending | — | Not run | Approval explicitly required; review hold is the documented suggestion. |
| REF-014 | §12, p. 13 | Record rejection reason on the persistent Referral record, including rejects without a lead. | M | 4 | Planned | — | Not run | — |

## Bonus calculation and payout controls

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| PAY-001 | §13, pp. 13–14 | Read the test-drive and purchase bonus amounts from AppSettings in INR. | M | 4 | Planned | — | Not run | — |
| PAY-002 | §13, pp. 13–14 | An unset bonus amount still creates a pending row with null amount. | M | 4 | Planned | — | Not run | — |
| PAY-003 | §13, pp. 13–14 | Show a dashboard warning that an amount has not been configured. | M | 4 | Planned | — | Not run | Protect the payout path while amount is unset; client supplies actual value. |
| PAY-004 | §13, pp. 13–14 | Create pending test_drive bonus only after referred lead reaches confirmed completed. | M | 4 | Planned | — | Not run | — |
| PAY-005 | §13, pp. 13–14 | Skip attendance bonus if there is no direct referrer. | M | 4 | Planned | — | Not run | — |
| PAY-006 | §13, pp. 13–14 | Skip repeated attendance entitlement for the same referral and type. | M | 4 | Planned | — | Not run | — |
| PAY-007 | §13, pp. 13–14 | Create additional pending purchase bonus only after verified referred purchase. | M | 4 | Planned | — | Not run | — |
| PAY-008 | §13, pp. 13–14 | Booking without attendance creates no attendance bonus. | M | 4 | Planned | — | Not run | — |
| PAY-009 | §13, pp. 13–14 | Attendance alone creates no purchase bonus. | M | 4 | Planned | — | Not run | — |
| PAY-010 | §13, pp. 13–14 | Self-referral or duplicate creates neither a new lead nor a bonus. | M | 4 | Planned | — | Not run | — |
| PAY-011 | §13, pp. 13–14 | Use pending to approved to paid flow. | M | 4 | Planned | — | Not run | — |
| PAY-012 | §13, pp. 13–14 | An admin can move pending or approved bonus to on_hold with a reason. | M | 4 | Planned | — | Not run | — |
| PAY-013 | §13, pp. 13–14 | An admin can move pending or approved bonus to rejected with a reason. | M | 4 | Planned | — | Not run | — |
| PAY-014 | §13, pp. 13–14 | Make paid bonus immutable except for an audited compensating admin action. | M | 4 | Planned | — | Not run | — |
| PAY-015 | §13, pp. 13–14 | Notify eligible referrer when a pending bonus is created, given an approved template. | M | 4 | Planned | — | Not run | — |
| PAY-016 | §13, pp. 13–14 | Notify eligible referrer on payout status changes, given an approved template. | M | 4 | Planned | — | Not run | — |
| PAY-017 | §05.4 and §13, pp. 5 and 14 / MVP §5.2, p. 3 | Record payments manually in the approved MVP flow. | M | 4 | Planned | — | Not run | Payment method and reference policy pending; automatic integration not approved. |

## Notification triggers and channels

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| NOT-001 | §14, p. 14 | Send each driver journey communication via WhatsApp. | M | 3 | Partial | WA-FLOW, WA-GW | E-WA, E-CLOUD | Phase 3 journey exercises the Cloud gateway with simulated Meta responses. Staging delivery pending. |
| NOT-002 | §14, p. 14 | Send optional test-drive reminder only with client and template approval. | C | 3 | Approval pending | — | Not run | — |
| NOT-003 | §14, p. 14 | Notify referred person via approved WhatsApp template after required consent. | M | 4 | Planned | — | Not run | — |
| NOT-004 | §14, p. 14 | Notify eligible referrer via WhatsApp when referral is accepted. | M | 4 | Planned | — | Not run | — |
| NOT-005 | §14, p. 14 | Notify eligible referrer via WhatsApp when attendance is confirmed. | M | 4 | Planned | — | Not run | — |
| NOT-006 | §14, p. 14 | Notify eligible referrer via WhatsApp when purchase is verified. | M | 4 | Planned | — | Not run | — |
| NOT-007 | §14, p. 14 | Notify eligible referrer via WhatsApp when payout status changes. | M | 4 | Planned | — | Not run | — |
| NOT-008 | §14, p. 14 | Limit referrer notification to an eligible lead and do not add a referrer SMS channel. | M | 4 | Planned | — | Not run | — |
| NOT-009 | §14, p. 14 | Send salesperson in-app inbox alert on a new lead captured from their QR. | M | 5 | Verified | [Lead capture](../app/Services/LeadCaptureService.php), [notification service](../app/Services/OperationsNotifications.php) | MySQL QR-to-booking regression verifies QR alert attribution; [push tests](../tests/Feature/SalespersonPushTest.php) verify duplicate events create a single alert and push job. | — |
| NOT-010 | §14, p. 14 | Send salesperson in-app inbox alert when their lead books a test drive. | M | 5 | Verified | [Booking job](../app/Jobs/SendWhatsAppMessageJob.php), [notification service](../app/Services/OperationsNotifications.php) | MySQL regression verifies linked lead and drive after confirmation, correct recipient and unread/read transitions. | Live Meta confirmation is tracked separately. |
| NOT-011 | §14, p. 14 | Send salesperson push via FCM if later approved. | S | 5 | Partial | [Flutter registration](../mobile/lib/services/staff_push.dart), [send job](../app/Jobs/SendSalespersonPush.php), [HTTP v1 client](../app/Services/FcmPush.php) | [MySQL push test](../tests/Feature/SalespersonPushTest.php) with simulated FCM verifies recipient isolation, session revocation and no customer details in the push request. | Disabled by default. Approved Firebase project, migration, worker and physical device delivery verification are pending. |
| NOT-012 | §14, p. 14 | Show optional enabled showroom staff an own-showroom dashboard alert when a drive is booked. | C | 5 | Approval pending | — | Not run | — |
| NOT-013 | §14, p. 14 | Send same-day showroom reminder only if approved. | S | 5 | Approval pending | — | Not run | — |
| NOT-014 | §14, p. 14 | Allow showroom email or WhatsApp alerts only after client approval. | C | 5 | Approval pending | — | Not run | — |
| NOT-015 | §14, p. 14 | Show admin dashboard alerts for bonuses awaiting approval. | M | 5 | Planned | — | Not run | — |
| NOT-016 | §14, p. 14 | Show admin dashboard alerts when a bonus enters hold. | M | 5 | Planned | — | Not run | — |
| NOT-017 | §14, p. 14 | Show a fraud flag alert if client enables fraud review. | C | 5 | Approval pending | — | Not run | — |
| NOT-018 | §14, p. 14 | Offer admin email alerts only if approved. | S | 5 | Approval pending | — | Not run | — |

## Security, consent, data rights, logging and scale

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| SEC-001 | §15, pp. 14–15 | Serve production/public hosts over HTTPS end to end. | M | 6 | Partial | FL, ENV, STORAGE | E-SRC; Android restricts HTTP to debug local hosts | Prove HTTPS, mobile TLS and reverse-proxy behavior on deployment. |
| SEC-002 | §15, pp. 14–15 | Set HSTS on public hosts. | M | 6 | Planned | — | Not run | Check the actual edge response. |
| SEC-003 | §15, pp. 14–15 | Ensure the public QR form has no mixed content. | M | 2 | Planned | — | Not run | Use controlled HTTPS for Phase 2 and recheck production in Phase 6. |
| SEC-004 | §15, pp. 14–15 | Encrypt personal data at rest with platform disk/database encryption. | M | 6 | Planned | — | Not run | Confirm hosting, backups and encryption verification; application key does not demonstrate disk encryption. |
| SEC-005 | §15, pp. 14–15 | Restrict catalog storage and disallow public listing. | M | 3 | Verified | WA-MOD, STORAGE | E-CAT | Private `local` disk + `/storage/...` returns 403. |
| SEC-006 | §15, pp. 14–15 | Keep Phase 1 secrets in environment, outside client source and tracked files. | M | 1 | Verified | ENV, FL | E-SRC, E-IGNORE | Repeat scans after later provider integrations and for release artifacts. |
| SEC-007 | §15, pp. 14–15 | Store Meta credentials in protected runtime config, never client or source. | M | 3 | Verified | ENV, WA-SET | E-SRC, E-WA | `UDO_WHATSAPP_APP_SECRET` / `UDO_WHATSAPP_VERIFY_TOKEN` kept in runtime env only. |
| SEC-008 | §15, pp. 14–15 | Keep QR/referral signing secrets server-side if the chosen design uses HMAC. | M | 2 | Verified | QR, SUP, ENV | E-QR, E-PUB | Opaque SHA-256 QR tokens store no secret; `UDO_HASH_KEY` stays server-side in env. |
| SEC-009 | §15, pp. 14–15 | Keep OTP provider keys server-side if OTP is approved. | C | 1 | Approval pending | — | Not run | Authentication/provider decision. |
| SEC-010 | §15, pp. 14–15 | Rate-limit OTP request and verification and lock repeated OTP requests to one mobile number. | C | 1 | Approval pending | AUTH | E-AUTH verifies local password throttles only | Production OTP approval and implementation. |
| SEC-011 | §15, pp. 14–15 | Rate-limit QR public form posts. | M | 2 | Verified | PUB-QR, APP-HTTP | E-PUB | Verified per-IP (30/min) and per-token-hash (20/min) `429` limits. |
| SEC-012 | §15, pp. 14–15 | Rate-limit referral public form posts. | M | 4 | Planned | — | Not run | — |
| SEC-013 | §15, pp. 14–15 | Rate-limit webhook handling without losing authorized provider retries. | M | 3 | Verified | WA-FLOW, APP-HTTP | E-SRC, E-WA | `whatsapp-webhook` limiter (`120/min` per IP) applied on `POST /api/v1/webhooks/whatsapp`. |
| SEC-014 | §15, pp. 14–15 | Enforce API token expiration. | M | 1 | Verified | AUTH, API | E-AUTH; expired bearer rejected | Production sign-in separately blocked. |
| SEC-015 | §15, pp. 14–15 | Expire staff browser sessions. | M | 1 | Verified | AUTH, ENV | E-PROBE; stale database session redirects to sign-in | Production session configuration remains subject to release testing. |
| SEC-016 | §15, pp. 14–15 | Enforce role checks on server. | M | 1 | Verified | ACCESS, WEB, API | E-ROLE; Phase 1 paths | Future roles/record levels must be exercised. |
| SEC-017 | §15, pp. 14–15 | Audit privileged Phase 1 mutations. | M | 1 | Verified | AUD, U, SH, ST | E-MASTER verifies user/showroom/stand/threshold create & update plus `ip` | — |
| SEC-018 | §15, pp. 14–15 | Audit privileged lead transitions, consent withdrawal, attendance and purchase. | M | 3 | Verified | AUD, LD, TD, PUR, WA-FLOW | E-WA, E-TD, E-PUR | Verified `lead.status`, `consent.withdrawn`, `attendance`, and `lead.purchased` audits. |
| SEC-019 | §15, pp. 14–15 | Audit authorized payout actions and corrections. | M | 4 | Planned | — | Not run | — |
| SEC-020 | §15, pp. 14–15 | Exclude raw OTP from logs if OTP is approved. | C | 1 | Approval pending | — | Not run | Provider/error path and diagnostic checks. |
| SEC-021 | §15, pp. 14–15 | Exclude complete access tokens from all logs. | M | 1 | Verified | AUTH, ENV, LOG | E-AUTH verifies `RedactSensitiveLogProcessor` scrubs bearer/Sanctum tokens and passwords | Production reverse-proxy log rules remain Phase 6 verification. |
| SEC-022 | §15, pp. 14–15 | Prefer masked/hashed mobile numbers in operating logs. | S | 1 | Verified | AUTH, U, LOG | E-AUTH verifies masked mobiles in logs; E-MASTER confirms audit omission; rate limiter hashes normalized key | — |
| SEC-023 | §15, pp. 14–15 | Collect only name and WhatsApp number at QR capture, with required purpose/consent metadata. | M | 2 | Verified | PUB-QR, LD, CON | E-PUB | Verified only `name`, `wa_number`, `consent`, and `submission_key` are collected. |
| SEC-024 | §15, pp. 14–15 | Collect no government identity document in QR form. | M | 2 | Verified | PUB-QR | E-PUB | Verified form renders no government ID inputs. |
| SEC-025 | §15, pp. 14–15 | Collect attendance and purchase facts later with authorized access. | M | 3 | Verified | TD, PUR | E-TD, E-PUR | Verified role-gated post-capture attendance and purchase endpoints. |
| SEC-026 | §15, pp. 14–15 | Show the responsible data collector before first WhatsApp message. | M | 2 | Partial | PUB-QR, CON | E-PUB | Displays `consent_texts.controller_name`; production wording awaits `DEC-022`. |
| SEC-027 | §15, pp. 14–15 | Show catalog, test drive and referral purposes before first message. | M | 2 | Partial | PUB-QR, CON | E-PUB | Displays `consent_texts.purpose`; production wording awaits `DEC-022`. |
| SEC-028 | §15, pp. 14–15 | Show how to withdraw consent before the first message. | M | 2 | Partial | PUB-QR, CON | E-PUB | Displays `consent_texts.body`; live STOP wording and Phase 3 handling await `DEC-022` & Phase 3. |
| SEC-029 | §15, pp. 14–15 | Store consent text version, granted timestamp and channel. | M | 2 | Verified | CON | E-PUB | Verified `text_version`, `granted_at` (UTC), `channel` (`qr_form`), and immutability. |
| SEC-030 | §15, pp. 14–15 | Store withdrawal timestamp and reason. | M | 3 | Verified | CON, WA-FLOW | E-WA | Verified `withdrawn_at` & `withdraw_reason` persistence. |
| SEC-031 | §15, pp. 14–15 | Do not use phone numbers for unrelated campaigns without fresh consent. | M | 3 | Verified | WA-FLOW | E-WA | Only mapped UDO journey templates sent after verified consent. |
| SEC-032 | §15, pp. 14–15 | Honor STOP promptly and block later promotional sends. | M | 3 | Verified | WA-FLOW, SUP | E-WA | Verified immediate suppression + job runtime check blocks queued & future sends. |
| SEC-033 | §15, pp. 14–15 | Keep number suppression effective even after a fresh referral for the same number. | M | 4 | Planned | — | Not run | — |
| SEC-034 | §15, pp. 14–15 | Honor correction requests promptly with an authorized, audited workflow. | M | 5 | Planned | — | Not run | — |
| SEC-035 | §15, pp. 14–15 | Honor deletion requests promptly with an authorized, audited workflow. | M | 5 | Planned | — | Not run | Resolve history needed for reward reporting and legal retention; see DEC. |
| SEC-036 | §15, pp. 14–15 | Agree retention period with client; after period archive/delete data no longer needed for payouts or law. | C | 5 | Approval pending | — | Not run | Optional configurable period; mandatory delete/correction and history obligations are tracked separately. |
| SEC-037 | §15, pp. 14–15 | Retain non-identifying aggregate statistics where needed after deletion or archival. | S | 5 | Approval pending | — | Not run | — |
| SEC-038 | §15, pp. 14–15 | Use structured operational logs. | M | 1 | Verified | LOG | E-AUTH verifies JSON-formatted logs with redaction via `StructuredLogTap` | — |
| SEC-039 | §15, pp. 14–15 | Correlate requests using a request identifier. | M | 1 | Verified | LOG, APP-HTTP | E-AUTH verifies `X-Request-Id` echo/generation and `Context` propagation into JSON logs | Carry identifiers through Phase 3 jobs and webhook calls. |
| SEC-040 | §15, pp. 14–15 | Maintain a redacted MessageLog table with delivery events. | M | 3 | Verified | WA-FLOW | E-WA | Verified `message_logs` with `payload_redacted` & delivery status progression. |
| SEC-041 | §15, pp. 14–15 | Maintain AuditLog table with audit evidence for foundation records. | M | 1 | Verified | AUD, MIG | E-MASTER, E-DB | IP and all Phase 1 master mutations verified. |
| SEC-042 | §15, pp. 14–15 | Target provider acceptance of first thank-you within one minute under normal conditions. | S | 3 | Approval pending | — | Not run | Optional benchmark; measure separately from acceptance and delivery status. |
| SEC-043 | §15, pp. 14–15 | Design public and QR screens for modest Android devices with patchy networks. | S | 2 | Partial | PUB-QR, UI-WEB | E-PUB, E-SRC | Lightweight plain Blade/CSS/vanilla JS form with zero third-party bundles; Flutter & field network tests pending. |
| SEC-044 | §15, pp. 14–15 | Ensure QR UI can render without waiting for map tiles. | M | 2 | Verified | PUB-QR, UI-WEB | E-PUB | Zero map dependencies on public QR pages or QR API. |
| SEC-045 | §15, pp. 14–15 | Support a launch city with hundreds of stands under realistic traffic. | M | 6 | Planned | — | Not run | Capacity verification and agreed staging inputs. |
| SEC-046 | §15, pp. 14–15 | Avoid hard-coding the city or preventing later territory expansion. | M | 6 | Unverified | ST, SEED | E-SRC; no city seed; singleton thresholds are allowed | Review data isolation and extension once all modules exist. |
| SEC-047 | §15, pp. 14–15 | Make webhook handlers safe under concurrent workers and retries. | M | 3 | Verified | WA-FLOW | E-WA | Verified `UNIQUE(direction, provider_id)` + `lockForUpdate` transactions. |
| SEC-048 | §15, pp. 14–15 | Make outbound sending safe under concurrent workers and retries. | M | 3 | Verified | WA-FLOW | E-WA | Verified `lockForUpdate` + runtime re-checks + transient-only backoff retry. |
| SEC-049 | §15, pp. 14–15 | Deduplicate each outbound template by lead ID, template and transition ID. | M | 3 | Verified | WA-FLOW | E-WA | Verified `UNIQUE(lead_id, template_name, transition_key)` prevents double-sends. |

## Technology selections and approved substitutes

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| TEC-001 | §16, pp. 15–16 | NestJS/TypeScript or Python/FastAPI as original backend suggestions. | S | 1 | Superseded | BE | Stack decision recorded | PHP/Laravel approved. |
| TEC-002 | §16, pp. 15–16 | PostgreSQL as original database suggestion. | S | 1 | Superseded | DB | Stack decision recorded | MySQL approved. |
| TEC-003 | §16, pp. 15–16 | Redis with BullMQ or Celery as original cache/queue suggestions. | S | 1 | Superseded | ENV, MIG | Stack decision recorded | Laravel database queue selected in approved roadmap. |
| TEC-004 | §16, pp. 15–16 | S3-compatible storage as suggested substrate. | S | 3 | Approval pending | — | Not run | Choose hosting-compatible private storage; no provider preselected. |
| TEC-005 | §16, pp. 15–16 | Keep object storage private with authorized short-lived staff download and Meta-compliant media transfer. | M | 3 | Partial | WA-MOD, WA-GW | E-CAT, E-CLOUD | Private-disk HTTP isolation and Meta upload request covered locally. Staging media delivery and staff download evidence remain pending. |
| TEC-006 | §16, pp. 15–16 | React/Next.js as original web/dashboard/public-form suggestions. | S | 1 | Superseded | BE, WEB | Stack decision recorded | PHP/Laravel Blade approved. |
| TEC-007 | §16, pp. 15–16 | Public forms are mobile-fast and usable without login. | M | 2 | Verified | PUB-QR, UI-WEB | E-PUB | Guest route without staff auth; single-column CSS layout. |
| TEC-008 | §16, pp. 15–16 | Use Flutter/Dart for Android-first staff app; React Native was the original alternative. | M | 1 | Verified | FL | E-FL | Physical-device end-to-end verification remains open. |
| TEC-009 | §16, pp. 15–16 | Prioritize reliable QR experience over a heavy offline map. | S | 2 | Approval pending | — | Not run | — |
| TEC-010 | §16, pp. 15–16 | Use an Indian SMS OTP provider only if approved. JWT is a suggestion; expiring Laravel sessions/tokens underpin local auth. | C | 1 | Approval pending | — | Not run | Decide production staff credentials/method. |
| TEC-011 | §16, pp. 15–16 | Use official Meta Cloud API with template mapping in settings instead of fixed compiled names. | M | 3 | Verified | WA-SET, WA-GW | E-WA | `TemplateRegistry` + `app_settings.template_map` + `WhatsAppGateway` contract verified. |
| TEC-012 | §16, pp. 15–16 | Optional FCM push subject to later approval. | S | 5 | Partial | [Firebase setup](../README.md#salesperson-notifications), NOT-011 | Verified simulated FCM HTTP v1 delivery with server-side credentials configuration and Android permission gating in code. | Approved Firebase setup and live delivery pending. |
| TEC-013 | §16, pp. 15–16 | Choose hosting region based on the client's residency preference. | C | 6 | Approval pending | — | Not run | No assumed region or vendor. |

## Open client decisions and source reconciliation

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| DEC-001 | §17, p. 16 | Keep unconfirmed rules configurable and proceed only with authorized phase work. | M | 1 | Verified | DOC, ENV, ST | E-DOC, E-STD; local-only auth, blank threshold settings, and `UDO_WARM_CATEGORY_ENABLED=false` | Phase 2 remains unstarted awaiting approval. |
| DEC-002 | §17, p. 16 | Confirm production staff sign-in method, account provisioning and any OTP provider. | C | 1 | Blocked | AUTH, ENV | E-AUTH; production returns 503 and rejects existing local tokens | Client selection and scope approval before enabling production access. |
| DEC-003 | §17, p. 16 | Obtain the two bonus amounts. | C | 4 | Approval pending | — | Not run | Rows remain pending with null amounts until supplied. |
| DEC-004 | §17, p. 16 | Confirm payment method. | C | 4 | Approval pending | — | Not run | — |
| DEC-005 | §17, p. 16 | Confirm authorized bonus approver. | C | 4 | Approval pending | — | Not run | — |
| DEC-006 | §17, p. 16 | Confirm payment-reference requirements. | C | 4 | Approval pending | — | Not run | Section 05.4 and proposed API allow when available; §18 expects a reference on paid. Resolve before Phase 4 acceptance. |
| DEC-007 | §17, p. 16 | Obtain the launch showroom list. | C | 3 | Approval pending | — | Not run | — |
| DEC-008 | §17, p. 16 | Confirm showroom hours and applicable exceptions. | C | 3 | Approval pending | — | Not run | — |
| DEC-009 | §17, p. 16 | Confirm how slots and showroom assignment are chosen. | C | 3 | Approval pending | — | Not run | — |
| DEC-010 | §17, p. 16 | Confirm whether missed slots are automatically classified or require a staff-recorded no-show. | C | 3 | Approval pending | — | Not run | §05.4 calls out staff actions; §06 describes elapsed slot/no confirmation. |
| DEC-011 | §17, p. 16 | Confirm rescheduling eligibility and rules. | C | 3 | Approval pending | — | Not run | — |
| DEC-012 | §17, p. 16 | Confirm roles that can verify attendance and no-show. | C | 3 | Approval pending | — | Not run | — |
| DEC-013 | §17, p. 16 | Confirm roles that can mark purchase. | C | 3 | Approval pending | — | Not run | — |
| DEC-014 | §17, p. 16 | Confirm how purchase is verified and what evidence a manual action requires. | C | 3 | Approval pending | — | Not run | Do not assume integration or manual tick is sufficient. |
| DEC-015 | §17, p. 16 | Resolve whether a verified purchase can be recorded without completed attendance. | C | 3 | Approval pending | — | Not run | §06 permits purchased from completed; §§05.4/13 define a separate verified purchase trigger. |
| DEC-016 | §17, p. 16 | Confirm one launch language and later language pack scope. | C | 3 | Approval pending | — | Not run | — |
| DEC-017 | §17, p. 16 | Obtain approved catalog version, media and optional client-supplied price. | C | 3 | Approval pending | — | Not run | No public-article price. |
| DEC-018 | §17, p. 16 | Keep CRM/dealer integration outside MVP unless explicitly commissioned and approved. | C | 3 | Approval pending | — | Not run | — |
| DEC-019 | §17, p. 16 | Confirm the initial stand service area and approved stand seed data. | C | 2 | Approval pending | SEED | E-DB; no client rows seeded | Use no hard-coded city. |
| DEC-020 | §17, p. 16 | Confirm hot/weak thresholds and optional warm eligibility. | C | 1 | Approval pending | ST | E-DB; values unset | Production values and separate warm flag remain pending. |
| DEC-021 | §17, p. 16 | Confirm the legal owner of the WhatsApp Business account and Meta onboarding contacts. | C | 3 | Approval pending | — | Not run | — |
| DEC-022 | §17, p. 16 | Confirm controller/data ownership and consent wording before live capture. | C | 2 | Approval pending | CON, PUB-QR | E-PUB verifies mechanism with synthetic text | No wording seeded; live wording loaded via `udo:consent-text:create` once approved. |
| DEC-023 | §17, p. 16 | Confirm how each referred recipient independently opts in and supplies any required name. | C | 4 | Approval pending | — | Not run | Sections 05.3/07.2 accept number-only at referral; §09 has lead name; never invent a name or treat referrer submit as consent. |
| DEC-024 | §17, p. 16 | Resolve STOP for already-purchased leads and administrative reopening without restoring consent. | C | 3 | Approval pending | — | Not run | Suppress immediately in all states; reconcile §06 terminal purchase with §18 STOP at any point and preserve audit. |
| DEC-025 | §17, p. 16 | Confirm if the referral link appears after a Yes booking and feature-flag if approved. | C | 4 | Approval pending | — | Not run | — |
| DEC-026 | §17, p. 16 | Confirm required lead filters from the referenced client proposal, staff number masking, data retention and rights handling. | C | 5 | Approval pending | — | Not run | Referenced proposal unavailable; retain source fields and existing requirements. |
| DEC-027 | §17, p. 16 | Confirm hosting, public hostname, data residency, release owners and approved account access. | C | 6 | Approval pending | — | Not run | — |
| DEC-028 | §17, p. 16 | Confirm maps, GPS, observed counts and optional stand metadata. | C | 2 | Approval pending | — | Not run | No collection of optional data without approval. |
| DEC-029 | §17, p. 16 | Confirm cap and fraud workflow, including review authority. | C | 4 | Approval pending | — | Not run | — |
| DEC-030 | §17, p. 16 | Confirm push, email reminders and any additional channels. | C | 5 | Approval pending | — | Not run | — |
| DEC-031 | §17, p. 16 | Freeze list query name and existing-QR read contract. | C | 2 | Verified | API, ST, QR, OPENAPI | E-STD, E-QR | Frozen `query` (with `search` alias) and metadata-only `GET /api/v1/visits/{id}/qr` (no `qr_url`) in `docs/api/openapi.yaml`. |
| DEC-032 | §17, p. 16 | Confirm a Meta-supported format for the initial interactive vehicle choice. | C | 3 | Approval pending | — | Not run | Validate approved template then supported list or one UDO quick reply, retaining same flow and draft-copy approval. |
| DEC-033 | §17, p. 16 | Confirm payout status recovery from hold/reject and what counts as a lost prior customer. | C | 4 | Approval pending | — | Not run | Keep original valid transitions and generic public errors while awaiting clarification. |

## Original acceptance criteria and phase gates

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| ACC-001 | §18, pp. 17–18 | Demonstrate applicable module behavior in a test environment including failure cases. | M | 1 | Partial | TEST, FL | E-AUTH, E-MASTER, E-STD, E-ROLE, E-BLADE, E-FL | `17` PHPUnit tests (`230` assertions) and `5` Flutter widget tests passed before final 1-line CSS alignment edit; live Android profile/sign-out & post-CSS rerun remain pending. |
| ACC-002 | §18, pp. 17–18 | Test decision-dependent outcomes against approved configuration. | M | 6 | Planned | — | Not run | Collect decisions and UAT evidence. |
| ACC-003 | §18, pp. 17–18 | Admin can create stand with name, locality and auto count. | M | 1 | Verified | ST, ST-FORM | E-STD, E-BLADE | — |
| ACC-004 | §18, pp. 17–18 | Category follows configured thresholds on a created stand. | M | 1 | Verified | ST, ST-FORM | E-STD, E-BLADE | — |
| ACC-005 | §18, pp. 17–18 | Salesperson can open a stand and create a visit. | M | 2 | Partial | ST, VIS, API | E-STD, E-VIS | Backend stand read and visit start verified; Flutter UI pending mobile dev. |
| ACC-006 | §18, pp. 17–18 | Visit is in the history and attributed to the creating salesperson. | M | 2 | Verified | VIS, API | E-VIS | Verified `GET /api/v1/visits` attribution & scoping. |
| ACC-007 | §18, pp. 17–18 | Changing thresholds recategorizes stands without code changes. | M | 1 | Verified | ST | E-STD; warm/hot/weak cases | — |
| ACC-008 | §18, pp. 17–18 | QR URL binds salesperson, stand and enabled visit. | M | 2 | Verified | QR | E-QR | Verified issuance binding and invariant checks. |
| ACC-009 | §18, pp. 17–18 | Lead created from QR stores the same attribution. | M | 2 | Verified | LD, PUB-QR | E-PUB | Verified lead stores `salesperson_id`, `stand_id`, `visit_id`, and `qr_code_id`. |
| ACC-010 | §18, pp. 17–18 | Expired QR cannot create a lead. | M | 2 | Verified | QR, PUB-QR | E-QR, E-PUB | Verified HTTP 410 on GET & POST for expired QR. |
| ACC-011 | §18, pp. 17–18 | Revoked QR cannot create a lead. | M | 2 | Verified | QR, PUB-QR | E-QR, E-PUB | Verified HTTP 410 on GET & POST for revoked/reissued/visit-ended QR. |
| ACC-012 | §18, pp. 17–18 | Tampered QR cannot create a lead. | M | 2 | Verified | QR, PUB-QR | E-QR, E-PUB | Verified HTTP 410 on GET & POST for tampered token. |
| ACC-013 | §18, pp. 17–18 | QR form requires name. | M | 2 | Verified | PUB-QR | E-PUB | Validated `required|string|max:150` on `PublicQrLeadRequest`. |
| ACC-014 | §18, pp. 17–18 | QR form requires a valid Indian mobile. | M | 2 | Verified | PUB-QR, LD | E-PUB | Verified invalid formats rejected & valid 10-digit/+91 normalized. |
| ACC-015 | §18, pp. 17–18 | QR form requires consent tick when enabled. | C | 2 | Partial | PUB-QR, CON | E-PUB | Verified unchecked consent fails validation; live wording awaits `DEC-022`. |
| ACC-016 | §18, pp. 17–18 | QR form does not ask for government ID. | M | 2 | Verified | PUB-QR | E-PUB | Verified public form excludes government ID inputs. |
| ACC-017 | §18, pp. 17–18 | Submitting the same number again creates no second active lead. | M | 2 | Verified | PUB-QR, LD | E-PUB | Verified duplicate & concurrent checks keep single lead and return 409. |
| ACC-018 | §18, pp. 17–18 | Successful capture results in thank-you/vehicle-selection template and whatsapp_sent after provider acceptance. | M | 3 | Partial | WA-FLOW, WA-GW | E-WA, E-CLOUD | QR lead status and first-message receipt verified through the Cloud gateway with simulated Meta responses. Live acceptance pending. |
| ACC-019 | §18, pp. 17–18 | Selecting UDO delivers only approved catalog and then the Yes/No question. | M | 3 | Verified | WA-FLOW, WA-MOD | E-WA, E-CAT | Verified model selection -> approved catalog -> Yes/No question sequence. |
| ACC-020 | §18, pp. 17–18 | Yes creates a test-drive record. | M | 3 | Verified | WA-FLOW, TD | E-WA, E-TD | Verified single active `TestDrive` created on Yes reply. |
| ACC-021 | §18, pp. 17–18 | Yes confirmation includes date, time and showroom once available. | M | 3 | Verified | TD, WA-FLOW | E-TD, E-WA | Verified `date`, `time_slot`, `showroom_name`, `showroom_address` placeholders sent. |
| ACC-022 | §18, pp. 17–18 | No sets test_drive_declined and sends unique referral link only usable for that lead. | M | 4 | Planned | — | Not run | Phase 3 sets `test_drive_declined` and sends a thank-you. Phase 4 supplies and verifies the unique referral link. |
| ACC-023 | §18, pp. 17–18 | STOP sets lost under agreed transition, records consent withdrawal and prevents promotional templates. | M | 3 | Verified | WA-FLOW, SUP | E-WA | Verified STOP in mid & `purchased` states, withdrawal + suppression + block. |
| ACC-024 | §18, pp. 17–18 | No WhatsApp message before applicable consent is stored. | M | 3 | Verified | WA-FLOW | E-WA | Verified pre-queue & runtime consent/suppression gates block sends. |
| ACC-025 | §18, pp. 17–18 | Valid referred number becomes a new lead. | M | 4 | Planned | — | Not run | — |
| ACC-026 | §18, pp. 17–18 | Referred person is notified with referrer name and UDO and enters the same journey. | M | 4 | Planned | — | Not run | — |
| ACC-027 | §18, pp. 17–18 | Reject self or already-registered referrals without duplicate or changed attribution. | M | 4 | Planned | — | Not run | — |
| ACC-028 | §18, pp. 17–18 | Retain the first successful referrer on repeat submission by another referrer. | M | 4 | Planned | — | Not run | — |
| ACC-029 | §18, pp. 17–18 | Only authorized roles mark attendance, no-show or purchase and each action is audited. | M | 3 | Verified | TD, PUR, AUD | E-TD, E-PUR | Verified admin + own-showroom `showroom_staff`, salesperson 403, and audit rows. |
| ACC-030 | §18, pp. 17–18 | Test-drive bonus is generated only after a referred lead is marked attended and only once. | M | 4 | Planned | — | Not run | — |
| ACC-031 | §18, pp. 17–18 | Purchase bonus is generated only after referred lead is marked purchased and is additional to attendance bonus. | M | 4 | Planned | — | Not run | — |
| ACC-032 | §18, pp. 17–18 | A booking without attendance generates no bonus. | M | 4 | Planned | — | Not run | — |
| ACC-033 | §18, pp. 17–18 | Bonus amounts come from settings and can be null pending client input. | M | 4 | Planned | — | Not run | — |
| ACC-034 | §18, pp. 17–18 | Admin can transition authorized bonuses through pending, approved, paid, on hold and rejected. | M | 4 | Planned | — | Not run | — |
| ACC-035 | §18, pp. 17–18 | Require a reason for holding or rejecting. | M | 4 | Planned | — | Not run | — |
| ACC-036 | §18, pp. 17–18 | Capture payment reference on paid per §18 requirement. | M | 4 | Planned | — | Not run | Resolve tension with §05.4 and the suggested API before closing acceptance. |
| ACC-037 | §18, pp. 17–18 | A salesperson cannot read another salesperson's leads via API. | M | 2 | Verified | LD, API | E-VIS | Verified `404` on other salesperson's lead & scoped list. |
| ACC-038 | §18, pp. 17–18 | Admin can filter leads. | M | 5 | Planned | — | Not run | — |
| ACC-039 | §18, pp. 17–18 | Funnel counts match underlying records. | M | 5 | Planned | — | Not run | — |
| ACC-040 | §18, pp. 17–18 | Admin can upload or approve a catalog. | M | 3 | Verified | WA-MOD | E-CAT | Verified admin upload & approval toggle. |
| ACC-041 | §18, pp. 17–18 | Unapproved assets are never sent through WhatsApp. | M | 3 | Verified | WA-MOD, WA-FLOW | E-CAT, E-WA | Verified unapproved assets blocked pre-queue & at runtime. |
| ACC-042 | §18, pp. 17–18 | Enabled showroom staff see only their own showroom's test drives. | C | 3 | Verified | TD, ACCESS | E-TD | Verified own-showroom list/actions and 404/403 on cross-showroom targets. |
| ACC-043 | §18, pp. 17–18 | Public forms use HTTPS. | M | 6 | Planned | — | Not run | — |
| ACC-044 | §18, pp. 17–18 | No secrets appear in client-side source or release build. | M | 6 | Planned | ENV, FL | E-IGNORE checks current repo paths only | Scan released APK and configs once integrations exist. |
| ACC-045 | §18, pp. 17–18 | Webhook signature verification rejects forged payload. | M | 3 | Verified | WA-FLOW | E-WA | Verified forged `X-Hub-Signature-256` rejected with 403. |
| ACC-046 | §18, pp. 17–18 | Audit entries exist for consent withdrawal. | M | 3 | Verified | WA-FLOW, AUD | E-WA | Verified `consent.withdrawn` & `lead.consent_withdrawn` audits. |
| ACC-047 | §18, pp. 17–18 | Audit entries exist for attendance. | M | 3 | Verified | TD, AUD | E-TD | Verified `attendance` audit entries. |
| ACC-048 | §18, pp. 17–18 | Audit entries exist for verified purchase. | M | 3 | Verified | PUR, AUD | E-PUR | Verified `lead.purchased` audit entries. |
| ACC-049 | §18, pp. 17–18 | Audit entries exist for payout decisions. | M | 4 | Planned | — | Not run | — |
| ACC-050 | §18, pp. 17–18 | Audit entries exist for staff role changes. | M | 1 | Verified | AUD, U | E-MASTER; previous and new roles asserted | — |

## Approved MVP and roadmap release gates

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| REL-001 | MVP §§7–9, p. 4 / approved roadmap | Keep Git root and development/testing environments standalone. | M | 1 | Verified | DOC, DB, ENV | E-DB, E-IGNORE | Standalone remote pending; no existing CRM changes. |
| REL-002 | MVP §§7–9, p. 4 / approved roadmap | Build Android project and verify development dependencies. | M | 1 | Verified | FL, BE | E-FL, E-DB | — |
| REL-003 | MVP §§7–9, p. 4 / approved roadmap | Start Meta onboarding and template review early. | M | 1 | Blocked | — | No onboarding evidence in repo | Account owner, WABA, sending number and template review are Phase 3 prerequisites; seek approval before external action. |
| REL-004 | MVP §§7–9, p. 4 / approved roadmap | Exercise provider integration, failures, retry safety and real template use in staging. | M | 3 | Planned | — | Not run | Meta test account and approved template IDs. |
| REL-005 | MVP §§7–9, p. 4 / approved roadmap | Reconcile payout records and audit trail. | M | 4 | Planned | — | Not run | Use fixture transactions and UAT with approved rules. |
| REL-006 | MVP §§7–9, p. 4 / approved roadmap | Reconcile reports and notifications to source records. | M | 5 | Planned | — | Not run | End-to-end QA across roles. |
| REL-007 | MVP §§7–9, p. 4 / approved roadmap | Verify Android devices, mobile browsers, MySQL and staging WhatsApp together. | M | 6 | Planned | — | Not run | Debug and mocked widgets alone do not close this. |
| REL-008 | MVP §§7–9, p. 4 / approved roadmap | Deploy and test queue worker, scheduler and backups including restore. | M | 6 | Planned | — | Not run | Approvals and staging environment. |
| REL-009 | MVP §§7–9, p. 4 / approved roadmap | Conduct UAT and obtain sign-off before deployment. | M | 6 | Planned | — | Not run | Authorized stakeholder and approved configurations. |
| REL-010 | MVP §§7–9, p. 4 / approved roadmap | Deliver Android release and Laravel deployment with operational handover after UAT. | M | 6 | Planned | — | Not run | Signing material, hosting owner and final release approval. |
| REL-011 | User audit instruction / §18, pp. 17–18 | Perform final requirement-by-requirement coverage review, with 100% mandatory and approved rows implemented and verified. | M | 6 | Planned | — | Not run | Zero unresolved mandatory rows at release. |

## Phase 1 UI review

The UI review extended the original baseline with the user's permanent UI/UX requirements. Existing source-audit findings retain their prior disposition. [Design reference and screenshot index](UI_DESIGN_GUIDELINES.md).

| Evidence | Verification and result |
| --- | --- |
| E-UI-WEB | Chrome CDP desktop (1366px) and 390px phone viewports exercised sign-in, validation, 10-digit normalization login, dashboard IST time, stands (`query`), stand edit (`lat`/`lng`), thresholds (`warm` disabled notice & IST time), showrooms (`lat`/`lng`/`hours_json`), and users. `13` web screenshots captured prior to the 1-line `.field { align-content: start; }` CSS edit. `17` Laravel tests (`230` assertions) and Pint passed prior to that CSS edit; final post-CSS re-run was blocked by `BypassSandbox` cancellation. |
| E-UI-ANDROID | `dart format`, `flutter analyze --no-pub`, and `5` widget tests (including `normalizeStaffMobile`) passed, and debug APK (`http://10.0.2.2:8010`) built. On `emulator-5554`, live invalid-credential UI error (`Check the mobile number and password.`) was verified via `uiautomator dump` against the testing API; live profile/sign-out execution and valid Android `screencap` PNGs remain pending due to headless black frames and `BypassSandbox` cancellations. |
| E-UI-VISUAL | `13` updated web captures inspected visually using synthetic records (`docs/ui-review/phase-1/web-*.png`). Existing Android PNGs in `docs/ui-review/phase-1/android-*.png` are black/mangled from headless emulator `screencap`/redirection and require re-capture. Approved dealership screenshot/artwork, formal screen-reader review, and physical Android device testing remain pending. |

| ID | Original source | Requirement | Class | Phase | Status | Implementation paths (refs above) | Verification and result | Pending dependencies / decisions |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| UI-001 | Phase 1 UI/UX brief | Use the supplied CAI Mahindra website screenshot as the primary visual reference when available. | C | 1 | Blocked | UI-DOC | Attachment unavailable during this review; approved direction taken from the brief and official public site | Review against the supplied image once available. |
| UI-002 | Phase 1 UI/UX brief | Use approved CAI Mahindra guidelines, artwork, logos, launch assets, and product images where supplied. | C | 1 | Approval pending | UI-DOC | Public CAI and Mahindra references reviewed; project name rendered as text | Await approved dealership/UDO artwork and launcher asset. |
| UI-003 | Phase 1 UI/UX brief | Use a consistent automotive palette of red accents, white/light-grey surfaces and charcoal text. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-WEB, E-UI-ANDROID | — |
| UI-004 | Phase 1 UI/UX brief | Use a modern type hierarchy, consistent spacing, clean layouts, meaningful icons and purpose-built presentation. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-VISUAL | — |
| UI-005 | Phase 1 UI/UX brief | Use patterns consistent with Anhet's existing frontend architecture and avoid additional unnecessary frontend dependencies. | M | 1 | Verified | UI-WEB, UI-FL | E-SRC, E-UI-WEB; Blade and Flutter facilities only | — |
| UI-006 | Phase 1 UI/UX brief | Centralize web and Flutter colours, typography and spacing. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-VISUAL | — |
| UI-007 | Phase 1 UI/UX brief | Provide reusable buttons, cards, inputs, tables and status indicators. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-WEB and Flutter component theme inspection | — |
| UI-008 | Phase 1 UI/UX brief | Provide reusable dialog styling with accessible labelling and dismissal. | M | 1 | Partial | UI-WEB, UI-FL | Native Blade dialog and Flutter dialog theme present | Verify keyboard focus and closure when a feature needs a dialog. |
| UI-009 | Phase 1 UI/UX brief | Apply the design system to current Laravel admin pages, including management lists and create/edit forms. | M | 1 | Verified | UI-WEB | E-UI-WEB, E-UI-VISUAL | — |
| UI-010 | Phase 1 UI/UX brief | Apply the design system to current Flutter sign-in and profile. | M | 1 | Verified | UI-FL | E-UI-ANDROID, E-UI-VISUAL | — |
| UI-011 | Phase 1 UI/UX brief | Keep authentication consistent across Laravel and Flutter. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-WEB, E-UI-ANDROID | — |
| UI-012 | Phase 1 UI/UX brief | Verify responsive Phase 1 layouts and touch-friendly controls. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-WEB, E-UI-ANDROID; narrow and large-text verification | — |
| UI-013 | Phase 1 UI/UX brief | Provide consistent loading and actionable network failure states. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-WEB, E-UI-ANDROID; offline and retry simulations | — |
| UI-014 | Phase 1 UI/UX brief | Provide consistent empty, success, error and validation states. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-WEB, E-UI-ANDROID; positive and negative paths | — |
| UI-015 | Phase 1 UI/UX brief | Use clear navigation and actions appropriate to the signed-in role. | M | 1 | Verified | UI-WEB, UI-FL | E-UI-WEB verified salesperson visibility and server denial | — |
| UI-016 | Phase 1 UI/UX brief | Provide keyboard reachability, visible focus, readable type, accessible status labels and touch targets. | M | 1 | Partial | UI-WEB, UI-FL | E-UI-WEB, E-UI-ANDROID, E-UI-VISUAL | Formal screen-reader and physical-device review remain open. |
| UI-017 | Phase 1 UI/UX brief | Keep motion restrained and respect reduced motion. | M | 1 | Verified | UI-WEB, UI-FL | E-SRC; web reduced-motion media query and standard Flutter controls | — |
| UI-018 | Phase 1 UI/UX brief | Review and capture existing web and Android screens without changing application logic, schema, API or permissions. | M | 1 | Verified | UI-DOC, UI-WEB, UI-FL | E-UI-WEB, E-UI-ANDROID, E-UI-VISUAL; regression suite passed | — |
| UI-019 | Phase 1 UI/UX brief | Document permanent UI/UX rules and the design reference. | M | 1 | Verified | UI-DOC | E-UI-VISUAL | — |
| UI-020 | Phase 1 UI/UX brief | Apply guest design system to public QR capture forms. | M | 2 | Partial | PUB-QR, UI-WEB | E-PUB | Applied `publicLayout.blade.php` + shared CSS tokens/inputs/feedback; browser viewport screenshot review pending. |
| UI-021 | Phase 1 UI/UX brief | Apply guest design system to public referral forms. | M | 4 | Planned | UI-WEB | Not run | Implement with referral workflow and approved consent. |
| UI-022 | Phase 1 UI/UX brief | Render QR codes large and high-contrast and verify physical scanning. | M | 2 | Planned | UI-DOC | Not run | QR implementation and sunlight/device validation. |
| UI-023 | Phase 1 UI/UX brief | Use required dashboards, reports, charts and data tables with readable hierarchy and actual data. | M | 5 | Planned | UI-DOC | Not run | Original reporting scope and verification apply. |
| UI-024 | Phase 1 UI/UX brief | Apply the shared system across all earlier and upcoming modules and preserve functional acceptance throughout. | M | 6 | Planned | UI-DOC | Not run | Track visual parity per authorized phase. |
| UI-025 | Phase 1 UI/UX brief | For each subsequent phase verify responsive layouts, all relevant states and design consistency, capture screenshots, then request approval. | M | 6 | Planned | UI-DOC | Not run | Repeat before every phase gate. |

## 14 December 2026 client change batch

The five-page client handover is reconciled against the original 18-page Development Requirements and the four-page MVP plan. The original lead state machine, opt-out, scope, consent, referral attribution and verified purchase rules remain the operational contracts. Changes use a separate sales classification. The general QR is an explicit exception to original QR-001 stand attribution. It keeps the original salesperson, token expiry and revocation rules.

| ID | Handover section and page | Class | Related phase | Status and implementation evidence | Pending decision or verification |
| --- | --- | --- | --- | --- | --- |
| CR-01 | §1 p1. E/T/B/R classification, display, filters and history | Approved | 2, 5 | Local tests verified admin edits, history audit, API filters and status separation. [Classification controller](../app/Http/Controllers/Master/LeadClassificationController.php) | Confirm any new roles or transition restrictions. |
| CR-02 | §2 pp1–2. One APK QR action, general and stand-specific intake, plate capture and VAHAN | Approved with dependencies | 2 | Local tests verified both QR paths, stand/visit attribution, expiry by revocation and the mocked plate reader. The same APK button passed widget tests for both paths. The [public form](../resources/views/public/qr-form.blade.php) starts with a blank optional stand for general QR and displays the mapped stand for stand-specific QR. MySQL tests verified saving an active choice, accepting no choice, rejecting inactive choices, and preserving the token stand against an alternative submission. The client-change suite passed 11 tests with 151 assertions, and three Flutter QR widget tests passed. [General QR form](ui-review/client-change/qr-general-stand-selection.png), [stand-specific form](ui-review/client-change/qr-specific-stand-selection.png), [QR service](../app/Services/QrTokenService.php), [plate controller](../app/Http/Controllers/QrPlateScanController.php) | VAHAN contract, access and permitted fields, real OCR and physical scan acceptance. |
| CR-03 | §3 p2. Driver and existing vehicle fields and exchange flag | Approved | 2 | Implemented shared validation, public and APK input and central lead display. Local tests cover normalized plates, exchange flag and coordinates. [Intake fields](../app/Support/LeadIntakeFields.php) | Device acceptance of the full dropdown and camera journey. Exchange follow-ups use explicitly configured routing. |
| CR-04 | §4 p2. APK manual capture and phone follow-up | Approved | 2 | Local API verified creation, duplicate handling, scoped edits, phone outcome, and absence of WhatsApp consent. The APK widget test verified form submission after scrolling. A 320 px large-text widget check verified field spacing, section grouping, and scrolling to the first invalid field. The [Android emulator screenshot](ui-review/client-change/manual-lead-android.png) shows the updated form. Flutter analysis and all 22 widget tests passed. [Capture service](../app/Services/LeadCaptureService.php), [APK form](../mobile/lib/screens/manual_lead_screen.dart) | Physical device acceptance. |
| CR-05 | §5 p2. Test-drive filters, pending remarks and D+1/D+2 | Approved with dependencies | 3, 5 | Test drive filters and configurable in-app escalation are implemented. MySQL verified scoped updates, required remarks and idempotent D+1/D+2. [Test drive filters](../app/Http/Controllers/Master/TestDriveController.php), [task service](../app/Services/FollowUpTasks.php) | Confirm business calendar, timing, notification channels and recipients before automatic activation. Event-created follow-ups require approved due offsets. |
| CR-06 | §6 pp2–3. Salesperson and admin task screens | Approved | 5 | Implemented assignment, daily and open views, staff filtering, status changes and escalation display. MySQL verified permissions and the task screen. The APK widget test verified required remarks and the saved update. [Task controller](../app/Http/Controllers/FollowUpTaskController.php), [APK tasks](../mobile/lib/screens/tasks_screen.dart) | Physical device and live administrator acceptance. |
| CR-07 | §7 p3. Separate purchase interest, test-drive and finance answers | Approved with dependencies | 3 | Separate persisted answers use explicit quick replies. Local tests verified interest, finance and opt-out separation. Original test-drive flow remains the scheduling path. [WhatsApp journey](../app/Services/WhatsAppCustomerJourney.php) | Meta approvals, wording, consent scope and finance routing. The two decline paths share referral-prompt delivery history. |
| CR-08 | §8 p3. Post-drive rating, feedback and alerts | Approved with dependencies | 3, 5 | Local tests verified rating, optional feedback and one manager alert per drive. The admin lead and dashboard show recorded feedback. [WhatsApp journey](../app/Services/WhatsAppCustomerJourney.php) | Approved rating criteria, wording, alert recipient and live provider verification. |
| CR-09 | §9 p3. Booking response and advance, order and purchase events | Approved with dependencies | 3, 5 | Implemented separate booking response, config-gated staff events, and a purchase template hook on the verified purchase path. Local tests verified disabled behavior, role gate and event audit. [Order controller](../app/Http/Controllers/Master/LeadOrderStatusController.php) | Authoritative DMS or payment event source and template approval. |
| CR-10 | §10 p4. Referral identification, relationship, conversions and rewards | Approved with dependencies | 4, 5 | Existing consent-based attribution, direct-referrer eligibility and payout workflow exercised by regression suite. Dashboard adds verified referred-purchase counts. [Referral service](../app/Services/ReferralCaptureService.php), [dashboard](../app/Http/Controllers/DashboardController.php) | Reward amounts, settlement policy and live referral acceptance. |
| CR-11 | §11 p4. Bulk WhatsApp, attachments and status history | Approved with dependencies | 5 | Admin selection, custom messages in open conversations, approved template mode, private attachment storage and per-recipient logs implemented. Local tests verified consent, session eligibility and replay. [Campaign controller](../app/Http/Controllers/Master/BulkWhatsAppController.php) | Approved messaging purposes, attachment policy and live Meta media delivery. |
| CR-12 | §12 p4. Sales and service on WhatsApp and web | Approved with dependencies | 3, 5 | Configurable choices and contacts plus website sales callback capture are implemented. Local tests verified central phone follow-up without WhatsApp consent. [Website assistance](../app/Http/Controllers/PublicAssistanceController.php), [WhatsApp journey](../app/Services/WhatsAppCustomerJourney.php) | First-time WhatsApp enrolment policy, approved contacts, callback ownership and final conversation design. |
| CR-13 | §13 p4. Permission-based location, manual tagging and source analysis | Approved with dependencies | 2, 5 | Implemented optional public coordinates, scoped APK location editing and stand/source reporting. Local tests verified location storage and cross-salesperson denial. [Intake fields](../app/Support/LeadIntakeFields.php), [lead API](../app/Http/Controllers/Api/LeadController.php) | Physical location permission verification and approval of automatic stand matching. |
| CR-14 | §14 pp4–5. Dashboard metrics and filters | Approved | 5 | Dashboard adds classification, booking and follow-up counts, referral conversion and customer feedback. Existing date, stand and salesperson filters apply. Local feature and synthetic browser checks covered rendering. [Dashboard controller](../app/Http/Controllers/DashboardController.php) | Client metric reconciliation in staging. Filtered lead and salesperson CSV exports are available under the existing admin data-rights gate. Analytics and its CSV include referral leads per salesperson. [Current metric definitions for client review](dashboard-metrics.md). |
| CR-15 | §15 p5. STOP review and suppression | Approval-dependent | 3, 6 | Existing STOP is covered by the new interest/finance regression and the existing WhatsApp suite. Bulk rechecks opt-out and consent at send time. [Inbound handler](../app/Services/InboundMessageHandler.php) | Any behavioral adjustment requires written client and provider approval. |
| CR-16 | §16 p5. Nine client decisions and technical dependencies | Approval-dependent | 6 | Open, with dependencies and controls listed in the [rollout guide](client-change-rollout.md). | Client and provider confirmation. |
| CR-17 | §17 p5. Central lead record, independent fields, source metadata, authorization and audit | Approved | 2–5 | Shared intake and audited, scoped mutations. Local tests cover linked and centralized records, duplicate handling and rejected cross-record writes. [Lead model](../app/Models/Lead.php), [lead data-rights service](../app/Services/LeadDataRights.php) | Full staging audit before release. |

**Verification on 14 December 2026.** Isolated MySQL 8.4 passed all eight [change-batch integration tests](../tests/Feature/ClientChangeRequirementsTest.php) with 104 assertions. The full Laravel run had 69 tests and 1,070 assertions, with five failures also reproduced on clean Git HEAD. The baseline failures cover the existing reporting label assertion, the deferred OTP sign-in session, the existing QR number masking expectation, the admin home heading assertion, and the catalog asset approval expectation. These remain release verification items. Flutter analysis passed and all 21 widget tests passed, including the general QR, manual form submission, saved task remarks, and narrow layout checks.

Chrome captured synthetic data at desktop and phone widths. The browser reported no horizontal overflow for the captured views. [Dashboard](ui-review/client-change/admin-dashboard.png), [desktop tasks](ui-review/client-change/follow-up-tasks.png), [phone tasks](ui-review/client-change/follow-up-tasks-mobile.png), [phone QR registration](ui-review/client-change/qr-registration.png). Screens use the existing CAI Mahindra Blade design system. Live camera, GPS, Meta callbacks, and production rollout remain pending.

**Pending-item follow-up.** The 11 change-batch tests passed with 135 assertions. The full Laravel suite ran 72 tests with 1,101 assertions and reproduced the same five baseline failures. The additive task migration is applied to the dedicated development schema. Authenticated smoke checks returned HTTP 200 for Dashboard, Leads, Tasks and Test Drives. Synthetic Chrome captures cover desktop and phone-width CSV controls and plate matching. [Desktop Leads](ui-review/client-change/lead-export.png), [phone-width Leads](ui-review/client-change/lead-export-mobile.png), [plate review](ui-review/client-change/plate-review.png).

The [Android Quick Actions screenshot](ui-review/client-change/quick-actions-android.png) shows the spaced dashboard grid. Flutter analysis and all 23 widget tests passed, including the stacked layout at larger text sizes.

### 15 December 2026 local web and Android verification

Development fixtures use the `QA-MXN73ARJ` prefix. Chrome and the Android Studio emulator used the same development database. The public referral test used the web referral mode and fake messaging.

| IDs | Result | Evidence |
| --- | --- | --- |
| CR-03, CR-04, CR-17 | A signed-in salesperson submitted a manual lead in Android. The admin found the same lead. The database confirmed manual source, salesperson assignment and no WhatsApp consent. | [Android entry](ui-review/client-change/e2e-android-manual-entry.png), [web lead](ui-review/client-change/e2e-web-manual-lead.png) |
| CR-05, CR-06 | A web admin assigned the lead's follow-up. Android showed it due today and blocked a pending update without remarks. After Android completion, the web portal showed Completed and the same remarks. Scheduled D+1 and D+2 and record scoping are covered by the automated feature tests. | [Android remarks validation](ui-review/client-change/e2e-android-task-required-remarks.png), [Android completed](ui-review/client-change/e2e-android-task-completed.png), [web completed](ui-review/client-change/e2e-web-task-completed.png) |
| CR-02, CR-10 | Chrome loaded a locally issued general QR URL and registered a synthetic referrer with consent. The public referral form rejected the same number and accepted a different consenting number. The portal showed the direct relationship and the referred lead linked back to its referrer. Attendance and verified-purchase reward regressions passed on the isolated test database. | [QR registration](ui-review/client-change/e2e-public-qr-registration.png), [self-referral rejection](ui-review/client-change/e2e-public-self-referral-rejected.png), [referral received](ui-review/client-change/e2e-public-referral-received.png), [referral attribution](ui-review/client-change/e2e-web-referral-attribution.png) |
| CR-14 | Analytics and its CSV now include the existing salesperson referral count. Chrome showed one referral from two synthetic leads. The test asserts the count in both the web view and the CSV. | [Analytics](ui-review/client-change/e2e-web-referral-analytics.png), [metric definitions](dashboard-metrics.md) |

The updated client-change suite passed 11 tests and 139 assertions. The separate signed-referral and reward tests passed 56 assertions. The full Laravel suite ran 72 tests and 1,105 assertions with the same five baseline failures recorded above. Pint and Dart formatting checks passed. Physical camera scanning, geolocation and real provider delivery remain open.

### Post-merge integration stabilization (15 December 2026)

Merged HEAD `90e601a` (integrating client-change PR #10/#11 onto checkpoint `7d8808e`) was reconciled without altering approved EC2 staging (`7d8808e`) or enabling journey flags:

- **Model & service restoration**: Restored missing `Lead` casts (`LeadClassification`, `driver_vehicle_details`, `latitude`, `longitude`, `exchange_follow_up`, `booking_response`, `advance_payment_received_at`, `order_confirmed_at`), restored `OperationsNotifications::customerResponse()` and `followUp()`, restored `routes/api.php` `/api/v1/tasks*`, restored `routes/console.php` `udo-follow-up-escalations`, and merged `LeadDataRights`, `master/leads/show.blade.php`, and `master/reports/leads.blade.php` fields while preserving `Lead::visibleWhatsAppNumber()`.
- **Schema & rollback cooperation**: Reconciled `2026_12_14_000000`–`000400` with `2026_12_15_000100`–`000400` using `WhatsAppJourneySchema` column/index/foreign-key validation and resumability. Shared columns (`leads.purchase_interest`, `leads.test_drive_response`, `leads.finance_assistance`) are preserved on partial rollback while the cooperating migration remains recorded. Fixed MySQL 1553 foreign-key index rollback failures by ensuring supporting indexes on `follow_up_tasks.lead_id` and `qr_codes.salesperson_id` before dropping `follow_up_tasks_lead_automation_unique` or `qr_salesperson_visit_revoked_idx`, and guarded `2026_12_14_*` rollbacks against non-empty history.
- **Journey reconciliation & consent scoping**: Restored `WhatsAppCustomerJourney` routing alongside `WhatsAppJourney` with `WhatsAppJourney` authoritative for overlapping `purchase_interest`, `test_drive_response`, `finance_assistance`, and post-drive feedback when `UDO_WHATSAPP_DOCUMENTED_JOURNEY=true` (`hi`/`hello`/`chat:sales`/`chat:service`/`booking_response` remain active under `UDO_CLIENT_WHATSAPP_JOURNEY=true`). Removed the direct un-scoped `leads.test_drive_response` overwrite in `InboundMessageHandler` in favor of `WhatsAppJourney::storeConsentScopedDecision()`, restored renewal-aware transactional deduplication for active/sent `decline_thanks` messages in `OutboundMessageService::queueDeclineThanks()`, and aligned `ClientChangeRequirementsTest` with approved `test_drive_question` prompt-correlation (`provider_id` + `reply_to`).
- **Verification**: Covered by `WhatsAppJourneyMigrationTest` (including EC2 `7d8808e` upgrade simulation, partial DDL resume, shared-column rollback, and history blocks), `PostMergeIntegrationTest`, `ClientChangeRequirementsTest`, `WhatsAppJourneyConcurrencyTest`, and the full Laravel, Pint, PHP lint, `git diff --check`, Dart format, Flutter analyze, Flutter widget tests, and Android debug APK checks. Live WhatsApp delivery, physical Android testing, and production-scale migration rehearsal remain pending.

### Customer feedback integration fix (15 December 2026)

- **Authoritative resolution ([`TestDriveFeedback`](../app/Services/TestDriveFeedback.php), [`TestDrive`](../app/Models/TestDrive.php))**: Centralized feedback storage guards, single-drive resolution, conflict arbitration, and strict timestamp evidence hierarchy (`test_drives.feedback_at` -> explicit `audit_logs.after_json['feedback_at']` -> explicitly correlated inbound `message_logs.sent_at`, without falling back to `attended_at`, `updated_at`, `audit_logs.created_at`, or `staff_notifications.created_at`). Server processing-only times are recorded separately as `recorded_at` while keeping submission time explicitly unknown (`timestamp_known = false`) and excluding unconfirmed submission times from bounded date-range filters. Historical inbound recovery requires explicit `feedback_drive_id` or prompt-matching `reply_to` within consent intervals, excludes hashed FAQ/session/decline inbound triggers, respects interactive/opt-out/workflow boundaries, and leaves uncorroborated legacy text messages explicitly unknown without calendar-date heuristics. `TestDrive` automatically invalidates preloaded feedback caches on `save()` and `refresh()`.
- **Consent isolation & provider timestamp validation ([`WhatsAppJourney`](../app/Services/WhatsAppJourney.php), [`WhatsAppCustomerJourney`](../app/Services/WhatsAppCustomerJourney.php), [`InboundMessageHandler`](../app/Services/InboundMessageHandler.php), [`OutboundMessageService`](../app/Services/OutboundMessageService.php))**: Scoped `WhatsAppCustomerJourney::wasSent()` and `activePrompt()` to the active consent grant / `staging_reenrollment` renewal (including `purchase_interest_question`, `finance_question`, `vehicle_booking_question`, and `test_drive_feedback_question`), resolved client-journey feedback target drives strictly from the active-consent prompt rather than `latest('id')` alone, rejected missing/malformed/future or pre-prompt provider timestamps in `WhatsAppCustomerJourney` (preserving local synthetic non-`provider_event` defaults), validated active consent in `WhatsAppJourney::feedback()`, recorded non-PII `reply_to` and `feedback_drive_id` correlation tags on inbound logs, and prevented cross-journey overwrites or retries.
- **Consumer integration & query batching**: Wired `TestDriveFeedback` into [`DashboardController`](../app/Http/Controllers/DashboardController.php), [`dashboard.blade.php`](../resources/views/dashboard.blade.php), [`AdminLeadController`](../app/Http/Controllers/Master/AdminLeadController.php), [`leads/show.blade.php`](../resources/views/master/leads/show.blade.php), [`Master\TestDriveController`](../app/Http/Controllers/Master/TestDriveController.php), [`test_drives/index.blade.php`](../resources/views/master/test_drives/index.blade.php), [`Api\LeadController`](../app/Http/Controllers/Api/LeadController.php), [`TestDriveResource`](../app/Http/Resources/TestDriveResource.php), [`LeadResource`](../app/Http/Resources/LeadResource.php), [`ReportingController::lead()`](../app/Http/Controllers/Master/ReportingController.php), and [`LeadDataRights`](../app/Services/LeadDataRights.php). Added `TestDriveFeedback::preloadForDrives()` and narrowed batched SQL queries (`admin/test-drives` 34 -> 8 queries, `api/v1/leads` 36 -> 10 queries for 10 historical records; O(1) constant across pagination).
- **Regression & concurrency coverage**: Covered by [`FeedbackIntegrationTest`](../tests/Feature/FeedbackIntegrationTest.php) and [`WhatsAppJourneyConcurrencyTest`](../tests/Feature/WhatsAppJourneyConcurrencyTest.php) across documented/client journeys, dual-flag combinations, Staging Lead #19 (`TestDrive #10`, `2026-12-15T11:44:49Z`) synthetic twin, unrelated `Hi`/FAQ/referral/multi-drive boundaries, consent withdrawal & re-enrollment, invalid cloud timestamps, processing-time separation, IST boundaries, MySQL worker concurrency, showroom/salesperson isolation, exports/anonymization, and constant-query paginated API checks.

### Phase 2–3, Gap Closure (Phases A–E) & Staging Checkpoint `9a80174` (16 December 2026)

- **Core Remediation & Final Gap Closure ([Compliance Report](FINAL_PROJECT_REQUIREMENTS_COMPLIANCE_REPORT.md))**:
  - **Phase 2 (`f9fa937`)**: Resolved duplicate `purchase_update` / `vehicle_purchased` dispatch (`DEF-01` nested purchase transition guard in [`PurchaseService`](../app/Services/PurchaseService.php) & [`OutboundMessageService`](../app/Services/OutboundMessageService.php)), implemented Option A task visibility & cross-system deduplication across `follow_up_tasks` and `whatsapp_follow_up_tasks` (`DEF-02` in [`FollowUpTasks`](../app/Services/FollowUpTasks.php) & [`FollowUpTaskController`](../app/Http/Controllers/FollowUpTaskController.php)), and tightened consent-scoped reply validation, finance referral dedupe, and per-drive low-rating alert deduplication (`DEF-03`).
  - **Phase 3 & Phases A–E (`9a80174331ae1eb292eaf3b67a39388316ba6a5e`)**: Added read-only Bulk Campaign History/recipient status & bulk-only queue rate limiter (`DEF-04` in [`BulkWhatsAppController`](../app/Http/Controllers/Master/BulkWhatsAppController.php) & [`SendWhatsAppMessageJob`](../app/Jobs/SendWhatsAppMessageJob.php)), Stand-wise Analytics breakdown (`GAP-03` in [`OperationsReport`](../app/Services/OperationsReport.php)), config-driven WhatsApp & interactive Website `Sales`/`Service` Chatbot sharing [`ChatbotFlowService`](../app/Services/ChatbotFlowService.php) without auto-consent or fabricated contacts (`DEF-06`), dedicated web-only `Manager` role (`users.manager_id`) with strict team scoping & D+2/low-rating routing (`DEF-05` in [`StaffManagement`](../app/Services/StaffManagement.php), [`DashboardController`](../app/Http/Controllers/DashboardController.php), [`ManagerRoleTest`](../tests/Feature/ManagerRoleTest.php)), and configurable `app_settings.vehicle_brands` dropdown with `'Other (specify)'` and unlisted brand preservation across Web, API, and Flutter (`PhaseCRegistrationAndMasterDataTest`, [`manual_lead_screen.dart`](../mobile/lib/screens/manual_lead_screen.dart)).
- **Independent Verification & Staging Deployment (`i-0768efb8735b21ab0`)**:
  - Independent review verdict: **`APPROVED`**. Complete Laravel suite passed **`164 tests, 2,234 assertions`** on isolated MySQL 8.0.45 (`127.0.0.1:33337`, zero failures/skips); `pint --test`, `php -l`, `git diff --check`, `udo:preflight-whatsapp-rollback`, `dart format`, `flutter analyze` (`0` issues), **`24/24`** Flutter widget tests, and staging APK build (`mobile/build/app/outputs/flutter-apk/app-debug.apk`, `183,560,087` bytes, SHA-256 `2ca4a7d2d30fa92a23c7760140f860a138d0880086784c70cac7dee62c329dd3`) all passed cleanly.
  - EC2 staging backed up (`/var/backups/mahindra-9a80174.xpbtW7tW`), backup restoration & upgrade rehearsed cleanly in isolated `cai_mahindra_udo_rehearsal`, workers drained (`PRE_DEPLOY_QUEUED=0`, `POST_DEPLOY_QUEUED=0`), checkpoint `9a80174` deployed with Nginx `/p/assistance/{sales,service,chat}` routing, `38/38` migrations `[Ran]`, zero unintended WhatsApp outbound dispatches, and `Lead #19` / `TestDrive #10` (`5/5` feedback) and tasks `#1–3` verified intact.
  - **Open Disposition**: `73/80` mandatory requirements fully implemented (`91.25%`); `7` mandatory items remain partial (`AUD-LM-04`, `AUD-LM-18`, `AUD-QR-06`, `AUD-WA-02`, `AUD-WA-05`, `AUD-RF-04`, `AUD-CB-05`); `3` unapproved/externally blocked conditional items (`AUD-QR-07` VAHAN, `AUD-QR-11`, `AUD-QR-12`) + `1` blocked conditional sign-off (`AUD-DB-08`); physical Scenario C2c and subsequent UAT scenarios queued one at a time.

### Final Documented Gap Closure & Staging Rollout — Checkpoint `54bd6c3` (16 December 2026)

- **7-Phase Gap Closure (`54bd6c35e99687dba628332f802f904840017d4c`)**:
  - **`AUD-RF-04` (`AdminReferralRequest`, `ReferralCaptureService::captureFromPortal`, `ReportingController::storeReferral`, `referrals.blade.php`)**: Added authenticated consent-safe Admin Portal `Add referral lead` workflow creating referral leads with `phone_follow_up_status='pending'`, accepted `Referral`, masked `AuditLog`, and `NewLead` task without auto-granting WhatsApp consent or queuing unsolicited WhatsApp messages.
  - **`AUD-QR-06` (`QrPlateScanController`)**: Retained primary `--psm 11` OCR path and added bounded `--psm 6` fallback (`timeout(5)`) when `--psm 11` yields zero candidates while preserving ambiguity rejection when multiple plates are detected and editable manual input without VAHAN.
  - **`AUD-LM-04` & `AUD-LM-18` (`LeadIntakeFields`, `PublicQrLeadController::checkPlate`, `Api\LeadController::checkPlate`, `OperationsReport`, `ManualLeadScreen`)**: Added non-blocking capture-time duplicate registration warning across Public QR HTML/JS (`/p/q/{token}/plate-check`) and Mobile API/Flutter APK (`/api/v1/leads/plate-check`, zero PII), plus dedicated `referral` (`yes`/`no`) filter across `OperationsReportRequest`, `OperationsReport::leads()`, and `filters.blade.php`.
  - **`AUD-WA-05` & `AUD-WA-02` (`OperationsNotifications::financeRecipient`, `WhatsAppJourney`, `WhatsAppCustomerJourney`, `FollowUpTasks`, `OutboundMessageService`, `TemplateRegistry`)**: Unified `UDO_FINANCE_RECIPIENT_ID` routing and safe salesperson fallback across both journeys + scoped mobile API task/lead access (`404` IDOR protection), fixed null-language template fallback in `OutboundMessageService` / `TemplateRegistry`, and mapped all **15/15 Meta-`APPROVED` staging templates** across **18 logical keys** on EC2 staging (`UNIQUE_META_TEMPLATES=15 APPROVED=15`).
  - **`AUD-CB-05` & Compliance Re-audit**: Verified fail-closed `404`/`503` unconfigured chatbot routing, action `422` validation, and duplicate-mobile update without creating duplicate leads (`DocumentedGapClosureTest`). Reached **`80/80` mandatory (`100.0%`)** and **`86/92` mandatory + conditional (`93.48%`)** implementation completeness (`AUD-QR-07` VAHAN, `AUD-QR-11`/`12`, and `AUD-DB-08` remain cleanly un-fabricated).
- **Verification & Deployment Evidence**: Full Laravel suite passed **`170 tests, 2,353 assertions`**, `pint --test`, `php -l`, `git diff --check`, `udo:preflight-whatsapp-rollback`, `dart format` (`18 files, 0 changed`), `flutter analyze --no-pub` (`0` issues), **`25/25`** Flutter widget tests, and staging APK (`mobile/build/app/outputs/flutter-apk/app-debug.apk`, SHA-256 `ED51C5BF802F499FA06C6E288CF9567DD22B7C59F2C5A6456CC6B5D6A5601B84`). Deployed cleanly with backup `/var/backups/mahindra-gap-closure.vGNEtlKV`, verified live `--psm 6` OCR (`TN09CD5678` `HTTP 200`), live QR & Android Emulator duplicate-plate warning (`6373`), Admin referral SSR, and preserved `Lead #19`/`TestDrive #10` (`5/5`), `Lead #20` (`2/5`), `jobs=0`, and `+918080811780` ready for Scenario C3b -> C3c.

### Post-Pull Integration (`e50358e`), Provider-Independent VAHAN Readiness & Final Compliance Audit — Checkpoint `6c14b9c` (16 December 2026)

- **Scope & Requirements Reconciliation (`6c14b9cb65570772fb35c1e11d390945b4ab2938`)**:
  - **Remote Main Pull (`d01e873..e50358e`) & Regression Alignment**: Reconciled `PhaseCRegistrationAndMasterDataTest` with `e50358e`'s optional, non-preselected General QR Auto Stand dropdown (`Select an Auto Stand (optional)`, moving **`AUD-QR-08`** to **`FULLY IMPLEMENTED`** while keeping geo-suggest/policy sign-off tracked under Clarification #2), alongside `e50358e`'s Mobile Dashboard KPI -> `My leads` drilldown filters (`dashboard_filter=today|today_drives|upcoming_drives|referrals`), Catalog auto-image detection, and Lead Detail action layout (`lead-detail__actions`).
  - **Provider-Independent VAHAN API Readiness (`AUD-QR-07` — Clarification #1)**: Added [`VahanLookupGateway`](../app/Contracts/VahanLookupGateway.php), [`VahanLookupResult`](../app/Services/Vahan/VahanLookupResult.php), [`NullVahanLookupGateway`](../app/Services/Vahan/NullVahanLookupGateway.php), and [`VahanLookupService`](../app/Services/Vahan/VahanLookupService.php) behind `UDO_VAHAN_ENABLED=false` / `UDO_VAHAN_DRIVER=disabled` ([`config/udo.php`](../config/udo.php), [`.env.example`](../.env.example), [`AppServiceProvider`](../app/Providers/AppServiceProvider.php)) with normalized Indian plate validation, IP-hashed `RateLimiter` (`vahan-lookup`), strict allowlist sanitization (`brand`, `fuel_type`, `usage`, `vehicle_age`, stripping non-documented/PII keys), fail-safe manual fallback inside [`QrPlateScanController`](../app/Http/Controllers/QrPlateScanController.php), non-PII `vahan.lookup` `AuditLog`, and editable JS prefill ([`lead-intake.js`](../public/js/lead-intake.js)). Zero fabricated endpoints, auth mechanisms, or credentials were added; external provider integration remains blocked on Clarification #1.
  - **End-to-End Automated & Compliance Closure**: Expanded [`DocumentedGapClosureTest`](../tests/Feature/DocumentedGapClosureTest.php) (`8 tests, 150 assertions`) verifying VAHAN disabled/stubbed/malformed/exception fallback, rate limiting, PII stripping, plus end-to-end WhatsApp booking/advance/order/purchase & chatbot workflows, and published [FINAL_INDEPENDENT_END_TO_END_COMPLIANCE_AUDIT.md](FINAL_INDEPENDENT_END_TO_END_COMPLIANCE_AUDIT.md) (`80/80` mandatory = `100.0%`; `87/90` PDF scope = `96.67%`; `87/92` full matrix = `94.57%`, `88/92` incl. `AUD-QR-07` prep; `100%` reverse scope compliance).
- **Verification & Staging Deployment Evidence (`i-0768efb8735b21ab0`)**:
  - Full Laravel suite on isolated MySQL `127.0.0.1:33337` (`cai_mahindra_udo_test`) passed **`173 tests, 2,418 assertions`** (`0` failures, `0` skips); `migrate:fresh` ran `38/38`; `pint --test`, `php -l`, `git diff --check`, `udo:preflight-whatsapp-rollback`, `dart format` (`18 files, 0 changed`), `flutter analyze --no-pub` (`0` issues), and **`25/25`** Flutter widget tests passed. Rebuilt staging APK (`mobile/build/app/outputs/flutter-apk/app-debug.apk`, `183,565,443` bytes, SHA-256 `716B37ECCFEBD6336E38A7C4D158645EE4A7347240BED8B56E29CC6CD620A8C0`).
  - Backed up EC2 staging to `/var/backups/mahindra-6c14b9c.N9Co5Slg`, deployed `release-6c14b9c.tar.gz` (`SHA256=e3514efa39648b7033f267cc578a9b1411807c9b6de9445040df631a7ab384c6`), verified live HTTPS `--psm 11` (`KA01AB1234` `200`, `vahan_status=disabled`), `--psm 6` (`TN09CD5678` `200`), blank/invalid `.txt` (`422`), General QR optional stand selector (`HAS_OPTIONAL_STAND=1`), Emulator `Pixel_10a` APK `Kavi` Today's Leads drilldown (`2` leads), Emulator Chrome native location permission & fallback UI, and EC2 RBAC/preserved state (`seller_web_admin=302`, `mgr_dash=200`, `mgr_admin_users=403`, `admin_lead_detail_v2=200` `lead-detail__actions`, `td10_rating=5`, `td11_rating=2`, `dashboard_rating_count=2`, `dashboard_rating_avg=3.5`, `leads_count=22`, `jobs=0`, `15/15` Meta templates `APPROVED`).

### Lead Details UI Deduplication (`b70bd65`) & Physical Camera OCR / GPS Stabilization (`a0c9cb1`) (17 December 2026)

- **Lead Details Deduplication (`b70bd65bc60e333a250bbfeb33a5cb3127d2b5f2`)**: Removed duplicated `Assign follow-up task` and `Referral and personal data` blocks inside Card #1 of [`show.blade.php`](../resources/views/master/leads/show.blade.php) left after merging PR #12, restored `.lead-detail__profile` multi-column metadata grid, preserved `Follow-up tasks` list (`Mark complete`) inside `.lead-detail__actions`, aligned task-card visibility with `view-team-leads-reports` for Managers, and added regression assertions in [`ManagerRoleTest`](../tests/Feature/ManagerRoleTest.php).
- **Physical Camera OCR Root-Cause Resolution (`a0c9cb18b5b5d224253f07f9098d60f789e5b0f9` — `AUD-QR-06`)**:
  - Diagnosed physical phone OCR failure from EC2 `/var/log/nginx/error.log` (`client intended to send too large body: 2842142 bytes` -> `413` HTML causing `lead-intake.js` JSON parse failure) plus PHP `upload_max_filesize = 2M` and missing `php8.3-gd`.
  - Configured EC2 Nginx `443 ssl` block with `client_max_body_size 16m;`, installed `php8.3-gd` (`exif` + `gd`), raised PHP-FPM limits (`/etc/php/8.3/fpm/conf.d/99-udo-uploads.ini`: `16M`/`16M`/`256M`), updated [`QrPlateScanRequest`](../app/Http/Requests/QrPlateScanRequest.php) (`max:10240`, `webp`, `8192x8192`), added bounded EXIF orientation (`3`/`6`/`8`), resize (`<=2200px`), `IND` HSRP prefix stripping, grayscale/contrast fallback, and temp-file cleanup in [`QrPlateScanController`](../app/Http/Controllers/QrPlateScanController.php), plus browser `<canvas>` orientation/resize and HTTP `413`/non-JSON handling in [`lead-intake.js`](../public/js/lead-intake.js).
- **Physical GPS Two-Stage Acquisition (`a0c9cb1` — `AUD-QR-09`)**: Updated [`lead-intake.js`](../public/js/lead-intake.js) with high-accuracy GPS (`12s`) -> bounded coarse/network fallback (`15s` on `TIMEOUT`/`POSITION_UNAVAILABLE` only, zero retry on `PERMISSION_DENIED`) and cache-busted asset query (`?v={{ filemtime(...) }}`) in [`qr-form.blade.php`](../resources/views/public/qr-form.blade.php). Fixed 1s webhook timestamp race in [`WhatsAppAndTestDriveTest`](../tests/Feature/WhatsAppAndTestDriveTest.php) and added `test_hsrp_ind_prefix_preprocessing_and_gps_coordinate_persistence` in [`DocumentedGapClosureTest`](../tests/Feature/DocumentedGapClosureTest.php).
- **Verification & Staging Status (`i-0768efb8735b21ab0`)**: Full Laravel suite passed **`174 tests, 2,443 assertions`** (`0` failures/skips) on isolated MySQL `127.0.0.1:33337`, `migrate:fresh` ran `38/38`, `udo:preflight-whatsapp-rollback`, `pint --test`, `php -l`, `node --check`, `git diff --check`, `dart format`, `flutter analyze`, and **`25/25`** Flutter tests all passed cleanly. Backed up EC2 (`/var/backups/mahindra-b70bd65.cx4guLsB`, `/var/backups/mahindra-a0c9cb1.JmTJlZhP`), deployed `b70bd65` & `a0c9cb1`, verified live EC2 `/admin/leads/19` Admin/Manager single-card RBAC, `2.04 MB` `IND KA 01 AB 1234` & EXIF `Orientation=6` `TN 09 CD 5678` `HTTP 200` (`LEFT_TMP=0`), and Chrome live GPS/Stage-2 fallback/Denied/Canvas OCR against `qr_id=54`. Physical real-phone OCR retest, real-device outdoor GPS retest, Scenario C3b -> C3c (`+918080811780`), and Section 16 client sign-offs (`#1–#14`) remain pending.
