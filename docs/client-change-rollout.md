# UDO client change rollout

Scope comes from the five-page UDO Mahindra Final Change Requirements and Development Handover dated 14 December 2026. The [traceability matrix](REQUIREMENTS_TRACEABILITY_MATRIX.md) maps each section and records delivery evidence. The [API contract](api/openapi.yaml) covers the mobile and admin endpoints.

## Operating decisions

- Enquiry, Test Drive, Booked, and Retail are sales classifications. The existing lead statuses continue to drive catalog, booking, attendance, verified purchase, consent withdrawal, and referral rewards. Existing test-drive and purchased leads are backfilled as T and R. A test-drive request promotes E to T, and verified purchase sets R. Admin classification edits use the existing reporting role and are audited.
- Stand-specific QR codes retain visit, salesperson, and stand attribution. General QR codes retain salesperson attribution and have no visit. The registration form starts with an empty Auto Stand field and lets the driver choose an active stand or leave it blank. A stand-specific QR displays its assigned stand and locks that selection. Manual entries create the same type of lead record for phone follow-up and grant no WhatsApp consent.
- Admins can assign follow-up tasks from a lead and optionally link a test drive and designate an active admin for escalation. Staff update their own tasks. The admin view distinguishes manual escalations from D+2 escalations.
- Customers can reply to the feedback prompt with `RATING 4`, `RATING 4 Your feedback`, `REVIEW Your feedback`, or `NEGATIVE FEEDBACK Your feedback`. Include the supported syntax in the approved feedback template. Use two quick replies for the interest, finance, and vehicle booking templates, and retain the STOP instruction in approved customer copy.

## Follow-up implementation

- Configurable tasks can start at new lead capture, purchase interest, test-drive request, exchange enquiry, or finance request. Set a positive due offset in minutes for each approved event using the corresponding setting in the example environment file. An unset offset leaves that event off. New leads, purchase interest, and test drives use the assigned salesperson. Exchange and finance require active configured recipients. An active admin can be nominated for escalation. The same event on the same lead or test drive creates one task.
- The purchase-interest decline and test-drive decline share referral-prompt delivery history. A queued or already accepted prompt satisfies both paths. The two customer answers retain their own values and workflow transitions.
- Leads and Analytics now offer CSV downloads through the existing admin data-rights permission. The Leads export uses the current filters, including test-drive stage. Lead detail shows matching normalized vehicle plates for review while retaining distinct enquiries and existing mobile-number duplicate handling.

## Configuration and acceptance dependencies

| Decision | Deployment controls |
| --- | --- |
| Plate reading and VAHAN | Install and validate local Tesseract plus PHP `gd` and `exif` extensions before setting `UDO_PLATE_OCR_EXECUTABLE`. Configure Nginx `client_max_body_size 16m;` and PHP `upload_max_filesize = 16M`, `post_max_size = 16M`, and `memory_limit = 256M` so mobile camera uploads are resized cleanly. The browser uses the device capture picker and offers manual entry. VAHAN requires the authorized API contract, fields, and limits. |
| General QR stand assignment | The driver can select an active stand or submit without one. Location description and optional coordinates are available for review. |
| Referral rewards | Existing direct-referrer rules and payout records apply. Amounts and settlement changes require confirmed policy. |
| D+1 and D+2 | In-app alerts activate when `UDO_FOLLOW_UP_D1_MINUTES` and `UDO_FOLLOW_UP_D2_MINUTES` contain two explicit increasing offsets. They use elapsed time from the task due time. Confirm business calendar, recipients, and channels. |
| WhatsApp interactions | Keep `UDO_CLIENT_WHATSAPP_JOURNEY` off until copy, Meta templates and consent are approved. Confirm `UDO_FINANCE_RECIPIENT_ID`, `UDO_LOW_RATING_THRESHOLD`, optional `UDO_FEEDBACK_MANAGER_ID`, and pipe-separated `UDO_NEGATIVE_FEEDBACK_TERMS`. Existing STOP and suppression apply. |
| Sales and service | Configure `UDO_SALES_CONTACT` and `UDO_SERVICE_CONTACT` with approved numbers. Website assistance links to those contacts. Website sales-call intake requires an agreed notice in `UDO_WEBSITE_SALES_NOTICE` and an active salesperson in `UDO_WEBSITE_SALES_ASSIGNEE_ID`. WhatsApp supports known opted-in leads during an open conversation. First-time WhatsApp enquiries and service callback ownership require agreement. |
| Classification rules | Admin edits use the existing admin gate. Confirm any additional roles and transition restrictions. |
| Order events | `UDO_ORDER_STATUS_SOURCE=staff` enables audited staff recording of advance received and order confirmed once approved. Verified purchases use their existing path. DMS and payment integrations require the upstream contract. |
| Bulk WhatsApp | Enter approved exact consent purposes separated by `\|` in `UDO_WHATSAPP_BULK_CONSENT_PURPOSES` before enabling `UDO_WHATSAPP_BULK_ENABLED`. A custom message requires an open conversation. The mapped bulk template requires approval. Configure attachment extensions and size in `UDO_WHATSAPP_BULK_ATTACHMENTS` and `UDO_WHATSAPP_BULK_ATTACHMENT_MAX_KB`. Supported types are PDF, JPEG, and PNG. |

Apply the additive migrations before updating the app. Verify public capture over HTTPS, the new screens with synthetic data, and actual Meta approvals and callbacks in staging before production approval.
