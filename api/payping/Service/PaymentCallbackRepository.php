<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

interface PaymentCallbackRepository
{
    public function transaction(callable $work): mixed;
    /** Lock attempt found by the SHA-256 callback-token hash. */
    public function lockByCallbackTokenHash(string $binaryHash): ?array;
    /** Insert only normalized allow-listed fields; return false for an identical duplicate event. */
    public function insertNotification(int $companyId, int $transactionId, array $callback, string $processingState): bool;
    public function queueVerification(int $companyId, int $transactionId, int $paymentRefId): void;
    public function markCallbackReviewRequired(int $companyId, int $transactionId, string $reasonCode): void;
}
