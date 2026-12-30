# Mahindra UDO staging acceptance

## Latest Final v1.0 demo release (`0aef8b2`)

Synchronized backend and Android revision `0aef8b25dc5adca2f851d9f5bfc3a383585c9f81` was deployed to EC2 demo `https://43.204.238.130` on 28 December 2026 after creating verified backup `/var/backups/mahindra-field-0aef8b2.alKHSyTM` (`database.sql.gz` `61,784` bytes gzip-verified, 26 replaced runtime files, `previous-revision`, archived `Mahindra-UDO-ceadc14.apk`, and `rollback.sh`).

- **Runtime & artifact sync:** All **26 / 26** deployed runtime file SHA-256 hashes matched Git identically; `/var/www/mahindra-udo/REVISION` updated from `ceadc14a...` to `0aef8b25dc5adca2f851d9f5bfc3a383585c9f81`; `/var/www/udo-apk/Mahindra-UDO-0aef8b2.apk` (`163,150,857` bytes, SHA-256 `8cb1ec4df29a1c5eeedc5ea2aa68e7c5a4f0bf14a9040eeee5c5c954c42c27cd`) matched local `.local/phone-build/mahindra-udo-demo-0aef8b2.apk` (previous `.local/phone-build/mahindra-udo-demo-6e60ac2.apk` preserved as rollback artifact).
- **Health & live checks:** `nginx`, `php8.5-fpm`, `mysql`, `udo-queue`, and `udo-schedule.timer` verified `active`; public HTTPS returned `/up = 200`, `/login = 200`, `/admin/settings/targets = 302`, `/admin/travel-claims = 302`, `/api/v1/field-setup = 401`; live authenticated API confirmed `D03` standalone `field_work` GPS rejected (`HTTP 422`), `D05` `claim_policy` returned (`rate_per_km = '5.00'`), `D07` `requires_outcome` returned, and live server-rendered views confirmed `Stand classification`, `Record location on visits and test drives`, Warm gap warning on `/admin/settings/stand-thresholds`, and `Daily km` on `/admin/field-work`. All DB row counts preserved (`migrations = 49`), `0` Laravel ERROR/CRITICAL entries for the day, and all temporary `/32` SSH rules revoked.
- **Automated & physical acceptance:** Laravel PHPUnit passed **383 / 383 tests (4,894 assertions)**, Laravel Pint passed, JS tests passed **7 / 7**, Flutter passed **63 / 63 tests** with **0** `flutter analyze` issues, and `:app:compileDebugKotlin` succeeded. Prior physical Android handset suite (`PT-01`–`PT-12`) passed **12 / 12** on `mahindra-udo-demo-6e60ac2.apk` vs EC2 `b0775b9` (28 Dec 2026); quick handset verification on the rebuilt `0aef8b2` APK and live Meta Cloud API WhatsApp verification remain open before production go-live. [Requirements traceability](REQUIREMENTS_TRACEABILITY_MATRIX.md).

## Current demo release (historical `34d6dee`)

Runtime `34d6dee` passed deployment verification on 21 December 2026. The changed escalation service matched Git after the file and database backup. The read-only demo check verified an eligible manager is selected when the previous recipient is unavailable. Laravel passed 324 tests and 4,047 assertions. The escalation regression verified API eligibility, the active team recipient and exactly one D+2 notification. Demo D+1/D+2 operating settings remain unconfigured.

At runtime `492d329`, all nine changed file hashes matched after backup. Nginx, PHP-FPM, MySQL and the queue worker were active. The dashboard check matched appointment counts with Analytics, verified the filtered link and matched Pending, D+1 and D+2 totals to task drilldowns. Laravel passed 323 tests and 4,040 assertions. Android source is unchanged from `a05f232`. Flutter analysis and all 50 widget tests passed in the preceding review.

The demo login and public assistant returned HTTP 200. The assistant displayed the welcome and both callback options. The unauthenticated web Tasks route redirected to sign-in and the task API returned HTTP 401.

The demo uses Meta Cloud, the documented journey and driver-picked slots. The bulk flag is enabled. Automatic D+1 and D+2 are unconfigured. The recorded approved catalogue languages are English, Tamil, Kannada and Hindi. Active consent is English-only. Meta showed 45 regional templates and 15 revised English templates pending. Vehicle lookup uses the restricted StampMitra sandbox. The provider authorization request remains tracked as **#20644**.

