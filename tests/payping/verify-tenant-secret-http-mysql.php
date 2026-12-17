<?php
declare(strict_types=1);

/** Real HTTP/JWT integration through api/index.php using a disposable CI schema. */
$root = dirname(__DIR__, 2);
$envPath = $root . '/.env';
if (file_exists($envPath)) { fwrite(STDERR, "Refusing to overwrite an existing .env file.\n"); exit(2); }
$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = getenv('MYSQL_PORT') ?: '3306';
$user = getenv('MYSQL_USER') ?: 'root';
$pass = getenv('MYSQL_PASSWORD') ?: 'root';
// Unique disposable schema: never DROP a predictable pre-existing developer/CI database.
$dbName = 'payping_row4_http_ci_' . bin2hex(random_bytes(6));
$jwtSecret = bin2hex(random_bytes(32));
$server = null; $envCreated = false; $admin = null; $failed = false; $serverLog = sys_get_temp_dir() . '/payping-row4-http-' . bin2hex(random_bytes(6)) . '.log';

function http_check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException("FAIL: {$label}"); }
    echo "PASS: {$label}\n";
}
function make_test_jwt(string $secret, string $role, int $cid, int $uid): string {
    $b64 = static fn(string $v): string => base64_encode($v);
    $header = $b64(json_encode(['alg'=>'HS256','typ'=>'JWT'], JSON_THROW_ON_ERROR));
    $payload = $b64(json_encode(['uid'=>$uid,'role'=>$role,'cid'=>$cid,'jti'=>bin2hex(random_bytes(8)),
        'iat'=>time(),'exp'=>time()+300], JSON_THROW_ON_ERROR));
    return $header.'.'.$payload.'.'.$b64(hash_hmac('sha256',$header.'.'.$payload,$secret,true));
}
function request_api(string $url, string $method, ?string $token = null, ?string $body = null): array {
    $headers = ["Accept: application/json"];
    if ($token !== null) $headers[] = "Authorization: Bearer ".$token;
    if ($body !== null) $headers[] = "Content-Type: application/json";
    $options = ['method'=>$method,'header'=>implode("\r\n",$headers),'ignore_errors'=>true,'timeout'=>5];
    if ($body !== null) $options['content'] = $body;
    $ctx = stream_context_create(['http'=>$options]);
    $body = file_get_contents($url,false,$ctx); $status = 0;
    foreach (($http_response_header ?? []) as $h) if (preg_match('/^HTTP\/\S+\s+(\d+)/',$h,$m)) $status=(int)$m[1];
    $json = json_decode((string)$body,true);
    return [$status,is_array($json)?$json:[],(string)$body];
}

