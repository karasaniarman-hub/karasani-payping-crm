<?php
declare(strict_types=1);

/**
 * Executes the real tenant-secret route against an isolated MySQL schema.
 * JWT signature/role matching is covered separately by verify-tenant-secret-auth-helper.php;
 * this test supplies the already-verified claims at the route boundary.
 */
if (($argv[1] ?? '') === 'route') {
    $host=getenv('MYSQL_HOST')?:'127.0.0.1';$port=getenv('MYSQL_PORT')?:'3306';
    $user=getenv('MYSQL_USER')?:'root';$pass=getenv('MYSQL_PASSWORD')?:'root';
    $dbName='payping_row4_route_ci';
    $pdo=new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",$user,$pass,[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC
    ]);
    $testRole=(string)($argv[2]??'manager');
    $testCid=(int)($argv[3]??1);
    $method=(string)($argv[4]??'GET');
    $id='secrets';
    $parts=['secrets','settings'];
    $_GET['company_id']='2'; // hostile client-supplied tenant selector must be ignored.
    $_SERVER['REQUEST_METHOD']=$method;
    function db(): PDO { global $pdo; return $pdo; }
    function require_role(...$roles): array {
        global $testRole,$testCid;
        if(!in_array($testRole,$roles,true)) json_error('forbidden',403);
        return ['role'=>$testRole,'cid'=>$testCid,'uid'=>7];
    }
    function get_body(): array { return ['company_id'=>2,'access_token'=>'must-not-be-read-on-GET']; }
    function json_success($data=[],string $message=''): void {
        echo json_encode(['success'=>true,'data'=>$data,'message'=>$message],JSON_UNESCAPED_UNICODE);
        exit(0);
    }
    function json_error(string $message,int $status=400): void {
        echo json_encode(['success'=>false,'error'=>$message,'status'=>$status],JSON_UNESCAPED_UNICODE);
        exit(0);
    }
    include __DIR__.'/../../api/routes/payping.php';
    exit(0);
}

function route_mysql_check(bool $ok,string $label): void {
    if(!$ok){fwrite(STDERR,"FAIL: {$label}\n");exit(1);}
    echo "PASS: {$label}\n";
}
$host=getenv('MYSQL_HOST')?:'127.0.0.1';$port=getenv('MYSQL_PORT')?:'3306';
$user=getenv('MYSQL_USER')?:'root';$pass=getenv('MYSQL_PASSWORD')?:'root';
$dbName='payping_row4_route_ci';
$admin=new PDO("mysql:host={$host};port={$port};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");
$admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($admin, $dbName): void {
    try { $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`"); } catch (Throwable $ignored) {}
});
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE tenant_payment_provider_settings(
 id INT AUTO_INCREMENT PRIMARY KEY,company_id INT NOT NULL,provider VARCHAR(24) NOT NULL,
 enabled TINYINT(1) NOT NULL,secret_ref VARCHAR(64) NULL,secret_version VARCHAR(16) NULL,
 credential_fingerprint VARCHAR(32) NULL,last_validated_at DATETIME NULL,
 created_by INT NULL,updated_by INT NULL,created_at DATETIME NULL,updated_at DATETIME NULL,
 UNIQUE KEY uq_company_provider(company_id,provider)
) ENGINE=InnoDB");
$pdo->exec("INSERT INTO tenant_payment_provider_settings
 (company_id,provider,enabled,secret_ref,secret_version,credential_fingerprint,last_validated_at,updated_at)
 VALUES
 (1,'payping',1,'tenant-one-ref','4','11111111111111111111111111111111',NULL,'2026-12-17 10:00:00'),
 (2,'payping',1,'tenant-two-ref','9','22222222222222222222222222222222',NULL,'2026-12-17 10:00:00')");

function call_secret_route(string $role,int $cid,string $method='GET'): array {
    $cmd=[PHP_BINARY,__FILE__,'route',$role,(string)$cid,$method];
    $pipes=[];
    $proc=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc)) throw new RuntimeException('Unable to start secret route subprocess.');
    fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
    $payload=json_decode((string)$stdout,true);
    if(!is_array($payload)) throw new RuntimeException('Secret route returned invalid JSON; exit='.$exit.' stderr='.$stderr.' stdout='.$stdout);
    return $payload;
}

$get=call_secret_route('manager',1,'GET');
route_mysql_check(($get['success']??false)===true && ($get['data']['configured']??false)===true,
    'real GET settings route returns configured metadata for authenticated tenant');
route_mysql_check(($get['data']['fingerprint_suffix']??'')==='111111',
    'client-supplied company_id cannot switch GET settings from tenant 1 to tenant 2');
$serialized=json_encode($get,JSON_UNESCAPED_UNICODE);
route_mysql_check(!preg_match('/access_token|ciphertext|wrapped_dek|auth_tag|secret_ref|11111111111111111111111111111111/',$serialized),
    'GET settings response excludes credential and vault material');
$denied=call_secret_route('supervisor',1,'GET');
route_mysql_check(($denied['success']??true)===false && (int)($denied['status']??0)===403,
    'real secret route denies a non-manager role at the route boundary');
$deleted=call_secret_route('manager',1,'DELETE');
route_mysql_check(($deleted['success']??false)===true,
    'real DELETE route accepts the authenticated tenant manager');
$state=$pdo->query("SELECT company_id,enabled FROM tenant_payment_provider_settings ORDER BY company_id")->fetchAll(PDO::FETCH_KEY_PAIR);
route_mysql_check((int)$state[1]===0 && (int)$state[2]===1,
    'DELETE disables only the JWT tenant and leaves another tenant unchanged');
$admin->exec("DROP DATABASE `{$dbName}`");
echo "VERIFY_TENANT_SECRET_ROUTE_MYSQL=PASS (6 assertions)\n";
