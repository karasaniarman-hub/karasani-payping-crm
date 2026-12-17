<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$helper = file_get_contents($root . '/api/payping/order_confirmation_sms.php');
$orders = file_get_contents($root . '/api/routes/orders.php');
$migration = file_get_contents($root . '/database/005-order-payping-sms.sql');
if (!is_string($helper) || !is_string($orders) || !is_string($migration)) {
    fwrite(STDERR, "Unable to read post-confirmation SMS sources\n");
    exit(1);
}

$confirmPos = strpos($orders, 'if ($action === \'confirm\') {');
$hookPos = strpos($orders, "payping_send_order_confirmation_link_sms(");
$deliverPos = strpos($orders, 'if ($action === \'deliver\') {');
$checks = [
    'hook is inside confirmation action' => $confirmPos !== false && $hookPos !== false && $deliverPos !== false && $confirmPos < $hookPos && $hookPos < $deliverPos,
    'hook uses tenant from verified order lookup' => str_contains($orders, '$ordCid') && str_contains($orders, '(int)($user[\'uid\'] ?? 0)'),
    'tenant opt-in must be explicitly enabled' => str_contains($helper, "visitor_order_payping_link_sms_enabled") && str_contains($helper, "!== '1'"),
    'only cash orders are eligible' => str_contains($helper, '$order[\'payment_type\'] !== \'cash\''),
    'order must already be confirmed' => str_contains($helper, '$order[\'status\'] !== \'confirmed\''),
    'unique tenant/order claim is inserted before provider calls' => strpos($helper, 'INSERT INTO order_payping_sms') < strpos($helper, '$initiator->start(') && strpos($helper, 'INSERT INTO order_payping_sms') < strpos($helper, 'homa_send_sms('),
    'stable per-order idempotency key' => str_contains($helper, '\'order-confirm-\' . $orderId'),
    'ambiguous outcomes are not auto-retried' => str_contains($helper, "'manual_review'") && str_contains($helper, "'unknown'") && str_contains($helper, 'ارسال مجدد خودکار ممنوع است'),
    'SMS sent only after payment link exists' => strpos($helper, '$payment[\'redirect_url\']') < strpos($helper, 'homa_send_sms('),
    'migration enforces one claim per tenant order' => str_contains($migration, 'UNIQUE KEY uq_order_payping_sms_tenant_order (company_id, order_id)'),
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
