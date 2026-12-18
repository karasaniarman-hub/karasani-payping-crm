<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use Karasani\PayPing\Persistence\PdoTenantPayPingSecretRepository;
use Karasani\PayPing\Security\KmsKeyEncryptionService;
use Karasani\PayPing\Security\TenantSecretCipher;
use Karasani\PayPing\Security\WrappedDataKey;
use RuntimeException;
use Throwable;

final class PdoTenantPayPingSecretProvider implements TenantPayPingSecretProvider
{
    public function __construct(
        private readonly PdoTenantPayPingSecretRepository $repository,
        private readonly KmsKeyEncryptionService $kms,
        private readonly TenantSecretCipher $cipher = new TenantSecretCipher()
    ) {}

    public function resolveAccessToken(int $companyId, string $secretRef, ?string $secretVersion): string
    {
        if ($companyId < 1 || !preg_match('/^[a-f0-9]{32,64}$/', $secretRef)) {
            throw new RuntimeException('Tenant credential reference is invalid.');
        }
        $row=$this->repository->findSecret($companyId,$secretRef,$secretVersion);
        if (!$row) throw new RuntimeException('Tenant credential not found.');
        $version=(string)$row['secret_version'];
        $wrapped=new WrappedDataKey((string)$row['kms_key_id'],(string)$row['wrapped_dek']);
        $dek=$this->kms->unwrapDataKey($wrapped,$companyId,$secretRef,$version);
        if (strlen($dek)!==32) throw new RuntimeException('KMS returned an invalid data key.');
        try {
            $aad=TenantSecretCipher::aad($companyId,'payping',$secretRef,$version);
            return $this->cipher->decrypt(
                (string)$row['ciphertext'],$dek,(string)$row['nonce'],(string)$row['auth_tag'],$aad
            );
        } finally {
            if (function_exists('sodium_memzero')) sodium_memzero($dek);
        }
    }
}
