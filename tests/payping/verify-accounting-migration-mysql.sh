#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
MYSQL_USER="${MYSQL_USER:-root}"
MYSQL_PASSWORD="${MYSQL_PASSWORD:-root}"
MYSQL=(mysql --protocol=TCP --host="$MYSQL_HOST" --port="$MYSQL_PORT" --user="$MYSQL_USER" --password="$MYSQL_PASSWORD" --default-character-set=utf8mb4 --batch --skip-column-names)
FIXTURE="$ROOT/tests/fixtures/payping/row3-accounting-schema.sql"
MIGRATION="$ROOT/database/003-accounting-integrity.sql"
sql() { "${MYSQL[@]}" "$@"; }
sql -e 'DROP DATABASE IF EXISTS payping_ci; CREATE DATABASE payping_ci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
sql payping_ci < "$FIXTURE"
sql payping_ci < "$MIGRATION"
sql payping_ci < "$MIGRATION"
assert_eq() {
  local actual="$1" expected="$2" message="$3"
  if [[ "$actual" != "$expected" ]]; then echo "FAIL: $message (expected=$expected actual=$actual)" >&2; exit 1; fi
  echo "PASS: $message"
}
assert_eq "$(sql payping_ci -e "SELECT COUNT(*) FROM accounts WHERE company_id=1 AND system_key='payping_clearing' AND code='1107' AND type='asset' AND nature='debit' AND level=3")" "1" "standard tenant receives one correctly mapped PayPing clearing account"
assert_eq "$(sql payping_ci -e "SELECT COUNT(*) FROM accounts WHERE company_id=1 AND system_key IN ('ar','customer_advances','payping_clearing') GROUP BY company_id")" "3" "all three PayPing system mappings exist exactly once"
assert_eq "$(sql payping_ci -e "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema='payping_ci' AND table_name='accounts' AND index_name='uq_accounts_company_system_key' AND non_unique=0")" "2" "unique tenant/system-key index has both columns"
assert_eq "$(sql payping_ci -e "SELECT COUNT(*) FROM accounts WHERE company_id=2")" "0" "empty tenant chart remains untouched"
assert_eq "$(sql payping_ci -e "SELECT COUNT(*) FROM accounts WHERE company_id=3 AND code='1107' AND system_key='payping_clearing'")" "1" "existing Sandbox-style PayPing clearing account is preserved"
assert_eq "$(sql payping_ci -e "SELECT COUNT(*) FROM accounts WHERE company_id=3")" "7" "migration does not duplicate accounts in a tenant already mapped"
sql -e 'DROP DATABASE IF EXISTS payping_ci_bad; CREATE DATABASE payping_ci_bad CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
sql payping_ci_bad < "$FIXTURE"
sql payping_ci_bad -e "UPDATE accounts SET type='liability' WHERE company_id=1 AND code='1103'"
if sql payping_ci_bad < "$MIGRATION" >/tmp/payping-row3-bad-migration.log 2>&1; then echo 'FAIL: migration accepted an incompatible populated chart' >&2; exit 1; fi
assert_eq "$(sql payping_ci_bad -e "SELECT COUNT(*) FROM accounts WHERE company_id=1 AND code='1107'")" "0" "incompatible chart is rejected without creating a clearing account"
# Existing but incompatible 1107 must stop the migration without being overwritten.
sql -e 'DROP DATABASE IF EXISTS payping_ci_bad_1107; CREATE DATABASE payping_ci_bad_1107 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
sql payping_ci_bad_1107 < "$FIXTURE"
sql payping_ci_bad_1107 -e "UPDATE accounts SET type='liability' WHERE company_id=3 AND code='1107'"
if sql payping_ci_bad_1107 < "$MIGRATION" >/tmp/payping-row3-bad-1107.log 2>&1; then echo 'FAIL: migration accepted an incompatible existing 1107 account' >&2; exit 1; fi
assert_eq "$(sql payping_ci_bad_1107 -e "SELECT COUNT(*) FROM accounts WHERE company_id=3 AND code='1107' AND type='liability'")" "1" "incompatible existing 1107 is rejected and left untouched"

# A system key assigned to the wrong account code must be rejected.
sql -e 'DROP DATABASE IF EXISTS payping_ci_bad_key; CREATE DATABASE payping_ci_bad_key CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
sql payping_ci_bad_key < "$FIXTURE"
sql payping_ci_bad_key -e "UPDATE accounts SET system_key='customer_advances' WHERE company_id=1 AND code='1103'"
if sql payping_ci_bad_key < "$MIGRATION" >/tmp/payping-row3-bad-key.log 2>&1; then echo 'FAIL: migration accepted a system key assigned to the wrong account code' >&2; exit 1; fi
assert_eq "$(sql payping_ci_bad_key -e "SELECT COUNT(*) FROM accounts WHERE company_id=1 AND code='1107'")" "0" "wrong system-key assignment is rejected before creating 1107"

echo 'VERIFY_ACCOUNTING_MIGRATION_MYSQL=PASS'
