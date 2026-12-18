# PayPing Sandbox MySQL Test Execution Contract

This document defines the only permitted execution path for the three MySQL integration tests on `karasani-app-01`.

## Approved source and database

- Repository: `karasaniarman-hub/karasani-payping-crm`
- Test branch: `assistant/payping-mysql-tests-isolated`
- Expected test commit (update only after reviewing the branch head): `e8870e38982b50a5f3c248c65e437fb9bae42bb7`
- Database: `payping_test_20261211`
- MySQL container: `kcrm-payping-sbx-mysql-clean-20261210`

The active Sandbox release is not the test source. The execution path must check out the exact test branch commit into a new temporary directory and must not copy files into, switch, or modify the active release.

## Required isolation

1. Run only on the dedicated Sandbox host and only against the named MySQL container and database.
2. Use a disposable PHP CLI container based on the approved PHP 8.3 runtime, with `pdo_mysql` enabled. Do not execute inside `karasanicrm-php` or any CRM container.
3. Do not mount `/var/run/docker.sock` into the PHP container. Do not attach the PHP container to CRM or Vault networks. Provide only the minimum database connectivity needed to reach the dedicated Sandbox MySQL container.
4. Pass credentials through a root-owned, mode-0600 temporary environment file or equivalent protected mechanism. Never print passwords, place them in command-line arguments, or commit them to the repository.
5. The DB account must be scoped to `payping_test_20261211`. PHP tests need temporary-table privileges (and session-local ALTER for the injected CHECK constraint). The concurrency test needs CREATE, DROP, SELECT, INSERT, UPDATE, and access to `information_schema.tables`, scoped to that schema.
6. Verify `SELECT DATABASE()` equals `payping_test_20261211` before any fixture creation. Abort on any mismatch.
7. Do not run `DROP DATABASE`, `CREATE DATABASE`, migrations, application bootstraps, workers, callbacks, or deployment steps.
8. Keep execution disabled until the host-side root helper enforces all the checks above and accepts only the fixed test source, fixed database, and fixed container. Do not expose a generic command or arbitrary path/SQL parameter.

## Test order

Run sequentially and stop on the first non-zero exit:

1. `php tests/payping/verify-finalizer-mysql.php`
2. `php tests/payping/verify-accounting-rollback-mysql.php`
3. `bash tests/payping/verify-settlement-concurrency-mysql.sh`

The first two tests create session-local temporary tables. Those disappear when their PDO connections close. The third test creates only its five `ppci_*` fixture tables and removes them on exit. It must abort rather than overwrite any pre-existing fixture table.

## Result reporting

Capture each exit code and the three terminal markers:

- `VERIFY_ROW2_FINALIZER_MYSQL=PASS`
- `VERIFY_ROW3_ACCOUNTING_ROLLBACK=PASS`
- `VERIFY_ROW3_SETTLEMENT_CONCURRENCY=PASS`

A test run is successful only if all three markers appear and all three exit codes are zero. The concurrency script models lock/interleaving outcomes with synthetic SQL fixtures; it does not execute the production PHP finalizer concurrently and must not be described as an end-to-end application concurrency test.

## Current execution gate

The installed host helper currently reports `TEST_EXECUTION=DISABLED_PENDING_SAFE_TEST_REWRITE`. This gate must remain closed until the host-side helper is reviewed and updated to implement this contract. The repository workflow must not bypass that helper or enable tests by itself.
