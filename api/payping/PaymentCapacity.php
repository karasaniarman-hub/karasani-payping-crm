<?php
declare(strict_types=1);

namespace Karasani\PayPing;

final class PaymentCapacity
{
    /**
     * Calculate how much can be reserved for an order.
     * collectedAmount must be the sum of eligible settlements explicitly attached to this order.
     * Unlinked store-level settlements require a separate reconciliation policy.
     */
    public static function available(int $invoiceAmount, int $collectedAmount, int $activeReservations): int
    {
        if ($invoiceAmount < 0 || $collectedAmount < 0 || $activeReservations < 0) {
            throw new \InvalidArgumentException('Amounts must not be negative.');
        }
        $remaining = $invoiceAmount - $collectedAmount - $activeReservations;
        return max(0, $remaining);
    }

    public static function canReserve(int $requestedAmount, int $availableAmount): bool
    {
        return $requestedAmount > 0 && $availableAmount > 0 && $requestedAmount <= $availableAmount;
    }
}
