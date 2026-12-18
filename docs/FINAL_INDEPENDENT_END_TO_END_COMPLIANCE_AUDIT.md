# Mahindra UDO independent review verdict

**Local review conclusion for `8ba40af`: verified the StampMitra developer sandbox through the QR intake workflow.** Its external test API returned a matching synthetic registration and manufacturer. Documented negative, expired, outage, payment-simulation and rate-limit scenarios completed. The Laravel integration test passed 33 assertions through the QR route. The full final regression passed 223 tests and 2,829 assertions; 40 migrations applied, two JavaScript prefill tests, targeted Pint, PHP syntax and diff checks passed. The review verified local/testing environment restriction, test-key and explicit sample allowlist, sandbox response marker, exact registration matching, consent, minimization, cooldown and safe manual fallback. It corrected the missing-record status using the actual provider response. Fuel and manufacturing date were absent from the provider contract and response. The original VAHAN-based operational authorization and complete field mapping remain open. EC2 deployment and live activation remain disabled at the user's direction. See [provider assessment](vehicle-lookup-provider.md).

Earlier local checkpoint `5ec9377` verified simulated Cashfree responses. The focused review checked consent before the outbound request, QR authorization, fixed endpoints, credential handling, response allowlisting, uncertain-send reconciliation, rate limits and editable fields. It resolved stale OCR response and stale vehicle-prefill handling. Laravel passed all 210 tests and 2,784 assertions, JavaScript prefill regressions passed 2/2, Flutter analysis and 26 widget tests passed, and all 40 migrations were applied in isolated MySQL. The rebuilt APK matched the previous hash and cold-launched on the local emulator.

**Last verified staging runtime `7c41363`.** Deployment matched all 19 changed runtime files. The historical-record fingerprint before and after the additive migration matched, and all nine linked tasks were preserved. The controlled website and fake WhatsApp smoke checks completed successfully. This staging evidence predates the local Cashfree adapter.

The earlier review approved `1863025` for staging. The classification endpoint now rejects backward changes unless the exact pair is configured. The check uses the locked lead's current state. The same rule controls the Admin dropdown. The focused review checked role authorization, invalid and unlisted changes, transaction boundaries, audited changes and idempotent resubmission. The reviewed corrections cover unified task lifecycle and permissions, purchase acknowledgement in both journeys, Manager feedback alerts, geographic analysis and Dashboard accuracy. EC2 fingerprints matched Git for all 24 server files changed from `054d87e` through `68d572c`. The classification correction was subsequently deployed to staging after backup.

| Reviewed issue | Evidence |
| --- | --- |
| Task ownership after reassignment | Current lead team controls linked tasks. Regressions cover reads, completion and stale reminder suppression. Nine staging links matched their historical lead, assignee and completion state. |
| Purchase follow-up without a due-time rule | Both journeys create the follow-up and queue one acknowledgement per active consent. Tests cover replay, independent finance and drive responses, service window fallback and STOP. |
| Low rating or negative text | Tests cover positive and negative high-rated reviews, low scores, scoped recipients and duplicate webhook events. |
| Geographic reporting | Source and location aggregates include manual and missing locations and honor team filters. |
| Dashboard and drilldowns | Task counts use task assignee. Drive drilldowns use drive-event dates. IST boundary and current-team restrictions are tested. Staging aggregates reconciled with MySQL. |

**Scope verdict.** The reviewed release delta maps to client §§5–8 and §§13–14 plus supporting migration, audit and access controls. No unauthorized business feature was identified in that delta. Existing gated OTP, FCM, showroom roles and separately approved FAQ support retain their documented scope. Operational scripts and development tooling are outside the business feature count. This evidence does not establish a numerical repository-wide reverse-scope percentage.

**Completion.** The control inventory remains 84 implemented mandatory controls and five of six conditional controls (89/90 applicable), with 15/16 functional sections implemented. StampMitra provides genuine provider-hosted sandbox testing. Authorization for actual VAHAN-based retrieval, confirmed field coverage and operational activation remain external for AUD-QR-07. The six physical and live checks remain open.

**Section 15 clarification.** The client asked to remove the visible STOP prompt from chatbot replies. Revision `140dc2b` deployed that copy change. Remediation in `ce101cc` preserves typed STOP and corrects repeat suppression for senders without a lead.

## Remediation review

| Audit finding | Reviewed correction and verification |
| --- | --- |
| Repeat STOP after a released suppression | Unknown STOP shares the inbound keyword gate, serializes changes on the unique number row and records the event hash transactionally. Tests verify old-event replay, renewed suppression and a blocked greeting. |
| Welcome lost after temporary rejection | The signed webhook requests a retry only for explicit transient failures. An event lock, attempt cap and cache state prevent duplicate provider acceptance. Ambiguous sends are closed without automatic resend. |
| Missing Service contact | The notification records an encrypted, validated number for its assigned staff user. Tests cover both channels, duplicate submissions, role isolation and the guarded additive migration. The final focused review also identified the salesperson-only access path; assigned recipients can read the callback number and use the mobile call action. The staging owner and non-owner API smoke checks passed. |
| Commercial messaging | Existing business events are authoritative. Eligible notices pause without a mapping and resume in place with the original consent. Historical events recorded while disabled stay unsent. |
| Dashboard counts and reports | Shared filters cover historical bookings, Retail, accepted referrals, referral purchases and matching test-drive event counts. Tests check Admin and Manager scopes and IST dates. |
| Website chatbot | Nginx and the deployed routes are valid. The effective staging configuration has neither contact nor callback assignment, so the route deliberately returns 404. With process-local synthetic notices and existing active assignees, the page returned 200 and both flows completed. All synthetic data was rolled back. |

At the preceding staging checkpoint, full Laravel verification passed with 194 tests and 2,720 assertions on isolated MySQL. Flutter analysis and 26 widget tests passed. The staging APK rebuilt with the SHA-256 recorded in the staging report and cold-launched on the Android emulator.

## Historical evidence

The review of `64314df` identified stale access after reassignment, a missing alternate-journey follow-up, inconsistent assignee filtering and omitted event-date filters. Those findings led to `68d572c`. Earlier camera upload and GPS fallback fixes were tested with sample images and browser permission scenarios. Physical acceptance for those fixes is still outstanding.
