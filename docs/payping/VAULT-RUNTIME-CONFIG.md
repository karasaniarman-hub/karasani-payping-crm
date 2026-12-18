# Vault Transit runtime configuration for PayPing

The CRM KMS runtime is constructed by `KmsRuntime::service()` from four non-secret process configuration values:

| Variable | Purpose | Example |
|---|---|---|
| `PAYPING_VAULT_ADDR` | Internal HTTPS Vault address reachable from the CRM PHP container | `https://vault:8200` |
| `PAYPING_VAULT_CA_FILE` | Read-only path to the internal CA certificate inside the PHP container | `/run/karasani-vault/ca.crt` |
| `PAYPING_VAULT_TOKEN_FILE` | Read-only path to the Vault Agent sink file inside the PHP container | `/run/karasani-vault-agent/token` |
| `PAYPING_VAULT_TRANSIT_KEY` | Name of the single shared Transit key | `payping-credential-dek` |

## Secret handling requirements

- These four values are configuration only; none is a Vault token, API key, KEK, or other credential.
- The Vault token value MUST NOT be stored in `.env`, process environment, source control, logs, database, or API responses.
- `PAYPING_VAULT_TOKEN_FILE` contains only the path. The token value is read from the protected sink file at request time, so Vault Agent renewal is observed without restarting PHP.
- The token sink must be a regular, non-symlink file with no group/other permissions (normally mode `0600`), readable by the PHP workload user.
- The CA file must be mounted read-only. TLS verification is mandatory; plaintext HTTP and redirects are rejected.
- The Vault Agent token must be short-lived and scoped to the one Transit key's encrypt/decrypt operations only. No Vault root token is permitted for CRM runtime use.
- CRM company separation remains enforced by authenticated `company_id` lookup, `secret_ref`, versioning, and AES-GCM AAD. Do not create a Transit key or Vault identity per company for this scope.

## Current deployment blocker

The current host evidence shows no shared Docker network between `karasanicrm-php` and `karasani-vault`, and the PHP container has no CA or token-sink mount. Therefore these variables must not be populated with guessed paths or endpoints yet. The code now has the runtime factory, but it will fail closed until the host supplies the approved non-secret values and mounts and the CRM-to-Vault network path is established. This document does not authorize or perform any host, Vault, Compose, network, token, policy, Sandbox, database, worker, or production change.
