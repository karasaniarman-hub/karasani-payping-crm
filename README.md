# Karasani CRM — PayPing Integration

Private working repository for the PayPing payment-channel integration in Karasani CRM.

## Project boundaries

- Karasani CRM remains the source of truth for orders, invoices, balances, and accounting.
- PayPing is only a payment collection and server-side verification channel.
- Payment channel is separate from the order settlement type.
- Amounts are in toman; no rial conversion is applied.
- Every payment transaction is scoped to one company and one invoice/order.
- Successful verification must be finalized atomically and idempotently.
- Partial payments reduce only their linked invoice; overpayments require review.
- No card data, credentials, `.env` files, database dumps, runtime images, or customer data belong in this repository.
- Worker activation and production changes require separate explicit authorization.

## Current handoff status

- Roadmap items 1 and 2 are complete in the project handoff.
- Roadmap item 3 is active and not yet closed.
- The tested Sandbox source has not yet been imported into this repository. This README is a repository bootstrap commit, not a source-code release.

See the project handoff document maintained with the working materials for detailed evidence and acceptance criteria.
