# Restricted PayPing host manager — installation boundary

## Purpose
Install one root-owned, fixed-entrypoint command for narrowly allowlisted host operations. The initial version is deliberately read-only. It does not modify Docker networks, Compose mounts, Vault configuration, policies, auth methods, tokens, databases, CRM runtime, workers, or Production.

## Initial fixed commands
- `preflight`: inspect only the CRM PHP and Vault containers, their network names, mount destinations/RW flags, Compose labels, and whether they share a Docker network.
- `sandbox-inventory`: inspect only the three documented PayPing Sandbox container names.
- `vault-preflight`: inspect the Vault container and request Vault status; no secret values are printed.

The manager rejects all other arguments. It never accepts arbitrary Docker/Vault arguments and never prints container environment variables.

## Installation
The repository is private, so do not fetch this file from unauthenticated `raw.githubusercontent.com`. Use a checked-out repository copy on the host or transfer the exact reviewed file through an authenticated GitHub Actions checkout.

A host administrator must install it as root:
```bash
install -o root -g root -m 0755 ops/payping/karasani-payping-host-manager /usr/local/sbin/karasani-payping-host-manager
```

Then install the exact command allowlist:
```bash
cat > /etc/sudoers.d/karasani-payping-host-manager <<'SUDOERS'
actions-runner ALL=(root) NOPASSWD: /usr/local/sbin/karasani-payping-host-manager preflight
actions-runner ALL=(root) NOPASSWD: /usr/local/sbin/karasani-payping-host-manager sandbox-inventory
actions-runner ALL=(root) NOPASSWD: /usr/local/sbin/karasani-payping-host-manager vault-preflight
SUDOERS
chmod 0440 /etc/sudoers.d/karasani-payping-host-manager
visudo -cf /etc/sudoers.d/karasani-payping-host-manager
```

## Why changes are not enabled yet
The live Sandbox PHP container and its Compose service have not been verified. The historical archive identifies a candidate callback container, but it does not prove that the container still exists or is the correct CRM Sandbox runtime. Therefore there is no safe target for a Docker network attachment or PHP CA/token mounts yet.

After the inventory confirms the exact Sandbox PHP service, a separately reviewed version can add fixed operations for:
1. attaching only that Sandbox PHP container/service to the private Vault network;
2. adding read-only CA and Vault Agent token-sink mounts through its actual Compose file;
3. validating the Vault Agent sink and Transit configuration.

Those operations must use fixed paths and exact target identifiers, create timestamped backups, validate Compose before recreation, and refuse Production container/service names. Vault auth/policy setup must remain a separate narrowly-scoped step and must not expose token material.
