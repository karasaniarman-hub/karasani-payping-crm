<?php
declare(strict_types=1);

namespace Karasani\PayPing\Accounting;

use DomainException;

/** Pure accounting policy: no SQL, no fallback to cash. */
final class PaymentJournalPolicy
{
    /**
     * @param array{sales_journal_posted?:int|string,delivery_status?:string} $order
     * @param array<string,array{id:int,type:string,nature:string}|null> $accounts
     * @return array{debit_account_id:int,credit_account_id:int,credit_system_key:string}
     */
    public static function resolve(array $order, array $accounts): array
    {
        $clearing = $accounts['payping_clearing'] ?? null;
        if (!$clearing || $clearing['type'] !== 'asset' || $clearing['nature'] !== 'debit') {
            throw new DomainException('PayPing clearing account is missing or incompatible.');
        }

        // Delivery status can be updated before the CRM posts the sales journal.
        // Use the posted order journal as the accounting recognition boundary.
        $salesRecognized = (int)($order['sales_journal_posted'] ?? 0) === 1;
        $creditKey = $salesRecognized ? 'ar' : 'customer_advances';
        $credit = $accounts[$creditKey] ?? null;
        $expectedType = $creditKey === 'ar' ? 'asset' : 'liability';
        $expectedNature = $creditKey === 'ar' ? 'debit' : 'credit';
        if (!$credit || $credit['type'] !== $expectedType || $credit['nature'] !== $expectedNature) {
            throw new DomainException('PayPing credit-side account is missing or incompatible: ' . $creditKey);
        }

        return [
            'debit_account_id' => (int)$clearing['id'],
            'credit_account_id' => (int)$credit['id'],
            'credit_system_key' => $creditKey,
        ];
    }
}
