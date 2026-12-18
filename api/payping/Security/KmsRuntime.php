<?php
declare(strict_types=1);

namespace Karasani\PayPing\Security;

use RuntimeException;

/**
 * Builds the Vault Transit adapter from non-secret host configuration.
 *
 * PAYPING_VAULT_ADDR, PAYPING_VAULT_CA_FILE, PAYPING_VAULT_TOKEN_FILE and
 * PAYPING_VAULT_TRANSIT_KEY are configuration values only. The Vault token
 * itself is read exclusively from the protected token sink file.
 */
final class KmsRuntime
{
    public static function service(): KmsKeyEncryptionService
    {
        $address = getenv('PAYPING_VAULT_ADDR');
        $caFile = getenv('PAYPING_VAULT_CA_FILE');
        $tokenFile = getenv('PAYPING_VAULT_TOKEN_FILE');
        $transitKey = getenv('PAYPING_VAULT_TRANSIT_KEY');

        foreach ([$address, $caFile, $tokenFile, $transitKey] as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new RuntimeException('External KMS adapter is not provisioned.');
            }
        }

        $tokens = new VaultTokenFileProvider($tokenFile);
        $client = new VaultTransitClient($address, $caFile, $tokens);
        return new VaultTransitKmsKeyEncryptionService($client, $transitKey);
    }
}
