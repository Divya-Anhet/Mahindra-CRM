# Dashboard metric definitions

Current application behavior for client review. Dashboard periods start at midnight India Standard Time. Auto Stand, Salesperson and Lead classification scope metrics through the associated lead where applicable.

| Metric | What the dashboard counts |
| --- | --- |
| Total Enquiries | Lead records created during the selected period. |
| Today's Leads | Leads created today. The comparison uses yesterday's count. |
| Test Drive Requests | Test-drive records created during the selected period. |
| Test Drives Confirmed | Test-drive records booked during the period whose lead recorded a positive test-drive response. A current re-enrollment uses its own response. |
| Test Drives Scheduled | Test-drive records booked during the period with a date and showroom that still await an attendance decision. The dashboard, its drilldown and the Test Drives filter use the same definition. |
| Total Bookings | Distinct leads currently classified Booked and created in the period, or with an audited change to Booked during the period. |
| Retail Conversions | Purchased leads created during the period. |
| Referral Leads | Accepted referral records linked to a lead and created during the period. |
| Successful Referral Conversions | Leads captured from referrals with a purchase verified during the period. |
| Pending Follow-up Tasks | Open follow-up tasks due within the period, including delayed and WhatsApp-generated tasks. An unscheduled task uses its creation date for the period filter and appears once. |
| D+1 Follow-ups | Open follow-up tasks within the due-date scope whose D+1 notification was recorded. |
| D+2 Escalations | Open follow-up tasks within the due-date scope whose D+2 automatic escalation was recorded. |
| Customer Ratings and Feedback | Feedback recorded during the period. The average uses numeric ratings. The list shows the five most recent submissions. |

Analytics uses its own From and To dates. Its Referral leads column counts lead records created through referral intake and attributed to that salesperson. The same filter and count apply to the performance CSV.

Test-drive drilldowns show the number of matching event records on each lead row. The dashboard test-drive form carries the date range, stand, salesperson and classification into Test Drives. A booked date narrows that selection using India time. Booking drilldowns include audited bookings that later moved to Retail. Referral drilldowns use the referral or purchase event date, as applicable.

Definitions for confirmation, scheduling and sales booking use distinct events. Confirm which event and reporting date should drive each label before changing the calculations.
