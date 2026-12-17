#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
MYSQL_USER="${MYSQL_USER:-root}"
MYSQL_PASSWORD="${MYSQL_PASSWORD:-root}"
MYSQL=(mysql --protocol=TCP --host="$MYSQL_HOST" --port="$MYSQL_PORT" --user="$MYSQL_USER" --password="$MYSQL_PASSWORD" --default-character-set=utf8mb4 --batch --skip-column-names)
DB="payping_sms_ci"
sql() { mysql --protocol=TCP --host="$MYSQL_HOST" --port="$MYSQL_PORT" --user="$MYSQL_USER" --password="$MYSQL_PASSWORD" --default-character-set=utf8mb4 --batch --skip-column-names "$@"; }
sql -e "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sql "$DB" < "$ROOT/database/005-order-payping-sms.sql"
sql "$DB" -e "INSERT INTO order_payping_sms(company_id,order_id,status) VALUES (10,100,'processing'),(11,100,'processing')"
count="$(sql "$DB" -e "SELECT COUNT(*) FROM order_payping_sms")"
if [[ "$count" != "2" ]]; then echo "FAIL: different tenants must be able to claim the same order ID" >&2; exit 1; fi
if sql "$DB" -e "INSERT INTO order_payping_sms(company_id,order_id,status) VALUES (10,100,'processing')" >/tmp/payping-sms-duplicate.log 2>&1; then
  echo "FAIL: duplicate tenant/order claim was accepted" >&2
  exit 1
fi
echo "PASS: tenant/order unique claim prevents duplicate SMS/Create attempts"
echo "VERIFY_ORDER_PAYPING_SMS_MIGRATION_MYSQL=PASS"
