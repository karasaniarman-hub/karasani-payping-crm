<?php
declare(strict_types=1);

namespace Karasani\PayPing\Accounting;

use DomainException;

/**
 * Strict journal-writing policy for the PayPing finalizer.
 * The actual PDO inserts live in PdoPaymentFinalizationRepository so that
 * settlement, allocation, journal and success state share one transaction.
 */
final class PayPingJournalWriter
{
    /** @return array{debit:int,credit:int,lines:list<array<string,int|string|null>>} */
    public static function balancedLines(int $amount, int $debitAccountId, int $creditAccountId,
                                         int $storeId, int $orderId, int $userId,
                                         string $debitDescription, string $creditDescription): array
    {
        if ($amount <= 0 || $debitAccountId <= 0 || $creditAccountId <= 0 || $storeId <= 0 || $orderId <= 0) {
            throw new DomainException('Invalid PayPing journal dimensions.');
        }
        if ($debitAccountId === $creditAccountId) {
            throw new DomainException('PayPing journal debit and credit accounts must differ.');
        }
        return [
            'debit' => $amount,
            'credit' => $amount,
            'lines' => [
                ['account_id' => $debitAccountId, 'debit' => $amount, 'credit' => 0,
                 'description' => $debitDescription, 'store_id' => $storeId,
                 'user_id' => $userId ?: null, 'order_id' => $orderId],
                ['account_id' => $creditAccountId, 'debit' => 0, 'credit' => $amount,
                 'description' => $creditDescription, 'store_id' => $storeId,
                 'user_id' => $userId ?: null, 'order_id' => $orderId],
            ],
        ];
    }
}
