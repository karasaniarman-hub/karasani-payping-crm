<?php
declare(strict_types=1);

use Karasani\PayPing\Security\VaultTokenProvider;
use Karasani\PayPing\Security\VaultTransitClient;
use Karasani\PayPing\Security\VaultTransitKmsKeyEncryptionService;
use Karasani\PayPing\Security\WrappedDataKey;

require dirname(__DIR__, 2) . '/api/payping/Security/VaultTokenProvider.php';
require dirname(__DIR__, 2) . '/api/payping/Security/VaultTransitClient.php';
require dirname(__DIR__, 2) . '/api/payping/Security/WrappedDataKey.php';
require dirname(__DIR__, 2) . '/api/payping/Security/KmsKeyEncryptionService.php';
require dirname(__DIR__, 2) . '/api/payping/Security/VaultTransitKmsKeyEncryptionService.php';

function vault_contract_check(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$label}\n"); exit(1); }
    echo "PASS: {$label}\n";
}

function vault_contract_rejects(callable $work): bool {
    try { $work(); } catch (RuntimeException) { return true; }
    return false;
}

$provider = new class implements VaultTokenProvider {
    public function token(): string { return 'short-lived-test-token'; }
};
$ca = tempnam(sys_get_temp_dir(), 'vault-ca-');
if ($ca === false) throw new RuntimeException('Unable to create temporary CA fixture.');
file_put_contents($ca, "test-ca");
try {
    $rejectedHttp = vault_contract_rejects(
        fn() => new VaultTransitClient('http://vault:8200', $ca, $provider)
    );
    vault_contract_check($rejectedHttp, 'plaintext HTTP Vault endpoint is rejected');

    $client = new VaultTransitClient('https://vault.internal:8200', $ca, $provider);
    $kms = new VaultTransitKmsKeyEncryptionService($client, 'payping-credential-dek');
    vault_contract_check($kms instanceof VaultTransitKmsKeyEncryptionService,
        'one shared Transit key adapter can be constructed with a workload token provider');

    vault_contract_check(vault_contract_rejects(
        fn() => new VaultTransitKmsKeyEncryptionService($client, 'invalid/key/path')
    ), 'Transit key name is constrained to one configured key');

    vault_contract_check(vault_contract_rejects(
        fn() => new VaultTransitClient('https://user:pass@vault.internal:8200', $ca, $provider)
    ), 'credentials embedded in Vault URL are rejected');

    $wrapped = new WrappedDataKey('another-key', 'vault:v1:opaque');
    vault_contract_check(vault_contract_rejects(
        fn() => $kms->unwrapDataKey($wrapped, 1, str_repeat('a', 32), '1')
    ), 'wrapped DEK from an unexpected Transit key is rejected before network access');

    $expectedKey = new WrappedDataKey('payping-credential-dek', 'vault:v1:opaque');
    vault_contract_check(vault_contract_rejects(
        fn() => $kms->unwrapDataKey($expectedKey, 0, str_repeat('a', 32), '1')
    ), 'invalid company binding is rejected before network access');

    vault_contract_check(vault_contract_rejects(
        fn() => $kms->unwrapDataKey($expectedKey, 1, 'not-a-secret-ref', '1')
    ), 'invalid secret reference is rejected before network access');

    vault_contract_check(vault_contract_rejects(
        fn() => $kms->unwrapDataKey($expectedKey, 1, str_repeat('a', 32), '0')
    ), 'invalid secret version is rejected before network access');

    echo "VERIFY_VAULT_TRANSIT_ADAPTER_CONTRACT=PASS (8 assertions)\n";
} finally {
    @unlink($ca);
}
