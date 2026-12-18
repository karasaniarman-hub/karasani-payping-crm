<?php
declare(strict_types=1);

use Karasani\PayPing\Persistence\PdoTenantPayPingSecretRepository;
use Karasani\PayPing\Security\KmsKeyEncryptionService;
use Karasani\PayPing\Security\KmsRuntime;
use Karasani\PayPing\Security\WrappedDataKey;
use Karasani\PayPing\Security\TenantSecretCipher;
use Karasani\PayPing\Service\PdoTenantPayPingSecretProvider;
use Karasani\PayPing\Service\TenantPayPingCredentialManager;

require_once __DIR__.'/../../api/payping/Security/WrappedDataKey.php';
require_once __DIR__.'/../../api/payping/Security/KmsKeyEncryptionService.php';
require_once __DIR__.'/../../api/payping/Security/TenantSecretCipher.php';
require_once __DIR__.'/../../api/payping/Security/KmsRuntime.php';
require_once __DIR__.'/../../api/payping/Persistence/PdoTenantPayPingSecretRepository.php';
require_once __DIR__.'/../../api/payping/Service/TenantPayPingSecretProvider.php';
require_once __DIR__.'/../../api/payping/Service/PdoTenantPayPingSecretProvider.php';
require_once __DIR__.'/../../api/payping/Service/TenantPayPingCredentialManager.php';

final class FakeRow4Kms implements KmsKeyEncryptionService {
    private string $master;
    public function __construct() { $this->master=random_bytes(32); }
    public function wrapDataKey(string $plainDataKey,int $companyId,string $secretRef,string $version): WrappedDataKey {
        $nonce=random_bytes(12);$tag='';
        $aad=$companyId.'|'.$secretRef.'|'.$version;
        $cipher=openssl_encrypt($plainDataKey,'aes-256-gcm',$this->master,OPENSSL_RAW_DATA,$nonce,$tag,$aad,16);
        return new WrappedDataKey('fake-kms-ci-key-v1',$nonce.$tag.$cipher);
    }
    public function unwrapDataKey(WrappedDataKey $wrapped,int $companyId,string $secretRef,string $version): string {
        if($wrapped->keyId!=='fake-kms-ci-key-v1'||strlen($wrapped->ciphertext)<29) throw new RuntimeException('fake KMS key invalid');
        $nonce=substr($wrapped->ciphertext,0,12);$tag=substr($wrapped->ciphertext,12,16);$cipher=substr($wrapped->ciphertext,28);
        $plain=openssl_decrypt($cipher,'aes-256-gcm',$this->master,OPENSSL_RAW_DATA,$nonce,$tag,$companyId.'|'.$secretRef.'|'.$version);
        if(!is_string($plain)) throw new RuntimeException('fake KMS unwrap denied');
        return $plain;
    }
}
function row4_check(bool $ok,string $label): void {
    if(!$ok){fwrite(STDERR,"FAIL: {$label}\n");exit(1);}
    echo "PASS: {$label}\n";
}
$host=getenv('MYSQL_HOST')?:'127.0.0.1';$port=getenv('MYSQL_PORT')?:'3306';
$user=getenv('MYSQL_USER')?:'root';$pass=getenv('MYSQL_PASSWORD')?:'root';$dbName='payping_row4_secret_ci';
$admin=new PDO("mysql:host={$host};port={$port};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$admin->exec("DROP DATABASE IF EXISTS `{$dbName}`");$admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo=new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE companies(id INT PRIMARY KEY) ENGINE=InnoDB");
$pdo->exec("INSERT INTO companies VALUES(1),(2)");
$pdo->exec("CREATE TABLE tenant_payment_provider_settings(
 id INT AUTO_INCREMENT PRIMARY KEY,company_id INT NOT NULL,provider VARCHAR(24) NOT NULL DEFAULT 'payping',
 enabled TINYINT(1) NOT NULL DEFAULT 0,secret_ref VARCHAR(191) NULL,secret_version VARCHAR(64) NULL,
 credential_fingerprint VARCHAR(32) NULL,last_validated_at DATETIME NULL,created_by INT NULL,updated_by INT NULL,
 created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_tpps_company_provider(company_id,provider),FOREIGN KEY(company_id) REFERENCES companies(id)
) ENGINE=InnoDB");
$sql=file_get_contents(__DIR__.'/../../database/004-tenant-payping-secrets.sql');
foreach(array_filter(array_map('trim',preg_split('/;\s*(?:\r?\n|$)/',$sql))) as $statement) $pdo->exec($statement);
$kms=new FakeRow4Kms();$repo=new PdoTenantPayPingSecretRepository($pdo);
$manager=new TenantPayPingCredentialManager($repo,$kms);$provider=new PdoTenantPayPingSecretProvider($repo,$kms);
$tokenA='sandbox-token-company-A-'.bin2hex(random_bytes(8));
$stored=$manager->replace(1,11,$tokenA);
row4_check($stored['configured']===true && $stored['enabled']===false,'credential is stored disabled by default');
$status=$manager->status(1);
row4_check($status['configured']===true && $status['enabled']===false && !array_key_exists('secret',$status),'status exposes metadata only');
$ref=(string)$pdo->query("SELECT secret_ref FROM tenant_payment_provider_settings WHERE company_id=1")->fetchColumn();
$version=(string)$pdo->query("SELECT secret_version FROM tenant_payment_provider_settings WHERE company_id=1")->fetchColumn();
$resolved=$provider->resolveAccessToken(1,$ref,$version);
row4_check(hash_equals($tokenA,$resolved),'same tenant resolves its own secret');
$ciphertext=(string)$pdo->query("SELECT ciphertext FROM tenant_payping_secret_vault WHERE company_id=1")->fetchColumn();
row4_check(!str_contains($ciphertext,$tokenA),'database stores ciphertext, not plaintext token');
try{$provider->resolveAccessToken(2,$ref,$version);row4_check(false,'cross-tenant secret reference is denied');}
catch(Throwable $e){row4_check(true,'cross-tenant secret reference is denied');}
$tokenB='rotated-token-company-A-'.bin2hex(random_bytes(8));
$rotated=$manager->replace(1,11,$tokenB);
row4_check($rotated['secret_version']==='2' && $rotated['enabled']===false,'rotation creates a new version and disables provider pending validation');
$newRef=(string)$pdo->query("SELECT secret_ref FROM tenant_payment_provider_settings WHERE company_id=1")->fetchColumn();
$newVersion=(string)$pdo->query("SELECT secret_version FROM tenant_payment_provider_settings WHERE company_id=1")->fetchColumn();
row4_check(hash_equals($tokenB,$provider->resolveAccessToken(1,$newRef,$newVersion)),'rotated version resolves correctly');
row4_check((int)$pdo->query("SELECT COUNT(*) FROM tenant_payping_secret_vault WHERE company_id=1")->fetchColumn()===2,'previous version retained for controlled recovery');
$pdo->exec("UPDATE tenant_payping_secret_vault SET auth_tag=REPEAT(CHAR(0),16) WHERE secret_ref=".$pdo->quote($newRef));
try{$provider->resolveAccessToken(1,$newRef,$newVersion);row4_check(false,'tampered ciphertext authentication is rejected');}
catch(Throwable $e){row4_check(true,'tampered ciphertext authentication is rejected');}

