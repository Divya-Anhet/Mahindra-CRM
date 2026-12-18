# Android delivery and acceptance review

Branch: `Anees-Crm`. Reviewed application dependency: `e47ca28` on staging. The local Android review includes the previously completed stand discovery, visit summary, activity, direct contact, QR display and IST work plus the location and task-session corrections below. The commit containing this report records the reviewed Android source.

## Requirements and findings

The reference set is the 18-page **CAI Mahindra UDO Development Requirements**, the five-page **UDO Mahindra Final Change Requirements for the Development Team**, the available **UDO Mahindra Implementation Plan**, the rollout and API contracts, and the repository's UI/design and review rules. The separately named `CAI_Mahindra_UDO_MVP_Plan.pdf` was absent from the supplied project documentation and Git history. The implementation plan in Markdown is the available planning reference. The [Android control table](REQUIREMENTS_TRACEABILITY_MATRIX.md#android-salesperson-implementation-audit) and the shared AUD rows above it record the requirements, sources, implementation, evidence and dependencies.

| Finding | Resolution and evidence |
| --- | --- |
| Final PDF §13, MOB-044. A QR lead with saved GPS and no description showed Unrecorded in Android. | Lead Detail prefers the normalized manual description and falls back to a finite, in-range coordinate pair returned by the existing API. A partial or malformed pair is omitted. The app requests no new device permission and adds no endpoint, logging, or outbound location transmission. The owner-scoped API, manual update and admin lead page all preserve the same coordinates. |
| Original §§7.1, 15 and final PDF §6. An immediate task refresh failure could escape the widget's error handling, and an expired token on the task screen or editor could leave the user trying a stale session. | Failed requests can be retried and the authorized task route propagates a 401 to the existing sign-out and secure-storage cleanup. Regression tests cover load retry, expired reload, expired update and no saved change on denial. |
| Final PDF §4, MOB-041. The owner could not update a phone lead when the number was masked. | Android compares the authenticated staff ID with the existing lead assignee ID. The owner can update the details and phone follow-up status without sending or revealing the masked number. The server's existing owner check remains authoritative. Widget and API tests cover owner edits, hidden contact actions, and denied access. |
| Original §§5.1, 7.1, 10–11. Visit check-in, check-out and QR revocation. | Check-in remains available in Android. Check-out is supported by the owner-scoped visit API and revokes the active visit QR. The approved navigation removes an End visit control from the Visits list. |
| Original §§7.1, 9, 11. Direct contact, QR presentation and IST. | Existing contact permissions, confirmation and a fresh lead access check guard dialer/chat handoff. The full-viewport QR view fits narrow and landscape layouts. Tasks, visits, alerts, QR metadata, and activity use India time or the server's India-time labels. |

The final source review checked lead/token authorization, the public QR consent boundary, deduplication and reissue, scoped notifications and tasks, optional device permissions, configuration flags and secret handling. Flutter screens were checked against the shared layout, touch targets and error states. The profile, narrow layout and contact/QR evidence from the preceding local revision remains linked in the [acceptance checklist](STAGING_MANUAL_ACCEPTANCE_REPORT.md). Formal screen-reader and physical-device QR checks remain pending. The implementing assistant performed the final review in a separate pass. A second reviewer has not signed off.

## Regression and integration evidence

| Verification | Evidence |
| --- | --- |
| Flutter analysis and regression | Zero analyzer issues and 39 widget tests passed. The new cases cover GPS-only, manual, combined, malformed and missing locations, task retry and expiration, and phone follow-up while a lead number is masked. A legacy test double was corrected to return a masked value on edits that omit the phone field. |
| Focused Laravel QR, visits, authentication, OTP and operations | 24 tests and 426 assertions passed on the isolated test schema. The QR location regression checks the seller response, manual-location update preserving both coordinates, denied access for another seller, and the authorized admin page. |
| Full Laravel regression | 227 tests and 2,898 assertions passed. The disposable integration database also applied all 40 existing migrations from an empty schema. |
| Android through Laravel, MySQL and Admin CRM | Both QR types were issued from the emulator. The real public form rejected missing consent, accepted a new lead, treated a replay as the same submission and rejected a duplicate number. General reissue revoked the original URL. A stand QR kept the visit and stand attribution, and check-out revoked its token. The same GPS-only lead appeared in Android, the authorized API and Admin CRM. Editing its location in Android preserved the GPS pair. The emulator submitted a manual lead without granting WhatsApp consent and updated a task assigned through Admin. The API rejected cross-user lead and notification access and rejected a bearer token after logout. The final APK updated the masked phone lead in Android and the Admin CRM showed the saved follow-up status. |
| Debug build | Local emulator artifact `.local/android-closure/mahindra-udo-local-integration-debug.apk`, SHA-256 `4EAF0470200713A4167CD52B67B8BB3C1EC0DD79C3026F9CA618FFB76ADA2BC7`. This APK is built for `http://10.0.2.2:8392`. |
| Provider test boundaries | Meta, SMS and OTP coverage use fake gateways in automated tests. StampMitra's authenticated synthetic sandbox baseline is separately documented. The live VAHAN authorization and dealer-use conditions are pending in ticket #20644. No external provider was activated during this review. |

