<?php
declare(strict_types=1);

namespace Karasani\PayPing\Persistence;

use Karasani\PayPing\Accounting\PayPingJournalWriter;
use Karasani\PayPing\Service\PaymentFinalizationRepository;
use Karasani\PayPing\Service\VerifiedPaymentProof;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * MySQL 8 / PDO persistence adapter for the atomic PayPing finalizer.
 * Requires the v0.3-reviewed draft migrations to be applied on an isolated
 * Development database first. This class never connects by itself.
 */
final class PdoPaymentFinalizationRepository implements PaymentFinalizationRepository
{
    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('PdoPaymentFinalizationRepository requires PDO MySQL.');
        }
    }

    public function transaction(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Finalizer must own the outer DB transaction.');
        }
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function lockPaymentTransaction(int $companyId, int $transactionId): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT id, company_id, order_id, provider, client_ref_id, payment_code, payment_ref_id,
                    amount, status, reservation_state, callback_first_received_at
             FROM order_payment_transactions
             WHERE company_id = ? AND id = ?
             FOR UPDATE"
        );
        $q->execute([$companyId, $transactionId]);
        $row = $q->fetch();
        return $row ?: null;
    }

    public function lockOrder(int $companyId, int $orderId): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT o.id, o.company_id, o.store_id, o.user_id, o.order_no,
                    o.final_amount, o.status, o.delivery_status,
                    EXISTS (
                      SELECT 1 FROM journal_entries je
                      WHERE je.company_id = o.company_id
                        AND je.ref_type = 'order'
                        AND je.ref_id = o.id
                        AND je.status = 'posted'
                    ) AS sales_journal_posted
             FROM orders o
             WHERE o.company_id = ? AND o.id = ?
             FOR UPDATE"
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

    public function hasUnallocatedReceiptsForStore(int $companyId, int $storeId): bool
    {
        $q = $this->pdo->prepare("SELECT 1 FROM settlements
            WHERE company_id = ? AND store_id = ? AND order_id IS NULL
              AND method <> 'credit_note'
              AND NOT (method = 'check' AND check_status = 'bounced')
            LIMIT 1");
        $q->execute([$companyId, $storeId]);
        return (bool)$q->fetchColumn();
    }

    public function hasMatchingSuccessCallback(int $companyId, int $transactionId, string $clientRefId,
                                               string $paymentCode, int $paymentRefId, int $amount): bool
    {
        $q = $this->pdo->prepare(
            "SELECT 1 FROM order_payment_notifications
             WHERE company_id = ? AND transaction_id = ? AND callback_status = 1
               AND client_ref_id = ? AND payment_code = ? AND payment_ref_id = ?
               AND reported_amount = ?
               AND processing_state IN ('received','queued','processed')
             LIMIT 1"
        );
        $q->execute([$companyId, $transactionId, $clientRefId, $paymentCode, $paymentRefId, $amount]);
        return (bool)$q->fetchColumn();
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

    public function sumOtherActiveReservations(int $companyId, int $orderId, int $excludeTransactionId): int
    {
        $q = $this->pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0)
             FROM order_payment_transactions
             WHERE company_id = ? AND order_id = ?
               AND id <> ? AND reservation_state = 'active'"
        );
        $q->execute([$companyId, $orderId, $excludeTransactionId]);
        return (int)$q->fetchColumn();
    }

    public function findSystemAccount(int $companyId, string $systemKey): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT id, type, nature
             FROM accounts
             WHERE company_id = ? AND system_key = ? AND is_active = 1"
        );
        $q->execute([$companyId, $systemKey]);
        $rows = $q->fetchAll();
        if (count($rows) !== 1) {
            return null;
        }
        return [
            'id' => (int)$rows[0]['id'],
            'type' => (string)$rows[0]['type'],
            'nature' => (string)$rows[0]['nature'],
        ];
    }

    public function createPayPingSettlement(array $transaction, array $order, VerifiedPaymentProof $proof): int
    {
        $sourceRef = 'order_payment_txn:' . (int)$transaction['id'];
        $note = 'PayPing verified order payment; transaction ' . (int)$transaction['id'];
        $q = $this->pdo->prepare(
            "INSERT INTO settlements
                (company_id, store_id, order_id, amount, method, paid_at,
                 reference, note, created_by, created_actor_type, source, source_ref)
             VALUES (?, ?, ?, ?, 'payping', ?, ?, ?, NULL, 'system', 'payping', ?)"
        );
        $q->execute([
            (int)$transaction['company_id'],
            (int)$order['store_id'],
            (int)$order['id'],
            (int)$transaction['amount'],
            substr($proof->paidAtUtc, 0, 10),
            (string)$proof->paymentRefId,
            $note,
            $sourceRef,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function createAllocation(array $transaction, int $settlementId): int
    {
        $q = $this->pdo->prepare(
            "INSERT INTO order_payment_allocations
                (company_id, order_id, transaction_id, settlement_id, amount)
             VALUES (?, ?, ?, ?, ?)"
        );
        $q->execute([
            (int)$transaction['company_id'],
            (int)$transaction['order_id'],
            (int)$transaction['id'],
            $settlementId,
            (int)$transaction['amount'],
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function createPayPingJournal(array $transaction, array $order, int $settlementId,
                                         int $debitAccountId, int $creditAccountId, string $creditSystemKey,
                                         VerifiedPaymentProof $proof): int
    {
        $amount = (int)$transaction['amount'];
        if (!in_array($creditSystemKey, ['ar','customer_advances'], true)) {
            throw new RuntimeException('Unsupported PayPing journal credit account policy.');
        }
        $creditDescription = $creditSystemKey === 'ar'
            ? 'Accounts receivable settled by PayPing'
            : 'Customer advance received by PayPing';
        $lines = PayPingJournalWriter::balancedLines(
            $amount,
            $debitAccountId,
            $creditAccountId,
            (int)$order['store_id'],
            (int)$order['id'],
            (int)($order['user_id'] ?? 0),
            'PayPing clearing for order ' . (string)$order['order_no'],
            $creditDescription
        );

        // Deterministic, reserved prefix avoids a MAX(entry_no)+1 race with other writers.
        $entryNo = 'PP-S-' . str_pad((string)$settlementId, 20, '0', STR_PAD_LEFT);
        if (strlen($entryNo) > 30) {
            throw new RuntimeException('PayPing journal entry number exceeds schema width.');
        }

        $insertEntry = $this->pdo->prepare(
            "INSERT INTO journal_entries
                (company_id, entry_no, entry_date, kind, description, status,
                 total_debit, total_credit, ref_type, ref_id,
                 created_by, created_actor_type, posted_at)
             VALUES (?, ?, ?, 'auto', ?, 'posted', ?, ?, 'settlement', ?, NULL, 'system', UTC_TIMESTAMP())"
        );
        $insertEntry->execute([
            (int)$transaction['company_id'],
            $entryNo,
            substr($proof->paidAtUtc, 0, 10),
            'PayPing collection for order ' . (string)$order['order_no'],
            $lines['debit'],
            $lines['credit'],
            $settlementId,
        ]);
        $entryId = (int)$this->pdo->lastInsertId();

        $insertLine = $this->pdo->prepare(
            "INSERT INTO journal_lines
                (company_id, entry_id, account_id, debit, credit, description,
                 store_id, user_id, order_id, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($lines['lines'] as $index => $line) {
            $insertLine->execute([
                (int)$transaction['company_id'],
                $entryId,
                (int)$line['account_id'],
                (int)$line['debit'],
                (int)$line['credit'],
                (string)$line['description'],
                (int)$line['store_id'],
                $line['user_id'],
                (int)$line['order_id'],
                $index,
            ]);
        }
        return $entryId;
    }

    public function markSucceeded(int $companyId, int $transactionId, VerifiedPaymentProof $proof): void
    {
        $q = $this->pdo->prepare(
            "UPDATE order_payment_transactions
             SET status = 'succeeded', reservation_state = 'consumed',
                 gateway_amount = ?, paid_at = ?, verification_evidence = ?,
                 verified_at = UTC_TIMESTAMP(), last_http_status = ?, last_error_code = NULL,
                 updated_at = UTC_TIMESTAMP()
             WHERE company_id = ? AND id = ?
               AND status IN ('verification_pending','review_required')
               AND reservation_state = 'active'"
        );
        $httpStatus = $proof->evidenceType === 'verify_http_200' ? 200 : 409;
        $q->execute([$proof->gatewayAmount, $proof->paidAtUtc, $proof->evidenceType, $httpStatus, $companyId, $transactionId]);
        if ($q->rowCount() !== 1) {
            throw new RuntimeException('Payment state changed while finalizing; transaction rolled back.');
        }
        $notify = $this->pdo->prepare(
            "UPDATE order_payment_notifications
             SET processing_state = 'processed'
             WHERE company_id = ? AND transaction_id = ? AND callback_status = 1
               AND client_ref_id = ? AND payment_code = ? AND payment_ref_id = ?
               AND reported_amount = ?"
        );
        $notify->execute([$companyId, $transactionId, $proof->clientRefId, $proof->paymentCode,
            $proof->paymentRefId, $proof->amount]);
    }

    public function findAllocationForTransaction(int $companyId, int $transactionId): ?array
    {
        $q = $this->pdo->prepare(
            "SELECT a.id, a.settlement_id, a.amount, je.id AS journal_id
             FROM order_payment_allocations a
             LEFT JOIN journal_entries je
               ON je.company_id = a.company_id
              AND je.ref_type = 'settlement'
              AND je.ref_id = a.settlement_id
              AND je.status = 'posted'
             WHERE a.company_id = ? AND a.transaction_id = ?
             LIMIT 1"
        );
        $q->execute([$companyId, $transactionId]);
        $row = $q->fetch();
        if (!$row) return null;
        return [
            'id' => (int)$row['id'],
            'settlement_id' => (int)$row['settlement_id'],
            'amount' => (int)$row['amount'],
            'journal_id' => $row['journal_id'] !== null ? (int)$row['journal_id'] : null,
        ];
    }

    public function markReviewRequired(int $companyId, int $transactionId, string $safeReasonCode): void
    {
        if (!preg_match('/^[a-z0-9_]{3,64}$/', $safeReasonCode)) {
            throw new \InvalidArgumentException('Unsafe review reason code.');
        }
        $this->transaction(function () use ($companyId, $transactionId, $safeReasonCode): void {
            $q = $this->pdo->prepare(
                "UPDATE order_payment_transactions
                 SET status = 'review_required', reservation_state = 'active',
                     last_error_code = ?, updated_at = UTC_TIMESTAMP()
                 WHERE company_id = ? AND id = ? AND status <> 'succeeded'"
            );
            $q->execute([$safeReasonCode, $companyId, $transactionId]);
        });
    }
}
