<?php
declare(strict_types=1);

namespace Karasani\PayPing;

/**
 * Launch gate for stores with unresolved store-level receipts.
 * Settlements with order_id IS NULL are never auto-attached to an order.
 * Until finance explicitly reconciles them, starting another online payment
 * for that store is blocked to reduce the risk of collecting the same debt twice.
 */
final class UnallocatedReceiptGate
{
    public static function assertClearForOnlinePayment(int $unallocatedCount, int $unallocatedAmount): void
    {
        if ($unallocatedCount < 0 || $unallocatedAmount < 0) {
            throw new \InvalidArgumentException('Unallocated receipt aggregates must not be negative.');
        }
        if ($unallocatedCount === 0 && $unallocatedAmount !== 0) {
            throw new \LogicException('Unallocated receipt count/amount aggregate is inconsistent.');
        }
        if ($unallocatedCount > 0) {
            throw new \DomainException('Online payment is blocked until store-level unallocated receipts are reconciled.');
        }
    }
}
