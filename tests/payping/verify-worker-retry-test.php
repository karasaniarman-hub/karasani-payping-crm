<?php
declare(strict_types=1);

use Karasani\PayPing\PayPingClient;
use Karasani\PayPing\PayPingHttpResponse;
use Karasani\PayPing\PayPingTransport;
use Karasani\PayPing\Service\VerifyWorkerRepository;
use Karasani\PayPing\Service\TenantPayPingSecretProvider;
use Karasani\PayPing\Service\PaymentFinalizer;
use Karasani\PayPing\Service\VerifiedPaymentProof;
use Karasani\PayPing\Service\PayPingVerifyProofFactory;
use Karasani\PayPing\Service\PayPingVerifyWorker;

$base = dirname(__DIR__, 2) . '/api/payping/';
foreach ([
    'PayPingTransport.php',
    'PayPingClient.php',
    'Service/VerifyWorkerRepository.php',
    'Service/TenantPayPingSecretProvider.php',
    'Service/VerifiedPaymentProof.php',
    'Service/PaymentFinalizer.php',
    'Service/PayPingVerifyProofFactory.php',
    'Service/PayPingVerifyWorker.php',
] as $file) require_once $base . $file;

final class RetryTestTransport implements PayPingTransport {
    public function __construct(private string $mode) {}
    public function send(string $method, string $path, string $token, ?array $body = null): PayPingHttpResponse {
        if ($this->mode === 'throw') throw new RuntimeException('synthetic transport failure');
        if ($method !== 'POST' || $path !== '/v3/pay/verify') throw new RuntimeException('wrong request');
        return match ($this->mode) {
            'transport' => new PayPingHttpResponse(0, null, 'transport_error'),
            '502' => new PayPingHttpResponse(502, null),
            default => throw new RuntimeException('unknown mode'),
        };
    }
}
final class RetryTestRepository implements VerifyWorkerRepository {
    public array $scheduled = [];
    public array $reviews = [];
    public function markExpiredJobsForReview(): int { return 0; }
    public function claimDueVerifyJobs(int $limit): array {
        return [[
            'company_id'=>7, 'id'=>91, 'secret_ref'=>'synthetic-ref',
            'secret_version'=>null, 'payment_ref_id'=>12345,
            'payment_code'=>'synthetic-code', 'amount'=>5000,
            'verify_attempts'=>2, 'client_ref_id'=>'synthetic-client-91'
        ]];
    }
    public function findMatchingSuccessCallback(int $companyId,int $transactionId,string $clientRefId,string $paymentCode,int $paymentRefId,int $amount): ?array { return null; }
    public function scheduleVerifyRetry(int $companyId,int $transactionId,int $delaySeconds,int $httpStatus,string $reasonCode): bool {
        $this->scheduled[] = compact('companyId','transactionId','delaySeconds','httpStatus','reasonCode');
        return true;
    }
    public function markVerifyReviewRequired(int $companyId,int $transactionId,string $reasonCode,int $httpStatus): void {
        $this->reviews[] = compact('companyId','transactionId','reasonCode','httpStatus');
    }
}
final class RetryTestSecrets implements TenantPayPingSecretProvider {
    public function __construct(private bool $fail = false) {}
    public function resolveAccessToken(int $companyId,string $secretRef,?string $secretVersion): string {
        if ($this->fail) throw new RuntimeException('synthetic secret unavailable');
        return 'synthetic-token';
    }
}
final class RetryTestFinalizer implements PaymentFinalizer {
    public function finalize(int $companyId,int $transactionId,VerifiedPaymentProof $proof): array {
        throw new RuntimeException('finalizer must not run in retry tests');
    }
}

$cases = [
    ['transport', false, 0, 'verify_transport_error', 10],
    ['502', false, 502, 'verify_still_processing', 10],
    ['throw', false, 0, 'verify_transport_error', 10],
    ['transport', true, null, null, null],
];
foreach ($cases as [$mode,$secretFail,$status,$reason,$delay]) {
    $repo = new RetryTestRepository();
    $client = new PayPingClient(new RetryTestTransport($mode));
    $worker = new PayPingVerifyWorker(
        $repo, $client, new RetryTestSecrets($secretFail),
        new PayPingVerifyProofFactory(), new RetryTestFinalizer()
    );
    $result = $worker->runOnce(1);

    if ($secretFail) {
        if (count($repo->scheduled)!==0 || count($repo->reviews)!==1 ||
            $repo->reviews[0]['reasonCode']!=='tenant_secret_unavailable' ||
            $result['review_required']!==1) {
            throw new RuntimeException('FAIL: secret failure must go to review, not retry');
        }
        echo "PASS: secret failure goes to review without Verify retry\n";
        continue;
    }

    $s = $repo->scheduled[0] ?? null;
    if (count($repo->scheduled)!==1 || count($repo->reviews)!==0 ||
        $s['companyId']!==7 || $s['transactionId']!==91 ||
        $s['delaySeconds']!==$delay || $s['httpStatus']!==$status ||
        $s['reasonCode']!==$reason || $result['rescheduled']!==1) {
        throw new RuntimeException("FAIL: retry mismatch for mode=$mode");
    }
    echo "PASS: $mode retries same company/transaction with {$delay}s delay\n";
}
echo "VERIFY_WORKER_RETRY_TESTS=PASS\n";
