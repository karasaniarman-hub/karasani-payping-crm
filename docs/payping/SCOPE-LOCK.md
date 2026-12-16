# KARASANI CRM — PayPing Scope Lock
**Version:** 1.0 | **Status:** Approved by customer | **Date:** 2026-12-11

## Goal
Add PayPing collections to existing CRM orders, invoices, and statements and complete the salesperson, driver, credit/consignment reminder, and accounting-history workflows without creating an online store or parallel financial system.

## In scope
1. Payment link alongside salesperson order SMS for cash orders; independent link control in the superadmin panel.
2. Driver app: detect prior payment; choose POS or link for unpaid cash orders; enter destination mobile number.
3. Credit reminders daily at 10:00 from due date until fully settled.
4. Arbitrary partial payment and 7-day consignment reminders; independent balance per invoice.
5. Payment, link, SMS, receipt, and balance history in the accounting supervisor panel.
6. Independent PayPing key per company, server-side Verify, duplicate prevention, and tenant isolation.
7. Preserve existing CRM structures and integrate only after inspecting actual code and database.

## Out of scope
- Online store, cart, or online goods sales.
- New sale/settlement type named `online`.
- Independent accounting engine, ledger, or parallel collections system.
- General redesign of finance, invoices, or receipts.
- Changes to salesperson, sales-supervisor, or territory assignment.
- Coupling link control to order-SMS settings; these controls are independent.
- Unrelated driver/salesperson app or panel development.
- Splitting one transaction across multiple invoices without a newly approved need.
- Platform subscriptions, platform wallet, and payments unrelated to CRM orders.
- Worker activation or Production changes without explicit authorization.

## Scope-change control
Changes to roles, control locations, driver workflow, schedules, balance calculations, or financial structure require explicit customer approval. A technical proposal is not an approved decision until confirmed. Approved changes must be recorded in a new version while preserving the previous version. Every code change must identify effects on business rules and acceptance tests.

## Environment and release
Production must not be changed without explicit authorization. Development and testing begin in Sandbox. Existing branches/versions must not be deleted or replaced without backup and approval. The release is not Production-ready until real PayPing, Verify, security, tenant-isolation, and acceptance testing are complete.
