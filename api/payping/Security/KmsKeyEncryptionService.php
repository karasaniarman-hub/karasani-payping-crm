<?php
declare(strict_types=1);

namespace Karasani\PayPing\Security;

/**
 * Adapter boundary for the organization's KMS/HSM.
 * Implementations use the CRM workload identity and never persist/export the KEK.
 * Company isolation is enforced by authenticated CRM lookup and secret AAD.
 */
interface KmsKeyEncryptionService
{
    /** Wrap a freshly generated 32-byte DEK using the configured KMS key. */
    public function wrapDataKey(string $plainDataKey, int $companyId, string $secretRef, string $version): WrappedDataKey;

    /** Unwrap a DEK using the approved CRM workload identity. */
    public function unwrapDataKey(WrappedDataKey $wrapped, int $companyId, string $secretRef, string $version): string;
}
