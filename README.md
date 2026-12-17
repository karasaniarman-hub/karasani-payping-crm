# Karasani CRM — PayPing Integration

Reviewed Sandbox source snapshot: `app-v05-core-integrated-20261210` (backup dated 2026-12-16).

This is a source snapshot for review and continued development, not a standalone installation package or Production release.

## Safety exclusions

The Git-ready snapshot intentionally excludes:
- all `.sql` files (the supplied driver seed SQL contains a literal database credential and test data; the old schema snapshot is incomplete and must not be executed wholesale);
- backup/pre-change files (`*.bak`, `*.pre-*`, `*.woobak`);
- disabled artifacts (`*.disabled`);
- environment files, private-key files, database dumps, Docker images, runtime metadata, and customer data.

The actual DB schema and migration process must be sourced from the verified Sandbox database/migration history, not reconstructed from the excluded legacy SQL snapshot.

## Scope

- CRM remains the source of truth for orders, invoices, balances, and accounting.
- PayPing is only a payment collection and server-side verification channel.
- Payment channel is separate from the order settlement type.
- Amounts are in toman; no rial conversion is applied.
- Each payment transaction is scoped to one company and one invoice/order.
- Successful verification must be finalized atomically and idempotently.
- Partial payments reduce only their linked invoice; overpayments require review.
- Worker activation and Production changes require separate explicit authorization.

## Current project status

Roadmap items 1–3 are formally complete. Active work is on `assistant/row-4-secure-secrets` (PR #2 remains Draft; not merged). Row 4's encrypted Tenant Vault and Row 5's Create/Callback/Verify services are implemented with isolated CI coverage, but neither row is formally complete: real KMS/HSM, HTTP/ACL and concurrency/leak tests remain open for Row 4; HTTP/PDO integration, atomic finalizer DB tests and PayPing Sandbox E2E remain open for Row 5.

Latest confirmed CI on `35fa44c7d6bde68d5755e69562c0cb2bc46505b0`: [Push run 49981175742](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49981175742) and [PR run 49981184036](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49981184036), both successful. It includes PHP lint, CORS, five offline Initiation scenarios, ten Callback/Verify assertions, Verify retries, 15 MySQL Finalizer assertions, 13 manual-route/Finalizer assertions, and ten MySQL Vault assertions. These are isolated CI tests, not live CRM or PayPing Sandbox tests.

Current detailed status: [Row 4–9 progress report](docs/payping/ROW-4-TO-9-PROGRESS-2026-12-17.md). Acceptance evidence: [PP-AT-001–020 matrix](docs/payping/ACCEPTANCE-MATRIX-PP-AT-001-020.md). Consolidated plan: [Master execution handbook](docs/payping/PAYPING-CRM-MASTER-EXECUTION-HANDBOOK.md). Install/recovery draft: [Runbook](docs/payping/ROW-9-INSTALL-RECOVERY-RUNBOOK.md).

No merge, deployment, Production/Sandbox mutation, Worker activation, or live payment has been performed. Main remains untouched.


Roadmap items 1–3 are formally complete on `assistant/row-3-accounting-integrity`. Row 4 is active on `assistant/row-4-secure-secrets`; its dedicated CI run is pending and no completion is claimed. The consolidated project plan is in `docs/payping/PAYPING-CRM-MASTER-EXECUTION-HANDBOOK.md`. Current review and blockers: `docs/payping/ROW-4-TO-9-PROGRESS-2026-12-17.md`. Install/recovery draft: `docs/payping/ROW-9-INSTALL-RECOVERY-RUNBOOK.md`. Row 3 evidence: [CI run 49916451455](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49916451455). Row 4 CI: [run 49919358038](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49919358038).


PayPing acceptance matrix: `docs/payping/ACCEPTANCE-MATRIX-PP-AT-001-020.md`. Current technical status: `docs/payping/ROW-4-TO-9-PROGRESS-2026-12-17.md`.
