<?php
declare(strict_types=1);

namespace Karasani\PayPing\Security;

use RuntimeException;

/**
 * Wraps per-credential DEKs with one shared Vault Transit key.
 * Company binding is enforced by authenticated CRM lookup and AES-GCM AAD;
 * Vault authorization is workload-scoped, not a separate Vault identity per company.
 */
final class VaultTransitKmsKeyEncryptionService implements KmsKeyEncryptionService
{
    public function __construct(
        private readonly VaultTransitClient $client,
        private readonly string $transitKeyName
    ) {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/', $transitKeyName)) {
            throw new RuntimeException('Vault Transit key configuration is invalid.');
        }
    }

    public function wrapDataKey(string $plainDataKey, int $companyId, string $secretRef, string $version): WrappedDataKey
    {
        $this->assertMetadata($companyId, $secretRef, $version);
        if (strlen($plainDataKey) !== 32) {
            throw new RuntimeException('Vault Transit data key is invalid.');
        }
        return new WrappedDataKey(
            $this->transitKeyName,
            $this->client->encrypt($this->transitKeyName, $plainDataKey)
        );
    }

    public function unwrapDataKey(WrappedDataKey $wrapped, int $companyId, string $secretRef, string $version): string
    {
        $this->assertMetadata($companyId, $secretRef, $version);
        if (!hash_equals($this->transitKeyName, $wrapped->keyId)) {
            throw new RuntimeException('Vault Transit key reference is invalid.');
        }
        $dek = $this->client->decrypt($this->transitKeyName, $wrapped->ciphertext);
        if (strlen($dek) !== 32) {
            if (function_exists('sodium_memzero')) sodium_memzero($dek);
            throw new RuntimeException('Vault Transit returned an invalid data key.');
        }
        return $dek;
    }

    private function assertMetadata(int $companyId, string $secretRef, string $version): void
    {
        if ($companyId < 1
            || !preg_match('/^[a-f0-9]{32,64}$/', $secretRef)
            || !preg_match('/^[1-9][0-9]{0,8}$/', $version)) {
            throw new RuntimeException('Vault Transit key operation metadata is invalid.');
        }
    }
}
