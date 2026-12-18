# APP Host read-only inventory and CI evidence — 2026-12-18

## Execution identity
- Git branch: `assistant/row-4-secure-secrets`
- HEAD at inspection: `99cb972bba6d9dc79475fe5fd1f7af3cfadf5914`
- GitHub Actions run: [50260517801](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/50260517801), completed/success.
- Host runner: `karasani-app-01-vault-preflight`, machine `karasani-app-01`.
- Host inventory job: `host-readonly-inventory`, completed/success.
- All host operations were read-only. No ENV values, credentials, secret values, or file contents were read.

## Confirmed host inventory
- `karasanicrm-php`: running, image `local/karasanicrm-php:8.3.6`.
- PHP networks: `karasanicrm_backend`, `karasanicrm_egress`.
- PHP source and `.env` mounts are read-only; logs/private/invoices/uploads mounts are read-write.
- PHP Compose project/service: `karasanicrm/php`; Compose file:
  `/opt/karasani/stacks/karasanicrm/deployment-stage1/kcrm_stage_v1/compose.yaml`.
- `karasani-vault`: running, image `hashicorp/vault:2.2.2`, network only `karasani-vault-internal`.
- `SHARED_DOCKER_NETWORK=NO`: no shared Docker network between the inspected CRM PHP and Vault containers.
- PHP mount inventory contains no Vault CA or Vault Agent token sink mount.
- Historical callback container `payping-callback-http-test-20261210`: NOT_FOUND.
- `kcrm-payping-sbx-mysql-clean-20261210`: running, on `kcrm_payping_sbx_clean_net_20261210`.
- `kcrm-payping-sbx-mysql-20261210`: exited.
- Historical source path
  `/opt/karasani/staging/payping-crm-app-sbx-20261210/app-v05-core-integrated-20261210`:
  `NOT_FOUND_OR_NOT_VISIBLE` to the runner. No Git HEAD or source inventory could be collected from that path.

## Vault diagnostic limitation
The restricted host script's `vault-preflight` operation invoked Vault CLI against `https://127.0.0.1:8200`. TLS verification failed because the server certificate has no IP SAN for 127.0.0.1. The shell operation nevertheless exited successfully, so the Actions job's green conclusion does **not** mean Vault seal/initialization status was obtained. No TLS verification was disabled and no Vault configuration was changed.

## Source CI evidence
Run `50260517801` also completed the GitHub-hosted `php-and-mysql` job successfully. The logs show passing isolated CI tests for:
- PayPing finalizer MySQL transaction: successful commit, replay idempotency, sequential partial payments, overpayment review, tenant isolation, and injected journal failure rollback.
- Actual manual-settlement route interleaving with PayPing finalization and rollback on journal failure.
- Tenant secret route/HTTP/JWT behavior: tenant scope from signed JWT, role denial, metadata-only responses, no credential echo in HTTP response or server log, and fail-closed KMS behavior when not provisioned.
- Vault token-file provider contract (9 assertions), KMS runtime wiring (3 assertions), and Vault Transit adapter contract (8 assertions).
- Tenant secret storage/rotation/tamper/cross-tenant isolation tests.

These tests ran in isolated CI containers with a test KMS implementation where applicable. They do **not** prove connectivity to the APP Host Vault, real Transit wrap/unwrap, PayPing live Sandbox, or the target CRM Sandbox database.

## Current decision / blockers
1. Do not attach the live `karasanicrm-php` container to Vault: the inventory identifies it as the active `karasanicrm` Compose service, not a separately verified PayPing Sandbox runtime.
2. Do not deploy or migrate. The historical Sandbox PHP callback container and documented source directory were not found in the live inventory.
3. Real Vault integration remains blocked by the absent PHP-to-Vault network path, absent CA/token sink mounts, and unresolved Vault CLI TLS address.
4. Next permitted step is to identify the current Sandbox source/runtime path through an approved read-only host inventory. Any network, Compose, mount, Vault Agent, policy, key, DB, Worker, or Production change requires a separate reviewed plan and explicit authorization.

PR #2 remains Draft and unmerged. This evidence note makes no claim of deployment readiness.
