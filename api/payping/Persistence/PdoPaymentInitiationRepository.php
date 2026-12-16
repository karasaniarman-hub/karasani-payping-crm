<?php
declare(strict_types=1);

namespace Karasani\PayPing\Persistence;

use Karasani\PayPing\Service\PaymentInitiationRepository;
use PDO;
use RuntimeException;
use Throwable;

final class PdoPaymentInitiationRepository implements PaymentInitiationRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('PdoPaymentInitiationRepository requires PDO MySQL.');
        }
    }

    public function transaction(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) throw new RuntimeException('Initiation repository must own the outer transaction.');
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function lockOrder(int $companyId, int $orderId): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT id, company_id, store_id, user_id, order_no, final_amount, status,
                    delivery_status, payment_type
             FROM orders WHERE company_id = ? AND id = ? FOR UPDATE"
        );
        $q->execute([$companyId, $orderId]);
        $row = $q->fetch();
        return $row ?: null;
    }

    public function lockStoreForPaymentGate(int $companyId, int $storeId): bool
    {
        $q = $this->pdo->prepare("SELECT id FROM stores WHERE company_id = ? AND id = ? FOR UPDATE");
        $q->execute([$companyId, $storeId]);
        return $q->fetchColumn() !== false;
    }

    public function findByIdempotencyKey(int $companyId, string $idempotencyKey): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT id, company_id, order_id, status, create_state, reservation_state,
                    payment_code, redirect_url, amount
             FROM order_payment_transactions
             WHERE company_id = ? AND idempotency_key = ? LIMIT 1 FOR UPDATE"
        );
        $q->execute([$companyId, $idempotencyKey]);
        $row = $q->fetch();
        return $row ?: null;
    }

    public function findEnabledPayPingSettings(int $companyId): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT secret_ref, secret_version, credential_fingerprint
             FROM tenant_payment_provider_settings
             WHERE company_id = ? AND provider = 'payping' AND enabled = 1
             LIMIT 1"
        );
        $q->execute([$companyId]);
        $row = $q->fetch();
        if (!$row || !is_string($row['secret_ref'] ?? null) || trim($row['secret_ref']) === '') return null;
        return $row;
    }

    public function sumSettlementsForOrder(int $companyId, int $orderId): int
    {
        $q = $this->pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN method = 'credit_note' THEN ABS(amount) ELSE amount END), 0)
             FROM settlements
             WHERE company_id = ? AND order_id = ?
               AND NOT (method = 'check' AND check_status = 'bounced')"
        );
        $q->execute([$companyId, $orderId]);
        return (int)$q->fetchColumn();
    }

    public function sumActiveReservationsForOrder(int $companyId, int $orderId): int
    {
        $q = $this->pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0)
             FROM order_payment_transactions
             WHERE company_id = ? AND order_id = ? AND reservation_state = 'active'"
        );
        $q->execute([$companyId, $orderId]);
        return (int)$q->fetchColumn();
    }

    public function unallocatedReceiptsForStore(int $companyId, int $storeId): array
    {
        $q = $this->pdo->prepare(
            "SELECT COUNT(*) AS receipt_count,
                    COALESCE(SUM(amount), 0) AS receipt_amount
             FROM settlements
             WHERE company_id = ? AND store_id = ? AND order_id IS NULL
               AND method <> 'credit_note'
               AND NOT (method = 'check' AND check_status = 'bounced')"
        );
        $q->execute([$companyId, $storeId]);
        $row = $q->fetch() ?: ['receipt_count' => 0, 'receipt_amount' => 0];
        return ['count' => (int)$row['receipt_count'], 'amount' => (int)$row['receipt_amount']];
    }

    public function createInFlightAttempt(array $intent): int
    {
        $q = $this->pdo->prepare(
            "INSERT INTO order_payment_transactions
                (company_id, order_id, provider, secret_ref, secret_version, client_ref_id, idempotency_key,
                 callback_token_hash, amount, status, create_state, reservation_state, created_by, created_actor_type)
             VALUES (?, ?, 'payping', ?, ?, ?, ?, ?, ?, 'created', 'in_flight', 'active', ?, ?)"
        );
        $q->execute([
            (int)$intent['company_id'], (int)$intent['order_id'], (string)$intent['secret_ref'],
            $intent['secret_version'], (string)$intent['client_ref_id'], (string)$intent['idempotency_key'],
            $intent['callback_token_hash'], (int)$intent['amount'], $intent['created_by'],
            (string)($intent['created_actor_type'] ?? 'customer'),
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function markCreateCreated(int $companyId, int $transactionId, string $paymentCode,
                                     string $redirectUrl, int $providerAmount): void
    {
        $q = $this->pdo->prepare(
            "UPDATE order_payment_transactions
             SET payment_code = ?, redirect_url = ?, status = 'payment_pending',
                 create_state = 'created', last_http_status = 200,
                 updated_at = UTC_TIMESTAMP()
             WHERE company_id = ? AND id = ? AND create_state = 'in_flight'
               AND reservation_state = 'active' AND amount = ?"
        );
        $q->execute([$paymentCode, $redirectUrl, $companyId, $transactionId, $providerAmount]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Create result could not be bound to the reserved attempt.');
    }

    public function markCreateRejected(int $companyId, int $transactionId, string $safeReasonCode, int $httpStatus): void
    {
        $this->updateCreateOutcome($companyId, $transactionId, 'failed', 'rejected', 'released', $safeReasonCode, $httpStatus);
    }

    public function markCreateUnknown(int $companyId, int $transactionId, string $safeReasonCode, int $httpStatus): void
    {
        $this->updateCreateOutcome($companyId, $transactionId, 'review_required', 'unknown', 'active', $safeReasonCode, $httpStatus);
    }

    private function updateCreateOutcome(int $companyId, int $transactionId, string $status,
                                         string $createState, string $reservationState,
                                         string $reason, int $httpStatus): void
    {
        if (!preg_match('/^[a-z0-9_]{3,64}$/', $reason)) throw new \InvalidArgumentException('Unsafe Create result reason.');
        $q = $this->pdo->prepare(
            "UPDATE order_payment_transactions
             SET status = ?, create_state = ?, reservation_state = ?,
                 last_error_code = ?, last_http_status = ?, updated_at = UTC_TIMESTAMP()
             WHERE company_id = ? AND id = ? AND create_state = 'in_flight'
               AND reservation_state = 'active'"
        );
        $q->execute([$status, $createState, $reservationState, $reason, $httpStatus, $companyId, $transactionId]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Create attempt changed before its outcome was persisted.');
    }
}
