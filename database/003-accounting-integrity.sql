-- Row 3: tenant accounting-map integrity for PayPing.
-- Safe to re-run. Apply only to an isolated Development clone after a backup.
-- This migration does not rewrite orders, balances, journals, or settlements.

DROP PROCEDURE IF EXISTS karasani_payping_account_integrity_v1;
DELIMITER //
CREATE PROCEDURE karasani_payping_account_integrity_v1()
BEGIN
  DECLARE v_has_index INT DEFAULT 0;

  -- Never guess when an existing chart is incomplete or non-standard.
  IF EXISTS (
    SELECT 1
    FROM companies c
    JOIN accounts any_a ON any_a.company_id = c.id
    WHERE NOT EXISTS (
      SELECT 1 FROM accounts a
      JOIN accounts p ON p.id = a.parent_id AND p.company_id = a.company_id
      WHERE a.company_id = c.id AND a.code = '1103'
        AND a.level = 3 AND a.type = 'asset' AND a.nature = 'debit'
        AND p.code = '11' AND p.level = 2 AND p.type = 'asset' AND p.nature = 'debit'
    )
    OR NOT EXISTS (
      SELECT 1 FROM accounts a
      JOIN accounts p ON p.id = a.parent_id AND p.company_id = a.company_id
      WHERE a.company_id = c.id AND a.code = '2106'
        AND a.level = 3 AND a.type = 'liability' AND a.nature = 'credit'
        AND p.code = '21' AND p.level = 2 AND p.type = 'liability' AND p.nature = 'credit'
    )
    OR NOT EXISTS (
      SELECT 1 FROM accounts p
      WHERE p.company_id = c.id AND p.code = '11'
        AND p.level = 2 AND p.type = 'asset' AND p.nature = 'debit'
    )
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Row 3 stopped: populated tenant chart has missing/incompatible 1103, 2106, 11 or 21 mapping';
  END IF;

  IF EXISTS (
    SELECT 1 FROM accounts a
    LEFT JOIN accounts p ON p.id = a.parent_id AND p.company_id = a.company_id
    WHERE (a.code = '1103' AND (a.type <> 'asset' OR a.nature <> 'debit' OR a.level <> 3
          OR COALESCE(p.code, '') <> '11'
          OR (a.system_key IS NOT NULL AND a.system_key <> 'ar')))
       OR (a.code = '2106' AND (a.type <> 'liability' OR a.nature <> 'credit' OR a.level <> 3
          OR COALESCE(p.code, '') <> '21'
          OR (a.system_key IS NOT NULL AND a.system_key <> 'customer_advances')))
       OR (a.code = '1107' AND (a.type <> 'asset' OR a.nature <> 'debit' OR a.level <> 3
          OR a.name <> 'وجوه نزد درگاه پی‌پینگ' OR COALESCE(p.code, '') <> '11'
          OR (a.system_key IS NOT NULL AND a.system_key <> 'payping_clearing')))
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Row 3 stopped: an existing system account code has incompatible type, nature, level, name or key';
  END IF;

  IF EXISTS (
    SELECT 1 FROM accounts
    WHERE (system_key = 'ar' AND code <> '1103')
       OR (system_key = 'customer_advances' AND code <> '2106')
       OR (system_key = 'payping_clearing' AND code <> '1107')
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Row 3 stopped: a PayPing system key is already assigned to a different account code';
  END IF;

  IF EXISTS (
    SELECT 1 FROM accounts
    WHERE system_key IS NOT NULL
    GROUP BY company_id, system_key
    HAVING COUNT(*) > 1
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Row 3 stopped: duplicate non-null system_key exists within a tenant';
  END IF;

  IF EXISTS (
    SELECT 1
    FROM companies c
    JOIN accounts any_a ON any_a.company_id = c.id
    WHERE NOT EXISTS (
      SELECT 1 FROM accounts p
      WHERE p.company_id = c.id AND p.code = '11'
        AND p.level = 2 AND p.type = 'asset' AND p.nature = 'debit'
    )
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Row 3 stopped: populated tenant chart has no compatible current-assets parent 11';
  END IF;

  -- Existing standard charts get the missing PayPing clearing account.
  UPDATE accounts
     SET system_key = 'ar'
   WHERE code = '1103' AND level = 3 AND type = 'asset' AND nature = 'debit'
     AND (system_key IS NULL OR system_key = 'ar');

  UPDATE accounts
     SET system_key = 'customer_advances'
   WHERE code = '2106' AND level = 3 AND type = 'liability' AND nature = 'credit'
     AND (system_key IS NULL OR system_key = 'customer_advances');

  INSERT INTO accounts
    (company_id, code, name, parent_id, level, type, nature, system_key)
  SELECT c.id, '1107', 'وجوه نزد درگاه پی‌پینگ', p.id, 3,
         'asset', 'debit', 'payping_clearing'
    FROM companies c
    JOIN accounts p ON p.company_id = c.id AND p.code = '11'
                   AND p.level = 2 AND p.type = 'asset' AND p.nature = 'debit'
   WHERE EXISTS (SELECT 1 FROM accounts x WHERE x.company_id = c.id)
     AND NOT EXISTS (SELECT 1 FROM accounts x WHERE x.company_id = c.id AND x.code = '1107');

  UPDATE accounts
     SET system_key = 'payping_clearing'
   WHERE code = '1107' AND name = 'وجوه نزد درگاه پی‌پینگ'
     AND level = 3 AND type = 'asset' AND nature = 'debit'
     AND (system_key IS NULL OR system_key = 'payping_clearing');

  -- Enforce the one-system-account-per-tenant invariant at the database layer.
  SELECT COUNT(*) INTO v_has_index
    FROM (
      SELECT INDEX_NAME
      FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'accounts'
        AND INDEX_NAME = 'uq_accounts_company_system_key'
      GROUP BY INDEX_NAME
      HAVING MIN(NON_UNIQUE) = 0
         AND GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'company_id,system_key'
    ) AS expected_index;

  IF v_has_index = 0 AND EXISTS (
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'accounts'
      AND INDEX_NAME = 'uq_accounts_company_system_key'
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Row 3 stopped: index name uq_accounts_company_system_key already exists with an incompatible definition';
  END IF;

  IF v_has_index = 0 THEN
    ALTER TABLE accounts
      ADD UNIQUE KEY uq_accounts_company_system_key (company_id, system_key);
  END IF;
END//
DELIMITER ;

CALL karasani_payping_account_integrity_v1();
DROP PROCEDURE karasani_payping_account_integrity_v1;

-- Intentionally retain legacy 'online' in orders.payment_type ENUM for historical rows.
-- New API order creation rejects it; WooCommerce writes the CRM type 'cash' and
-- keeps its independent paid flag in orders.woo_paid. No historical rows are rewritten.
