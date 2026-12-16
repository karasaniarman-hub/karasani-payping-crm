<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

/**
 * Contract only. A real implementation must use KARASANI's approved Secret Provider.
 * No environment-variable, database-plaintext, Docker-secret, or KEK shortcut is supplied.
 */
interface TenantPayPingSecretProvider
{
    public function resolveAccessToken(int $companyId, string $secretRef, ?string $secretVersion): string;
}
