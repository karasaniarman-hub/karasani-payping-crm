# Row 1 — Repository baseline and Finalizer test preparation

**Scope:** GitHub repository only. This report does not claim APP Host/Sandbox source identity or live database acceptance.

## Baseline

- Repository: `karasaniarman-hub/karasani-payping-crm`
- Working branch: `assistant/row-1-finalizer-repository-prep`
- Parent baseline: `assistant/row-3-accounting-integrity`
- Initial code baseline commit (parent branch): `09d955becf38ef0c5c9befc7765e5da4778e3829`
- Row 1 changes are isolated on this branch and submitted separately; no merge or deployment is part of this row.

## Finalizer source inventory

| Purpose | Repository path |
|---|---|
| Finalizer contract | `api/payping/Service/PaymentFinalizer.php` |
| Finalizer orchestration | `api/payping/Service/PayPingPaymentFinalizer.php` |
| Repository interface | `api/payping/Service/PaymentFinalizationRepository.php` |
| MySQL/PDO adapter | `api/payping/Persistence/PdoPaymentFinalizationRepository.php` |
| Verified proof value object | `api/payping/Service/VerifiedPaymentProof.php` |
| Verify response → proof factory | `api/payping/Service/PayPingVerifyProofFactory.php` |
| Accounting decision policy | `api/payping/Accounting/PaymentJournalPolicy.php` |
| Balanced journal writer | `api/payping/Accounting/PayPingJournalWriter.php` |
| MySQL finalizer regression | `tests/payping/verify-finalizer-mysql.php` |
| CI workflow | `.github/workflows/payping-row3-ci.yml` |

The repository interface is under `Service/`; the concrete PDO implementation is under `Persistence/`.

## Repeatable checks

PHP syntax checks for the Finalizer dependency set:

```bash
php -l api/payping/Service/PaymentFinalizer.php
php -l api/payping/Service/PayPingPaymentFinalizer.php
php -l api/payping/Service/PaymentFinalizationRepository.php
php -l api/payping/Persistence/PdoPaymentFinalizationRepository.php
php -l api/payping/Service/VerifiedPaymentProof.php
php -l api/payping/Service/PayPingVerifyProofFactory.php
php -l api/payping/Accounting/PaymentJournalPolicy.php
php -l api/payping/Accounting/PayPingJournalWriter.php
php -l tests/payping/verify-finalizer-mysql.php
```

The MySQL integration test is intentionally **CI-only**. The workflow supplies `PAYPING_FINALIZER_TEST_ALLOW_DATABASE_RESET=1` for that single step. The script additionally requires GitHub Actions run identity and a loopback MySQL host. It creates a unique database name per run/attempt, refuses to reuse an existing database, and removes only its own fixture. Do not manually export the opt-in flag or point this test at Sandbox/Production.

The workflow command is:

```bash
php tests/payping/verify-finalizer-mysql.php
```

The test covers successful finalization, unique system-attributed settlement, one invoice allocation, balanced journal, replay idempotency, sequential partial payments, overpayment review, tenant isolation, and injected journal-write rollback.

## Verification boundary

- Prior successful CI evidence exists for the Finalizer integration on the parent working branch. It is isolated MySQL CI evidence only.
- This Row 1 change adds an execution guard and branch/PR CI coverage; the new CI run must pass before this row can be marked complete.
- GitHub branch contents do not prove the same files or commit are present on APP Host.
- No Sandbox DB, Production DB, container, Vault, Worker, live PayPing account, or live payment is accessed or changed.
