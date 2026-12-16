<?php
declare(strict_types=1);

namespace Karasani\PayPing\Security;

use RuntimeException;

/**
 * The host must register a real KMS adapter using workload identity.
 * No local-key, environment-key, or database-key fallback is permitted.
 */
final class KmsRuntime
{
    public static function service(): KmsKeyEncryptionService
    {
        if (!function_exists('karasani_payping_kms_key_service')) {
            throw new RuntimeException('External KMS adapter is not provisioned.');
        }
        $service = \karasani_payping_kms_key_service();
        if (!$service instanceof KmsKeyEncryptionService) {
            throw new RuntimeException('External KMS adapter is unavailable.');
        }
        return $service;
    }
}
