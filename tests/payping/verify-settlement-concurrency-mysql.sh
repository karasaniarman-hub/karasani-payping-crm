#!/usr/bin/env bash
set -euo pipefail

MYSQL_HOST="${MYSQL_HOST:-127.0.0.1}"
MYSQL_PORT="${MYSQL_PORT:-3306}"
MYSQL_USER="${MYSQL_USER:-}"
MYSQL_PASSWORD="${MYSQL_PASSWORD:-}"
export MYSQL_PWD="$MYSQL_PASSWORD"
MYSQL_DATABASE="payping_test_20261211"
if [[ -z "$MYSQL_USER" || -z "$MYSQL_PASSWORD" ]]; then
  echo "MYSQL_USER and MYSQL_PASSWORD are required; refusing unsafe defaults." >&2
  exit 2
fi
MYSQL=(mysql --protocol=TCP --host="$MYSQL_HOST" --port="$MYSQL_PORT" --user="$MYSQL_USER" --database="$MYSQL_DATABASE" --default-character-set=utf8mb4 --batch --skip-column-names)
sql() { "${MYSQL[@]}" "$@"; }
OWNED_FIXTURES_CREATED=0
cleanup() {
  if [[ "$OWNED_FIXTURES_CREATED" == "1" ]]; then
    sql -e 'DROP TABLE IF EXISTS ppci_decisions, ppci_order_payment_transactions, ppci_settlements, ppci_orders, ppci_stores' >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT
if [[ "$(sql -e 'SELECT DATABASE()')" != "$MYSQL_DATABASE" ]]; then
  echo "Refusing to run outside $MYSQL_DATABASE." >&2
  exit 2
fi

# Never delete pre-existing objects, even when they use this test's prefix.
EXISTING_FIXTURES="$(sql -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('ppci_stores','ppci_orders','ppci_settlements','ppci_order_payment_transactions','ppci_decisions')")"
if [[ "$EXISTING_FIXTURES" != "0" ]]; then
  echo "Refusing to run: one or more ppci_* fixture tables already exist in $MYSQL_DATABASE." >&2
  exit 2
fi

