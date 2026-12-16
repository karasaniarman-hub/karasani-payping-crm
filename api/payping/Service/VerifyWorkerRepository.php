<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

interface VerifyWorkerRepository
{
    /** Move expired verification jobs to review_required; reservations remain active. */
    public function markExpiredJobsForReview(): int;

    /** Claim due jobs atomically using SELECT ... FOR UPDATE SKIP LOCKED and a short lease. */
    public function claimDueVerifyJobs(int $limit): array;

    /** Find a persisted positive callback tuple for the documented 409/code=110 path. */
    public function findMatchingSuccessCallback(int $companyId, int $transactionId, string $clientRefId,
                                                string $paymentCode, int $paymentRefId, int $amount): ?array;

    /** Retry only the same Verify request before the persisted deadline. */
    public function scheduleVerifyRetry(int $companyId, int $transactionId, int $delaySeconds, int $httpStatus, string $reasonCode): bool;

    /** Stop automatic work but preserve the active reservation for reconciliation. */
    public function markVerifyReviewRequired(int $companyId, int $transactionId, string $reasonCode, int $httpStatus): void;
}
