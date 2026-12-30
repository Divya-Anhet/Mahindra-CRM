# Mahindra UDO independent review verdict

## Latest Final v1.0 defect-closure review (`0aef8b2`, 28 December 2026)

**Synchronized backend + Android release `0aef8b25dc5adca2f851d9f5bfc3a383585c9f81` passed independent two-auditor code review, full automated regression suites, and EC2 demo deployment verification. Production go-live sign-off remains open pending dealership inputs, live Meta Cloud API WhatsApp delivery, and client demo sign-off.**

- **Audit defect closure:** Resolved all 10 confirmed independent-audit defects (`D01`–`D10`) and all 4 Phase 2 compliance items (`2.1`–`2.4`) covering historical reporting-date allocations and `coverage_figures`, Manager/salesperson team isolation (`CustomerAllocation::scopeVisibleTo` and scoped `last_visit_at`), strict location-recording scope (attendance, customer visits, and test drives only), mandatory decision reasons on both travel-claim Accept and Reject, trip-date `claim_policy` in API & Android, deadlock-safe verified travel-claim proof storage, mandatory follow-up outcomes on customer-request tasks, WhatsApp closing-message delivery sequencing, monthly `StandClassification` effective dates, Warm stand gap prevention, batched `Daily km` reporting without arbitrary `2,000` km caps, exact Haversine float geofence boundaries, and EC2 `REVISION`/hosted-APK reconciliation.
- **Independent verification:** Laravel PHPUnit **383 / 383 tests (4,894 assertions)** on isolated MySQL, Laravel Pint passed, JS tests **7 / 7**, Flutter **63 / 63 tests**, `flutter analyze` **0 issues**, `:app:compileDebugKotlin` succeeded, EC2 **26 / 26** runtime file SHA-256 checksums matched, `/var/www/mahindra-udo/REVISION` updated to `0aef8b25dc5adca2f851d9f5bfc3a383585c9f81`, and `/var/www/udo-apk/Mahindra-UDO-0aef8b2.apk` matched local `.local/phone-build/mahindra-udo-demo-0aef8b2.apk` (`8cb1ec4df29a1c5eeedc5ea2aa68e7c5a4f0bf14a9040eeee5c5c954c42c27cd`). [Requirements traceability](REQUIREMENTS_TRACEABILITY_MATRIX.md) · [Staging acceptance](STAGING_MANUAL_ACCEPTANCE_REPORT.md#latest-final-v10-demo-release-0aef8b2).

## Prior final disposition (`34d6dee`)

**Runtime `34d6dee` passed automated and demo verification. End-to-end sign-off remains open.** The follow-up review reproduced a D+2 escalation failure after the prior recipient became inactive. The fix uses the eligible team manager or configured fallback and preserves an eligible explicit recipient. The demo verified the changed file and fallback selection. Laravel passed 324 tests and 4,047 assertions. The previous release verified Overview, Analytics and task drilldown totals. Android analysis and 50 widget tests passed in the preceding review. [Current staging evidence](STAGING_MANUAL_ACCEPTANCE_REPORT.md#current-demo-release).

The public demo offers Sales and Service callbacks. Dealership approval of production routing and operating values remains open. Regional consent and Meta template approvals are pending. Ticket **#20644** gates production VAHAN retrieval. The project owner reported successful stand QR scanning, real-plate OCR and editing, then deferred the remaining device testing. Live WhatsApp acceptance, dealership approval and provider authorization remain open. [Remaining actions](IMPLEMENTATION_HANDOVER.md).

## Prior review evidence

**Callback closure review `e47ca28`, approved and verified on staging.** The focused follow-up review found an unavailable cross-menu link and selection of showroom recipients blocked by staff sign-in rules. The corrections constrain site navigation to available destinations and use the existing staff eligibility rule for Service. All five prior audit fixes passed their targeted regressions. The full suite passed 227 tests and 2,884 assertions. After backup, 32 deployed hashes and the historical fingerprint matched. Synthetic Sales and Service routing and notification authorization passed on the deployed routes. Operational recipient designation and notices are still absent. [Staging evidence](STAGING_MANUAL_ACCEPTANCE_REPORT.md).

At that checkpoint, the inventory recorded 84/84 mandatory, 89/90 applicable and 15/16 functional sections. StampMitra's public reference did not establish authorized VAHAN provenance or approval of the dealership's QR enquiry use case. A written provider response is required before real-data verification. Fuel type and vehicle age are captured manually when unavailable. Physical camera/GPS and live WhatsApp acceptance were deferred. [Provider questions](vehicle-lookup-provider.md).

**Approved for controlled staging.** Review of `8ba40af` found that a configured allowlist could admit a registration outside StampMitra's published fixtures and that unsupported inputs consumed the shared lookup quota. Checkpoint `d4c30a1` intersects the configured list with published fixtures and rejects unsupported inputs before quota or audit writes. Both QR flows save corrected vehicle details to Lead Management with provider success or manual fallback. Consent, rate limits, response minimization, production rejection and credential checks passed.

Earlier research into direct VAHAN onboarding reached NTR's organization registration form. The check ended before mobile verification and produced no direct credentials. [Historical access assessment](vehicle-lookup-provider.md#direct-morth-and-nic-vahan-access).

The third-party follow-up rechecked the published StampMitra fixtures and actual General QR requests. The authenticated smoke test passed 33 assertions, and the focused provider suite passed 31 tests and 154 assertions. The existing sandbox implementation was retained. The production approval decision awaits written evidence of provenance and eligible use from StampMitra ticket **20644**. [Provider assessment](vehicle-lookup-provider.md).

EC2 deployed `d4c30a1` after a database and runtime backup. All 31 checked runtime hashes matched. The historical data fingerprint matched after testing, with synthetic records rolled back. Both QR forms and consented lookups passed against StampMitra's authenticated sandbox using a private process. Public lookup stays disabled. The complete local suite passed 225 tests and 2,874 assertions, targeted regressions passed 55 tests and 444 assertions, and the actual local provider test passed 33 assertions. Fresh and upgrade migration coverage, destructive rollback protection, 40 applied migrations, Pint, PHP and JS syntax checks, Flutter analysis, 26 widget tests and the APK build passed. The focused review was performed in a separate pass by the implementing assistant. No second reviewer signed off.

Section 2 conditions retrieval on authorized VAHAN access and available data. Section 3 requires fuel type and vehicle age to be captured, and both remain editable when absent from the RC result. Section 16 item 1 leaves exact fields and authorized access pending. StampMitra's sandbox verifies the integration contract, while its official reference leaves the production upstream source unspecified. Production release remains open pending authorized VAHAN provenance and intended-use approval. [Provider assessment](vehicle-lookup-provider.md).

Earlier local checkpoint `5ec9377` verified simulated Cashfree responses. The focused review checked consent before the outbound request, QR authorization, fixed endpoints, credential handling, response allowlisting, uncertain-send reconciliation, rate limits and editable fields. It resolved stale OCR response and stale vehicle-prefill handling. Laravel passed all 210 tests and 2,784 assertions, JavaScript prefill regressions passed 2/2, Flutter analysis and 26 widget tests passed, and all 40 migrations were applied in isolated MySQL. The rebuilt APK matched the previous hash and cold-launched on the local emulator.

**Previous staging runtime `7c41363`.** Deployment matched all 19 changed runtime files. The historical-record fingerprint before and after the additive migration matched, and all nine linked tasks were preserved. The controlled website and fake WhatsApp smoke checks completed successfully.

The earlier review approved `1863025` for staging. The classification endpoint now rejects backward changes unless the exact pair is configured. The check uses the locked lead's current state. The same rule controls the Admin dropdown. The focused review checked role authorization, invalid and unlisted changes, transaction boundaries, audited changes and idempotent resubmission. The reviewed corrections cover unified task lifecycle and permissions, purchase acknowledgement in both journeys, Manager feedback alerts, geographic analysis and Dashboard accuracy. EC2 fingerprints matched Git for all 24 server files changed from `054d87e` through `68d572c`. The classification correction was subsequently deployed to staging after backup.

| Reviewed issue | Evidence |
| --- | --- |
| Task ownership after reassignment | Current lead team controls linked tasks. Regressions cover reads, completion and stale reminder suppression. Nine staging links matched their historical lead, assignee and completion state. |
| Purchase follow-up without a due-time rule | Both journeys create the follow-up and queue one acknowledgement per active consent. Tests cover replay, independent finance and drive responses, service window fallback and STOP. |
| Low rating or negative text | Tests cover positive and negative high-rated reviews, low scores, scoped recipients and duplicate webhook events. |
| Geographic reporting | Source and location aggregates include manual and missing locations and honor team filters. |
| Dashboard and drilldowns | Task counts use task assignee. Drive drilldowns use drive-event dates. IST boundary and current-team restrictions are tested. Staging aggregates reconciled with MySQL. |

**Scope verdict.** The reviewed release delta maps to client §§5–8 and §§13–14 plus supporting migration, audit and access controls. No unauthorized business feature was identified in that delta. Existing gated OTP, FCM, showroom roles and separately approved FAQ support retain their documented scope. Operational scripts and development tooling are outside the business feature count. This evidence does not establish a numerical repository-wide reverse-scope percentage.

**Historical completion.** That baseline recorded 84 mandatory controls and five of six conditional controls implemented, with 15/16 functional sections implemented. The current inventory also counts approved lead-language support and the Analytics funnel. Both baselines track production VAHAN retrieval under AUD-QR-07.

**Section 15 clarification.** The client asked to remove the visible STOP prompt from chatbot replies. Revision `140dc2b` deployed that copy change. Remediation in `ce101cc` preserves typed STOP and corrects repeat suppression for senders without a lead.

## Historical remediation review

| Audit finding | Reviewed correction and verification |
| --- | --- |
| Repeat STOP after a released suppression | Unknown STOP shares the inbound keyword gate, serializes changes on the unique number row and records the event hash transactionally. Tests verify old-event replay, renewed suppression and a blocked greeting. |
| Welcome lost after temporary rejection | The signed webhook requests a retry only for explicit transient failures. An event lock, attempt cap and cache state prevent duplicate provider acceptance. Ambiguous sends are closed without automatic resend. |
| Missing Service contact | The notification records an encrypted, validated number for its assigned staff user. Tests cover both channels, duplicate submissions, role isolation and the guarded additive migration. The final focused review also identified the salesperson-only access path; assigned recipients can read the callback number and use the mobile call action. The staging owner and non-owner API smoke checks passed. |
| Commercial messaging | Existing business events are authoritative. Eligible notices pause without a mapping and resume in place with the original consent. Historical events recorded while disabled stay unsent. |
| Dashboard counts and reports | Shared filters cover historical bookings, Retail, accepted referrals, referral purchases and matching test-drive event counts. Tests check Admin and Manager scopes and IST dates. |
| Website chatbot | At that earlier staging checkpoint, the route returned 404 with no callback destinations. With process-local synthetic notices and eligible assignees, the page returned 200 and both flows completed. The synthetic data was rolled back. |

At the preceding staging checkpoint, full Laravel verification passed with 194 tests and 2,720 assertions on isolated MySQL. Flutter analysis and 26 widget tests passed. The staging APK rebuilt with the SHA-256 recorded in the staging report and cold-launched on the Android emulator.

## Historical evidence

The review of `64314df` identified stale access after reassignment, a missing alternate-journey follow-up, inconsistent assignee filtering and omitted event-date filters. Those findings led to `68d572c`. Earlier camera upload and GPS fallback fixes were tested with sample images and browser permission scenarios. Physical acceptance for those fixes is still outstanding.
