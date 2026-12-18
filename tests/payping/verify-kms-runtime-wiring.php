<?php
declare(strict_types=1);

use Karasani\PayPing\Security\KmsKeyEncryptionService;
use Karasani\PayPing\Security\KmsRuntime;
use Karasani\PayPing\Security\VaultTokenFileProvider;
use Karasani\PayPing\Security\VaultTokenProvider;
use Karasani\PayPing\Security\VaultTransitClient;
use Karasani\PayPing\Security\VaultTransitKmsKeyEncryptionService;
use Karasani\PayPing\Security\WrappedDataKey;

$root = dirname(__DIR__, 2) . '/api/payping/Security/';
foreach ([
    'WrappedDataKey.php',
    'KmsKeyEncryptionService.php',
    'VaultTokenProvider.php',
    'VaultTokenFileProvider.php',
    'VaultTransitClient.php',
    'VaultTransitKmsKeyEncryptionService.php',
    'KmsRuntime.php',
] as $file) {
    require_once $root . $file;
}

function kms_runtime_check(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$label}\n"); exit(1); }
    echo "PASS: {$label}\n";
}

function kms_runtime_rejects(callable $work): bool {
    try { $work(); } catch (RuntimeException) { return true; }
    return false;
}

$names = [
    'PAYPING_VAULT_ADDR',
    'PAYPING_VAULT_CA_FILE',
    'PAYPING_VAULT_TOKEN_FILE',
    'PAYPING_VAULT_TRANSIT_KEY',
];
try {
    foreach ($names as $name) putenv($name);
    kms_runtime_check(kms_runtime_rejects(fn() => KmsRuntime::service()),
        'missing Vault runtime configuration fails closed');

    $dir = sys_get_temp_dir() . '/kms-runtime-' . bin2hex(random_bytes(6));
    if (!mkdir($dir, 0700)) throw new RuntimeException('Unable to create runtime fixture.');
    $ca = $dir . '/ca.pem';
    $token = $dir . '/token';
    file_put_contents($ca, "test-ca");
    file_put_contents($token, "short-lived-test-token\n");
    chmod($ca, 0600);
    chmod($token, 0600);

    putenv('PAYPING_VAULT_ADDR=https://vault.internal:8200');
    putenv('PAYPING_VAULT_CA_FILE=' . $ca);
    putenv('PAYPING_VAULT_TOKEN_FILE=' . $token);
    putenv('PAYPING_VAULT_TRANSIT_KEY=payping-credential-dek');

    $service = KmsRuntime::service();
    kms_runtime_check($service instanceof VaultTransitKmsKeyEncryptionService,
        'non-secret host configuration constructs the real Vault Transit KMS adapter');

    putenv('PAYPING_VAULT_ADDR=http://vault.internal:8200');
    kms_runtime_check(kms_runtime_rejects(fn() => KmsRuntime::service()),
        'runtime rejects a non-TLS Vault endpoint');
    echo "VERIFY_KMS_RUNTIME_WIRING=PASS (3 assertions)\n";
} finally {
    foreach ($names as $name) putenv($name);
    if (isset($ca)) @unlink($ca);
    if (isset($token)) @unlink($token);
    if (isset($dir)) @rmdir($dir);
}
