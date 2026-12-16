<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

interface PaymentInitiationRepository
{
    public function transaction(callable $work): mixed;

    /** SELECT order by tenant and id FOR UPDATE. */
    public function lockOrder(int $companyId, int $orderId): ?array;

    /** Lock the store row after locking the order; serializes store-level unallocated receipt checks. */
    public function lockStoreForPaymentGate(int $companyId, int $storeId): bool;

    /** Existing attempt for the tenant-scoped Idempotency-Key. */
    public function findByIdempotencyKey(int $companyId, string $idempotencyKey): ?array;

    /** Enabled PayPing setting; must contain a reference, never a raw token. */
    public function findEnabledPayPingSettings(int $companyId): ?array;

    /** Eligible receipts attached to this exact order, including existing PayPing collections. */
    public function sumSettlementsForOrder(int $companyId, int $orderId): int;

    /** Active reservations belonging to attempts for this exact order. */
    public function sumActiveReservationsForOrder(int $companyId, int $orderId): int;

    /** @return array{count:int,amount:int} non-credit-note unallocated receipts for this store. */
    public function unallocatedReceiptsForStore(int $companyId, int $storeId): array;

    /** Insert attempt with reservation_state=active and create_state=in_flight before remote Create. */
    public function createInFlightAttempt(array $intent): int;

    public function markCreateCreated(int $companyId, int $transactionId, string $paymentCode,
                                       string $redirectUrl, int $providerAmount): void;

    /** Only use when a definitive provider validation/auth rejection proves no payment was created. */
    public function markCreateRejected(int $companyId, int $transactionId, string $safeReasonCode, int $httpStatus): void;

    /** Ambiguous result: retain active reservation and never retry Create automatically. */
    public function markCreateUnknown(int $companyId, int $transactionId, string $safeReasonCode, int $httpStatus): void;
}
