# KARASANI CRM — PayPing Acceptance Tests
**Version:** 1.0 | **Status:** Acceptance criteria; execution not asserted | **Date:** 2026-12-11

| ID | Scenario | Expected result |
|---|---|---|
| PP-AT-001 | Superadmin disables salesperson link | Order SMS is still sent according to its own setting; only the link is omitted |
| PP-AT-002 | Superadmin enables link and salesperson creates cash order | Link for that invoice accompanies order SMS |
| PP-AT-003 | Cash order is paid with PayPing | Order payment type remains unchanged; invoice balance updates |
| PP-AT-004 | Driver opens an already-paid order | Show “This order has already been paid”; no second collection |
| PP-AT-005 | Driver opens unpaid cash order | POS and payment-link options are shown |
| PP-AT-006 | Customer provides a new number | Link goes to that number; primary CRM number is not changed without authorization |
| PP-AT-007 | Customer chooses registered number | Link goes to registered number |
| PP-AT-008 | Credit invoice reaches due date | Link is sent daily at 10:00 from due date |
| PP-AT-009 | Credit invoice is fully settled | Further reminders stop |
| PP-AT-010 | Consignment invoice has a balance | Customer can pay an arbitrary amount, subject to confirmed PayPing support |
| PP-AT-011 | Consignment invoice receives partial payment | Only that invoice's balance decreases |
| PP-AT-012 | Consignment invoice remains outstanding | Reminder continues every seven days until fully settled |
| PP-AT-013 | Customer has multiple open invoices | Each invoice balance and reminder is independent |
| PP-AT-014 | Duplicate callback arrives | No duplicate financial record |
| PP-AT-015 | Callback arrives without valid Verify | Payment is not marked successful |
| PP-AT-016 | Amount or invoice ID mismatch | Payment is not marked successful; transaction is flagged for review |
| PP-AT-017 | Company A key is used for company B transaction | Request is rejected; tenant isolation is preserved |
| PP-AT-018 | Accounting role views history | History and balance are visible; raw key is not |
| PP-AT-019 | Successful payment is recorded | It is reflected exactly once in the balance of its invoice |
| PP-AT-020 | Credit/consignment/cheque order is handed to driver | Existing CRM workflow is preserved; it is not converted to cash link/POS flow |

## Execution reporting
For each release, record environment, code version, date, each test result, evidence, and open defects. Until executed, tests remain “not run”.
