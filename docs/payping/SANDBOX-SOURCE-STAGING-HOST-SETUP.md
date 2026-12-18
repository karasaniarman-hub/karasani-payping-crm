# Sandbox source-staging host setup

This installs one narrow host-side entrypoint. It copies source files into a new immutable release directory only. It does **not** create/restart containers, change Compose or networks, modify MySQL, touch Vault, execute source code, switch a live path, or deploy to Production.

## Exact scope and trust boundary

- Repository: `karasaniarman-hub/karasani-payping-crm`
- Allowed branch: `assistant/sandbox-deploy-path`
- Workflow is manual-dispatch only and checks that exact branch.
- The Runner's current checkout uses GitHub's REST archive fallback (no local `.git` metadata). Therefore the host helper deliberately does not invoke Git or rely on Git metadata.
- Workflow passes the exact checkout path, branch name, and full 40-character workflow commit SHA on stdin.
- Host helper accepts only the observed checkout path:
  `/opt/actions-runner/karasani-sandbox/karasani-payping-crm/karasani-payping-crm/payping-source`
- Checkout directory must be owned by dedicated Runner UID 1004; trusted path components may not be symlinks.
- Output: a new directory under `/opt/karasani/staging/payping-crm-app-sbx-20261210/releases/<commit-sha>`
- Existing release directories are never overwritten.
- Copies regular files only; rejects symlinks, hardlinks, special files, and oversized trees.
- Excludes `.env*`, `.git`, private/uploads/invoices/logs/backups/secrets directories, and private-key/certificate suffixes.
- A failed partial copy removes only the newly created partial release directory.

## Host sudo boundary

The dedicated Runner account may invoke only this fixed root-owned helper, without command-line arguments:

`/usr/local/sbin/karasani-payping-sandbox-stage-source`

The helper requires exactly three newline-separated stdin values: checkout path, branch, full commit SHA. No shell command, Docker, Compose, database, Vault, or general root command is granted.

## GitHub Actions

Run **Stage reviewed PayPing source to Sandbox** manually from branch `assistant/sandbox-deploy-path`. Do not dispatch it from `main`; the job condition will skip any other branch.

Expected output includes `STAGE_SOURCE=SUCCESS`, the full commit SHA, release path, file count and byte count, and `RUNTIME_CHANGED=NO`.

Source staging is not Sandbox runtime acceptance. A separate approved step is required to configure or run a PHP callback service. The existing official clean MySQL Sandbox is not modified by this workflow.
