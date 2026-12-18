<?php
declare(strict_types=1);

use Karasani\PayPing\CallbackToken;
use Karasani\PayPing\PayPingClient;
use Karasani\PayPing\PayPingHttpResponse;
use Karasani\PayPing\PayPingTransport;
use Karasani\PayPing\Service\PaymentInitiationRepository;
use Karasani\PayPing\Service\TenantPayPingSecretProvider;
use Karasani\PayPing\Service\PayPingPaymentInitiator;

$base = dirname(__DIR__, 2) . '/api/payping/';
foreach ([
    'CallbackToken.php',
    'PayPingTransport.php',
    'PayPingClient.php',
    'Service/PaymentInitiationRepository.php',
    'Service/PaymentInitiationException.php',
    'Service/TenantPayPingSecretProvider.php',
    'Service/PayPingPaymentInitiator.php',
] as $file) require_once $base . $file;

final class InitiationTestRepository implements PaymentInitiationRepository {
    public array $attempts = [];
    public array $outcomes = [];
    public int $createCalls = 0;
    public function __construct(public int $collected=0, public int $reserved=0, public bool $enabled=true, public string $orderStatus='confirmed', public string $paymentType='cash') {}
    public function transaction(callable $work): mixed { return $work(); }
    public function lockOrder(int $companyId,int $orderId): ?array {
        return ['id'=>$orderId,'company_id'=>$companyId,'store_id'=>55,'order_no'=>'T-100','final_amount'=>10000,'status'=>$this->orderStatus,'payment_type'=>$this->paymentType];
    }
    public function lockStoreForPaymentGate(int $companyId,int $storeId): bool { return true; }
    public function findByIdempotencyKey(int $companyId,string $key): ?array {
        foreach ($this->attempts as $a) if ($a['idempotency_key']===$key) return $a;
        return null;
    }
    public function findEnabledPayPingSettings(int $companyId): ?array {
        return $this->enabled ? ['secret_ref'=>'fake-ref','secret_version'=>'1'] : null;
    }
    public function sumSettlementsForOrder(int $companyId,int $orderId): int { return $this->collected; }
    public function sumActiveReservationsForOrder(int $companyId,int $orderId): int { return $this->reserved; }
    public function unallocatedReceiptsForStore(int $companyId,int $storeId): array { return ['count'=>0,'amount'=>0]; }
    public function createInFlightAttempt(array $intent): int {
        $this->createCalls++;
        $id=$this->createCalls;
        $this->attempts[]=['id'=>$id,'order_id'=>$intent['order_id'],'idempotency_key'=>$intent['idempotency_key'],
            'status'=>'created','create_state'=>'in_flight','reservation_state'=>'active','amount'=>$intent['amount']];
        return $id;
    }
    public function markCreateCreated(int $companyId,int $transactionId,string $paymentCode,string $redirectUrl,int $providerAmount): void {
        $this->outcomes[]='created';
        foreach ($this->attempts as &$a) if ($a['id']===$transactionId) {
            $a['status']='payment_pending'; $a['create_state']='created'; $a['redirect_url']=$redirectUrl;
        }
    }
    public function markCreateRejected(int $companyId,int $transactionId,string $reason,int $httpStatus): void {
        $this->outcomes[]='rejected';
        foreach ($this->attempts as &$a) if ($a['id']===$transactionId) {
            $a['status']='failed'; $a['create_state']='rejected'; $a['reservation_state']='released';
        }
    }
    public function markCreateUnknown(int $companyId,int $transactionId,string $reason,int $httpStatus): void {
        $this->outcomes[]='unknown';
        foreach ($this->attempts as &$a) if ($a['id']===$transactionId) {
            $a['status']='review_required'; $a['create_state']='unknown';
        }
    }
}
final class InitiationTestSecrets implements TenantPayPingSecretProvider {
    public function __construct(private bool $fail=false) {}
    public function resolveAccessToken(int $companyId,string $secretRef,?string $secretVersion): string {
        if ($this->fail) throw new RuntimeException('synthetic secret unavailable');
        return 'synthetic-token';
    }
}
final class InitiationTestTransport implements PayPingTransport {
    public int $calls=0;
    public function __construct(private string $mode='success', private int $expectedAmount=10000) {}
    public function send(string $method,string $path,string $token,?array $body=null): PayPingHttpResponse {
        $this->calls++;
        if ($method!=='POST' || $path!=='/v3/pay' || $token!=='synthetic-token') throw new RuntimeException('unexpected Create request');
        if ($this->mode==='throw') throw new RuntimeException('synthetic timeout');
        if ($this->mode==='reject') return new PayPingHttpResponse(401,['message'=>'rejected']);
        if ($this->mode==='mismatch') return new PayPingHttpResponse(200,['paymentCode'=>'pc-1','url'=>'https://pay.example/1','amount'=>$this->expectedAmount-1]);
        return new PayPingHttpResponse(200,['paymentCode'=>'pc-1','url'=>'https://pay.example/1','amount'=>$this->expectedAmount]);
    }
}
function check(bool $ok,string $message): void { if (!$ok) throw new RuntimeException('FAIL: '.$message); }

