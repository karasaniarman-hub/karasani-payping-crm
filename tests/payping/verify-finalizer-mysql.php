<?php
declare(strict_types=1);

use Karasani\PayPing\Persistence\PdoPaymentFinalizationRepository;
use Karasani\PayPing\Service\PayPingPaymentFinalizer;
use Karasani\PayPing\Service\VerifiedPaymentProof;

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('MYSQL_PORT') ?: '3306';
$user = getenv('MYSQL_USER') ?: 'root';
$pass = getenv('MYSQL_PASSWORD') ?: 'root';

// This integration test creates and drops an isolated database. Never allow it
// to run against a developer, Sandbox, or Production MySQL instance.
if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('PAYPING_FINALIZER_TEST_ALLOW_DATABASE_RESET') !== '1') {
    fwrite(STDERR, "REFUSED: run this destructive-fixture test only from its explicitly opted-in GitHub Actions step.\\n");
    exit(2);
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "REFUSED: Finalizer CI database host must be loopback.\\n");
    exit(2);
}
$runId = getenv('GITHUB_RUN_ID') ?: '';
$runAttempt = getenv('GITHUB_RUN_ATTEMPT') ?: '';
if (!preg_match('/^[0-9]+$/D', $runId) || !preg_match('/^[0-9]+$/D', $runAttempt)) {
    fwrite(STDERR, "REFUSED: GitHub Actions run identity is missing or invalid.\\n");
    exit(2);
}
$dbName = 'payping_finalizer_ci_' . $runId . '_' . $runAttempt;
$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
// CREATE without DROP: a pre-existing database is a hard failure, never a target
// for destructive reuse. Run ID + attempt also isolates concurrent/retried runs.
$admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($admin, $dbName): void {
    try {
        $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
    } catch (Throwable $e) {
        fwrite(STDERR, "WARNING: isolated Finalizer CI database cleanup failed.\\n");
    }
});
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

