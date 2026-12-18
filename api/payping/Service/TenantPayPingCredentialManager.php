<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use Karasani\PayPing\Persistence\PdoTenantPayPingSecretRepository;
use Karasani\PayPing\Security\KmsKeyEncryptionService;
use Karasani\PayPing\Security\TenantSecretCipher;
use Throwable;
use RuntimeException;

final class TenantPayPingCredentialManager
{
    public function __construct(
        private readonly PdoTenantPayPingSecretRepository $repository,
        private readonly KmsKeyEncryptionService $kms,
        private readonly TenantSecretCipher $cipher = new TenantSecretCipher()
    ) {}

    /** Store/rotate credential. It is always disabled until separately validated. */
    public function replace(int $companyId, int $actorId, string $accessToken): array
    {
        if ($companyId<1 || $actorId<1 || strlen($accessToken)<16 || strlen($accessToken)>4096
            || preg_match('/[\r\n\x00]/',$accessToken)) {
            throw new RuntimeException('Credential input is invalid.');
        }
        $secretRef=bin2hex(random_bytes(16));
        return $this->repository->transaction(function() use($companyId,$actorId,$accessToken,$secretRef): array {
            $version=$this->repository->nextVersion($companyId,'payping');
            $dek=random_bytes(32);
            try {
                $wrapped=$this->kms->wrapDataKey($dek,$companyId,$secretRef,$version);
                $aad=TenantSecretCipher::aad($companyId,'payping',$secretRef,$version);
                $encrypted=$this->cipher->encrypt($accessToken,$dek,$aad);
                $this->repository->insertSecret([
                    'secret_ref'=>$secretRef,'company_id'=>$companyId,'provider'=>'payping',
                    'secret_version'=>$version,'kms_key_id'=>$wrapped->keyId,'wrapped_dek'=>$wrapped->ciphertext,
                    'ciphertext'=>$encrypted['ciphertext'],'nonce'=>$encrypted['nonce'],'auth_tag'=>$encrypted['tag'],
                    'fingerprint'=>$encrypted['fingerprint']
                ]);
                $this->repository->pointSettingsToSecret($companyId,$secretRef,$version,$encrypted['fingerprint'],$actorId);
                return ['configured'=>true,'enabled'=>false,'secret_version'=>$version,
                        'fingerprint_suffix'=>substr($encrypted['fingerprint'],-6)];
            } finally {
                if (function_exists('sodium_memzero')) sodium_memzero($dek);
            }
        });
    }

    public function status(int $companyId): array
    {
        return $this->repository->getSettingsStatus($companyId);
    }

    public function disable(int $companyId,int $actorId): void
    {
        $this->repository->disable($companyId,$actorId);
    }
}
