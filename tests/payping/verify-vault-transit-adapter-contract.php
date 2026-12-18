<?php
declare(strict_types=1);

use Karasani\\PayPing\\Security\\VaultTokenProvider;
use Karasani\\PayPing\\Security\\VaultTransitClient;
use Karasani\\PayPing\\Security\\VaultTransitKmsKeyEncryptionService;

require dirname(__DIR__, 2) . '/api/payping/Security/VaultTokenProvider.php';
require dirname(__DIR__, 2) . '/api/payping/Security/VaultTransitClient.php';
require dirname(__DIR__, 2) . '/api/payping/Security/WrappedDataKey.php';
require dirname(__DIR__, 2) . '/api/payping/Security/KmsKeyEncryptionService.php';
require dirname(__DIR__, 2) . '/api/payping/Security/VaultTransitKmsKeyEncryptionService.php';

function vault_contract_check(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$label}\\n"); exit(1); }
    echo "PASS: {$label}\\n";
}

$provider = new class implements VaultTokenProvider {
    public function token(): string { return 'short-lived-test-token'; }
};
$ca = tempnam(sys_get_temp_dir(), 'vault-ca-');
if ($ca === false) throw new RuntimeException('Unable to create temporary CA fixture.');
file_put_contents($ca, "test-ca");
try {
    $rejectedHttp = false;
    try { new VaultTransitClient('http://vault:8200', $ca, $provider); }
    catch (RuntimeException) { $rejectedHttp = true; }
    vault_contract_check($rejectedHttp, 'plaintext HTTP Vault endpoint is rejected');

    $client = new VaultTransitClient('https://vault.internal:8200', $ca, $provider);
    $kms = new VaultTransitKmsKeyEncryptionService($client, 'payping-credential-dek');
    vault_contract_check($kms instanceof VaultTransitKmsKeyEncryptionService,
        'single shared Transit key adapter can be constructed with workload token provider');

    $badKeyRejected = false;
    try { new VaultTransitKmsKeyEncryptionService($client, 'invalid/key/path'); }
    catch (RuntimeException) { $badKeyRejected = true; }
    vault_contract_check($badKeyRejected, 'Transit key name is constrained to one configured key');

    $badAddressRejected = false;
    try { new VaultTransitClient('https://user:pass@vault.internal:8200', $ca, $provider); }
    catch (RuntimeException) { $badAddressRejected = true; }
    vault_contract_check($badAddressRejected, 'credentials embedded in Vault URL are rejected');

    echo "VERIFY_VAULT_TRANSIT_ADAPTER_CONTRACT=PASS (4 assertions)\\n";
} finally {
    @unlink($ca);
}