function check_result(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}
function proof_for(int $amount, string $clientRef, string $paymentCode, int $paymentRef): VerifiedPaymentProof {
    return new VerifiedPaymentProof($amount, $amount, $clientRef, $paymentCode, $paymentRef,
        '2026-12-16 12:00:00', 'verify_http_200');
}
function seed_order(PDO $pdo, int $companyId, int $orderId, int $storeId, int $amount, string $orderNo): void {
    $q = $pdo->prepare("INSERT INTO orders (id,company_id,store_id,user_id,order_no,final_amount,status,delivery_status)
                        VALUES (?,?,?,?,?,?,'approved','pending')");
    $q->execute([$orderId,$companyId,$storeId,7,$orderNo,$amount]);
}
function seed_payment(PDO $pdo, int $companyId, int $txId, int $orderId, int $amount,
                      string $clientRef, string $paymentCode, int $paymentRef): void {
    $q = $pdo->prepare("INSERT INTO order_payment_transactions
      (id,company_id,order_id,provider,client_ref_id,payment_code,payment_ref_id,amount,status,
       reservation_state,callback_first_received_at,updated_at)
      VALUES (?,?,?,'payping',?,?,?,?,'verification_pending','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $q->execute([$txId,$companyId,$orderId,$clientRef,$paymentCode,$paymentRef,$amount]);
    $n = $pdo->prepare("INSERT INTO order_payment_notifications
      (company_id,transaction_id,callback_status,client_ref_id,payment_code,payment_ref_id,
       reported_amount,processing_state)
      VALUES (?,?,1,?,?,?,?,'received')");
    $n->execute([$companyId,$txId,$clientRef,$paymentCode,$paymentRef,$amount]);
}

$schemas = [
"CREATE TABLE stores (id BIGINT PRIMARY KEY, company_id BIGINT NOT NULL) ENGINE=InnoDB",
"CREATE TABLE orders (
 id BIGINT PRIMARY KEY, company_id BIGINT NOT NULL, store_id BIGINT NOT NULL,
 user_id BIGINT NULL, order_no VARCHAR(40) NOT NULL, final_amount BIGINT NOT NULL,
 status VARCHAR(24) NOT NULL, delivery_status VARCHAR(24) NOT NULL
) ENGINE=InnoDB",
"CREATE TABLE accounts (
 id BIGINT PRIMARY KEY, company_id BIGINT NOT NULL, system_key VARCHAR(40) NOT NULL,
 type VARCHAR(20) NOT NULL, nature VARCHAR(20) NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE KEY uq_company_system (company_id,system_key)
) ENGINE=InnoDB",
"CREATE TABLE settlements (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, company_id BIGINT NOT NULL, store_id BIGINT NOT NULL,
 order_id BIGINT NULL, amount BIGINT NOT NULL, method VARCHAR(24) NOT NULL, paid_at DATE NOT NULL,
 reference VARCHAR(100) NULL, note TEXT NULL, check_status VARCHAR(16) NULL, created_by BIGINT NULL,
 created_actor_type VARCHAR(16) NOT NULL DEFAULT 'user', source VARCHAR(24) NOT NULL DEFAULT 'manual',
 source_ref VARCHAR(100) NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_settlement_source_ref (company_id,source,source_ref),
 KEY idx_set_company_order (company_id,order_id)
) ENGINE=InnoDB",
"CREATE TABLE order_payment_transactions (
 id BIGINT PRIMARY KEY, company_id BIGINT NOT NULL, order_id BIGINT NOT NULL, provider VARCHAR(24) NOT NULL,
 client_ref_id VARCHAR(100) NOT NULL, payment_code VARCHAR(100) NOT NULL, payment_ref_id BIGINT NOT NULL,
 amount BIGINT NOT NULL, status VARCHAR(32) NOT NULL, reservation_state VARCHAR(16) NOT NULL,
 callback_first_received_at DATETIME NULL, gateway_amount BIGINT NULL, paid_at DATETIME NULL,
 verification_evidence VARCHAR(64) NULL, verified_at DATETIME NULL, last_http_status INT NULL,
 last_error_code VARCHAR(64) NULL, updated_at DATETIME NULL
) ENGINE=InnoDB",
"CREATE TABLE order_payment_notifications (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, company_id BIGINT NOT NULL, transaction_id BIGINT NOT NULL,
 callback_status TINYINT NOT NULL, client_ref_id VARCHAR(100) NOT NULL, payment_code VARCHAR(100) NOT NULL,
 payment_ref_id BIGINT NOT NULL, reported_amount BIGINT NOT NULL, processing_state VARCHAR(16) NOT NULL
) ENGINE=InnoDB",
"CREATE TABLE order_payment_allocations (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, company_id BIGINT NOT NULL, order_id BIGINT NOT NULL,
 transaction_id BIGINT NOT NULL, settlement_id BIGINT NOT NULL, amount BIGINT NOT NULL,
 UNIQUE KEY uq_company_transaction (company_id,transaction_id),
 UNIQUE KEY uq_company_settlement (company_id,settlement_id)
) ENGINE=InnoDB",
"CREATE TABLE journal_entries (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, company_id BIGINT NOT NULL, entry_no VARCHAR(30) NOT NULL,
 entry_date DATE NOT NULL, kind VARCHAR(20) NOT NULL, description VARCHAR(255) NULL,
 status VARCHAR(20) NOT NULL, total_debit BIGINT NOT NULL, total_credit BIGINT NOT NULL,
 ref_type VARCHAR(40) NULL, ref_id BIGINT NULL, created_by BIGINT NULL,
 created_actor_type VARCHAR(16) NOT NULL DEFAULT 'user', posted_at DATETIME NULL,
 UNIQUE KEY uq_je_no (company_id,entry_no), UNIQUE KEY uq_je_ref (company_id,ref_type,ref_id)
) ENGINE=InnoDB",
"CREATE TABLE journal_lines (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, company_id BIGINT NOT NULL, entry_id BIGINT NOT NULL,
 account_id BIGINT NOT NULL, debit BIGINT NOT NULL, credit BIGINT NOT NULL,
 description VARCHAR(255) NULL, store_id BIGINT NULL, user_id BIGINT NULL,
 order_id BIGINT NULL, sort_order INT NOT NULL
) ENGINE=InnoDB"
];
foreach ($schemas as $schema) $pdo->exec($schema);

