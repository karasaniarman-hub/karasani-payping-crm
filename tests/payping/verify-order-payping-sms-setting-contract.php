<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$companies = file_get_contents($root . '/api/routes/companies.php');
$settings = file_get_contents($root . '/panel/settings.html');
if (!is_string($companies) || !is_string($settings)) {
    fwrite(STDERR, "Unable to read order SMS settings sources\n");
    exit(1);
}

$checks = [
    'tenant manager authorization' => str_contains($companies, "require_role('manager')"),
    'new PayPing setting key' => str_contains($companies, 'visitor_order_payping_link_sms_enabled'),
    'PayPing setting defaults off' => str_contains($companies, '$paypingLinkKey => 0'),
    'legacy PUT still requires only original keys' =>
        str_contains($companies, "$keys = ['visitor_order_sms_enabled', 'marketing_order_sms_enabled'];") &&
        str_contains($companies, 'foreach ($keys as $key)') &&
        str_contains($companies, 'if (array_key_exists($paypingLinkKey, $body)'),
    'new key is persisted when supplied' => str_contains($companies, 'execute([$cid, $paypingLinkKey'),
    'settings UI has explicit post-confirmation wording' => str_contains($settings, 'ارسال لینک پرداخت پی‌پینگ پس از تأیید سفارش'),
    'settings UI reads opt-in value' => str_contains($settings, 'visitor_order_payping_link_sms_enabled'),
    'settings UI saves opt-in value' => str_contains($settings, "document.getElementById('order-sms-payping-link').checked ? 1 : 0"),
];

$failed = [];
foreach ($checks as $name => $ok) {
    echo ($ok ? 'PASS' : 'FAIL') . " - $name\n";
    if (!$ok) $failed[] = $name;
}
if ($failed) {
    fwrite(STDERR, "VERIFY_ORDER_PAYPING_SMS_SETTING_CONTRACT=FAIL\n");
    exit(1);
}
echo 'VERIFY_ORDER_PAYPING_SMS_SETTING_CONTRACT=PASS (' . count($checks) . " assertions)\n";
