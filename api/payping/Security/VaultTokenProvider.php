<?php
declare(strict_types=1);

namespace Karasani\\PayPing\\Security;

/**
 * Supplies a short-lived Vault token from the host's approved workload identity.
 * Implementations must not store tokens in source control or return them to callers
 * other than the Vault HTTP client.
 */
interface VaultTokenProvider
{
    public function token(): string;
}
