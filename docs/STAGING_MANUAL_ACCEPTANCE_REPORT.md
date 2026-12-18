# Mahindra UDO staging acceptance

## Callback closure release

Checkpoint `e47ca28753399fceb259f913a48d0c1b731bfe91` is deployed to EC2. SSM command `9049e83a-790d-4663-87e2-f3887d79f332` completed after the validated database and runtime backup at `/var/backups/mahindra-e47ca28753399fceb259f913a48d0c1b731bfe91.rSRILO`. All 32 runtime hashes and the before/after historical fingerprint matched. The 40 applied migrations were unchanged. HTTPS login returned 200 and invalid QR returned 410.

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

The latest local candidate adds the GPS-only Lead Detail fallback, fixes task retry and expired sessions, and restores the owner's phone follow-up editor when number masking is enabled. Flutter analysis passed with zero issues, all 39 widget tests passed, and Laravel passed 227 tests and 2,898 assertions. A local emulator run used the real Laravel API and a disposable MySQL database. It verified both QR types, public consent and duplicate handling, staff scope, GPS and manual location in the same record, the Admin-to-Android task round trip, and the masked phone follow-up. No provider was activated. [Android closure and APK](ANDROID_IMPLEMENTATION_CLOSURE.md) · [Requirements](REQUIREMENTS_TRACEABILITY_MATRIX.md#android-salesperson-implementation-audit).

The earlier emulator evidence below covers the direct My Leads contact actions, full-screen QR and India-time changes retained by this candidate.

- My Leads opened the Android dialer with a reserved test number after confirmation. The WhatsApp prompt cancelled cleanly, and the widget fake verified the external WhatsApp URI without message text. No call, WhatsApp message or SMS was sent. [My Leads](ui-review/mobile-final-acceptance/my-leads-contact-and-ist.png) · [Dialer confirmation](ui-review/mobile-final-acceptance/dialer-confirmation.png) · [WhatsApp confirmation](ui-review/mobile-final-acceptance/whatsapp-confirmation.png).
- The emulator rendered General and stand-specific QR codes. General QR reissue returned a new ID, and the stand QR retained the stand, salesperson, and issue and expiry times. Widget tests also check portrait, landscape, four-module quiet space, visit QR reissue and a failed reissue after revocation. [General QR](ui-review/mobile-final-acceptance/general-qr-fullscreen.png) · [Stand QR](ui-review/mobile-final-acceptance/stand-qr-fullscreen.png) · [Stand metadata](ui-review/mobile-final-acceptance/stand-qr-metadata.png).
- With the emulator configured for `America/Los_Angeles`, the fixture timestamp `2026-12-04T18:30:00Z` appeared as 5 December at 12:00 AM IST on the lead list, detail, Due today task list and notification. The fixture recorded the `status=today` request. [Lead Detail](ui-review/mobile-final-acceptance/india-time-lead-detail.png) · [Due today](ui-review/mobile-final-acceptance/india-time-tasks.png) · [Notification](ui-review/mobile-final-acceptance/india-time-notification.png).

Earlier fixture-only APK SHA-256 `086D9E167F8294FA3FB5705FB4A06CF2CD2227AF24B6298443A4E306309F6D11`.

The lab run and the staging release have separate acceptance status. The application paths for an Android build connected to staging, a physical phone, and a live authorized WhatsApp recipient remain subject to the checks below.

| Physical Android check | Status | Acceptance evidence required |
| --- | --- | --- |
| My Leads contact actions | Pending manual acceptance | Verify recipient confirmation, dialer handoff, installed WhatsApp handoff, and safe behavior for masked or withdrawn numbers. Use authorized test records and complete no call or message as part of the handoff check. |
| General and stand-specific QR | Pending manual acceptance | On two phones, scan both codes and verify the intended registration page and attribution. Reissue and confirm the prior token is rejected. Include a scan in sunlight, per original §11. |
| India date and time | Pending staging acceptance | Verify tasks near Kolkata midnight appear under the correct Due today filter, and compare clocks on lead, visit, QR and notification displays with the stored UTC values. |
| GPS-only lead location display | Implemented locally. Physical validation pending. | Android displays the saved pair when no manual description is available. On staging, submit a GPS-only lead and compare the APK, admin detail and saved coordinates. See MOB-044. |

## Outstanding physical acceptance

Zero of these six outstanding checks have a recorded pass for this release. Prior automated, browser and emulator results remain useful evidence. The outstanding-check denominator excludes already verified historical scenarios.

1. On a physical phone, scan the active salesperson QR and photograph a real plate using **Read plate**.
2. Verify the recognized registration can be edited and retains the edit.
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
