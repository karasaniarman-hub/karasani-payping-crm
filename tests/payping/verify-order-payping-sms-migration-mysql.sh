#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
MYSQL_USER="${MYSQL_USER:-root}"
MYSQL_PASSWORD="${MYSQL_PASSWORD:-root}"
DB="payping_sms_ci"
sql() { mysql --protocol=TCP --host="$MYSQL_HOST" --port="$MYSQL_PORT" --user="$MYSQL_USER" --password="$MYSQL_PASSWORD" --default-character-set=utf8mb4 --batch --skip-column-names "$@"; }
sql -e "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sql "$DB" < "$ROOT/database/005-order-payping-sms.sql"
sql "$DB" -e "INSERT INTO order_payping_sms(company_id,order_id,status) VALUES (9,99,'processing')"
sql "$DB" < "$ROOT/database/006-order-payping-sms-outbox.sql"
legacy_state="$(sql "$DB" -e "SELECT status FROM order_payping_sms WHERE company_id=9 AND order_id=99")"
if [[ "$legacy_state" != "manual_review" ]]; then echo "FAIL: legacy processing claim must be preserved for manual review" >&2; exit 1; fi
sql "$DB" -e "INSERT INTO order_payping_sms(company_id,order_id,status) VALUES (10,100,'queued'),(11,100,'queued')"
tenant_rows="$(sql "$DB" -e "SELECT COUNT(*) FROM order_payping_sms WHERE order_id=100")"
if [[ "$tenant_rows" != "2" ]]; then echo "FAIL: different tenants must be able to queue the same order ID" >&2; exit 1; fi
total_rows="$(sql "$DB" -e "SELECT COUNT(*) FROM order_payping_sms")"
if [[ "$total_rows" != "3" ]]; then echo "FAIL: migration must preserve the legacy manual-review row" >&2; exit 1; fi
if sql "$DB" -e "INSERT INTO order_payping_sms(company_id,order_id,status) VALUES (10,100,'queued')" >/tmp/payping-sms-duplicate.log 2>&1; then
  echo "FAIL: duplicate tenant/order queue row was accepted" >&2
  exit 1
fi
queue_columns="$(sql "$DB" -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='order_payping_sms' AND COLUMN_NAME IN ('actor_user_id','available_at','attempts','lease_token','lease_until','processed_at')")"
if [[ "$queue_columns" != "6" ]]; then echo "FAIL: outbox lease/scheduling columns are missing" >&2; exit 1; fi
echo "PASS: tenant/order uniqueness and outbox scheduling schema"
echo "VERIFY_ORDER_PAYPING_SMS_MIGRATION_MYSQL=PASS"