The project owner reported that a physical phone opened a fresh stand-specific QR, recognized a real plate and allowed the registration field to be edited. The form was left unsubmitted. Remaining physical testing is deferred at the project owner's request. No customer messages were sent during this closure check. Live WhatsApp acceptance and production approvals remain open. [Acceptance checklist](#outstanding-physical-acceptance) · [Responsible owners](IMPLEMENTATION_HANDOVER.md).

## Historical callback closure release

Checkpoint `e47ca28753399fceb259f913a48d0c1b731bfe91` was deployed to the earlier EC2 staging environment. SSM command `9049e83a-790d-4663-87e2-f3887d79f332` completed after the validated database and runtime backup at `/var/backups/mahindra-e47ca28753399fceb259f913a48d0c1b731bfe91.rSRILO`. All 32 runtime hashes and the before/after historical fingerprint matched. The 40 applied migrations were unchanged. HTTPS login returned 200 and invalid QR returned 410.

The read-only inventory found seven active salesperson accounts eligible for mobile sign-in and two active administrator accounts eligible for web sign-in. Neither callback recipient has an approved designation in the available configuration. The public website assistant returns 404 while both destinations are unconfigured. Its effective welcome is “Welcome to Mahindra! How can we assist you today?”

With process-local synthetic recipients, the deployed assistant returned HTTP 200, showed Sales and Service, validated numbers and callback permission, routed one central Sales lead and one encrypted Service notification, and deduplicated replayed submissions. Unauthorized notification access was rejected. The owner could retrieve the callback number, and another staff account could not. The test blocked outbound messaging, granted no WhatsApp consent and rolled back its records. A configured destination with no eligible recipient is omitted from the menu.

Relevant regression selection passed 27 tests and 311 assertions, and the full isolated MySQL suite passed 227 tests and 2,884 assertions. Flutter and the APK were verified at the preceding checkpoint. This release changed two PHP runtime files and no mobile source.

To activate both callbacks, confirm an active Salesperson ID, an eligible Service recipient ID and approved callback notices for each. The Service assignee and notice are shared with the WhatsApp path. Approved company phone numbers are needed only for direct-call options. Set `UDO_WEBSITE_SALES_ASSIGNEE_ID`, `UDO_WEBSITE_SALES_NOTICE`, `UDO_SERVICE_CALLBACK_ASSIGNEE_ID` and `UDO_SERVICE_CALLBACK_NOTICE` after those assignments are approved. Optional direct contacts use `UDO_SALES_CONTACT` and `UDO_SERVICE_CONTACT`.

### Temporary callback routing verification

Read-only SSM command `1e0553e4-f6e0-4b49-a1fa-d9c7d2e063b6` confirmed seven eligible salespeople and two eligible admins, empty operational destinations and HTTP 404 on `/p/assistance`. SSM command `ec15c168-2543-41d7-9e95-68c81d0d8b24` passed 30 checks using process-local, staging-only selections. Sales went to Suresh (2). Website and simulated WhatsApp Service requests went to Admin (1). The controlled website returned HTTP 200, rendered both menus and the supplied notices, and offered callbacks only. The notices were “Thank you for your interest in Mahindra. Our sales team will contact you shortly.” and “Thank you for contacting Mahindra. Our service team will contact you shortly to assist you.”

The test verified phone validation and permission, Sales lead capture, replay protection, encrypted Service phone storage, and recipient-only access for both Service records. Website submissions created no WhatsApp consent or messages. The simulated WhatsApp Service flow used the shared recipient and required notice setting. Its confirmation used the application's built-in wording and was captured by the in-memory fake gateway. Temporary records and test tokens rolled back. The public route returned HTTP 404 after testing. Operational activation requires dealership approval of the destinations and copy.

## Previous vehicle sandbox release

Checkpoint `d4c30a1312bf3c1bfd873baa6846b3093b1c39d9` was deployed to EC2 `i-0768efb8735b21ab0` after backing up the runtime, caches and MySQL. The six physical and live WhatsApp checks remain deferred.

