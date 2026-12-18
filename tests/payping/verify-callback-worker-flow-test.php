<?php
declare(strict_types=1);

use Karasani\PayPing\CallbackToken;
use Karasani\PayPing\PayPingCallbackParser;
use Karasani\PayPing\PayPingClient;
use Karasani\PayPing\PayPingHttpResponse;
use Karasani\PayPing\PayPingTransport;
use Karasani\PayPing\Service\PaymentCallbackRepository;
use Karasani\PayPing\Service\PayPingCallbackReceiver;
use Karasani\PayPing\Service\VerifyWorkerRepository;
use Karasani\PayPing\Service\TenantPayPingSecretProvider;
use Karasani\PayPing\Service\PaymentFinalizer;
use Karasani\PayPing\Service\VerifiedPaymentProof;
use Karasani\PayPing\Service\PayPingVerifyProofFactory;
use Karasani\PayPing\Service\PayPingVerifyWorker;

$base = dirname(__DIR__, 2) . '/api/payping/';
foreach ([
    'CallbackToken.php','PayPingCallbackParser.php','PayPingTransport.php','PayPingClient.php',
    'Service/PaymentCallbackRepository.php','Service/PayPingCallbackReceiver.php',
    'Service/VerifyWorkerRepository.php','Service/TenantPayPingSecretProvider.php',
    'Service/VerifiedPaymentProof.php','Service/PaymentFinalizer.php',
    'Service/PayPingVerifyProofFactory.php','Service/PayPingVerifyWorker.php',
] as $file) require_once $base . $file;

function pp_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
}

final class CallbackFlowRepository implements PaymentCallbackRepository {
    public array $notifications = [];
    public array $queued = [];
    public array $reviews = [];
    public function __construct(public array $transactionRow) {}
    public function transaction(callable $work): mixed { return $work(); }
    public function lockByCallbackTokenHash(string $binaryHash): ?array {
        return hash_equals($this->transactionRow['callback_token_hash'], $binaryHash)
            ? $this->transactionRow : null;
    }
    public function insertNotification(int $companyId,int $transactionId,array $callback,string $processingState): bool {
        $key=bin2hex($callback['payloadFingerprint']);
        if(isset($this->notifications[$key])) return false;
        $this->notifications[$key]=['company_id'=>$companyId,'transaction_id'=>$transactionId,
            'callback'=>$callback,'state'=>$processingState];
        return true;
    }
    public function queueVerification(int $companyId,int $transactionId,int $paymentRefId): void {
        $this->queued[]=compact('companyId','transactionId','paymentRefId');
    }
    public function markCallbackReviewRequired(int $companyId,int $transactionId,string $reasonCode): void {
        $this->reviews[]=compact('companyId','transactionId','reasonCode');
    }
}

$issued=CallbackToken::issue();
$callbackBase=['clientRefId'=>'client-0001','paymentCode'=>'pay-code-1',
    'paymentRefId'=>123456,'amount'=>25000,'gatewayAmount'=>24750];
$tx=['id'=>71,'company_id'=>9,'status'=>'payment_pending','reservation_state'=>'active',
    'client_ref_id'=>'client-0001','payment_code'=>'pay-code-1','payment_ref_id'=>123456,
    'amount'=>25000,'callback_token_hash'=>$issued['hash']];
$callbackRepo=new CallbackFlowRepository($tx);
$receiver=new PayPingCallbackReceiver($callbackRepo,new PayPingCallbackParser());
$body='status=1&data='.urlencode(json_encode($callbackBase,JSON_THROW_ON_ERROR));
$accepted=$receiver->receive($issued['token'],$body);
pp_check($accepted['status']==='queued' && $accepted['duplicate']===false,'valid callback queues Verify only');
pp_check(count($callbackRepo->queued)===1 && count($callbackRepo->reviews)===0,'valid callback has no financial finalization side effect');
$duplicate=$receiver->receive($issued['token'],$body);
pp_check($duplicate['status']==='queued' && $duplicate['duplicate']===true && count($callbackRepo->queued)===1,
    'duplicate callback is acknowledged without a second Verify queue item');

$mismatch=$callbackBase; $mismatch['amount']=24999;
$mismatchBody='status=1&data='.urlencode(json_encode($mismatch,JSON_THROW_ON_ERROR));
$review=$receiver->receive($issued['token'],$mismatchBody);
pp_check($review['status']==='review_required' && count($callbackRepo->reviews)===1,
    'callback amount mismatch is routed to manual review');

$failedBody='status=0&data='.urlencode(json_encode($callbackBase,JSON_THROW_ON_ERROR));
$failed=$receiver->receive($issued['token'],$failedBody);
pp_check($failed['status']==='review_required','negative callback is not treated as payment success');

$succeededTx=$tx; $succeededTx['status']='succeeded';
$succeededRepo=new CallbackFlowRepository($succeededTx);
$succeededReceiver=new PayPingCallbackReceiver($succeededRepo,new PayPingCallbackParser());
$late=$succeededReceiver->receive($issued['token'],$body);
pp_check($late['status']==='already_succeeded' && count($succeededRepo->queued)===0,
    'callback after success cannot enqueue another financial action');