$pdo->exec("INSERT INTO stores VALUES (20,1),(21,2)");
$pdo->exec("INSERT INTO accounts VALUES
 (1107,1,'payping_clearing','asset','debit',1),
 (1103,1,'ar','asset','debit',1),
 (2106,1,'customer_advances','liability','credit',1),
 (2107,2,'payping_clearing','asset','debit',1),
 (2103,2,'ar','asset','debit',1),
 (2206,2,'customer_advances','liability','credit',1)");

require_once __DIR__ . '/../../api/payping/Accounting/PaymentJournalPolicy.php';
require_once __DIR__ . '/../../api/payping/Accounting/PayPingJournalWriter.php';
require_once __DIR__ . '/../../api/payping/Service/PaymentFinalizationRepository.php';
require_once __DIR__ . '/../../api/payping/Service/VerifiedPaymentProof.php';
require_once __DIR__ . '/../../api/payping/Service/PaymentFinalizer.php';
require_once __DIR__ . '/../../api/payping/Service/PayPingReviewRequired.php';
require_once __DIR__ . '/../../api/payping/Persistence/PdoPaymentFinalizationRepository.php';
require_once __DIR__ . '/../../api/payping/Service/PayPingPaymentFinalizer.php';

$finalizer = new PayPingPaymentFinalizer(new PdoPaymentFinalizationRepository($pdo));

// Successful payment, accounting settlement/allocation/journal and tenant actor attribution.
seed_order($pdo,1,10,20,100,'INV-10');
seed_payment($pdo,1,100,10,50,'client-100','code-100',900100);
$result = $finalizer->finalize(1,100,proof_for(50,'client-100','code-100',900100));
check_result($result['status']==='succeeded','verified PayPing payment finalizes successfully');
check_result((int)$pdo->query("SELECT COUNT(*) FROM settlements WHERE company_id=1 AND source='payping' AND source_ref='order_payment_txn:100' AND method='payping' AND created_actor_type='system' AND created_by IS NULL")->fetchColumn()===1,
 'PayPing settlement is uniquely sourced and attributed to system');
check_result((int)$pdo->query("SELECT COUNT(*) FROM order_payment_allocations WHERE company_id=1 AND transaction_id=100 AND amount=50")->fetchColumn()===1,
 'successful payment creates one invoice allocation');
check_result((int)$pdo->query("SELECT total_debit=total_credit FROM journal_entries WHERE company_id=1 AND ref_type='settlement' AND ref_id=".$result['settlement_id'])->fetchColumn()===1,
 'PayPing journal is balanced');

// Replay must return the same allocation/journal and create no duplicate rows.
$replay = $finalizer->finalize(1,100,proof_for(50,'client-100','code-100',900100));
check_result(($replay['idempotent']??false)===true && $replay['settlement_id']===$result['settlement_id'],
 'replayed successful payment returns the original settlement');
check_result((int)$pdo->query("SELECT COUNT(*) FROM settlements WHERE company_id=1 AND order_id=10")->fetchColumn()===1,
 'replay does not create a second settlement');

// Two partial payments consume the same invoice balance without exceeding it.
seed_order($pdo,1,20,20,100,'INV-20');
seed_payment($pdo,1,200,20,40,'client-200','code-200',900200);
seed_payment($pdo,1,201,20,60,'client-201','code-201',900201);
$p1=$finalizer->finalize(1,200,proof_for(40,'client-200','code-200',900200));
$p2=$finalizer->finalize(1,201,proof_for(60,'client-201','code-201',900201));
check_result($p1['status']==='succeeded' && $p2['status']==='succeeded',
 'two partial PayPing payments can settle one invoice in sequence');
check_result((int)$pdo->query("SELECT SUM(amount) FROM settlements WHERE company_id=1 AND order_id=20")->fetchColumn()===100,
 'partial allocations exactly match invoice amount');

// Overpayment is moved to review with no settlement/allocation/journal.
seed_order($pdo,1,30,20,100,'INV-30');
seed_payment($pdo,1,300,30,110,'client-300','code-300',900300);
$over=$finalizer->finalize(1,300,proof_for(110,'client-300','code-300',900300));
check_result($over['status']==='review_required' && $over['reason']==='order_overpayment_or_competing_reservation',
 'PayPing overpayment is routed to review');
check_result((int)$pdo->query("SELECT COUNT(*) FROM settlements WHERE company_id=1 AND order_id=30")->fetchColumn()===0
 && (int)$pdo->query("SELECT COUNT(*) FROM order_payment_allocations WHERE company_id=1 AND transaction_id=300")->fetchColumn()===0,
 'overpayment review creates no financial rows');

// Tenant isolation: a tenant-2 transaction cannot resolve tenant-1 order 10.
seed_payment($pdo,2,400,10,20,'client-400','code-400',900400);
$tenant=$finalizer->finalize(2,400,proof_for(20,'client-400','code-400',900400));
check_result($tenant['status']==='review_required' && $tenant['reason']==='order_not_found_in_tenant',
 'cross-tenant order reference is rejected');
check_result((int)$pdo->query("SELECT COUNT(*) FROM settlements WHERE company_id=2 AND order_id=10")->fetchColumn()===0,
 'tenant isolation prevents cross-company settlement');

// Inject a journal-line write failure after settlement/allocation/header inserts.
// The finalizer must roll back every financial row and leave the reservation active.
seed_order($pdo,1,40,20,100,'INV-40');
seed_payment($pdo,1,500,40,25,'client-500','code-500',900500);
$pdo->exec("CREATE TRIGGER fail_payping_journal_line BEFORE INSERT ON journal_lines
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected PayPing journal line failure'");
$failed=false;
try {
    $finalizer->finalize(1,500,proof_for(25,'client-500','code-500',900500));
} catch (Throwable $e) {
    $failed=true;
}
check_result($failed,'injected PayPing journal write failure escapes finalizer');
check_result((int)$pdo->query("SELECT COUNT(*) FROM settlements WHERE company_id=1 AND order_id=40")->fetchColumn()===0
 && (int)$pdo->query("SELECT COUNT(*) FROM order_payment_allocations WHERE company_id=1 AND transaction_id=500")->fetchColumn()===0
 && (int)$pdo->query("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND description='PayPing collection for order INV-40'")->fetchColumn()===0,
 'finalizer journal failure rolls back settlement and allocation atomically');
$state=$pdo->query("SELECT status,reservation_state FROM order_payment_transactions WHERE id=500 AND company_id=1")->fetch();
check_result($state['status']==='verification_pending' && $state['reservation_state']==='active',
 'journal failure preserves the pending payment reservation for retry/review');

// The shutdown handler also cleans this run-specific fixture if an assertion exits early.
$admin->exec("DROP DATABASE `{$dbName}`");
echo "VERIFY_ROW2_FINALIZER_MYSQL=PASS\n";