| Verification | Result |
| --- | --- |
| Runtime and backup | 12 changed and 19 inherited hashes matched. Backup `/var/backups/mahindra-d4c30a1312bf3c1bfd873baa6846b3093b1c39d9.YCoRqf` includes a validated compressed MySQL dump. SSM deployment command `6f2a3617-f866-4f08-a4cb-efded8e28f26` succeeded. |
| Data preservation | 40 migrations applied with no pending migrations or new schema changes. Equal pre/post historical fingerprint covering leads, follow-ups, test drives, referrals and staff notifications. Temporary synthetic QR, stand, visit and staff rows were rolled back. |
| Actual provider sandbox | Local Laravel smoke passed 33 assertions. Both deployed QR forms and CSRF-protected lookup routes returned a matching synthetic registration and manufacturer in an isolated application process. Returned fields were limited to the permitted set. |
| Credential handling | Root-only sandbox secret encrypted in transit using an ephemeral receiver key. The staging runtime, caches, public files and logs passed the exact-key scan. Local Git history, source and rebuilt APK passed the RC key-pattern scan. Public lookup remains disabled. |
| Health | Nginx, PHP-FPM, MySQL and the queue worker active. Public HTTPS login 200, invalid QR 410, website assistant 404 because there are no Sales or Service contacts or valid configured callback assignments. |
| Local regression | 225 Laravel tests and 2,874 assertions; focused selection 55 tests and 444 assertions. Fresh/upgrade migrations and rollback guards covered, with 40 applied locally. Targeted Pint, PHP lint, JS syntax, two JavaScript prefill tests and Git diff checks passed. |
| Mobile APK | Flutter analysis and 26 widget tests passed. Rebuilt APK hash `38362C8B5D8DCBC238A4CFB86EC46B75EF6E3D185E4FDD500FAB83A2F546CF0D` matches the previous emulator-tested artifact. |

## Previous verified EC2 deployment

| Item | Verified result |
| --- | --- |
| Runtime | EC2 `i-0768efb8735b21ab0`, Mumbai. On 18 December 2026, deployed `ce101cc` and the final callback delta `7c4136307cff745428edb09b4688bef0c5956f32` after backup. All 19 cumulative changed runtime file SHA-256 values matched Git. |
| Recovery point | `/var/backups/mahindra-ce101cc9fffe9fdab38e49eabef838e76716c0bf.dzW05A` contains the prior runtime files and validated compressed MySQL backup. Final controller backup: `/var/backups/mahindra-7c4136307cff745428edb09b4688bef0c5956f32.sBNfRp`. |
| Database | 40 applied migrations. The historic fingerprint encompassing lead, task, drive, referral and notification identifiers and key states matched before and after migration. Nine linked tasks preserved. |
| Dashboard | On EC2, bookings, accepted referrals, verified referral conversions and Retail counts matched their drilldown query results. Local Admin and Manager tests cover IST, stand, salesperson, classification and multiple drive events for one lead. |
| Health and API | Nginx, PHP-FPM, MySQL and queue worker active. Public HTTPS login returned 200 after deployment. The authenticated salesperson profile, dashboard, tasks and WhatsApp follow-ups returned 200; unauthenticated profile returned 401 and salesperson access to admin leads returned 403. The public /up path returned 404 during the earlier probe; service status and login/API checks establish availability. |
| Configuration | Documented journey on, client journey off, WhatsApp chatbot on. VAHAN disabled. Sales and Service contact numbers, notices and callback assignees are unconfigured. Website chatbot deliberately returns HTTP 404 until configured. |
| Controlled chatbot test | Process-local settings and fake gateway verified website page (HTTP 200), both menu options, sales capture without marketing consent, encrypted service contact with deduplication, temporary welcome rejection and successful retry, old-event deduplication, repeat STOP and subsequent blocked welcome. Synthetic database changes rolled back. The final mobile callback API additionally returned the callable contact for the assigned salesperson and hid it from the other staff account. |
| Reviewed test baseline | 194 Laravel tests and 2,720 assertions, all passed on isolated MySQL. Flutter analysis and 26 widget tests passed. APK rebuilt and installed with successful emulator cold launch. PHP lint, Pint, JS syntax and diff checks passed. |
| APK | `mobile/build/app/outputs/flutter-apk/app-debug.apk`. SHA-256 `38362C8B5D8DCBC238A4CFB86EC46B75EF6E3D185E4FDD500FAB83A2F546CF0D`. |

## Frozen sandbox verification

