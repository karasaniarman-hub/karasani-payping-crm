#!/usr/bin/env bash
set -euo pipefail

MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
MYSQL_USER="${MYSQL_USER:-root}"
MYSQL_PASSWORD="${MYSQL_PASSWORD:-root}"
# Destructive fixtures are restricted to an explicitly opted-in GitHub Actions step.
RUN_ID="${GITHUB_RUN_ID:-}"
RUN_ATTEMPT="${GITHUB_RUN_ATTEMPT:-}"
if [[ "${GITHUB_ACTIONS:-}" != "true" || "${PAYPING_MYSQL_TEST_ALLOW_DATABASE_RESET:-}" != "1" || ! "$MYSQL_HOST" =~ ^(127\.0\.0\.1|localhost|::1)$ || ! "$RUN_ID" =~ ^[0-9]+$ || ! "$RUN_ATTEMPT" =~ ^[0-9]+$ ]]; then
  echo "REFUSED: destructive MySQL fixture is CI-only, loopback-only, and requires explicit opt-in." >&2
  exit 2
fi
case "$MYSQL_HOST" in 127.0.0.1|localhost|::1) ;; *) echo "REFUSED: MySQL host must be loopback." >&2; exit 2 ;; esac
SUFFIX="${RUN_ID}_${RUN_ATTEMPT}"
MYSQL=(mysql --protocol=TCP --host="$MYSQL_HOST" --port="$MYSQL_PORT" --user="$MYSQL_USER" --password="$MYSQL_PASSWORD" --default-character-set=utf8mb4 --batch --skip-column-names)
sql() { "${MYSQL[@]}" "$@"; }
DB_NAME="payping_row3_concurrency_${SUFFIX}"
cleanup() { sql -e "DROP DATABASE IF EXISTS \`${DB_NAME}\`" || true; }
trap cleanup EXIT

