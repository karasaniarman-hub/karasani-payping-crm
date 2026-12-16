<?php
declare(strict_types=1);

namespace Karasani\\PayPing\\Persistence;

use PDO;
use RuntimeException;

final class PdoTenantPayPingSecretRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('Tenant PayPing secret repository requires PDO MySQL.');
        }
    }

    public function transaction(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) throw new RuntimeException('Secret repository requires an outer transaction.');
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (\\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Serialize version allocation on the tenant row. The company row is a stable
     * lock target even when the vault has no rows yet; aggregate SELECT ... FOR
     * UPDATE is not a reliable mutex in MySQL.
     */
    public function nextVersion(int $companyId, string $provider): string
    {
        if ($companyId < 1 || $provider !== 'payping') {
            throw new RuntimeException('Tenant secret version scope is invalid.');
        }
        $tenant = $this->pdo->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE');
        $tenant->execute([$companyId]);
        if ($tenant->fetchColumn() === false) {
            throw new RuntimeException('Tenant does not exist.');
        }

        $q = $this->pdo->prepare(
            'SELECT COALESCE(MAX(CAST(secret_version AS UNSIGNED)), 0)
             FROM tenant_payping_secret_vault WHERE company_id = ? AND provider = ?'
        );
        $q->execute([$companyId, $provider]);
        return (string)(((int)$q->fetchColumn()) + 1);
    }

    public function insertSecret(array $row): void
    {
        $q = $this->pdo->prepare(
            "INSERT INTO tenant_payping_secret_vault
             (secret_ref,company_id,provider,secret_version,kms_key_id,wrapped_dek,ciphertext,nonce,auth_tag,credential_fingerprint,status)
             VALUES (?,?,?,?,?,?,?,?,?,?,'active')"
        );
        $q->execute([
            $row['secret_ref'], $row['company_id'], $row['provider'], $row['secret_version'],
            $row['kms_key_id'], $row['wrapped_dek'], $row['ciphertext'], $row['nonce'], $row['auth_tag'],
            $row['fingerprint']
        ]);
    }

    public function pointSettingsToSecret(int $companyId, string $secretRef, string $version, string $fingerprint, int $actorId): void
    {
        $q = $this->pdo->prepare(
            "INSERT INTO tenant_payment_provider_settings
             (company_id,provider,enabled,secret_ref,secret_version,credential_fingerprint,created_by,updated_by)
             VALUES (?,'payping',0,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE enabled=0,secret_ref=VALUES(secret_ref),
               secret_version=VALUES(secret_version),credential_fingerprint=VALUES(credential_fingerprint),
               updated_by=VALUES(updated_by),updated_at=CURRENT_TIMESTAMP"
        );
        $q->execute([$companyId, $secretRef, $version, $fingerprint, $actorId, $actorId]);
    }

    public function findSecret(int $companyId, string $secretRef, ?string $version): ?array
    {
        $sql = "SELECT secret_ref,company_id,provider,secret_version,kms_key_id,wrapped_dek,ciphertext,nonce,auth_tag,credential_fingerprint,status
                FROM tenant_payping_secret_vault
                WHERE company_id=? AND provider='payping' AND secret_ref=? AND status='active'";
        $params = [$companyId, $secretRef];
        if ($version !== null) { $sql .= ' AND secret_version=?'; $params[] = $version; }
        $sql .= ' LIMIT 1';
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        $row = $q->fetch();
        return $row ?: null;
    }

    public function getSettingsStatus(int $companyId): array
    {
        $q = $this->pdo->prepare(
            "SELECT enabled,secret_ref,secret_version,credential_fingerprint,last_validated_at,updated_at
             FROM tenant_payment_provider_settings WHERE company_id=? AND provider='payping' LIMIT 1"
        );
        $q->execute([$companyId]);
        $row = $q->fetch();
        return [
            'configured' => (bool)($row && !empty($row['secret_ref'])),
            'enabled' => (bool)($row['enabled'] ?? false),
            'secret_version' => $row['secret_version'] ?? null,
            'fingerprint_suffix' => isset($row['credential_fingerprint']) ? substr((string)$row['credential_fingerprint'], -6) : null,
            'last_validated_at' => $row['last_validated_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    public function disable(int $companyId, int $actorId): void
    {
        $q = $this->pdo->prepare(
            "UPDATE tenant_payment_provider_settings SET enabled=0,updated_by=?,updated_at=CURRENT_TIMESTAMP
             WHERE company_id=? AND provider='payping'"
        );
        $q->execute([$actorId, $companyId]);
    }
}
