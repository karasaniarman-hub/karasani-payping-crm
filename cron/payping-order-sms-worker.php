<?php
declare(strict_types=1);

// One-shot CLI runner. No cron is installed by this repository change.
// Explicit opt-in is required every time the process is invoked.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
if ((string)getenv('PAYPING_ORDER_SMS_WORKER_ENABLED') !== '1') {
    fwrite(STDOUT, "PayPing order SMS worker is disabled. Set PAYPING_ORDER_SMS_WORKER_ENABLED=1 only in a validated non-production environment.\n");
    exit(0);
}

require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/helpers.php';
require_once __DIR__ . '/../api/homa_sms.php';
require_once __DIR__ . '/../api/payping/bootstrap.php';

$pdo = db();
$initiator = new \Karasani\PayPing\Service\PayPingPaymentInitiator(
    new \Karasani\PayPing\Persistence\PdoPaymentInitiationRepository($pdo),
    new \Karasani\PayPing\PayPingClient(new \Karasani\PayPing\CurlPayPingTransport()),
    new \Karasani\PayPing\Service\PdoTenantPayPingSecretProvider(
        new \Karasani\PayPing\Persistence\PdoTenantPayPingSecretRepository($pdo),
        \Karasani\PayPing\Security\KmsRuntime::service()
    ),
    rtrim(APP_URL, '/') . '/api/payping/callback'
);
$worker = new \Karasani\PayPing\Service\OrderPayPingSmsOutboxWorker($pdo, $initiator);
$result = $worker->processOne();
fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