$draftRepo=new InitiationTestRepository(orderStatus: 'draft');
$draftTransport=new InitiationTestTransport();
$draftSvc=new PayPingPaymentInitiator($draftRepo,new PayPingClient($draftTransport),new InitiationTestSecrets(),'https://crm.example/api/payping/callback');
try {
    $draftSvc->start(7,100,12,'idem-key-draft1','09120000000','Test Buyer');
    throw new RuntimeException('expected draft order rejection');
} catch (Karasani\PayPing\Service\PaymentInitiationException $e) {
    check($e->reasonCode==='order_not_invoice_eligible','draft order rejection reason');
}
check($draftTransport->calls===0 && $draftRepo->createCalls===0,'draft order cannot create PayPing attempt');
echo "PASS: draft order cannot initiate PayPing\n";

$repo=new InitiationTestRepository();
$transport=new InitiationTestTransport();
$svc=new PayPingPaymentInitiator($repo,new PayPingClient($transport),new InitiationTestSecrets(),'https://crm.example/api/payping/callback');
$first=$svc->start(7,101,12,'idem-key-0001','09120000000','Test Buyer');
check($first['status']==='payment_pending' && $first['redirect_url']==='https://pay.example/1','successful Create');
check($transport->calls===1 && $repo->attempts[0]['amount']===10000,'one Create and correct amount');
$again=$svc->start(7,101,12,'idem-key-0001','09120000000','Test Buyer');
check(($again['idempotent']??false)===true && $again['redirect_url']===$first['redirect_url'],'idempotent replay');
check($transport->calls===1 && $repo->createCalls===1,'no second Create on replay');
echo "PASS: Create success and idempotent replay\n";

$repo2=new InitiationTestRepository(); $transport2=new InitiationTestTransport('throw');
$svc2=new PayPingPaymentInitiator($repo2,new PayPingClient($transport2),new InitiationTestSecrets(),'https://crm.example/api/payping/callback');
$unknown=$svc2->start(7,102,12,'idem-key-0002','09120000000','Test Buyer');
check($unknown['status']==='manual_review' && $repo2->outcomes===['unknown'],'ambiguous timeout retains reservation');
$replay=$svc2->start(7,102,12,'idem-key-0002','09120000000','Test Buyer');
check($replay['status']==='manual_review' && $transport2->calls===1,'ambiguous Create is not retried');
echo "PASS: ambiguous timeout is not retried\n";

$repo3=new InitiationTestRepository(); $transport3=new InitiationTestTransport();
$svc3=new PayPingPaymentInitiator($repo3,new PayPingClient($transport3),new InitiationTestSecrets(true),'https://crm.example/api/payping/callback');
$secretFail=$svc3->start(7,103,12,'idem-key-0003','09120000000','Test Buyer');
check($secretFail['status']==='failed' && $repo3->outcomes===['rejected'] && $transport3->calls===0,'secret failure prevents network call');
echo "PASS: secret failure prevents Create\n";