# From this point onward, this process owns the ppci_* fixture names.
OWNED_FIXTURES_CREATED=1
sql <<'SQL'
CREATE TABLE ppci_stores (
  id BIGINT PRIMARY KEY,
  company_id BIGINT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE ppci_orders (
  id BIGINT PRIMARY KEY,
  company_id BIGINT NOT NULL,
  store_id BIGINT NOT NULL,
  final_amount BIGINT NOT NULL
) ENGINE=InnoDB;
CREATE TABLE ppci_settlements (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  company_id BIGINT NOT NULL,
  order_id BIGINT NOT NULL,
  amount BIGINT NOT NULL,
  method VARCHAR(24) NOT NULL
) ENGINE=InnoDB;
CREATE TABLE ppci_order_payment_transactions (
  id BIGINT PRIMARY KEY,
  company_id BIGINT NOT NULL,
  order_id BIGINT NOT NULL,
  amount BIGINT NOT NULL,
  status VARCHAR(32) NOT NULL,
  reservation_state VARCHAR(16) NOT NULL
) ENGINE=InnoDB;
CREATE TABLE ppci_decisions (
  scenario VARCHAR(32) PRIMARY KEY,
  result VARCHAR(32) NOT NULL
) ENGINE=InnoDB;
INSERT INTO ppci_stores VALUES (1,1);
INSERT INTO ppci_orders VALUES (101,1,1,100),(102,1,1,100);
INSERT INTO ppci_order_payment_transactions VALUES
  (1001,1,101,50,'verification_pending','active'),
  (1002,1,102,60,'verification_pending','active');
SQL

# Interleaving A: manual receipt owns the order lock first. PayPing must wait,
# then observe the committed manual receipt and accept only the remaining invoice balance.
sql <<'SQL' &
START TRANSACTION;
SELECT id FROM ppci_orders WHERE id=101 AND company_id=1 FOR UPDATE;
SELECT id FROM ppci_stores WHERE id=1 AND company_id=1 FOR UPDATE;
SET @collected = (SELECT COALESCE(SUM(amount),0) FROM ppci_settlements WHERE company_id=1 AND order_id=101);
SET @reserved = (SELECT COALESCE(SUM(amount),0) FROM ppci_order_payment_transactions
                 WHERE company_id=1 AND order_id=101 AND reservation_state='active');
SET @available = GREATEST(0,100-@collected-@reserved);
INSERT INTO ppci_decisions VALUES('manual_first_manual', IF(40<=@available,'accepted','rejected'));
INSERT INTO ppci_settlements(company_id,order_id,amount,method)
  SELECT 1,101,40,'cash' WHERE 40<=@available;
DO SLEEP(3);
COMMIT;
SQL
MANUAL_PID=$!
sleep 0.5
sql <<'SQL'
START TRANSACTION;
SELECT id FROM ppci_order_payment_transactions WHERE id=1001 AND company_id=1 FOR UPDATE;
SELECT id FROM ppci_orders WHERE id=101 AND company_id=1 FOR UPDATE;
SELECT id FROM ppci_stores WHERE id=1 AND company_id=1 FOR UPDATE;
SET @collected = (SELECT COALESCE(SUM(amount),0) FROM ppci_settlements WHERE company_id=1 AND order_id=101);
SET @reserved = (SELECT COALESCE(SUM(amount),0) FROM ppci_order_payment_transactions
                 WHERE company_id=1 AND order_id=101 AND id<>1001 AND reservation_state='active');
SET @available = GREATEST(0,100-@collected-@reserved);
INSERT INTO ppci_decisions VALUES('manual_first_payping', IF(50<=@available,'succeeded','review_required'));
INSERT INTO ppci_settlements(company_id,order_id,amount,method)
  SELECT 1,101,50,'payping' WHERE 50<=@available;
UPDATE ppci_order_payment_transactions
  SET status=IF(50<=@available,'succeeded','review_required'),
      reservation_state=IF(50<=@available,'consumed','active')
  WHERE id=1001 AND company_id=1;
COMMIT;
SQL
wait "$MANUAL_PID"

# Interleaving B: PayPing owns transaction/order locks first. Manual receipt
# must wait, then observe the PayPing settlement and reject the excess amount.
sql <<'SQL' &
START TRANSACTION;
SELECT id FROM ppci_order_payment_transactions WHERE id=1002 AND company_id=1 FOR UPDATE;
SELECT id FROM ppci_orders WHERE id=102 AND company_id=1 FOR UPDATE;
SELECT id FROM ppci_stores WHERE id=1 AND company_id=1 FOR UPDATE;
INSERT INTO ppci_settlements(company_id,order_id,amount,method) VALUES(1,102,60,'payping');
UPDATE ppci_order_payment_transactions SET status='succeeded',reservation_state='consumed'
 WHERE id=1002 AND company_id=1;
DO SLEEP(3);
COMMIT;
SQL
PAYPING_PID=$!
sleep 0.5
sql <<'SQL'
START TRANSACTION;
SELECT id FROM ppci_orders WHERE id=102 AND company_id=1 FOR UPDATE;
SELECT id FROM ppci_stores WHERE id=1 AND company_id=1 FOR UPDATE;
SET @collected = (SELECT COALESCE(SUM(amount),0) FROM ppci_settlements WHERE company_id=1 AND order_id=102);
SET @reserved = (SELECT COALESCE(SUM(amount),0) FROM ppci_order_payment_transactions
                 WHERE company_id=1 AND order_id=102 AND reservation_state='active');
SET @available = GREATEST(0,100-@collected-@reserved);
INSERT INTO ppci_decisions VALUES('payping_first', IF(50<=@available,'accepted','rejected'));
INSERT INTO ppci_settlements(company_id,order_id,amount,method)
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
assert_eq "$(sql -e "SELECT result FROM ppci_decisions WHERE scenario='manual_first_manual'")" "accepted" "manual receipt fits after reserving the active PayPing amount"
assert_eq "$(sql -e "SELECT result FROM ppci_decisions WHERE scenario='manual_first_payping'")" "succeeded" "PayPing finalizer observes the committed manual receipt and accepts only the remaining amount"
assert_eq "$(sql -e "SELECT COALESCE(SUM(amount),0) FROM ppci_settlements WHERE order_id=101")" "90" "manual-first interleaving keeps total collections within the invoice amount"
assert_eq "$(sql -e "SELECT result FROM ppci_decisions WHERE scenario='payping_first'")" "rejected" "manual receipt observes a committed PayPing settlement"
assert_eq "$(sql -e "SELECT COALESCE(SUM(amount),0) FROM ppci_settlements WHERE order_id=102")" "60" "PayPing-first interleaving cannot over-collect the invoice"

echo 'VERIFY_ROW3_SETTLEMENT_CONCURRENCY=PASS'
