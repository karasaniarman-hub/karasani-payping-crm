# PayPing — Roadmap Row 3 Technical Review
**Review snapshot:** Sandbox source backup dated 2026-12-16  
**Status:** Open — no financial-route patch has been applied

## Verified source and test evidence
- Source root: `app-v05-core-integrated-20261210`.
- Source archive contained 350 files; `api/payping/` contained 31 files.
- PHP syntax check: 101 PHP files passed `php -l`.
- `tests/payping/verify-worker-retry-test.php`: all four cases passed; final marker `VERIFY_WORKER_RETRY_TESTS=PASS`.
- SQL files were excluded from the Git-ready package after review found a test seed SQL file containing a literal database credential and test data. The old schema snapshot was reported incomplete and must not be executed wholesale.
- Backup/pre-change files and disabled/obsolete variants are not part of this clean source package.

## Row 3 findings

### Invoice binding and allocation table
- Each PayPing transaction is linked to one order/invoice.
- `order_payment_allocations` is used by delivery accounting to recognize PayPing prepayments against that same order.
- Current model and constraints are one transaction to one settlement/allocation for one order; this is not a multi-invoice allocation engine.
- The allocation table is required by current accounting reconciliation and must not be removed.

### PayPing finalization
- Finalizer owns a database transaction, locks the payment transaction, then locks the matching order and store.
- It totals settlements for that company/order and other active reservations before accepting payment.
- It rejects amounts above the remaining invoice balance into review.
- It writes PayPing settlement, allocation, balanced journal, and succeeded state within the finalization transaction.
- Replay is idempotent under previously recorded Sandbox MySQL tests.

### Accounting policy
- PayPing clearing is the debit side.
- Credit side is accounts receivable when the order's sales journal is already posted; otherwise customer advances.
- Delivery accounting reads successful PayPing allocations and recognizes the prepayment against the same order.
- PayPing uses a dedicated verified finalizer; generic manual-settlement endpoint does not accept method `payping`. This separation is intentional.

### Confirmed concurrency gap in generic manual settlements
- `api/routes/settlements.php` POST validates ownership and has a two-minute duplicate heuristic, but does not open a transaction or lock the associated order.
- It inserts the settlement and then calls `acc_auto_settlement`.
- PayPing finalizer does lock the order. A manual receipt can therefore race the PayPing finalizer and both may act on a stale remaining balance.
- Next code change should serialize order-linked manual receipts on the same company/order row lock used by PayPing. Any balance guard must preserve store-level receipts with no `order_id`, negative `credit_note` behavior, bounced-check treatment, and all existing settlement methods.
- This is a financial-path change and must be tested against isolated Sandbox MySQL before row 3 can close.

### Existing accounting failure semantics
- `acc_auto_settlement` intentionally catches accounting errors and logs them so the operational receipt is not rolled back.
- Merely wrapping the current route in a transaction does not guarantee settlement+journal atomicity.
- Do not silently change this legacy accounting policy or create a parallel journal engine. Any change must be narrow, coordinated with accounting behavior, and covered by forced journal-failure tests.

### Scope discrepancy requiring resolution
- Current source still accepts `payment_type=online` in `api/routes/orders.php`; `api/woo_routes.php` also maps paid WooCommerce orders to `online`.
- This conflicts with approved PayPing scope, which prohibits introducing or using `online` as a CRM settlement type.
- Before changing it, trace every WooCommerce and historical-order dependency. Do not remove the branch blindly or rewrite historical data.

### Actor/audit convention
- PayPing settlement and journal rows are written as `created_actor_type=system` with `created_by=NULL`, reflecting server-side verified finalization.
- Source snapshot did not establish a broader CRM-wide convention for these fields. Confirm schema nullability and audit expectations before changing actor attribution.

## Explicit non-actions
- No Production code, database, container, worker, or configuration was changed.
- No live PayPing payment was initiated.
- No Worker was activated.
- No database migration or source-code financial patch was applied during this review.

## Exit criteria for row 3
1. Serialize manual order-linked settlements with PayPing on the same order lock.
2. Prove no overcollection under both interleavings (manual-first and PayPing-first) in isolated Sandbox MySQL.
3. Prove duplicate manual receipt handling and preserve existing settlement types.
4. Force accounting journal failure and document/verify intended rollback or legacy recovery behavior.
5. Resolve `payment_type=online` scope discrepancy without breaking WooCommerce or historical records.
6. Confirm actor/audit semantics against actual DDL and accounting conventions.
7. Re-run PayPing idempotency, partial-payment, overpayment, tenant-isolation, and rollback tests.