$repo4=new InitiationTestRepository(10000,0);
$transport4=new InitiationTestTransport();
$svc4=new PayPingPaymentInitiator($repo4,new PayPingClient($transport4),new InitiationTestSecrets(),'https://crm.example/api/payping/callback');
try { $svc4->start(7,104,12,'idem-key-0004','09120000000','Test Buyer'); throw new RuntimeException('expected no-balance rejection'); }
catch (Karasani\PayPing\Service\PaymentInitiationException $e) { check($e->reasonCode==='order_has_no_payable_balance','no-balance reason'); }
check($transport4->calls===0 && $repo4->createCalls===0,'no Create for fully paid order');
echo "PASS: fully collected order cannot Create\n";

$repo5=new InitiationTestRepository(); $transport5=new InitiationTestTransport('mismatch');
$svc5=new PayPingPaymentInitiator($repo5,new PayPingClient($transport5),new InitiationTestSecrets(),'https://crm.example/api/payping/callback');
$mismatch=$svc5->start(7,105,12,'idem-key-0005','09120000000','Test Buyer');
check($mismatch['status']==='manual_review' && $repo5->outcomes===['unknown'],'amount mismatch requires review');
check($transport5->calls===1,'mismatched Create called once');
echo "PASS: mismatched provider amount requires manual review\n";
$partialRepo=new InitiationTestRepository(paymentType: 'consignment');
$partialTransport=new InitiationTestTransport('success', 2500);
$partialSvc=new PayPingPaymentInitiator($partialRepo,new PayPingClient($partialTransport),new InitiationTestSecrets(),'https://crm.example/api/payping/callback');
$partial=$partialSvc->start(7,106,12,'idem-key-partial1','09120000000','Test Buyer',2500);
check($partial['status']==='payment_pending' && $partialRepo->attempts[0]['amount']===2500,'consignment requested amount is reserved and sent');
check($partialTransport->calls===1,'partial amount creates exactly one PayPing request');
$partialReplay=$partialSvc->start(7,106,12,'idem-key-partial1','09120000000','Test Buyer',2500);
check(($partialReplay['idempotent']??false)===true && $partialTransport->calls===1,'same partial amount is idempotent');
try { $partialSvc->start(7,106,12,'idem-key-partial1','09120000000','Test Buyer',2000); throw new RuntimeException('expected idempotency amount mismatch'); }
catch (Karasani\\PayPing\\Service\\PaymentInitiationException $e) { check($e->reasonCode==='idempotency_key_reused_with_different_amount','idempotency amount mismatch reason'); }
echo "PASS: consignment partial amount and amount-bound idempotency\\n";

$tooMuchRepo=new InitiationTestRepository(paymentType: 'consignment');
$tooMuchTransport=new InitiationTestTransport();
$tooMuchSvc=new PayPingPaymentInitiator($tooMuchRepo,new PayPingClient($tooMuchTransport),new InitiationTestSecrets(),'https://crm.example/api/payping/callback');
try { $tooMuchSvc->start(7,107,12,'idem-key-too-much','09120000000','Test Buyer',10001); throw new RuntimeException('expected amount-over-balance rejection'); }
catch (Karasani\\PayPing\\Service\\PaymentInitiationException $e) { check($e->reasonCode==='requested_amount_exceeds_order_balance','amount-over-balance reason'); }
check($tooMuchTransport->calls===0 && $tooMuchRepo->createCalls===0,'over-balance amount never reaches provider');
echo "PASS: partial amount cannot exceed invoice balance\\n";

$cashRepo=new InitiationTestRepository(paymentType: 'cash');
$cashTransport=new InitiationTestTransport();
$cashSvc=new PayPingPaymentInitiator($cashRepo,new PayPingClient($cashTransport),new InitiationTestSecrets(),'https://crm.example/api/payping/callback');
try { $cashSvc->start(7,108,12,'idem-key-cash-part','09120000000','Test Buyer',2500); throw new RuntimeException('expected non-consignment partial rejection'); }
catch (Karasani\\PayPing\\Service\\PaymentInitiationException $e) { check($e->reasonCode==='partial_amount_only_allowed_for_consignment','non-consignment partial rejection reason'); }
check($cashTransport->calls===0 && $cashRepo->createCalls===0,'non-consignment partial never reaches provider');
echo "PASS: partial amount is restricted to consignment\\n";

echo "VERIFY_PAYMENT_INITIATION_TESTS=PASS (9 scenarios)\\n";
