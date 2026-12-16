<?php
declare(strict_types=1);

namespace Karasani\PayPing\Persistence;

use Karasani\PayPing\Service\VerifyWorkerRepository;
use PDO;
use RuntimeException;
use Throwable;

final class PdoVerifyWorkerRepository implements VerifyWorkerRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('PdoVerifyWorkerRepository requires PDO MySQL.');
        }
    }

    public function markExpiredJobsForReview(): int
    {
        $q = $this->pdo->prepare(
            "UPDATE order_payment_transactions
             SET status = 'review_required', reservation_state = 'active',
                 last_error_code = 'verify_deadline_exceeded', updated_at = UTC_TIMESTAMP()
             WHERE provider = 'payping' AND status = 'verification_pending' AND reservation_state = 'active'
               AND verify_deadline_at IS NOT NULL AND verify_deadline_at <= UTC_TIMESTAMP()"
        );
        $q->execute();
        return $q->rowCount();
    }

    public function claimDueVerifyJobs(int $limit): array
    {
        if ($limit < 1 || $limit > 100) throw new \InvalidArgumentException('Worker batch size must be 1..100.');
        if ($this->pdo->inTransaction()) throw new RuntimeException('Worker claim must own its short DB transaction.');
        $this->pdo->beginTransaction();
        try {
            $q = $this->pdo->prepare(
                "SELECT t.id, t.company_id, t.order_id, t.provider, t.client_ref_id,
                        t.payment_code, t.payment_ref_id, t.amount, t.verify_attempts,
                        t.verify_deadline_at, t.secret_ref, t.secret_version
                 FROM order_payment_transactions t
                 WHERE t.provider = 'payping' AND t.status = 'verification_pending'
                   AND t.reservation_state = 'active'
                   AND t.next_verify_at IS NOT NULL AND t.next_verify_at <= UTC_TIMESTAMP()
                   AND t.verify_deadline_at IS NOT NULL AND t.verify_deadline_at > UTC_TIMESTAMP()
                   AND t.payment_code IS NOT NULL AND t.payment_ref_id IS NOT NULL
                 ORDER BY t.next_verify_at, t.id
                 LIMIT " . (int)$limit . " FOR UPDATE SKIP LOCKED"
            );
            $q->execute();
            $rows = $q->fetchAll();
            if ($rows) {
                $lease = $this->pdo->prepare(
                    "UPDATE order_payment_transactions
                     SET next_verify_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 60 SECOND),
                         verify_attempts = verify_attempts + 1,
                         updated_at = UTC_TIMESTAMP()
                     WHERE id = ? AND company_id = ? AND status = 'verification_pending'
                       AND reservation_state = 'active'"
                );
                foreach ($rows as &$row) {
                    $lease->execute([(int)$row['id'], (int)$row['company_id']]);
                    if ($lease->rowCount() !== 1) throw new RuntimeException('Verify job lease was lost during claim.');
                    $row['verify_attempts'] = (int)$row['verify_attempts'] + 1;
                }
                unset($row);
            }
            $this->pdo->commit();
            return $rows;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function findMatchingSuccessCallback(int $companyId, int $transactionId, string $clientRefId,
                                                string $paymentCode, int $paymentRefId, int $amount): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT callback_status AS status, client_ref_id AS clientRefId,
                    payment_code AS paymentCode, payment_ref_id AS paymentRefId,
                    reported_amount AS amount, gateway_amount AS gatewayAmount,
                    received_at AS callbackReceivedAtUtc
             FROM order_payment_notifications
             WHERE company_id = ? AND transaction_id = ? AND callback_status = 1
               AND client_ref_id = ? AND payment_code = ? AND payment_ref_id = ?
               AND reported_amount = ?
               AND gateway_amount IS NOT NULL
               AND processing_state IN ('received','queued','processed')
             ORDER BY received_at ASC, id ASC LIMIT 1"
        );
        $q->execute([$companyId, $transactionId, $clientRefId, $paymentCode, $paymentRefId, $amount]);
        $row = $q->fetch();
        if (!$row) return null;
        $row['status'] = (int)$row['status'];
        $row['paymentRefId'] = (int)$row['paymentRefId'];
        $row['amount'] = (int)$row['amount'];
        $row['gatewayAmount'] = (int)$row['gatewayAmount'];
        return $row;
    }

    public function scheduleVerifyRetry(int $companyId, int $transactionId, int $delaySeconds,
                                        int $httpStatus, string $reasonCode): bool
    {
        if ($delaySeconds < 1 || $delaySeconds > 60) throw new \InvalidArgumentException('Verify retry delay must be 1..60 seconds.');
        if (!preg_match('/^[a-z0-9_]{3,64}$/', $reasonCode)) throw new \InvalidArgumentException('Unsafe retry reason code.');
        $q = $this->pdo->prepare(
            "UPDATE order_payment_transactions
             SET next_verify_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND),
                 last_http_status = ?, last_error_code = ?, updated_at = UTC_TIMESTAMP()
             WHERE company_id = ? AND id = ? AND status = 'verification_pending'
               AND reservation_state = 'active'
               AND verify_deadline_at > DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND)"
        );
        $q->execute([$delaySeconds, $httpStatus, $reasonCode, $companyId, $transactionId, $delaySeconds + 2]);
        if ($q->rowCount() !== 1) {
            $this->markVerifyReviewRequired($companyId, $transactionId, 'verify_retry_would_miss_deadline', $httpStatus);
            return false;
        }
        return true;
    }

    public function markVerifyReviewRequired(int $companyId, int $transactionId, string $reasonCode, int $httpStatus): void
    {
        if (!preg_match('/^[a-z0-9_]{3,64}$/', $reasonCode)) throw new \InvalidArgumentException('Unsafe Verify reason code.');
        $q = $this->pdo->prepare(
            "UPDATE order_payment_transactions
             SET status = 'review_required', reservation_state = 'active',
                 last_http_status = ?, last_error_code = ?, updated_at = UTC_TIMESTAMP()
             WHERE company_id = ? AND id = ? AND status <> 'succeeded'"
        );
        $q->execute([$httpStatus, $reasonCode, $companyId, $transactionId]);
    }
}