sql -e "CREATE DATABASE ${DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
sql ${DB_NAME} <<'SQL'
CREATE TABLE stores (
  id BIGINT PRIMARY KEY,
  company_id BIGINT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE orders (
  id BIGINT PRIMARY KEY,
  company_id BIGINT NOT NULL,
  store_id BIGINT NOT NULL,
  final_amount BIGINT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE settlements (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  company_id BIGINT NOT NULL,
  order_id BIGINT NOT NULL,
  amount BIGINT NOT NULL,
  method VARCHAR(24) NOT NULL
) ENGINE=InnoDB;
CREATE TABLE order_payment_transactions (
  id BIGINT PRIMARY KEY,
  company_id BIGINT NOT NULL,
  order_id BIGINT NOT NULL,
  amount BIGINT NOT NULL,
  status VARCHAR(32) NOT NULL,
  reservation_state VARCHAR(16) NOT NULL
) ENGINE=InnoDB;
CREATE TABLE decisions (
  scenario VARCHAR(32) PRIMARY KEY,
  result VARCHAR(32) NOT NULL
) ENGINE=InnoDB;
INSERT INTO stores VALUES (1,1);
INSERT INTO orders VALUES (101,1,1,100),(102,1,1,100);
INSERT INTO order_payment_transactions VALUES
  (1001,1,101,50,'verification_pending','active'),
  (1002,1,102,60,'verification_pending','active');
SQL

# Interleaving A: manual receipt owns the order lock first. PayPing must wait,
# then observe the committed manual receipt and accept only the remaining invoice balance.
sql ${DB_NAME} <<'SQL' &
START TRANSACTION;
SELECT id FROM orders WHERE id=101 AND company_id=1 FOR UPDATE;
SELECT id FROM stores WHERE id=1 AND company_id=1 FOR UPDATE;
SET @collected = (SELECT COALESCE(SUM(amount),0) FROM settlements WHERE company_id=1 AND order_id=101);
SET @reserved = (SELECT COALESCE(SUM(amount),0) FROM order_payment_transactions
                 WHERE company_id=1 AND order_id=101 AND reservation_state='active');
SET @available = GREATEST(0,100-@collected-@reserved);
INSERT INTO decisions VALUES('manual_first_manual', IF(40<=@available,'accepted','rejected'));
INSERT INTO settlements(company_id,order_id,amount,method)
  SELECT 1,101,40,'cash' WHERE 40<=@available;
DO SLEEP(3);
COMMIT;
SQL
MANUAL_PID=$!
sleep 0.5
sql ${DB_NAME} <<'SQL'
START TRANSACTION;
SELECT id FROM order_payment_transactions WHERE id=1001 AND company_id=1 FOR UPDATE;
SELECT id FROM orders WHERE id=101 AND company_id=1 FOR UPDATE;
SELECT id FROM stores WHERE id=1 AND company_id=1 FOR UPDATE;
SET @collected = (SELECT COALESCE(SUM(amount),0) FROM settlements WHERE company_id=1 AND order_id=101);
SET @reserved = (SELECT COALESCE(SUM(amount),0) FROM order_payment_transactions
                 WHERE company_id=1 AND order_id=101 AND id<>1001 AND reservation_state='active');
SET @available = GREATEST(0,100-@collected-@reserved);
INSERT INTO decisions VALUES('manual_first_payping', IF(50<=@available,'succeeded','review_required'));
INSERT INTO settlements(company_id,order_id,amount,method)
  SELECT 1,101,50,'payping' WHERE 50<=@available;
UPDATE order_payment_transactions
  SET status=IF(50<=@available,'succeeded','review_required'),
      reservation_state=IF(50<=@available,'consumed','active')
  WHERE id=1001 AND company_id=1;
COMMIT;
SQL
wait "$MANUAL_PID"

# Interleaving B: PayPing owns transaction/order locks first. Manual receipt
# must wait, then observe the PayPing settlement and reject the excess amount.
sql ${DB_NAME} <<'SQL' &
START TRANSACTION;
SELECT id FROM order_payment_transactions WHERE id=1002 AND company_id=1 FOR UPDATE;
SELECT id FROM orders WHERE id=102 AND company_id=1 FOR UPDATE;
SELECT id FROM stores WHERE id=1 AND company_id=1 FOR UPDATE;
INSERT INTO settlements(company_id,order_id,amount,method) VALUES(1,102,60,'payping');
UPDATE order_payment_transactions SET status='succeeded',reservation_state='consumed'
 WHERE id=1002 AND company_id=1;
DO SLEEP(3);
COMMIT;
SQL
PAYPING_PID=$!
sleep 0.5
sql ${DB_NAME} <<'SQL'
START TRANSACTION;
SELECT id FROM orders WHERE id=102 AND company_id=1 FOR UPDATE;
SELECT id FROM stores WHERE id=1 AND company_id=1 FOR UPDATE;
SET @collected = (SELECT COALESCE(SUM(amount),0) FROM settlements WHERE company_id=1 AND order_id=102);
SET @reserved = (SELECT COALESCE(SUM(amount),0) FROM order_payment_transactions
                 WHERE company_id=1 AND order_id=102 AND reservation_state='active');
SET @available = GREATEST(0,100-@collected-@reserved);
INSERT INTO decisions VALUES('payping_first', IF(50<=@available,'accepted','rejected'));
INSERT INTO settlements(company_id,order_id,amount,method)
  SELECT 1,102,50,'cash' WHERE 50<=@available;
COMMIT;
SQL
wait "$PAYPING_PID"

assert_eq() {
  local actual="$1" expected="$2" message="$3"
  if [[ "$actual" != "$expected" ]]; then
    echo "FAIL: $message (expected=$expected actual=$actual)" >&2
    exit 1
  fi
  echo "PASS: $message"
}
assert_eq "$(sql ${DB_NAME} -e "SELECT result FROM decisions WHERE scenario='manual_first_manual'")" "accepted" "manual receipt fits after reserving the active PayPing amount"
assert_eq "$(sql ${DB_NAME} -e "SELECT result FROM decisions WHERE scenario='manual_first_payping'")" "succeeded" "PayPing finalizer observes the committed manual receipt and accepts only the remaining amount"
assert_eq "$(sql ${DB_NAME} -e "SELECT COALESCE(SUM(amount),0) FROM settlements WHERE order_id=101")" "90" "manual-first interleaving keeps total collections within the invoice amount"
assert_eq "$(sql ${DB_NAME} -e "SELECT result FROM decisions WHERE scenario='payping_first'")" "rejected" "manual receipt observes a committed PayPing settlement"
assert_eq "$(sql ${DB_NAME} -e "SELECT COALESCE(SUM(amount),0) FROM settlements WHERE order_id=102")" "60" "PayPing-first interleaving cannot over-collect the invoice"


echo 'VERIFY_ROW3_SETTLEMENT_CONCURRENCY=PASS'