if (!function_exists('pcntl_fork')) {
    throw new RuntimeException('pcntl is required for the concurrent version-allocation acceptance test.');
}
// Do not fork with live PDO sockets: child shutdown would send COM_QUIT on inherited sessions.
$manager = null; $provider = null; $repo = null; $pdo = null; $admin = null;
$barrier = sys_get_temp_dir() . '/payping-row4-' . bin2hex(random_bytes(6));
if (!mkdir($barrier, 0700)) throw new RuntimeException('Unable to create concurrency test barrier.');
$children = [];
for ($worker = 0; $worker < 2; $worker++) {
    $pid = pcntl_fork();
    if ($pid === -1) throw new RuntimeException('Unable to fork concurrency worker.');
    if ($pid === 0) {
        try {
            $childPdo = new PDO(
                "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
            file_put_contents($barrier . '/ready-' . $worker, '1', LOCK_EX);
            $deadline = microtime(true) + 10;
            while (!is_file($barrier . '/go') && microtime(true) < $deadline) usleep(10000);
            if (!is_file($barrier . '/go')) throw new RuntimeException('Concurrency barrier timed out.');
            $childManager = new TenantPayPingCredentialManager(
                new PdoTenantPayPingSecretRepository($childPdo),
                new FakeRow4Kms()
            );
            $result = $childManager->replace(1, 21 + $worker, 'concurrent-token-' . $worker . '-' . bin2hex(random_bytes(8)));
            file_put_contents($barrier . '/result-' . $worker, (string)$result['secret_version'], LOCK_EX);
            exit(0);
        } catch (Throwable $e) {
            file_put_contents($barrier . '/error-' . $worker, get_class($e) . ': ' . $e->getMessage(), LOCK_EX);
            exit(1);
        }
    }
    $children[] = $pid;
}
$readyDeadline = microtime(true) + 10;
while ((!is_file($barrier . '/ready-0') || !is_file($barrier . '/ready-1')) && microtime(true) < $readyDeadline) usleep(10000);
if (!is_file($barrier . '/ready-0') || !is_file($barrier . '/ready-1')) {
    file_put_contents($barrier . '/go', '1', LOCK_EX);
    throw new RuntimeException('Concurrent workers did not become ready.');
}
file_put_contents($barrier . '/go', '1', LOCK_EX);
$exitCodes = [];
foreach ($children as $pid) {
    pcntl_waitpid($pid, $status);
    $exitCodes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 255;
}
$versions = [];
for ($worker = 0; $worker < 2; $worker++) {
    $errorPath = $barrier . '/error-' . $worker;
    if (is_file($errorPath)) throw new RuntimeException('Concurrent worker failed: ' . file_get_contents($errorPath));
    $resultPath = $barrier . '/result-' . $worker;
    if (!is_file($resultPath)) throw new RuntimeException('Concurrent worker returned no version.');
    $versions[] = (int)file_get_contents($resultPath);
}
foreach (glob($barrier . '/*') ?: [] as $file) @unlink($file);
@rmdir($barrier);
sort($versions);
$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
row4_check($exitCodes === [0, 0] && $versions === [3, 4], 'two concurrent tenant rotations allocate distinct serialized versions');
row4_check(
    (int)$pdo->query("SELECT COUNT(*) FROM tenant_payping_secret_vault WHERE company_id=1")->fetchColumn() === 4,
    'both concurrent rotations commit exactly one vault row'
);

try { KmsRuntime::service(); row4_check(false,'production KMS fails closed when no host adapter is registered'); }
catch (RuntimeException $e) { row4_check(str_contains($e->getMessage(),'not provisioned'),'production KMS fails closed when no host adapter is registered'); }
$admin->exec("DROP DATABASE `{$dbName}`");
echo "VERIFY_TENANT_PAYPING_SECRETS_MYSQL=PASS\n";
