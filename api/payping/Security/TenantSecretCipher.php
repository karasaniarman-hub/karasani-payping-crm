<?php
declare(strict_types=1);

namespace Karasani\PayPing\Security;

use RuntimeException;

final class TenantSecretCipher
{
    public function encrypt(string $plaintext, string $dataKey, string $aad): array
    {
        if (strlen($dataKey) !== 32 || $plaintext === '') {
            throw new RuntimeException('Secret encryption input is invalid.');
        }
        $nonce = random_bytes(12);
        $tag = '';
        $key = hash_hkdf('sha256', $dataKey, 32, 'karasani-payping-secret-encryption-v1');
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Secret encryption failed.');
        }
        $fingerprintKey = hash_hkdf('sha256', $dataKey, 32, 'karasani-payping-secret-fingerprint-v1');
        $fingerprint = substr(hash_hmac('sha256', $plaintext, $fingerprintKey), 0, 32);
        sodium_memzero($key);
        sodium_memzero($fingerprintKey);
        return ['ciphertext'=>$ciphertext, 'nonce'=>$nonce, 'tag'=>$tag, 'fingerprint'=>$fingerprint];
    }

    public function decrypt(string $ciphertext, string $dataKey, string $nonce, string $tag, string $aad): string
    {
        if (strlen($dataKey) !== 32 || strlen($nonce) !== 12 || strlen($tag) !== 16) {
            throw new RuntimeException('Encrypted secret metadata is invalid.');
        }
        $key = hash_hkdf('sha256', $dataKey, 32, 'karasani-payping-secret-encryption-v1');
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
        sodium_memzero($key);
        if (!is_string($plaintext) || $plaintext === '') {
            throw new RuntimeException('Secret authentication or decryption failed.');
        }
        return $plaintext;
    }

    public static function aad(int $companyId, string $provider, string $secretRef, string $version): string
    {
        return implode('|', ['karasani-payping-secret-v1', $companyId, $provider, $secretRef, $version]);
    }
}
