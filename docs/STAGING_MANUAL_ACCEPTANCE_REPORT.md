# Mahindra UDO staging acceptance

## Current local vehicle integration evidence

Checkpoint `5ec9377` adds the Cashfree Secure ID adapter and optional consented vehicle lookup in the QR form. Local checkpoint `8ba40af` adds StampMitra's authenticated developer sandbox. An approved synthetic RC lookup and failure scenarios have been verified through the QR route (33 assertions). The test data supplied manufacturer but no fuel or manufacturing date. The previous EC2 runtime evidence below is the last verified staging baseline, dated 18 December 2026. No new EC2 changes, real vehicle queries or live WhatsApp tests were made. Deployment remains disabled.

| Local verification | Result |
| --- | --- |
| Laravel full regression | 223 tests, 2,829 assertions, zero failures or errors on isolated MySQL. |
| Provider simulation | Synthetic RC success, invalid/not-found results, mismatches, consent/QR authorization, credential failure, timeouts, outage recovery and rate limits tested with stray HTTP requests blocked. |
| JavaScript prefill | 2/2 passed. Manual input is preserved and stale untouched prefilled values clear when the registration changes. |
| Flutter | At the preceding local checkpoint, static analysis passed; 26/26 widget tests passed. APK rebuilt, installed and cold-launched on the local Android emulator. Mobile source and build configuration are unchanged in the StampMitra checkpoint. |
| Database and hygiene | 40/40 applied migrations on the isolated test schema; rollback preflight, targeted Pint, PHP syntax, JS syntax and diff checks passed. No schema change was introduced by the provider integration. |
| Actual provider sandbox acceptance | Passed for StampMitra synthetic test records through the QR route. Authorized real-data retrieval and complete required field coverage remain pending. See [provider assessment](vehicle-lookup-provider.md). |

## Last verified EC2 deployment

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

## Outstanding physical acceptance

Zero of these six outstanding checks have a recorded pass for this release. Prior automated, browser and emulator results remain useful evidence. The outstanding-check denominator excludes already verified historical scenarios.

1. On a physical phone, scan the active salesperson QR and photograph a real plate using **Read plate**.
2. Verify the recognized registration can be edited and retains the edit.
3. Outdoors, grant location permission and acquire coordinates.
4. Submit with fresh consent and verify the resulting lead’s coordinates in staging MySQL.
5. Complete live C3b with the authorized recipient. Verify three decline responses produce one referral offer and one usable link.
6. After C3b, complete C3c. Send STOP and verify suppression and blocked subsequent sends.

Visit QR #54 returned HTTP 200 again during closure and included the plate and location controls. The first physical attempt showed the OCR unreadable-plate response (HTTP 422 in the handler). Successful recognition remains pending. Its recorded expiry is 17 December 2026 at 23:59:59 IST. If testing later, issue a fresh visit QR from the salesperson app. A whole-project live acceptance percentage would require a common acceptance run across all mandatory scenarios.

## Historical evidence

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
