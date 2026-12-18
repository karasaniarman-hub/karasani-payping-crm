-- Sanitized MySQL 8 fixture based on the Sandbox DDL for companies/accounts.
-- Synthetic rows only. No customer, payment, or production data.
CREATE TABLE `companies` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `slug` varchar(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('active','suspended','expired') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT 'active',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `accounts` (
  `id` int NOT NULL AUTO_INCREMENT,
  `company_id` int NOT NULL,
  `code` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'کد حساب، مثل 1101',
  `name` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `parent_id` int DEFAULT NULL,
  `level` tinyint NOT NULL DEFAULT '1' COMMENT '1=گروه 2=کل 3=معین 4=تفصیلی',
  `type` enum('asset','liability','equity','income','expense','cogs') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `nature` enum('debit','credit') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'ماهیت: بدهکار یا بستانکار',
  `system_key` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'کلید حساب‌های موردنیاز سند خودکار؛ حذف‌ناپذیر',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `note` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_acc_code` (`company_id`,`code`),
  KEY `idx_acc_parent` (`company_id`,`parent_id`),
  KEY `idx_acc_sys` (`company_id`,`system_key`),
  KEY `idx_acc_type` (`company_id`,`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='کدینگ حساب — accounting-core-v1';

-- Synthetic tenant 1 has a standard populated chart, missing only PayPing clearing.
-- Synthetic tenant 2 has no chart and must remain untouched.
INSERT INTO companies (id, name, slug) VALUES
  (1, 'Synthetic CI Tenant One', 'ci-tenant-one'),
  (2, 'Synthetic CI Tenant Two', 'ci-tenant-two'),
  (3, 'Synthetic CI Tenant Three', 'ci-tenant-three');

INSERT INTO accounts (id, company_id, code, name, parent_id, level, type, nature, system_key) VALUES
  (1, 1, '1', 'دارایی', NULL, 1, 'asset', 'debit', NULL),
  (2, 1, '11', 'دارایی جاری', 1, 2, 'asset', 'debit', NULL),
  (3, 1, '1103', 'حساب‌های دریافتنی تجاری', 2, 3, 'asset', 'debit', 'ar'),
  (4, 1, '2', 'بدهی', NULL, 1, 'liability', 'credit', NULL),
  (5, 1, '21', 'بدهی جاری', 4, 2, 'liability', 'credit', NULL),
  (6, 1, '2106', 'پیش‌دریافت از مشتریان', 5, 3, 'liability', 'credit', 'customer_advances');

-- Tenant 3 already has the PayPing clearing account, matching the clean Sandbox DDL.
INSERT INTO accounts (company_id, code, name, parent_id, level, type, nature, system_key) VALUES
  (3, '1', 'دارایی', NULL, 1, 'asset', 'debit', NULL),
  (3, '11', 'دارایی جاری', 7, 2, 'asset', 'debit', NULL),
  (3, '1103', 'حساب‌های دریافتنی تجاری', 8, 3, 'asset', 'debit', 'ar'),
  (3, '2', 'بدهی', NULL, 1, 'liability', 'credit', NULL),
  (3, '21', 'بدهی جاری', 10, 2, 'liability', 'credit', NULL),
  (3, '2106', 'پیش‌دریافت از مشتریان', 11, 3, 'liability', 'credit', 'customer_advances'),
  (3, '1107', 'وجوه نزد درگاه پی‌پینگ', 8, 3, 'asset', 'debit', 'payping_clearing');
