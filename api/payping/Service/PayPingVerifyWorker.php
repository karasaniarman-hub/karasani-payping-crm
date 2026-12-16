<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use Karasani\PayPing\PayPingClient;
use Throwable;

/**
 * One bounded Worker iteration. It calls Verify only, never Create.
 * 202/502 are retried with short backoff and an internal 9-minute deadline buffer.
 */
final class PayPingVerifyWorker
{
    public function __construct(
        private readonly VerifyWorkerRepository $repository,
        private readonly PayPingClient $client,
        private readonly TenantPayPingSecretProvider $secrets,
        private readonly PayPingVerifyProofFactory $proofFactory,
        private readonly PaymentFinalizer $finalizer
    ) {}

    /** @return array{claimed:int,succeeded:int,rescheduled:int,review_required:int,expired:int} */
    public function runOnce(int $batchSize = 10): array
    {
        $expired = $this->repository->markExpiredJobsForReview();
        $jobs = $this->repository->claimDueVerifyJobs($batchSize);
        $summary = ['claimed' => count($jobs), 'succeeded' => 0, 'rescheduled' => 0,
                    'review_required' => 0, 'expired' => $expired];

        foreach ($jobs as $job) {
            $companyId = (int)$job['company_id'];
            $transactionId = (int)$job['id'];
            try {
                $token = $this->secrets->resolveAccessToken(
                    $companyId, (string)$job['secret_ref'],
                    isset($job['secret_version']) ? (string)$job['secret_version'] : null
                );
            } catch (Throwable $e) {
                $this->repository->markVerifyReviewRequired($companyId, $transactionId, 'tenant_secret_unavailable', 0);
                $summary['review_required']++;
                continue;
            }

            try {
                $response = $this->client->verifyPayment(
                    $token, (int)$job['payment_ref_id'], (string)$job['payment_code'], (int)$job['amount']
                );
            } catch (Throwable $e) {
                $attempt = max(1, (int)$job['verify_attempts']);
                $delay = min(30, 5 * (2 ** min(3, $attempt - 1)));
                $scheduled = $this->repository->scheduleVerifyRetry(
                    $companyId, $transactionId, $delay, 0, 'verify_transport_error'
                );
                if ($scheduled) $summary['rescheduled']++;
                else $summary['review_required']++;
                continue;
            }

            if ($response->transportError !== null || $response->httpStatus === 0
                || in_array($response->httpStatus, [202, 502], true)) {
                $attempt = max(1, (int)$job['verify_attempts']);
                $delay = min(30, 5 * (2 ** min(3, $attempt - 1)));
                $reason = ($response->transportError !== null || $response->httpStatus === 0)
                    ? 'verify_transport_error' : 'verify_still_processing';
                $scheduled = $this->repository->scheduleVerifyRetry(
                    $companyId, $transactionId, $delay, $response->httpStatus, $reason
                );
                if ($scheduled) $summary['rescheduled']++;
                else $summary['review_required']++;
                continue;
            }

            try {
                if ($response->httpStatus === 200) {
                    $proof = $this->proofFactory->fromHttp200($response, $job);
                } elseif ($response->httpStatus === 409
                    && (int)($response->json['metaData']['code'] ?? 0) === 110) {
                    $callback = $this->repository->findMatchingSuccessCallback(
                        $companyId, $transactionId, (string)$job['client_ref_id'],
                        (string)$job['payment_code'], (int)$job['payment_ref_id'], (int)$job['amount']
                    );
                    if (!$callback) throw new \InvalidArgumentException('No persisted positive callback tuple for 409/code 110.');
                    $proof = $this->proofFactory->fromAlreadyVerified409(
                        $response->json, $callback, $job, (string)$callback['callbackReceivedAtUtc']
                    );
                } else {
                    $this->repository->markVerifyReviewRequired(
                        $companyId, $transactionId, 'verify_unexpected_provider_response', $response->httpStatus
                    );
                    $summary['review_required']++;
                    continue;
                }
            } catch (Throwable $e) {
                $this->repository->markVerifyReviewRequired($companyId, $transactionId, 'verify_proof_mismatch', $response->httpStatus);
                $summary['review_required']++;
                continue;
            }

            $result = $this->finalizer->finalize($companyId, $transactionId, $proof);
            if (($result['status'] ?? '') === 'succeeded') $summary['succeeded']++;
            else $summary['review_required']++;
        }
        return $summary;
    }
}
