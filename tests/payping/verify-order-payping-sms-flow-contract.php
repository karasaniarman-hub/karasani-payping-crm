<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$helper = file_get_contents($root . '/api/payping/order_confirmation_sms.php');
$orders = file_get_contents($root . '/api/routes/orders.php');
$migration = file_get_contents($root . '/database/005-order-payping-sms.sql');
$outboxMigration = file_get_contents($root . '/database/006-order-payping-sms-outbox.sql');
if (!is_string($helper) || !is_string($orders) || !is_string($migration) || !is_string($outboxMigration)) {
    fwrite(STDERR, "Unable to read post-confirmation SMS sources\n");
    exit(1);
}

$confirmPos = strpos($orders, 'if ($action === \'confirm\') {');
$hookPos = strpos($orders, 'payping_enqueue_order_confirmation_link_sms(');
$deliverPos = strpos($orders, 'if ($action === \'deliver\') {');
$checks = [
    'hook is inside confirmation action' => $confirmPos !== false && $hookPos !== false && $deliverPos !== false && $confirmPos < $hookPos && $hookPos < $deliverPos,
    'hook uses tenant from verified order lookup' => str_contains($orders, '$ordCid') && str_contains($orders, '(int)($user[\'uid\'] ?? 0)'),
    'tenant opt-in must be explicitly enabled' => str_contains($helper, 'visitor_order_payping_link_sms_enabled') && str_contains($helper, "!== '1'"),
    'only confirmed cash orders are eligible' => str_contains($helper, "\$order['status'] !== 'confirmed'") && str_contains($helper, "\$order['payment_type'] !== 'cash'"),
    'outbox row is inserted with queued state' => str_contains($helper, "'queued'") && str_contains($helper, 'INSERT INTO order_payping_sms'),
    'enqueue performs no provider or SMS network call' => !str_contains($helper, 'PayPingPaymentInitiator') && !str_contains($helper, 'homa_send_sms(') && !str_contains($helper, 'CurlPayPingTransport'),
    'confirmation route labels hook as database-only outbox enqueue' => str_contains($orders, 'DB-only outbox enqueue; worker is not enabled.'),
    'tenant/order unique key prevents duplicate queue rows' => str_contains($migration, 'UNIQUE KEY uq_order_payping_sms_tenant_order (company_id, order_id)'),
    'outbox migration adds lease and retry scheduling fields' => str_contains($outboxMigration, 'lease_token') && str_contains($outboxMigration, 'lease_until') && str_contains($outboxMigration, 'available_at'),
];
$failed = [];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL') . " - $name\n";
    if (!$ok) $failed[] = $name;
}
if ($failed) {
    fwrite(STDERR, "VERIFY_ORDER_PAYPING_SMS_FLOW_CONTRACT=FAIL\n");
    exit(1);
}
echo 'VERIFY_ORDER_PAYPING_SMS_FLOW_CONTRACT=PASS (' . count($checks) . " assertions)\n";