The real local HTTP run used a fresh loopback-only MySQL database, normal Laravel authentication and CSRF-protected forms, and synthetic records. The final APK opened the edited phone lead from its notification and showed the saved follow-up without WhatsApp consent. The GPS lead screenshot shows the expected local welcome failure because the disposable environment has no template mapping. The recorded error code is `template_unmapped`. The regression suite contains the separate fake-gateway WhatsApp success and STOP cases. [GPS-only Android lead](ui-review/mobile-laravel-integration/laravel-gps-only-lead.png) · [Manual location takes precedence](ui-review/mobile-laravel-integration/laravel-manual-location-preferred.png) · [General QR](ui-review/mobile-laravel-integration/laravel-general-qr.png) · [Stand QR](ui-review/mobile-laravel-integration/laravel-stand-qr.png) · [Task round trip](ui-review/mobile-laravel-integration/laravel-task-roundtrip.png) · [Manual intake](ui-review/mobile-laravel-integration/laravel-manual-lead.png) · [Masked phone follow-up](ui-review/mobile-laravel-integration/laravel-phone-follow-up.png) · [Notification inbox](ui-review/mobile-laravel-integration/laravel-notification-inbox.png).

## Staging procedure and rollback

1. Wait for explicit staging approval. Confirm the EC2 runtime revision, trusted HTTPS URL, mobile auth mode, existing test recipients and their authorization. Record the database migration status, health and backup references before any change. Keep provider tokens and signing credentials in the approved private store.
2. Review the runtime diff against the deployed baseline. This candidate changes Android source and regression tests. It adds no Laravel runtime or database migrations. If runtime and schema match the verified baseline, deploy only an approved staging APK.
3. From `mobile/`, build a separate staging artifact with the approved host and auth mode. Use the current staging test signing identity and record the APK SHA-256 and source revision. Build defines contain the host and mode only.

   ```powershell
   flutter pub get
   flutter build apk --debug --dart-define=UDO_API_BASE_URL=https://13.204.201.20 --dart-define=UDO_AUTH_MODE=local-password
   Get-FileHash -Algorithm SHA256 build/app/outputs/flutter-apk/app-debug.apk
   ```

   Use `UDO_AUTH_MODE=otp` only after the approved staging provider is configured and verified. The password mode is the existing staging test mode. Production distribution requires the approved Android release signing and versioning process.

4. Install on an authorized staging phone. Verify login, profile, logout, QR validity, capture, role isolation, and the same lead and task in the APK and admin portal. Use approved synthetic data. Compare the results against the [acceptance checklist](STAGING_MANUAL_ACCEPTANCE_REPORT.md).
5. If the Android candidate fails, stop distribution and reinstall the archived previous staging APK using its verified signing identity and compatible version. The previous emulator APK backup SHA-256 is `38362C8B5D8DCBC238A4CFB86EC46B75EF6E3D185E4FDD500FAB83A2F546CF0D`. Preserve test evidence and inspect mobile/API logs for the failed path. APK-only rollback requires no database restore. If a later approved deployment changes backend runtime, roll it back from its pre-deploy runtime backup and confirm the matching schema before restoring traffic.

## Physical acceptance and external approvals

- Use separate salesperson and driver phones. Check both General and stand-specific QR in normal light and sunlight. Confirm attribution, expiry and previous-token rejection after reissue. Under weak network conditions, verify recovery without duplicate leads.
- Open My Leads contact actions on a physical phone. Verify confirmation, cancellation and the native dialer/installed WhatsApp handoff with an authorized synthetic contact. Stop at the handoff before placing a call or sending a message unless separately authorized.
- Verify the six shared scenarios in order. Capture a real plate, edit the recognized number, acquire outdoor GPS, verify coordinates in staging MySQL with fresh consent, complete the live three-decline referral deduplication check, then complete live STOP suppression. Use the [shared checklist](STAGING_MANUAL_ACCEPTANCE_REPORT.md#outstanding-physical-acceptance).
- Keep StampMitra public lookup disabled until written permission covers VAHAN data provenance, dealership use, approved fields and production limits. Confirm SMS provider credentials and live OTP if selected. Verify Meta templates, sender, webhook, test-recipient authorization and client decisions for callback owners, showroom/booking rules, escalation timing and payout settings before operational activation.

## Release verdicts

- **Implementation:** Confirmed local defects in the reviewed Android scope are corrected. The requirement matrix still identifies approval-dependent features and provider-dependent integration. The missing named MVP PDF limits claims about that separate document.
- **End-to-end acceptance:** Controlled Android-to-Laravel-to-MySQL-to-Admin integration passed. Physical-device and live-provider acceptance remain open.
- **Production readiness:** Pending release approval, physical acceptance and the production provider and operating decisions above. Staging deployment awaits explicit approval.
