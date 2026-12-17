# Mahindra UDO staging acceptance

| Item | Verified result |
| --- | --- |
| Runtime | EC2 instance `i-0768efb8735b21ab0`, Mumbai. The classification correction `1863025` was deployed after backup. All four changed runtime file hashes matched that commit. The staging reversal allowlist is empty. All 24 changed server files match Git blobs at `68d572c7b746023888808228b107c1243346245d` by SHA-256. |
| Recovery point | Classification release backup `/var/backups/mahindra-186302583f5347b1c1179f1dc30d1f7ef950f3a6.u912K4FR`. Prior release backup `/var/backups/mahindra-68d572c7b746023888808228b107c1243346245d.lrK1lnpU`. |
| Database | 39 applied migrations. All nine linked tasks match the original lead, assignee and completion state. |
| Dashboard | 23 leads, 12 drive requests, four confirmations, 12 scheduled, two accepted referrals, four open tasks. Zero bookings, purchases, referral conversions, D+1 and D+2. Two ratings averaged 3.5. Stand and salesperson lead counts matched MySQL. |
| Health and API | Release checks passed for Nginx, PHP-FPM, MySQL, worker and scheduler. HTTPS login returned 200. Authenticated profile, tasks and WhatsApp follow-ups returned 200. |
| Configuration | Cloud WhatsApp, documented journey on, alternate journey off, local-password staff auth, driver-picked slots. Bulk, WhatsApp chatbot and VAHAN disabled. Website assistance availability depends on configured contacts or assignees. |
| Controlled chatbot test | On EC2, process-local Sales/Service settings produced HTTP 200 for welcome and both menu selections. Website and WhatsApp sales capture and service callbacks passed with a fake outbound gateway and a rolled-back transaction. No live recipient was contacted. |
| Reviewed test baseline | 187 Laravel tests, 2,620 assertions, 25 Flutter widget tests. Flutter analysis, APK build and emulator cold launch passed. PHP lint, Pint, JS syntax and diff checks passed. |
| APK | `mobile/build/app/outputs/flutter-apk/app-debug.apk`. SHA-256 `9E8EA76C317F8A3DC1F1F6E8D109E1CF04AC68D53095A389E5C02399E7398570`. |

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

Earlier staging runs recorded physical sign-in, QR-to-lead capture and selected WhatsApp, booking and rating paths. The prior migration rehearsal restored an isolated backup and preserved historical task remarks and completion. Production-scale recovery and production provider acceptance remain separate release gates.
