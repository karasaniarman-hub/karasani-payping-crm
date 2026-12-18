<?php
declare(strict_types=1);

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('MYSQL_PORT') ?: '3306';
$user = getenv('MYSQL_USER') ?: 'root';
$pass = getenv('MYSQL_PASSWORD') ?: 'root';
$dsn = "mysql:host={$host};port={$port};charset=utf8mb4";
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO($dsn, $user, $pass, $options);
$db = 'payping_sms_claim_ci';
$admin->exec("DROP DATABASE IF EXISTS `{$db}`");
$admin->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$dsnDb = $dsn . ";dbname={$db}";
$a = new PDO($dsnDb, $user, $pass, $options);
$b = new PDO($dsnDb, $user, $pass, $options);
try {
    $a->exec("CREATE TABLE outbox (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        status VARCHAR(32) NOT NULL,
        available_at DATETIME NOT NULL,
        lease_token CHAR(36) NULL,
        lease_until DATETIME NULL,
        error VARCHAR(128) NULL,
        processed_at DATETIME NULL
    ) ENGINE=InnoDB");
    $a->exec("INSERT INTO outbox(status,available_at) VALUES
        ('queued',UTC_TIMESTAMP()),('queued',UTC_TIMESTAMP()),('processing',UTC_TIMESTAMP()),('payment_pending',UTC_TIMESTAMP())");

    $a->beginTransaction();
    $first = $a->query("SELECT id FROM outbox WHERE status='queued' AND available_at<=UTC_TIMESTAMP()
        ORDER BY id ASC LIMIT 1 FOR UPDATE SKIP LOCKED")->fetchColumn();
    $b->beginTransaction();
    $second = $b->query("SELECT id FROM outbox WHERE status='queued' AND available_at<=UTC_TIMESTAMP()
        ORDER BY id ASC LIMIT 1 FOR UPDATE SKIP LOCKED")->fetchColumn();
    if ((int)$first !== 1 || (int)$second !== 2) {
        throw new RuntimeException("SKIP LOCKED did not isolate concurrent claims: first={$first}, second={$second}");
    }
    $a->commit();
    $b->commit();
    echo "PASS - concurrent transactions claim different queued rows with SKIP LOCKED\n";

    $a->exec("UPDATE outbox SET status='processing',lease_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id=3");
    $a->exec("UPDATE outbox SET status='payment_pending',lease_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id=4");
    $a->exec("UPDATE outbox SET status='manual_review',lease_token=NULL,lease_until=NULL,processed_at=UTC_TIMESTAMP(),
        error='worker_lease_expired_result_requires_manual_review'
        WHERE status IN ('processing','payment_pending') AND lease_until IS NOT NULL AND lease_until<UTC_TIMESTAMP()");
    $states = $a->query("SELECT status FROM outbox WHERE id IN (3,4) ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    if ($states !== ['manual_review','manual_review']) {
        throw new RuntimeException('Expired worker leases did not move to manual_review.');
    }
    echo "PASS - expired processing/payment_pending leases become manual_review\n";
    echo "VERIFY_ORDER_PAYPING_SMS_OUTBOX_CLAIM_MYSQL=PASS\n";
} finally {
    if ($a->inTransaction()) $a->rollBack();
    if ($b->inTransaction()) $b->rollBack();
    $admin->exec("DROP DATABASE IF EXISTS `{$db}`");
}
