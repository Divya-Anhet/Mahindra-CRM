# Mahindra UDO task management remediation

This report covers Section 6 of the Final Change Requirements and R09 of Final v1.0, dated 24 December 2026. The local work starts from `Anees-Crm` revision `a125daa`. Staging and client acceptance remain open.

| Item | Baseline reproduction and cause | Correction and local evidence |
| --- | --- | --- |
| FIX-01 · R09 | A pending callback stayed with its former salesperson after customer allocation. A repeat request returned the open row without updating its ownership. | Reallocation transfers the same open customer-request task, records both owners in the audit history and notifies the new salesperson. Repeat requests also repair stale ownership. Completed and manual tasks retain their assignee. Tests cover web and API visibility, repeat requests, return to a previous owner and real MySQL contention in both execution orders. [Customer allocation](../app/Services/CustomerAllocations.php#L37) · [Follow-up service](../app/Services/FollowUpTasks.php#L102) · [Concurrency test](../tests/Feature/WhatsAppJourneyConcurrencyTest.php#L526) |
| FIX-02 · R09 | Submitting a website Sales request for an unsuppressed Lost lead displayed “Sales will call” although the follow-up service returned no task. Both website entry points treated submission as success. | The direct form and chatbot confirm the callback only after the service returns an actionable task. Lost and suppressed requests receive a neutral unavailable message. A new website capture rolls back if task assignment fails. Tests cover existing and new leads, reuse, suppression, unchanged consent and lifecycle, and task-assignment failure. [Website controller](../app/Http/Controllers/PublicAssistanceController.php#L28) · [Chatbot service](../app/Services/ChatbotFlowService.php#L190) · [Phone enquiry transaction](../app/Services/LeadCaptureService.php#L258) |
| FIX-03 · §6 | An unlinked WhatsApp follow-up for a team lead produced one row in the manager's Tasks list and zero on the dashboard. The dashboard scoped by assigned staff while the list scoped by lead team. | Both use the same unlinked WhatsApp visibility scope, including the lead-team boundary for managers. The existing linked-task scope continues to apply. Tests cover the pending drill-down count, lead-team isolation and linked-task regression behaviour. [Scope](../app/Models/WhatsAppFollowUpTask.php#L34) · [Dashboard](../app/Http/Controllers/DashboardController.php#L122) · [Tasks](../app/Http/Controllers/FollowUpTaskController.php#L79) |
| FIX-04 · R09 | Admin could complete a customer follow-up with an outcome before the assigned salesperson recorded one. The service checked the presence of remarks without checking the actor's role and assignment. | The task service enforces the assigned active salesperson and a nonblank outcome. Web status controls omit completion for supervisors on these tasks, and the existing Android API workflow submits the salesperson's outcome. Admin completion of other task types remains available. Tests cover Admin, Manager, another salesperson, blank outcome, valid completion and same-task status parity. [Authorization](../app/Models/FollowUpTask.php#L51) · [Update service](../app/Services/FollowUpTasks.php#L238) · [Web controls](../resources/views/master/tasks/index.blade.php#L115) |
| FIX-05 · §6 | Lead Details rendered “Due” before an empty timestamp on unscheduled tasks. | Lead Details displays “No due date” or the actual IST due date, alongside the same status and salesperson. Both variants are covered by the feature tests. [Lead Details](../resources/views/master/leads/show.blade.php#L160) |

## Daily tasks on Android

Section 6 asks the app to show “daily assigned tasks and pending tasks” without defining a separate assignment-day filter. **Due today** filters on deadlines within the current IST day. A task assigned today and due tomorrow appears in **Pending and delayed** when open. The Android screen also offers **Overdue**, **Completed**, and **Escalated**. If the client requires **Assigned today**, agree which reassignment events count and use the latest assignment timestamp. [Android task screen](../mobile/lib/screens/tasks_screen.dart#L74) · [API date filters](../app/Http/Controllers/FollowUpTaskController.php#L34)

## Review and compatibility

Reassignment and callback creation share the lead → customer → task lock order. A two-connection test initially exposed the opposite lock order. The corrected test waits for MySQL to show the worker's contending lead query and checks that both orders leave one open task with the current owner. Each reassignment is audited and gets a distinct notification occurrence. WhatsApp Sales keeps its existing event-specific notice, including when an existing request moves to a configured backup.

The changes require no schema migration, APK rebuild, new dependency or task API response field. Permission checks run server-side at the task update boundary. The web chatbot retains its response envelope and returns acknowledgement copy that reflects the outcome. The review also checked lifecycle and suppression boundaries, snapshot reads under MySQL, dashboard filtering and deduplication, and kept unrelated project functionality outside the change.

## Independent review approval

The deployment brief records approval after four additional corrections. Reallocation reconciles open callbacks even when the lead already has the target salesperson. Task-specific outcome checks run after task visibility is enforced, and supervisors cannot reopen completed R09 tasks or replace their outcomes. Unknown-user WhatsApp Sales capture rolls back when no task is assigned. Both web task views identify unscheduled tasks explicitly.

The independent review reported 424 Laravel tests and 5,401 assertions, 53 focused tests and 713 assertions, and 13 MySQL concurrency tests and 97 assertions. It also reported 65 passing Flutter tests, zero Flutter analyzer issues, nine passing JavaScript tests, and passing Pint, PHP syntax and Git diff checks. The verification results below record the earlier local remediation run.

## Modified files

- Controllers: `app/Http/Controllers/DashboardController.php`, `app/Http/Controllers/FollowUpTaskController.php`, and `app/Http/Controllers/PublicAssistanceController.php`.
- Request validation: `app/Http/Requests/FollowUpTaskRequest.php`.
- Models: `app/Models/FollowUpTask.php` and `app/Models/WhatsAppFollowUpTask.php`.
- Services: `app/Services/ChatbotFlowService.php`, `app/Services/CustomerAllocations.php`, `app/Services/FollowUpTasks.php`, `app/Services/LeadCaptureService.php`, `app/Services/OperationsNotifications.php`, and `app/Services/WhatsAppCustomerJourney.php`.
- Views: `resources/views/master/leads/show.blade.php`, `resources/views/master/tasks/index.blade.php`, and `resources/views/public/assistance.blade.php`.
- Tests: `tests/Feature/FollowUpAndClosingMessageTest.php`, `tests/Feature/TaskManagementRemediationTest.php`, and `tests/Feature/WhatsAppJourneyConcurrencyTest.php`.
- Documentation: `docs/REQUIREMENTS_TRACEABILITY_MATRIX.md` and `docs/TASK_MANAGEMENT_REMEDIATION_REPORT.md`.

## Verification and remaining acceptance

- Focused Laravel regression suite: 12 tests and 156 assertions passed. It covers reassignment, stale ownership, website acknowledgement, fallback and suppression, manager drill-down counts, role-restricted closure, and the IST date boundary.
- MySQL concurrency suite for callback reassignment: 2 tests and 11 assertions passed using separate connections and a verified wait on the lead row.
- Full Laravel suite: 422 tests and 5,381 assertions passed in 4m 26.908s. The isolated MySQL test daemon was stopped after the run.
- Flutter analysis: zero issues. Flutter widget suite: 65 passed, including the R09 outcome flow.
- Laravel Pint, changed PHP syntax checks and Git diff checks passed. JavaScript suite: 9 passed.
- The first full Laravel run found an extra notice on the WhatsApp fallback path. The notification now comes from the same transaction as the callback request, and the focused backup-owner regression passed after the correction.

Before staging sign-off, verify these scenarios with approved synthetic records.

1. Reassign a customer with an open callback. Submit another request from the website and confirm the same task, due time and new assignee on the portal and a physical Android device. Check the reassignment audit and staff notification.
2. On a physical Android device, submit a valid outcome. Refresh both portal views and compare the same task ID. Check the IST daily, overdue and completed filters with dates around midnight.
3. Compare the manager dashboard and its task list with linked and unlinked WhatsApp tasks in different teams. Verify that Admin can still complete a non-R09 task and that a supervisor cannot close an R09 task.
4. Submit approved synthetic website Sales requests for active, Lost and suppressed leads. Confirm the acknowledgement and task record agree. Verify that a fresh request leaves the Lost classification and suppression protections intact.
5. Confirm the interpretation of “daily assigned tasks,” the policy for callbacks from returning unsuppressed Lost leads, and dealership follow-up due-time and fallback settings.

The screenshot task IDs remain unverified. Staging verification, physical acceptance and client sign-off remain open.
