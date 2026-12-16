<?php
declare(strict_types=1);

namespace Karasani\PayPing\Persistence;

use Karasani\PayPing\Service\PaymentCallbackRepository;
use PDO;
use RuntimeException;
use Throwable;

final class PdoPaymentCallbackRepository implements PaymentCallbackRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('PdoPaymentCallbackRepository requires PDO MySQL.');
        }
    }

    public function transaction(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) throw new RuntimeException('Callback repository must own the outer transaction.');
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

    public function lockByCallbackTokenHash(string $binaryHash): ?array
    {
        if (strlen($binaryHash) !== 32) throw new \InvalidArgumentException('Callback token hash must be 32 bytes.');
        $q = $this->pdo->prepare(
            "SELECT id, company_id, order_id, client_ref_id, payment_code, amount,
                    payment_ref_id, status, reservation_state, provider
             FROM order_payment_transactions
             WHERE provider = 'payping' AND callback_token_hash = ? LIMIT 1 FOR UPDATE"
        );
        $q->execute([$binaryHash]);
        $row = $q->fetch();
        return $row ?: null;
    }

    public function insertNotification(int $companyId, int $transactionId, array $callback, string $processingState): bool
    {
        if (!in_array($processingState, ['received','queued','processed','ignored','review_required'], true)) {
            throw new \InvalidArgumentException('Invalid callback processing state.');
        }
        $q = $this->pdo->prepare(
            "INSERT IGNORE INTO order_payment_notifications
                (company_id, transaction_id, payload_fingerprint, callback_status, error_code,
                 client_ref_id, payment_code, payment_ref_id, reported_amount, gateway_amount, processing_state)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $q->execute([
            $companyId, $transactionId, $callback['payloadFingerprint'], $callback['status'],
            $callback['errorCode'], $callback['clientRefId'], $callback['paymentCode'],
            is_numeric($callback['paymentRefId']) ? (int)$callback['paymentRefId'] : null,
            $callback['amount'], $callback['gatewayAmount'], $processingState,
        ]);
        return $q->rowCount() === 1;
    }

    public function queueVerification(int $companyId, int $transactionId, int $paymentRefId): void
    {
        if ($paymentRefId <= 0) throw new \InvalidArgumentException('PaymentRefId must be positive.');
        $q = $this->pdo->prepare(
            "UPDATE order_payment_transactions
             SET payment_ref_id = ?, status = 'verification_pending',
                 callback_first_received_at = COALESCE(callback_first_received_at, UTC_TIMESTAMP()),
                 verify_deadline_at = COALESCE(verify_deadline_at, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 9 MINUTE)),
                 next_verify_at = UTC_TIMESTAMP(), last_error_code = NULL,
                 updated_at = UTC_TIMESTAMP()
             WHERE company_id = ? AND id = ?
               AND reservation_state = 'active'
               AND status IN ('created','payment_pending','verification_pending','review_required')
               AND (payment_ref_id IS NULL OR payment_ref_id = ?)"
        );
        $q->execute([$paymentRefId, $companyId, $transactionId, $paymentRefId]);
        // MySQL rowCount() may be 0 for a valid idempotent update when the callback
        // repeats within the same second. Verify the persisted postcondition instead.
        $check = $this->pdo->prepare(
            "SELECT 1 FROM order_payment_transactions
             WHERE company_id = ? AND id = ? AND payment_ref_id = ?
               AND status = 'verification_pending' AND reservation_state = 'active'
             LIMIT 1"
        );
        $check->execute([$companyId, $transactionId, $paymentRefId]);
        if (!$check->fetchColumn()) throw new RuntimeException('Callback could not queue Verify without changing the existing payment identity.');
    }

    public function markCallbackReviewRequired(int $companyId, int $transactionId, string $reasonCode): void
    {
        if (!preg_match('/^[a-z0-9_]{3,64}$/', $reasonCode)) throw new \InvalidArgumentException('Unsafe callback reason code.');
        $q = $this->pdo->prepare(
            "UPDATE order_payment_transactions
             SET status = 'review_required', reservation_state = 'active',
                 last_error_code = ?, updated_at = UTC_TIMESTAMP()
             WHERE company_id = ? AND id = ? AND status <> 'succeeded'"
        );
        $q->execute([$reasonCode, $companyId, $transactionId]);
    }
}
