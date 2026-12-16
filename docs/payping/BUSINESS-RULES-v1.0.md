# KARASANI CRM — PayPing Business Rules
**Version:** 1.0 | **Status:** Approved | **Date:** 2026-12-11

## 1. Foundation
- CRM is the source of truth for orders, invoices, statements, and customer balances.
- There is no online store. PayPing is only a collection channel for an existing order, invoice, or statement.
- “Online payment” is not a new sale or settlement type. Existing CRM order types (cash, credit, consignment, cheque, etc.) remain unchanged.
- Using PayPing must not change an order's `payment_type` to `online`.
- Amounts use the CRM's current unit. Conversion or multiplication by 10 without definitive documentation is prohibited.

## 2. Salesperson link
- For a salesperson's cash order, the PayPing link is sent with the existing order SMS.
- The “salesperson payment link” toggle belongs in the superadmin panel.
- This toggle controls only the link and must not affect the order SMS.
- Order-SMS settings and payment-link settings are independent.

## 3. Driver workflow
### A — Already paid
If PayPing payment has been verified server-side, show “This order has already been paid” and prohibit collecting again.

### B — Unpaid cash order
The driver can choose POS or payment link. For a link:
- The customer provides a mobile number.
- The driver enters it in the app and sends the link to that number.
- Both a newly supplied number and the registered customer number are supported.
- A newly supplied destination number must not change the customer's primary CRM number without authorization.

### C — Credit, consignment, or cheque
Preserve the current CRM registration and delivery workflow; do not replace it without reason.

## 4. Credit
- The due date is recorded by the salesperson in the existing structure.
- From the due date, send a payment link daily at 10:00 local company time.
- Stop automatic reminders after full settlement.

## 5. Consignment
- The customer may pay any amount from the invoice balance, subject to confirmed PayPing technical support.
- Each partial payment reduces only the balance of its own invoice.
- Send a reminder and payment link every seven days until fully settled.
- Each invoice is tracked independently; payment of one invoice does not affect another.

## 6. Accounting history
The accounting supervisor must be able to track: invoice total and balance; successful/failed transactions; partial payments and dates; link destination number; SMS history; POS/driver receipts according to existing CRM capabilities; due dates and reminders; full-settlement date and status.

## 7. Payment verification and recording
- A callback or browser redirect alone is not proof of payment.
- Success is accepted only after server-side Verify and matching amount, transaction ID, invoice, and company.
- Payment recording must be idempotent; repeated callbacks must not create duplicate financial records.
- A successful payment updates the balance of that invoice only.
- Bank-card data must not be stored in the database or logs.

## 8. Security and tenant isolation
- Each company has independent PayPing settings and keys.
- Raw-key access is minimized; unauthorized users must not see keys.
- Every transaction is bound to the correct company and tenant isolation is enforced.
- Raw keys must not be placed in source, Git, public files, logs, or Docker images.

## 9. Items requiring CRM/PayPing verification before implementation
Verify actual names of order/invoice/statement/due-date fields and tables; PayPing support for arbitrary amounts; validation policy for a new destination number; tenant timezone for 10:00; first consignment reminder timing if not defined in existing structures; retry and error policy. Do not guess.
