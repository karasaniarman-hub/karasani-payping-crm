<?php
declare(strict_types=1);

namespace Karasani\PayPing\Security;

/**
 * Adapter boundary for the organization's KMS/HSM.
 * Implementations must use workload identity and never persist/export the KEK.
 */
interface KmsKeyEncryptionService
{
    /** Wrap a freshly generated 32-byte DEK using the configured KMS key. */
    public function wrapDataKey(string $plainDataKey, int $companyId, string $secretRef, string $version): WrappedDataKey;

    /** Unwrap a DEK. KMS authorization must be tenant/workload scoped. */
    public function unwrapDataKey(WrappedDataKey $wrapped, int $companyId, string $secretRef, string $version): string;
}