final class VerifyFlowTransport implements PayPingTransport {
    public int $calls=0;
    public function __construct(private PayPingHttpResponse $response) {}
    public function send(string $method,string $path,string $token,?array $body=null): PayPingHttpResponse {
        $this->calls++;
        if($method!=='POST'||$path!=='/v3/pay/verify'||$token!=='test-token') throw new RuntimeException('unexpected Verify request');
        return $this->response;
    }
}
final class VerifyFlowRepository implements VerifyWorkerRepository {
    public array $reviews=[];
    public array $retries=[];
    public function __construct(private array $job,private ?array $matchingCallback=null) {}
    public function markExpiredJobsForReview(): int { return 0; }
    public function claimDueVerifyJobs(int $limit): array { return [$this->job]; }
    public function findMatchingSuccessCallback(int $companyId,int $transactionId,string $clientRefId,string $paymentCode,int $paymentRefId,int $amount): ?array {
        return $this->matchingCallback;
    }
    public function scheduleVerifyRetry(int $companyId,int $transactionId,int $delaySeconds,int $httpStatus,string $reasonCode): bool {
        $this->retries[]=compact('companyId','transactionId','delaySeconds','httpStatus','reasonCode'); return true;
    }
    public function markVerifyReviewRequired(int $companyId,int $transactionId,string $reasonCode,int $httpStatus): void {
        $this->reviews[]=compact('companyId','transactionId','reasonCode','httpStatus');
    }
}
final class VerifyFlowSecrets implements TenantPayPingSecretProvider {
    public function resolveAccessToken(int $companyId,string $secretRef,?string $secretVersion): string { return 'test-token'; }
}
final class VerifyFlowFinalizer implements PaymentFinalizer {
    public array $proofs=[];
    public function finalize(int $companyId,int $transactionId,VerifiedPaymentProof $proof): array {
        $this->proofs[]=['companyId'=>$companyId,'transactionId'=>$transactionId,'proof'=>$proof];
        return ['status'=>'succeeded','transaction_id'=>$transactionId];
    }
}
$job=['company_id'=>9,'id'=>71,'secret_ref'=>'secret-ref','secret_version'=>'1',
    'payment_ref_id'=>123456,'payment_code'=>'pay-code-1','amount'=>25000,
    'verify_attempts'=>1,'client_ref_id'=>'client-0001'];
$validVerify=['amount'=>25000,'clientRefId'=>'client-0001','paymentRefId'=>123456,
    'code'=>'pay-code-1','gatewayAmount'=>24750,'payedDate'=>'2026-12-17 10:00:00'];
$transport=new VerifyFlowTransport(new PayPingHttpResponse(200,$validVerify));
$verifyRepo=new VerifyFlowRepository($job);
$finalizer=new VerifyFlowFinalizer();
$worker=new PayPingVerifyWorker($verifyRepo,new PayPingClient($transport),new VerifyFlowSecrets(),
    new PayPingVerifyProofFactory(),$finalizer);
$summary=$worker->runOnce(1);
pp_check($summary['succeeded']===1 && count($finalizer->proofs)===1 && $transport->calls===1,
    'matching Verify HTTP 200 produces one finalizer proof');

$badVerify=$validVerify; $badVerify['amount']=24999;
$badTransport=new VerifyFlowTransport(new PayPingHttpResponse(200,$badVerify));
$badRepo=new VerifyFlowRepository($job);
$badFinalizer=new VerifyFlowFinalizer();
$badWorker=new PayPingVerifyWorker($badRepo,new PayPingClient($badTransport),new VerifyFlowSecrets(),
    new PayPingVerifyProofFactory(),$badFinalizer);
$badSummary=$badWorker->runOnce(1);
pp_check($badSummary['review_required']===1 && count($badRepo->reviews)===1 && count($badFinalizer->proofs)===0,
    'Verify amount mismatch is rejected and never reaches finalizer');

$callbackEvidence=['status'=>1,'clientRefId'=>'client-0001','paymentCode'=>'pay-code-1',
    'paymentRefId'=>123456,'amount'=>25000,'gatewayAmount'=>24750,'callbackReceivedAtUtc'=>'2026-12-17 10:01:00'];
$alreadyVerified=new VerifyFlowTransport(new PayPingHttpResponse(409,['metaData'=>['code'=>110]]));
$reconciledRepo=new VerifyFlowRepository($job,$callbackEvidence);
$reconciledFinalizer=new VerifyFlowFinalizer();
$reconciledWorker=new PayPingVerifyWorker($reconciledRepo,new PayPingClient($alreadyVerified),
    new VerifyFlowSecrets(),new PayPingVerifyProofFactory(),$reconciledFinalizer);
$reconciled=$reconciledWorker->runOnce(1);
pp_check($reconciled['succeeded']===1 && count($reconciledFinalizer->proofs)===1
    && $reconciledFinalizer->proofs[0]['proof']->evidenceType==='verify_409_callback_reconciled',
    'Verify 409/code 110 requires matching persisted success callback evidence');

$unproven409=new VerifyFlowTransport(new PayPingHttpResponse(409,['metaData'=>['code'=>110]]));
$unprovenRepo=new VerifyFlowRepository($job,null);
$unprovenFinalizer=new VerifyFlowFinalizer();
$unprovenWorker=new PayPingVerifyWorker($unprovenRepo,new PayPingClient($unproven409),
    new VerifyFlowSecrets(),new PayPingVerifyProofFactory(),$unprovenFinalizer);
$unproven=$unprovenWorker->runOnce(1);
pp_check($unproven['review_required']===1 && count($unprovenFinalizer->proofs)===0,
    'Verify 409 without matching callback evidence is held for review');

echo "VERIFY_CALLBACK_AND_WORKER_FLOW_TESTS=PASS (10 assertions)".PHP_EOL;
