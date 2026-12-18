<?php
declare(strict_types=1);

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('MYSQL_PORT') ?: '3306';
$user = getenv('MYSQL_USER') ?: 'root';
$pass = getenv('MYSQL_PASSWORD') ?: 'root';
// Destructive MySQL fixtures are CI-only and require explicit opt-in.
$runId = getenv('GITHUB_RUN_ID') ?: '';
$runAttempt = getenv('GITHUB_RUN_ATTEMPT') ?: '';
if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('PAYPING_MYSQL_TEST_ALLOW_DATABASE_RESET') !== '1'
    || !in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
    || !preg_match('/^[0-9]+$/D', $runId)
    || !preg_match('/^[0-9]+$/D', $runAttempt)) {
    fwrite(STDERR, "REFUSED: destructive rollback fixture is CI-only and loopback-only.\\n");
    exit(2);
}
$dbName = 'payping_row3_journal_ci_' . $runId . '_' . $runAttempt;


$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($admin, $dbName): void { try { $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`"); } catch (Throwable $e) { fwrite(STDERR, "WARNING: rollback fixture cleanup failed.\\n"); } });
$admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

function db(): PDO {
    global $pdo;
    return $pdo;
}
function assert_true(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$schemas = [
"CREATE TABLE accounts (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  company_id BIGINT NOT NULL,
  system_key VARCHAR(40) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB",
"CREATE TABLE orders (
  id BIGINT PRIMARY KEY,
  company_id BIGINT NOT NULL,
  order_no VARCHAR(40) NOT NULL
) ENGINE=InnoDB",
"CREATE TABLE settlements (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  company_id BIGINT NOT NULL,
  store_id BIGINT NOT NULL,
  order_id BIGINT NULL,
  amount BIGINT NOT NULL,
  method VARCHAR(24) NOT NULL,
  paid_at DATE NOT NULL,
  check_number VARCHAR(50) NULL,
  check_status VARCHAR(16) NULL
) ENGINE=InnoDB",
"CREATE TABLE journal_entries (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  company_id BIGINT NOT NULL,
  entry_no VARCHAR(30) NOT NULL,
  entry_date DATE NOT NULL,
  kind VARCHAR(20) NOT NULL,
  description VARCHAR(255) NULL,
  status VARCHAR(20) NOT NULL,
  total_debit BIGINT NOT NULL,
  total_credit BIGINT NOT NULL,
  ref_type VARCHAR(40) NULL,
  ref_id BIGINT NULL,
  created_by BIGINT NULL,
  posted_at DATETIME NULL,
  UNIQUE KEY uq_je_ref (company_id, ref_type, ref_id),
  UNIQUE KEY uq_je_no (company_id, entry_no)
) ENGINE=InnoDB",
"CREATE TABLE journal_lines (
  id BIGINT PRIMARY KEY AUTO_INCREMENT,
  company_id BIGINT NOT NULL,
  entry_id BIGINT NOT NULL,
  account_id BIGINT NOT NULL,
  debit BIGINT NOT NULL,
  credit BIGINT NOT NULL,
  description VARCHAR(255) NULL,
  store_id BIGINT NULL,
  user_id BIGINT NULL,
  order_id BIGINT NULL,
  sort_order INT NOT NULL
) ENGINE=InnoDB"
];
foreach ($schemas as $schema) {
    $pdo->exec($schema);
}
$pdo->exec("INSERT INTO accounts (id,company_id,system_key) VALUES
 (1,1,'ar'),(2,1,'cash'),(3,1,'sales_return'),(4,1,'notes_receivable')");
$pdo->exec("INSERT INTO orders (id,company_id,order_no) VALUES (10,1,'INV-10')");
require_once __DIR__ . '/../../api/acc_auto.php';

// Successful manual receipt: settlement and balanced journal are both committed.
$pdo->beginTransaction();
$pdo->exec("INSERT INTO settlements (id,company_id,store_id,order_id,amount,method,paid_at)
            VALUES (100,1,20,10,100,'cash','2026-12-16')");
acc_auto_settlement(1, 100, 7, true);
$pdo->commit();
assert_true((int)$pdo->query("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND ref_type='settlement' AND ref_id=100")->fetchColumn() === 1,
    'strict manual receipt writes exactly one journal');
assert_true((int)$pdo->query("SELECT total_debit=total_credit FROM journal_entries WHERE company_id=1 AND ref_id=100")->fetchColumn() === 1,
    'manual receipt journal is balanced');

// Inject a failure after the journal header is inserted but while its first line
// is written. Strict mode must propagate it so the caller rolls back both rows.
$pdo->exec("CREATE TRIGGER fail_journal_line BEFORE INSERT ON journal_lines
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected journal line failure'");
$pdo->beginTransaction();
$pdo->exec("INSERT INTO settlements (id,company_id,store_id,order_id,amount,method,paid_at)
            VALUES (101,1,20,10,50,'cash','2026-12-16')");
$thrown = false;
try {
    acc_auto_settlement(1, 101, 7, true);
} catch (Throwable $e) {
    $thrown = true;
    if ($pdo->inTransaction()) $pdo->rollBack();
}
assert_true($thrown, 'strict manual receipt propagates an injected journal-line write failure');
assert_true((int)$pdo->query("SELECT COUNT(*) FROM settlements WHERE id=101")->fetchColumn() === 0,
    'injected journal-line failure rolls back the settlement row');
assert_true((int)$pdo->query("SELECT COUNT(*) FROM journal_entries WHERE ref_type='settlement' AND ref_id=101")->fetchColumn() === 0,
    'injected journal-line failure rolls back the already-inserted journal header');

// Check status and journal must also roll back together on the same injected writer failure.
$pdo->exec("INSERT INTO settlements (id,company_id,store_id,order_id,amount,method,paid_at,check_number,check_status)
            VALUES (102,1,20,10,75,'check','2026-12-16','CHK-102','pending')");
$pdo->beginTransaction();
$pdo->exec("UPDATE settlements SET check_status='cleared' WHERE id=102 AND company_id=1");
$thrown = false;
try {
    acc_auto_check_status(1, 102, 7, 'cleared', true);
} catch (Throwable $e) {
    $thrown = true;
    if ($pdo->inTransaction()) $pdo->rollBack();
}
assert_true($thrown, 'strict cleared-check accounting propagates an injected journal-line write failure');
assert_true((string)$pdo->query("SELECT check_status FROM settlements WHERE id=102")->fetchColumn() === 'pending',
    'failed cleared-check journal restores the check to pending');
assert_true((int)$pdo->query("SELECT COUNT(*) FROM journal_entries WHERE ref_type='check_cleared' AND ref_id=102")->fetchColumn() === 0,
    'failed cleared-check journal leaves no partial journal');

$admin->exec("DROP DATABASE `{$dbName}`");
echo "VERIFY_ROW3_ACCOUNTING_ROLLBACK=PASS\n";
