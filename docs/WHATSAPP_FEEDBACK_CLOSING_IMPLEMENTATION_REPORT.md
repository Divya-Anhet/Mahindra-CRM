# WhatsApp closing after test-drive feedback

## Journey change

The previous implementation treated the Finance question or the referral thank-you as the end of the enquiry. The local DEF-02 patch moved the Finance trigger to the customer's answer. That still ended the accepted test-drive path before attendance and feedback.

The accepted test-drive path for QR and General QR leads now runs through attendance, feedback invitation, valid rating, database commit and immediate queue dispatch of the existing closing message. English and Tamil use the existing closing copy and configuration. Selecting a star still offers the existing optional comment. A valid text rating also closes the feedback flow, including the legacy rating format when that journey is enabled. Invalid, skipped or comment-only feedback leaves this path open. The existing early referral and decline branches remain available.

## Implementation and review

| File | Change or evidence |
| --- | --- |
| [WhatsAppJourney](../app/Services/WhatsAppJourney.php) | Queues closing after valid text or interactive feedback. Scopes the closing to the test drive and the active consent. Recognizes a sent closing when the same customer later opens the Sales and Service menu. |
| [WhatsAppCustomerJourney](../app/Services/WhatsAppCustomerJourney.php) | Uses the same trigger when the legacy journey saves its first valid rating. |
| [OutboundMessageService](../app/Services/OutboundMessageService.php) | Reuses the existing customer-session queue, dispatches after commit and can requeue a definitively failed closing under a row lock. |
| [SendWhatsAppMessageJob](../app/Jobs/SendWhatsAppMessageJob.php) | Rechecks the applicable consent before sending and preserves the existing referral completion check. |
| [FollowUpAndClosingMessageTest](../tests/Feature/FollowUpAndClosingMessageTest.php) | Covers Finance responses, both languages, invalid and repeated feedback, rollback, retry, re-enrollment and later sales operations. |
| [WhatsAppAndTestDriveTest](../tests/Feature/WhatsAppAndTestDriveTest.php) | Covers the signed webhook path and the optional comment. |
| [WhatsAppJourneyConcurrencyTest](../tests/Feature/WhatsAppJourneyConcurrencyTest.php) | Checks that competing submissions produce one feedback closing and one escalation. |
| [Requirements traceability matrix](REQUIREMENTS_TRACEABILITY_MATRIX.md) | Records the client clarification against R10. |

Feedback and the closing log are written in the inbound transaction. The existing job dispatches after commit without an added delay. Lead and test-drive locks serialize competing feedback submissions. The existing unique message-log key prevents a second queued closing for the same drive and consent. The worker rechecks the WhatsApp conversation window, recipient, suppression and consent. A known retryable send failure uses the existing job retry policy. Re-invoking the closing after a definitive failure can reuse that row when no provider receipt or in-flight send exists. An optional comment after a valid rating can exercise the same recovery check. An uncertain provider outcome remains protected against an automatic duplicate. Provider delivery and read events continue to determine those statuses.

Closing is a messaging action. Lead status, classification and attribution are managed through existing sales operations. The regression scenario uses the same lead to record advance, confirm an order and verify a purchase after closing, and checks the outbound notification for each event.

## Local verification

- The independent review was approved for staging. Release verification covered the QR-source guard, recovery after definite failure and preservation of uncertain provider outcomes.
- Focused Laravel release run passed with 33 tests and 378 assertions. It covered the feedback paths, signed replies and concurrent submissions.
- Full Laravel release regression passed with 411 tests and 5,269 assertions on isolated MySQL. Both runs finished without failures, errors or skips.
- An earlier broader run exposed a stale lead fixture in the second-drive case and timed out in an existing catalogue concurrency case. Refreshing the fixture corrected the second-drive setup. Both catalogue concurrency cases passed on rerun.
- Laravel Pint check, PHP syntax checks and `git diff --check` passed. The application changes are in Laravel, so Flutter and JavaScript suites were outside this patch.

## Staging acceptance after approval

1. Use an authorized demo recipient with active consent. Complete the accepted test-drive flow and record attendance. Run the scenario in both English and Tamil.
2. Verify that answering Finance leaves the feedback path open and that the correct feedback invitation arrives.
3. Choose a valid star rating. Confirm the test drive contains the rating and feedback timestamp in the CRM or database.
4. Verify the closing text on the phone and compare the feedback commit, CRM dispatch, provider acceptance and delivery timestamps. Record each timestamp available.
5. Repeat the same rating or replay its test webhook. Verify a single closing row and a single customer-visible closing. Confirm an optional comment can still be saved.
6. Open the same lead in the CRM. Check that classification and lifecycle status were preserved by the closing.
7. Record advance received through the existing authorized staging workflow.
8. Confirm the order through that workflow.
9. Verify the purchase against a demo invoice.
10. Verify each configured sales notification and its provider delivery evidence.

Live delivery timing and physical-device acceptance remain pending.
