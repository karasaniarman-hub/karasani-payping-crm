<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

interface PaymentFinalizationRepository
{
    /** Execute all callback work in one owned DB transaction. */
    public function transaction(callable $work): mixed;

    /** SELECT ... FOR UPDATE; returns null when missing. */
    public function lockPaymentTransaction(int $companyId, int $transactionId): ?array;

    /** SELECT ... FOR UPDATE; returns null when missing or outside tenant. */
    public function lockOrder(int $companyId, int $orderId): ?array;

    /** Lock the store row after the order row to serialize store-level receipt reconciliation. */
    public function lockStoreForPaymentGate(int $companyId, int $storeId): bool;

    /** Count store-level unallocated positive receipts (excluding credit notes and bounced checks). */
    public function hasUnallocatedReceiptsForStore(int $companyId, int $storeId): bool;

    /** Require a persisted, positive callback tuple matching this transaction. */
    public function hasMatchingSuccessCallback(int $companyId, int $transactionId, string $clientRefId,
                                               string $paymentCode, int $paymentRefId, int $amount): bool;

    /** Eligible positive receipts explicitly linked to this order. */
    public function sumSettlementsForOrder(int $companyId, int $orderId): int;

    /** Active reservations belonging to other payment attempts. */
    public function sumOtherActiveReservations(int $companyId, int $orderId, int $excludeTransactionId): int;

    /** @return array{id:int,type:string,nature:string}|null */
    public function findSystemAccount(int $companyId, string $systemKey): ?array;

    /** Create the provider settlement with a system actor and unique source reference. */
    public function createPayPingSettlement(array $transaction, array $order, VerifiedPaymentProof $proof): int;

    /** Create the one-to-one allocation for the payment attempt. */
    public function createAllocation(array $transaction, int $settlementId): int;

    /** Create a balanced posted journal entry and its two lines. */
    public function createPayPingJournal(array $transaction, array $order, int $settlementId,
                                         int $debitAccountId, int $creditAccountId, string $creditSystemKey,
                                         VerifiedPaymentProof $proof): int;

    /** Mark succeeded and consume the reservation, within current DB transaction. */
    public function markSucceeded(int $companyId, int $transactionId, VerifiedPaymentProof $proof): void;

    /** Existing allocation for idempotent replay. */
    public function findAllocationForTransaction(int $companyId, int $transactionId): ?array;

    /** Mark a business/integrity conflict for manual review; reservation stays active. */
    public function markReviewRequired(int $companyId, int $transactionId, string $safeReasonCode): void;
}