Final sandbox verification at `e47ca28` ran both complete QR routes in isolated local MySQL against StampMitra's published active and outage fixtures. Two cases passed 135 assertions. The read-only EC2 check `a4f42a33-d7d1-4e88-8c47-3d57e38b27fd` matched 13 runtime files, confirmed root-only credential permissions and verified that public lookup is disabled and the website chatbot destinations are still unconfigured. The sandbox verification is complete. Live VAHAN provenance and permitted dealership use remain pending in ticket **#20644**. [End-to-end evidence](vehicle-lookup-provider.md#end-to-end-qr-verification-at-e47ca28).

## Local Android candidate before staging approval

The latest local run on 19 December 2026 passed Flutter analysis, 45 Flutter tests, 19 targeted Laravel tests with 291 assertions and a debug APK build. The earlier Pixel emulator checks used synthetic leads and the fake messaging gateway. [Screenshots and APK details](ANDROID_IMPLEMENTATION_CLOSURE.md#local-android-verification-on-19-december-2026).

- [x] Widget and Laravel API tests verified that an unchanged historical stand survives a phone follow-up after deactivation. Assigning an active stand and explicitly clearing the assignment both succeed. A new assignment to an inactive stand is rejected.

- [x] Select Retail with no matching leads and verify the filter guidance. The unfiltered first-use state and a dashboard filter are also covered by widget tests.
- [x] Open both masked contact prompts in My Leads on the emulator and cancel. Widget tests exercise confirmed handoff with a mock launcher. Physical contact handoff remains pending.
- [x] Compare the selected stand's two booking totals with the API lists. Open today's card and verify one lead for a no-show followed by a rebooking. The unscheduled request stays out of both totals.
- [x] Select Retail, open the dashboard, select a stand and open Total Referrals. Confirm the list resets to All classifications and shows the same one referral credited to the referrer's stand.
- [x] Select Retail again and save a manual lead from the dashboard. Confirm the lead appears in My Leads and the API records no WhatsApp consent.

### Earlier local verification

On 19 December 2026 the local Android build passed Flutter analysis and all 40 tests after fixing the merged Lead Detail coordinate display. The Pixel emulator used Laravel and a disposable MySQL review schema. Both QR types, reissue, consent, replay and duplicate checks, visit attribution and check-out, owner-only lead access, location editing, admin-assigned tasks, manual intake without WhatsApp consent, notification ownership and token revocation passed. The app retained the synthetic GPS coordinates when a manual description was added. The preceding backend run passed 244 tests and 3,120 assertions. No live provider was activated. [Android closure and APK](ANDROID_IMPLEMENTATION_CLOSURE.md) · [Requirements](REQUIREMENTS_TRACEABILITY_MATRIX.md#android-salesperson-implementation-audit).

The earlier emulator evidence below covers the direct My Leads contact actions, full-screen QR and India-time changes retained by this candidate.

- My Leads opened the Android dialer with a reserved test number after confirmation. The WhatsApp prompt cancelled cleanly, and the widget fake verified the external WhatsApp URI without message text. No call, WhatsApp message or SMS was sent. [My Leads](ui-review/mobile-final-acceptance/my-leads-contact-and-ist.png) · [Dialer confirmation](ui-review/mobile-final-acceptance/dialer-confirmation.png) · [WhatsApp confirmation](ui-review/mobile-final-acceptance/whatsapp-confirmation.png).
- The emulator rendered General and stand-specific QR codes. General QR reissue returned a new ID, and the stand QR retained the stand, salesperson, and issue and expiry times. Widget tests also check portrait, landscape, four-module quiet space, visit QR reissue and a failed reissue after revocation. [General QR](ui-review/mobile-final-acceptance/general-qr-fullscreen.png) · [Stand QR](ui-review/mobile-final-acceptance/stand-qr-fullscreen.png) · [Stand metadata](ui-review/mobile-final-acceptance/stand-qr-metadata.png).
- With the emulator configured for `America/Los_Angeles`, the fixture timestamp `2026-12-04T18:30:00Z` appeared as 5 December at 12:00 AM IST on the lead list, detail, Due today task list and notification. The fixture recorded the `status=today` request. [Lead Detail](ui-review/mobile-final-acceptance/india-time-lead-detail.png) · [Due today](ui-review/mobile-final-acceptance/india-time-tasks.png) · [Notification](ui-review/mobile-final-acceptance/india-time-notification.png).

Earlier fixture-only APK SHA-256 `086D9E167F8294FA3FB5705FB4A06CF2CD2227AF24B6298443A4E306309F6D11`.

The lab run and the staging release have separate acceptance status. The application paths for an Android build connected to staging, a physical phone, and a live authorized WhatsApp recipient remain subject to the checks below.

| Physical Android check | Status | Acceptance evidence required |
| --- | --- | --- |
| My Leads contact actions | Pending manual acceptance | Verify recipient confirmation, dialer handoff, installed WhatsApp handoff, and safe behavior for masked or withdrawn numbers. Use authorized test records and complete no call or message as part of the handoff check. |
| General and stand-specific QR | Stand-specific scan reported successful by the project owner | General QR, saved attribution, reissue and invalidation, and a scan in sunlight remain open under original §11. |
| India date and time | Pending staging acceptance | Verify tasks near Kolkata midnight appear under the correct Due today filter, and compare clocks on lead, visit, QR and notification displays with the stored UTC values. |
| GPS-only lead location display | Verified locally. Physical validation pending. | Android shows the valid coordinate pair separately from the editable description. On staging, capture an outdoor location and compare the APK, admin detail and database before and after a manual edit. See MOB-044. |

## Outstanding physical acceptance

The project owner reported passes for the camera and on-form editing checks. The form was left unsubmitted, so server persistence still needs verification. Prior automated, browser and emulator results remain useful evidence.

1. On a physical phone, scan the active salesperson QR and photograph a real plate using **Read plate**. Reported passed by the project owner.
2. Verify the recognized registration can be edited and retains the edit on the form. Reported passed by the project owner.
3. Outdoors, grant location permission and acquire coordinates.
4. Submit with fresh consent and verify the resulting lead’s coordinates in staging MySQL.
5. Complete live C3b with the authorized recipient. Verify three decline responses produce one referral offer and one usable link.
6. After C3b, complete C3c. Send STOP and verify suppression and blocked subsequent sends.

Issue a fresh visit QR from the salesperson app when acceptance resumes. A whole-project live acceptance percentage requires a common acceptance run across the applicable scenarios.

## Historical evidence

Visit QR #54 previously returned HTTP 200 with plate and location controls. The first physical attempt showed an unreadable-plate response (HTTP 422), with no successful camera recognition recorded. Its recorded expiry was 17 December 2026 at 23:59:59 IST.

Prior staging baseline on 17 December (archival):

| Item | Recorded result |
| --- | --- |
| Runtime | EC2 instance `i-0768efb8735b21ab0`, Mumbai. The classification correction `1863025` was deployed after backup. All four changed runtime file hashes matched that commit. The staging reversal allowlist is empty. All 24 changed server files match Git blobs at `68d572c7b746023888808228b107c1243346245d` by SHA-256. |
| Recovery point | Classification release backup `/var/backups/mahindra-186302583f5347b1c1179f1dc30d1f7ef950f3a6.u912K4FR`. Prior release backup `/var/backups/mahindra-68d572c7b746023888808228b107c1243346245d.lrK1lnpU`. |
| Database | 39 applied migrations. All nine linked tasks match the original lead, assignee and completion state. |
| Dashboard | 23 leads, 12 drive requests, four confirmations, 12 scheduled, two accepted referrals, four open tasks. Zero bookings, purchases, referral conversions, D+1 and D+2. Two ratings averaged 3.5. Stand and salesperson lead counts matched MySQL. |
| Health and API | Release checks passed for Nginx, PHP-FPM, MySQL, worker and scheduler. HTTPS login returned 200. Authenticated profile, tasks and WhatsApp follow-ups returned 200. |
| Configuration | Cloud WhatsApp, documented journey on, alternate journey off, local-password staff auth, driver-picked slots. Bulk, WhatsApp chatbot and VAHAN disabled. Website assistance availability depends on configured contacts or assignees. |
| Controlled chatbot test | On EC2, process-local Sales/Service settings produced HTTP 200 for welcome and both menu selections. Website and WhatsApp sales capture and service callbacks passed with a fake outbound gateway and a rolled-back transaction. No live recipient was contacted. |
| Reviewed test baseline | 187 Laravel tests, 2,620 assertions, 25 Flutter widget tests. Flutter analysis, APK build and emulator cold launch passed. PHP lint, Pint, JS syntax and diff checks passed. |


Earlier staging runs recorded physical sign-in, QR-to-lead capture and selected WhatsApp, booking and rating paths. The prior migration rehearsal restored an isolated backup and preserved historical task remarks and completion. Production-scale recovery and production provider acceptance remain separate release gates.
