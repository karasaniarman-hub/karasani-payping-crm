<?php
declare(strict_types=1);

use Karasani\PayPing\Persistence\PdoPaymentFinalizationRepository;
use Karasani\PayPing\Service\PayPingPaymentFinalizer;
use Karasani\PayPing\Service\VerifiedPaymentProof;

// Child mode executes the real POST /api/settlements route with isolated auth/body stubs.
if (($argv[1] ?? '') === 'route') {
    $host = getenv('MYSQL_HOST') ?: '127.0.0.1';
    $port = getenv('MYSQL_PORT') ?: '3306';
    $user = getenv('MYSQL_USER') ?: 'root';
    $pass = getenv('MYSQL_PASSWORD') ?: 'root';
    $pdo = new PDO("mysql:host={$host};port={$port};dbname=payping_row3_route_ci;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    function db(): PDO { global $pdo; return $pdo; }
    function require_role(...$roles): array { return ['cid'=>1,'uid'=>7]; }
    function get_body(): array {
        global $argv;
        return json_decode(base64_decode($argv[2] ?? ''), true) ?: [];
    }
    function json_success($data = [], $message = ''): void {
        echo json_encode(['success'=>true,'data'=>$data,'message'=>$message], JSON_UNESCAPED_UNICODE);
        exit(0);
    }
    function json_error($message, $status = 400): void {
        echo json_encode(['success'=>false,'error'=>$message,'status'=>$status], JSON_UNESCAPED_UNICODE);
        exit(0);
    }
    $method='POST'; $id=null; $parts=[];
    include __DIR__ . '/../../api/routes/settlements.php';
    exit(0);
}

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('MYSQL_PORT') ?: '3306';
$user = getenv('MYSQL_USER') ?: 'root';
$pass = getenv('MYSQL_PASSWORD') ?: 'root';
$dbName = 'payping_row3_route_ci';
$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
$admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

function route_check(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}
function call_manual_settlement_route(array $body): array {
    $command = [PHP_BINARY, __FILE__, 'route', base64_encode(json_encode($body, JSON_THROW_ON_ERROR))];
    $pipes = [];
    $process = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not start settlement route subprocess.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    $decoded = json_decode((string)$stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Settlement route returned invalid JSON. exit='.$exit.' stderr='.$stderr.' stdout='.$stdout);
    }
    return $decoded;
}
function seed_route_order(PDO $pdo, int $id, int $amount): void {
    $q=$pdo->prepare("INSERT INTO orders (id,company_id,store_id,user_id,order_no,final_amount,status,delivery_status)
                      VALUES (?,1,20,7,?,?,'approved','delivered')");
    $q->execute([$id,'INV-'.$id,$amount]);
}
function seed_route_payment(PDO $pdo, int $id, int $orderId, int $amount): void {
    $client='route-client-'.$id; $code='route-code-'.$id; $ref=910000+$id;
    $q=$pdo->prepare("INSERT INTO order_payment_transactions
      (id,company_id,order_id,provider,client_ref_id,payment_code,payment_ref_id,amount,status,
       reservation_state,callback_first_received_at,updated_at)
      VALUES (?,1,?,'payping',?,?,?,?,'verification_pending','active',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $q->execute([$id,$orderId,$client,$code,$ref,$amount]);
    $n=$pdo->prepare("INSERT INTO order_payment_notifications
      (company_id,transaction_id,callback_status,client_ref_id,payment_code,payment_ref_id,reported_amount,processing_state)
      VALUES (1,?,1,?,?,?,?,'received')");
    $n->execute([$id,$client,$code,$ref,$amount]);
}
function route_proof(int $id,int $amount): VerifiedPaymentProof {
    return new VerifiedPaymentProof($amount,$amount,'route-client-'.$id,'route-code-'.$id,910000+$id,
        '2026-12-16 12:00:00','verify_http_200');
}

$schemas = [
"CREATE TABLE stores (id BIGINT PRIMARY KEY, company_id BIGINT NOT NULL) ENGINE=InnoDB",
"CREATE TABLE orders (
 id BIGINT PRIMARY KEY, company_id BIGINT NOT NULL, store_id BIGINT NOT NULL, user_id BIGINT NULL,
 order_no VARCHAR(40) NOT NULL, final_amount BIGINT NOT NULL, status VARCHAR(24) NOT NULL,
 delivery_status VARCHAR(24) NOT NULL
) ENGINE=InnoDB",
"CREATE TABLE accounts (
 id BIGINT PRIMARY KEY, company_id BIGINT NOT NULL, code VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL,
 parent_id BIGINT NULL, level TINYINT NOT NULL, type VARCHAR(20) NOT NULL, nature VARCHAR(20) NOT NULL,
 system_key VARCHAR(40) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB",
"CREATE TABLE settlements (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, company_id BIGINT NOT NULL, store_id BIGINT NOT NULL, order_id BIGINT NULL,
 amount BIGINT NOT NULL, method VARCHAR(24) NOT NULL, paid_at DATE NOT NULL, check_number VARCHAR(50) NULL,
 check_date DATE NULL, check_bank VARCHAR(100) NULL, check_status VARCHAR(16) NULL, reference VARCHAR(100) NULL,
 note TEXT NULL, created_by BIGINT NULL, created_actor_type VARCHAR(16) NOT NULL DEFAULT 'user',
 source VARCHAR(24) NOT NULL DEFAULT 'manual', source_ref VARCHAR(100) NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_settlement_source_ref (company_id,source,source_ref), KEY idx_set_company_order (company_id,order_id)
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
 UNIQUE KEY uq_company_transaction (company_id,transaction_id), UNIQUE KEY uq_company_settlement (company_id,settlement_id)
) ENGINE=InnoDB",
"CREATE TABLE journal_entries (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, company_id BIGINT NOT NULL, entry_no VARCHAR(30) NOT NULL,
 entry_date DATE NOT NULL, kind VARCHAR(20) NOT NULL, description VARCHAR(255) NULL, status VARCHAR(20) NOT NULL,
 total_debit BIGINT NOT NULL, total_credit BIGINT NOT NULL, ref_type VARCHAR(40) NULL, ref_id BIGINT NULL,
 created_by BIGINT NULL, created_actor_type VARCHAR(16) NOT NULL DEFAULT 'user', posted_at DATETIME NULL,
 UNIQUE KEY uq_je_no (company_id,entry_no), UNIQUE KEY uq_je_ref (company_id,ref_type,ref_id)
) ENGINE=InnoDB",
"CREATE TABLE journal_lines (
 id BIGINT PRIMARY KEY AUTO_INCREMENT, company_id BIGINT NOT NULL, entry_id BIGINT NOT NULL,
 account_id BIGINT NOT NULL, debit BIGINT NOT NULL, credit BIGINT NOT NULL, description VARCHAR(255) NULL,
 store_id BIGINT NULL, user_id BIGINT NULL, order_id BIGINT NULL, sort_order INT NOT NULL
) ENGINE=InnoDB"
];
foreach($schemas as $schema) $pdo->exec($schema);
$pdo->exec("INSERT INTO stores VALUES (20,1)");
$pdo->exec("INSERT INTO accounts VALUES
 (1103,1,'1103','حساب‌های دریافتنی',NULL,3,'asset','debit','ar',1),
 (1101,1,'1101','صندوق',NULL,3,'asset','debit','cash',1),
 (2106,1,'2106','پیش‌دریافت مشتریان',NULL,3,'liability','credit','customer_advances',1),
 (1107,1,'1107','وجوه نزد پی‌پینگ',NULL,3,'asset','debit','payping_clearing',1)");

require_once __DIR__ . '/../../api/payping/Accounting/PaymentJournalPolicy.php';
require_once __DIR__ . '/../../api/payping/Accounting/PayPingJournalWriter.php';
require_once __DIR__ . '/../../api/payping/Service/PaymentFinalizationRepository.php';
require_once __DIR__ . '/../../api/payping/Service/VerifiedPaymentProof.php';
require_once __DIR__ . '/../../api/payping/Service/PaymentFinalizer.php';
require_once __DIR__ . '/../../api/payping/Service/PayPingReviewRequired.php';
require_once __DIR__ . '/../../api/payping/Persistence/PdoPaymentFinalizationRepository.php';
require_once __DIR__ . '/../../api/payping/Service/PayPingPaymentFinalizer.php';
$finalizer=new PayPingPaymentFinalizer(new PdoPaymentFinalizationRepository($pdo));

// Manual-first: actual HTTP route reserves against the active PayPing amount,
// writes its CRM journal, then the actual finalizer accepts only the remaining balance.
seed_route_order($pdo,101,100);
seed_route_payment($pdo,1001,101,50);
$manualBody=['store_id'=>20,'order_id'=>101,'amount'=>40,'method'=>'cash','paid_at'=>'2026-12-16',
             'reference'=>'MANUAL-101','note'=>'manual-first'];
$manual=call_manual_settlement_route($manualBody);
route_check(($manual['success']??false)===true,'actual manual settlement route accepts amount within the remaining unreserved balance');
route_check((int)$pdo->query("SELECT SUM(amount) FROM settlements WHERE company_id=1 AND order_id=101")->fetchColumn()===40,
 'manual-first route commits the manual receipt');
route_check((int)$pdo->query("SELECT COUNT(*) FROM settlements WHERE company_id=1 AND order_id=101 AND created_by=7 AND created_actor_type='user' AND source='manual'")->fetchColumn()===1,
 'manual route preserves user actor attribution and manual source');
$duplicate=call_manual_settlement_route($manualBody);
route_check(($duplicate['success']??false)===true && ($duplicate['data']['duplicate']??false)===true,
 'actual manual route recognizes the same receipt retry before the overpayment guard');
$payping=$finalizer->finalize(1,1001,route_proof(1001,50));
route_check($payping['status']==='succeeded','PayPing finalizer accepts the remaining amount after the actual manual route');
route_check((int)$pdo->query("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND ref_type='settlement' AND ref_id=".$payping['settlement_id']." AND created_by IS NULL AND created_actor_type='system'")->fetchColumn()===1,
 'PayPing journal preserves system actor attribution');
route_check((int)$pdo->query("SELECT SUM(amount) FROM settlements WHERE company_id=1 AND order_id=101")->fetchColumn()===90,
 'manual-first actual route and finalizer stay within invoice amount');

// PayPing-first: the actual finalizer settles 60, then the actual manual route
// must reject a 50 receipt because only 40 remains.
seed_route_order($pdo,102,100);
seed_route_payment($pdo,1002,102,60);
$first=$finalizer->finalize(1,1002,route_proof(1002,60));
route_check($first['status']==='succeeded','PayPing-first payment finalizes');
$manualRejected=call_manual_settlement_route([
 'store_id'=>20,'order_id'=>102,'amount'=>50,'method'=>'cash','paid_at'=>'2026-12-16',
 'reference'=>'MANUAL-102','note'=>'payping-first'
]);
route_check(($manualRejected['success']??true)===false && (int)($manualRejected['status']??0)===409,
 'actual manual route rejects an over-collection after PayPing has committed');
route_check((int)$pdo->query("SELECT SUM(amount) FROM settlements WHERE company_id=1 AND order_id=102")->fetchColumn()===60,
 'PayPing-first actual route/finalizer interleaving does not over-collect');

// Inject an accounting-line failure through the actual manual route. Its
// settlement insert and already-started journal header must both roll back.
seed_route_order($pdo,103,100);
$pdo->exec("CREATE TRIGGER fail_route_journal_line BEFORE INSERT ON journal_lines
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='injected route journal line failure'");
$routeFailure=call_manual_settlement_route([
 'store_id'=>20,'order_id'=>103,'amount'=>20,'method'=>'cash','paid_at'=>'2026-12-16',
 'reference'=>'MANUAL-103','note'=>'rollback-test'
]);
route_check(($routeFailure['success']??true)===false && (int)($routeFailure['status']??0)===500,
 'actual manual route reports failure when its accounting journal insert fails');
route_check((int)$pdo->query("SELECT COUNT(*) FROM settlements WHERE company_id=1 AND order_id=103")->fetchColumn()===0,
 'actual manual route rolls back settlement on journal failure');
route_check((int)$pdo->query("SELECT COUNT(*) FROM journal_entries WHERE company_id=1 AND description='وصولی فروشگاه' AND ref_type='settlement'")->fetchColumn()===1,
 'manual route journal failure leaves no third partial journal');

$admin->exec("DROP DATABASE `{$dbName}`");
echo "VERIFY_ROW3_MANUAL_ROUTE_FINALIZER_MYSQL=PASS\n";
