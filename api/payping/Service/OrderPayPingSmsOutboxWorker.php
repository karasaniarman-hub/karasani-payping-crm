<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use PDO;
use Throwable;

/**
 * One-shot consumer for the order PayPing SMS outbox.
 * Expired in-flight leases become manual_review; they are never replayed.
 */
final class OrderPayPingSmsOutboxWorker
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly PayPingPaymentInitiator $initiator,
        private readonly int $leaseSeconds = 120
    ) {
        if ($leaseSeconds < 60 || $leaseSeconds > 600) {
            throw new \InvalidArgumentException('Outbox lease must be between 60 and 600 seconds.');
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** @return array{status:string,id?:int} */
    public function processOne(): array
    {
        $this->expireLeases();
        $job = $this->claimOne();
        if ($job === null) return ['status' => 'empty'];

        $id = (int)$job['id'];
        $lease = (string)$job['lease_token'];
        try {
            $order = $this->loadEligibleOrder((int)$job['company_id'], (int)$job['order_id']);
            if (!$order) {
                $this->finish($id, $lease, 'skipped', null, null, 'order_not_confirmed_cash_or_missing');
                return ['status' => 'skipped', 'id' => $id];
            }

            $phone = function_exists('homa_normalize_mobile')
                ? homa_normalize_mobile(trim((string)$order['buyer_phone']))
                : trim((string)$order['buyer_phone']);
            if (!preg_match('/^09\d{9}$/', $phone)) {
                $this->finish($id, $lease, 'skipped', null, null, 'invalid_buyer_mobile');
                return ['status' => 'skipped', 'id' => $id];
            }
            if (!function_exists('homa_send_sms')
                || !function_exists('homa_setting')
                || (string)homa_setting('homa_enabled', '0') !== '1'
                || trim((string)homa_setting('homa_token', '')) === '') {
                $this->finish($id, $lease, 'skipped', null, $phone, 'homa_not_enabled_or_token_missing');
                return ['status' => 'skipped', 'id' => $id];
            }

            $payment = $this->initiator->start(
                (int)$job['company_id'],
                (int)$job['order_id'],
                $job['actor_user_id'] !== null ? (int)$job['actor_user_id'] : null,
                'order-confirm-' . (int)$job['order_id'],
                $phone,
                trim((string)$order['store_name'])
            );
            $paymentStatus = (string)($payment['status'] ?? '');
            $transactionId = isset($payment['transaction_id']) ? (int)$payment['transaction_id'] : null;
            if ($paymentStatus !== 'payment_pending'
                || !is_string($payment['redirect_url'] ?? null)
                || $payment['redirect_url'] === '') {
                $state = $paymentStatus === 'failed' ? 'failed' : 'manual_review';
                $this->finish(
                    $id, $lease, $state, $transactionId, $phone,
                    'payping_create_' . ($paymentStatus !== '' ? $paymentStatus : 'unknown')
                );
                return ['status' => $state, 'id' => $id];
            }

            $amountQuery = $this->pdo->prepare(
                "SELECT amount FROM order_payment_transactions
                 WHERE id=? AND company_id=? AND order_id=? AND provider='payping' LIMIT 1"
            );
            $amountQuery->execute([$transactionId, (int)$job['company_id'], (int)$job['order_id']]);
            $amount = (int)$amountQuery->fetchColumn();
            if ($amount < 1) {
                $this->finish($id, $lease, 'manual_review', $transactionId, $phone, 'payment_amount_missing');
                return ['status' => 'manual_review', 'id' => $id];
            }

            // Persist link creation before SMS. A crash from here onward is manual-review only.
            $pending = $this->pdo->prepare(
                "UPDATE order_payping_sms SET status='payment_pending',payment_transaction_id=?,phone=?
                 WHERE id=? AND status='processing' AND lease_token=?"
            );
            $pending->execute([$transactionId, $phone, $id, $lease]);
            if ($pending->rowCount() !== 1) return ['status' => 'lease_lost', 'id' => $id];

            $message = 'مسئول خرید ' . trim((string)$order['store_name']) .
                " گرامی،\nلینک پرداخت سفارش " . (string)$order['order_no'] .
                ' به مبلغ ' . number_format($amount) .
                " تومان:\n" . (string)$payment['redirect_url'] .
                "\n" . (string)$order['company_name'];
            $sms = homa_send_sms($phone, $message);
            if (!empty($sms['ok'])) {
                $this->finish(
                    $id, $lease, 'sent', $transactionId, $phone,
                    null, isset($sms['id']) ? (string)$sms['id'] : null
                );
                return ['status' => 'sent', 'id' => $id];
            }

            // Homa's explicit error code is a definitive rejection; transport/unknown is non-retryable.
            $state = !empty($sms['code']) ? 'failed' : 'unknown';
            $this->finish(
                $id, $lease, $state, $transactionId, $phone,
                'homa_' . ($state === 'failed' ? 'rejected' : 'result_unknown')
            );
            return ['status' => $state, 'id' => $id];
        } catch (Throwable $e) {
            // Do not retry: Create or SMS may have reached its provider before the exception.
            try {
                $this->finish($id, $lease, 'manual_review', null, null, 'worker_exception');
            } catch (Throwable $ignored) {
                error_log('PayPing order SMS worker could not persist manual review; outbox_id=' . $id);
            }
            error_log('PayPing order SMS worker failed; outbox_id=' . $id);
            return ['status' => 'manual_review', 'id' => $id];
        }
    }

    private function expireLeases(): void
    {
        $q = $this->pdo->prepare(
            "UPDATE order_payping_sms
             SET status='manual_review', lease_token=NULL, lease_until=NULL, processed_at=UTC_TIMESTAMP(),
                 error='worker_lease_expired_result_requires_manual_review'
             WHERE status IN ('processing','payment_pending')
               AND lease_until IS NOT NULL AND lease_until < UTC_TIMESTAMP()"
        );
        $q->execute();
    }

    private function claimOne(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $q = $this->pdo->query(
                "SELECT id,company_id,order_id,actor_user_id
                 FROM order_payping_sms
                 WHERE status='queued' AND available_at <= UTC_TIMESTAMP()
                 ORDER BY id ASC LIMIT 1 FOR UPDATE SKIP LOCKED"
            );
            $job = $q->fetch();
            if (!$job) {
                $this->pdo->commit();
                return null;
            }
            $lease = $this->uuidV4();
            $claim = $this->pdo->prepare(
                "UPDATE order_payping_sms
                 SET status='processing',attempts=attempts+1,lease_token=?,
                     lease_until=DATE_ADD(UTC_TIMESTAMP(), INTERVAL {$this->leaseSeconds} SECOND),error=NULL
                 WHERE id=? AND status='queued'"
            );
            $claim->execute([$lease, (int)$job['id']]);
            if ($claim->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }
            $this->pdo->commit();
            $job['lease_token'] = $lease;
            return $job;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private function loadEligibleOrder(int $companyId, int $orderId): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT o.id,o.company_id,o.status,o.payment_type,o.order_no,
                    s.name AS store_name,s.buyer_phone,c.name AS company_name
             FROM orders o
             INNER JOIN stores s ON s.id=o.store_id AND s.company_id=o.company_id
             INNER JOIN companies c ON c.id=o.company_id
             WHERE o.id=? AND o.company_id=? LIMIT 1"
        );
        $q->execute([$orderId, $companyId]);
        $row = $q->fetch();
        if (!$row || $row['status'] !== 'confirmed' || $row['payment_type'] !== 'cash') return null;
        return $row;
    }

    private function finish(
        int $id,
        string $lease,
        string $status,
        ?int $transactionId,
        ?string $phone,
        ?string $safeError,
        ?string $messageId = null
    ): void {
        $allowed = ['sent','skipped','failed','unknown','manual_review'];
        if (!in_array($status, $allowed, true)) throw new \InvalidArgumentException('Invalid terminal outbox state.');
        $q = $this->pdo->prepare(
            "UPDATE order_payping_sms
             SET status=?,payment_transaction_id=COALESCE(?,payment_transaction_id),
                 phone=COALESCE(?,phone),provider_message_id=?,error=?,
                 lease_token=NULL,lease_until=NULL,processed_at=UTC_TIMESTAMP()
             WHERE id=? AND lease_token=? AND status IN ('processing','payment_pending')"
        );
        $q->execute([$status,$transactionId,$phone,$messageId,$safeError,$id,$lease]);
        if ($q->rowCount() !== 1) {
            throw new \RuntimeException('Outbox lease was lost before terminal state persistence.');
        }
    }

    private function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
    }
}
