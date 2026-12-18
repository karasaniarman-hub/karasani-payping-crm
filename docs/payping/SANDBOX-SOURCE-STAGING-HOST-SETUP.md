# Sandbox source-staging host setup

This installs one narrow host-side entrypoint. It does **not** create/restart containers, change Compose or networks, modify MySQL, touch Vault, or deploy to Production.

## Exact scope

- Allowed Git origin: `karasaniarman-hub/karasani-payping-crm`
- Allowed branch: `assistant/sandbox-deploy-path`
- Input: checkout path and full 40-character commit SHA on stdin
- Source must be inside `/opt/actions-runner/_work`
- Output: a new directory under `/opt/karasani/staging/payping-crm-app-sbx-20261210/releases/<commit-sha>`
- Existing release directories are never overwritten.
- The helper copies Git-tracked regular files only. It rejects symlinks, hardlinks, special files, traversal paths, dirty checkouts, wrong origin/branch/SHA, and oversized archives.
- It excludes `.env*`, private/uploads/invoices/logs/backups, `.git`, and private-key/certificate suffixes.
- It does not execute copied files or switch a live path.

## Install on karasani-app-01

Run as the host administrator. The helper is pinned to commit `6d067d98114a7e286842047084622d4f37edb039`.

```bash
set -euo pipefail
URL='https://raw.githubusercontent.com/karasaniarman-hub/karasani-payping-crm/6d067d98114a7e286842047084622d4f37edb039/ops/payping/karasani-payping-sandbox-stage-source.py'
TMP="$(mktemp)"
trap 'rm -f "$TMP"' EXIT

curl --fail --silent --show-error --location "$URL" -o "$TMP"
python3 -m py_compile "$TMP"
sudo install -o root -g root -m 0755 "$TMP" /usr/local/sbin/karasani-payping-sandbox-stage-source

printf '%s\n' 'actions-runner ALL=(root) NOPASSWD: /usr/local/sbin/karasani-payping-sandbox-stage-source' |
  sudo tee /etc/sudoers.d/karasani-payping-sandbox-stage-source >/dev/null
sudo chown root:root /etc/sudoers.d/karasani-payping-sandbox-stage-source
sudo chmod 0440 /etc/sudoers.d/karasani-payping-sandbox-stage-source
sudo visudo -cf /etc/sudoers.d/karasani-payping-sandbox-stage-source

echo '===== INSTALLED HELPER ====='
sudo stat -c '%U:%G %a %n' /usr/local/sbin/karasani-payping-sandbox-stage-source
echo '===== ALLOWLIST ====='
sudo -l -U actions-runner
```

The sudoers rule permits only this exact executable with no command-line arguments. The helper reads its two validated inputs from stdin.

## GitHub Actions

After installation, run **Stage reviewed PayPing source to Sandbox** manually from branch `assistant/sandbox-deploy-path`, or push a change to the workflow/helper paths on that branch. The workflow checks out the exact triggering commit and invokes the fixed helper.

Expected result: `STAGE_SOURCE=SUCCESS`, the full commit SHA, release path, file count and byte count. This is source staging only; Sandbox runtime acceptance is a separate step.