try {
    $admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $admin->exec("DROP DATABASE IF EXISTS {$dbName}");
    $admin->exec("CREATE DATABASE {$dbName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",$user,$pass,[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $pdo->exec("CREATE TABLE companies(id INT PRIMARY KEY,status VARCHAR(32) NOT NULL,created_at DATETIME NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE licenses(id INT AUTO_INCREMENT PRIMARY KEY,company_id INT NOT NULL,status VARCHAR(32) NOT NULL,
        starts_at DATETIME NOT NULL,expires_at DATETIME NOT NULL,KEY idx_license_company_status(company_id,status)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE system_settings(skey VARCHAR(190) PRIMARY KEY,svalue TEXT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE tenant_payment_provider_settings(id INT AUTO_INCREMENT PRIMARY KEY,company_id INT NOT NULL,
        provider VARCHAR(24) NOT NULL,enabled TINYINT(1) NOT NULL DEFAULT 0,secret_ref VARCHAR(64) NULL,
        secret_version VARCHAR(16) NULL,credential_fingerprint VARCHAR(32) NULL,last_validated_at DATETIME NULL,
        created_by INT NULL,updated_by INT NULL,created_at DATETIME NULL,updated_at DATETIME NULL,
        UNIQUE KEY uq_company_provider(company_id,provider)) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO companies(id,status,created_at) VALUES(1,'active',UTC_TIMESTAMP()),(2,'active',UTC_TIMESTAMP())");
    $pdo->exec("INSERT INTO licenses(company_id,status,starts_at,expires_at) VALUES
        (1,'active',UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY)),
        (2,'active',UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY))");
    $pdo->exec("INSERT INTO tenant_payment_provider_settings
        (company_id,provider,enabled,secret_ref,secret_version,credential_fingerprint,updated_at) VALUES
        (1,'payping',1,'tenant-one-ref','4','11111111111111111111111111111111',UTC_TIMESTAMP()),
        (2,'payping',1,'tenant-two-ref','9','22222222222222222222222222222222',UTC_TIMESTAMP())");

    $env = "DB_HOST={$host}\nDB_NAME={$dbName}\nDB_USER={$user}\nDB_PASS={$pass}\nJWT_SECRET={$jwtSecret}\nAPP_ENV=test\n";
    if (file_put_contents($envPath,$env,LOCK_EX)===false) throw new RuntimeException('Cannot create disposable test .env');
    $envCreated = true;

    $socket = stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);
    if (!$socket) throw new RuntimeException("Cannot allocate HTTP port: {$errstr}");
    $address = stream_socket_get_name($socket,false); fclose($socket);
    $httpPort = (int)substr(strrchr($address,':'),1);
    $baseUrl = "http://127.0.0.1:{$httpPort}/api/payping/secrets";
    $server = proc_open([PHP_BINARY,'-S',"127.0.0.1:{$httpPort}",'api/index.php'],
        [0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file',$serverLog,'a']],$pipes,$root);
    if (!is_resource($server)) throw new RuntimeException('Cannot start PHP HTTP server');
    $ready = false;
    for($i=0;$i<50;$i++){if(@file_get_contents("http://127.0.0.1:{$httpPort}/api/ping")!==false){$ready=true;break;}usleep(100000);}
    if(!$ready) throw new RuntimeException('PHP HTTP server did not become ready');

    [$noAuth] = request_api($baseUrl,'GET');
    http_check($noAuth===401,'HTTP endpoint rejects requests without bearer token');
    [$badJwt] = request_api($baseUrl,'GET','not.a.valid-token');
    http_check($badJwt===401,'HTTP endpoint rejects invalid JWT signature');
    $managerJwt=make_test_jwt($jwtSecret,'manager',1,7);
    [$managerStatus,$managerJson]=request_api($baseUrl.'?company_id=2','GET',$managerJwt);
    http_check($managerStatus===200 && ($managerJson['success']??false)===true,'real HTTP endpoint accepts signed manager JWT');
    $serialized=json_encode($managerJson,JSON_UNESCAPED_UNICODE);
    http_check(($managerJson['fingerprint_suffix']??'')==='111111'
        && !preg_match('/access_token|ciphertext|wrapped_dek|auth_tag|secret_ref|11111111111111111111111111111111/',$serialized),
        'JWT tenant scope overrides client company_id and response exposes metadata only');
    $supervisorJwt=make_test_jwt($jwtSecret,'supervisor',1,8);
    [$supervisorStatus]=request_api($baseUrl,'GET',$supervisorJwt);
    http_check($supervisorStatus===403,'real HTTP endpoint denies signed non-manager JWT');
    $probeSecret = 'never-log-this-payping-token-' . bin2hex(random_bytes(8));
    [$putStatus,$putJson,$putBody]=request_api($baseUrl,'PUT',$managerJwt,json_encode(['access_token'=>$probeSecret],JSON_THROW_ON_ERROR));
    http_check($putStatus===503 && ($putJson['success']??true)===false,
        'credential replacement fails closed with generic HTTP 503 when KMS is not provisioned');
    http_check(!str_contains($putBody,$probeSecret), 'HTTP error response does not echo the submitted credential');
    $errorLog = is_file($serverLog) ? (string)file_get_contents($serverLog) : '';
    http_check(!str_contains($errorLog,$probeSecret), 'server error log does not contain the submitted credential');
    [$deleteStatus,$deleteJson]=request_api($baseUrl,'DELETE',$managerJwt);
    http_check($deleteStatus===200 && ($deleteJson['success']??false)===true,'real HTTP endpoint permits tenant manager DELETE');
    $state=$pdo->query("SELECT company_id,enabled FROM tenant_payment_provider_settings ORDER BY company_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    http_check((int)$state[1]===0 && (int)$state[2]===1,'HTTP DELETE mutates only JWT tenant');
    echo "VERIFY_TENANT_SECRET_HTTP_MYSQL=PASS (10 assertions)\n";
} catch(Throwable $e) {
    $failed = true;
    fwrite(STDERR,"HTTP integration test error: ".$e->getMessage()."\n");
} finally {
    if(is_resource($server)){proc_terminate($server);proc_close($server);}
    if($envCreated && is_file($envPath)) @unlink($envPath);
    if(is_file($serverLog)) @unlink($serverLog);
    if($admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS {$dbName}");}catch(Throwable $ignored){}}
}
if ($failed) exit(1);
