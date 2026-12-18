# Row 2 — MySQL integration and rollback hardening

## Scope
GitHub repository and isolated GitHub Actions MySQL 8 only. This row does not claim live Sandbox or Production database acceptance.

## Changes
- Hardened the accounting journal rollback integration test.
- Hardened the accounting migration MySQL test.
- Hardened the settlement concurrency interleaving MySQL test.
- Added explicit per-step CI opt-in for destructive fixtures.

## Safety controls
All three tests now refuse execution unless all conditions hold:
- `GITHUB_ACTIONS=true`
- `PAYPING_MYSQL_TEST_ALLOW_DATABASE_RESET=1`
- MySQL host is loopback only (`127.0.0.1`, `localhost`, or `::1`)
- Numeric GitHub Actions run ID and attempt are present.

Each run uses a unique database name derived from run ID and attempt. Tests create their own database without dropping a fixed/shared database name and clean up only their own fixture. Migration test uses separate run-scoped databases for valid and invalid tenant-chart cases.

## Test coverage
- Accounting migration idempotency and tenant chart compatibility/rejection.
- Concurrent manual settlement vs PayPing reservation interleavings, preventing invoice over-collection.
- Manual receipt + journal atomic rollback when journal-line insertion fails.
- Cleared-check status + journal atomic rollback when journal-line insertion fails.

## Verification boundary
CI MySQL 8 is isolated test evidence. It does not prove execution against the official Sandbox MySQL container, the Sandbox schema/migration state, APP Host, Production, or a live PayPing payment. Sandbox acceptance remains a separate controlled operation after review of the target DB identity and backup/rollback plan.

No Sandbox/Production database, migration, Docker, Vault, Worker, live payment, or deployment is changed by this PR.
