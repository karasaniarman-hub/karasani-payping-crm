<?php
declare(strict_types=1);

/**
 * Static security contract for the PayPing tenant-secret HTTP boundary.
 *
 * This deliberately does not claim to replace an authenticated HTTP/PDO test;
 * it guards the critical route invariants until the host CRM test harness is
 * available in this repository.
 */
$routePath = dirname(__DIR__, 2) . '/api/routes/payping.php';
$route = file_get_contents($routePath);
if (!is_string($route)) {
    throw new RuntimeException('Unable to read PayPing route.');
}

function route_contract(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$secretStart = strpos($route, "['secrets']");
$createStart = strpos($route, "=== 'create'");
$callbackStart = strpos($route, '// Public provider callback');
route_contract($secretStart !== false && $createStart !== false && $callbackStart !== false,
    'secret, create and callback route sections exist');

$secretBlock = substr($route, $secretStart, $createStart - $secretStart);
route_contract((bool)preg_match("/require_role\('manager'\)/", $secretBlock),
    'tenant secret settings require the CRM manager role');
route_contract(!str_contains($secretBlock, "'superadmin'") && !str_contains($secretBlock, "'supervisor'"),
    'platform superadmin and supervisors are not granted tenant secret settings');
route_contract((bool)preg_match("/\$companyId\s*=\s*\(int\)\(\$user\['cid'\]\s*\?\?\s*0\)/", $secretBlock),
route_contract((bool)preg_match('/\\$companyId\\s*=\\s*\\(int\\)\\(\\$user\\[\\'cid\\'\\]\\s*\\?\\?\\s*0\\)/', $secretBlock),
route_contract(!preg_match('/\$_(GET|POST|REQUEST).*company_id|\$body\[[\'"]company_id[\'"]\]/', $secretBlock),
    'secret settings never accept company_id from client input');
route_contract(str_contains($secretBlock, "getSettingsStatus(\$companyId)"),
    'GET settings returns repository metadata status only');
route_contract(str_contains($secretBlock, "error_log('PayPing tenant secret operation failed.')")
    && !str_contains($secretBlock, 'error_log($e->')
    && !str_contains($secretBlock, 'json_error($e->getMessage()'),
    'secret operation errors use static log and response messages');

$repositoryPath = dirname(__DIR__, 2) . '/api/payping/Persistence/PdoTenantPayPingSecretRepository.php';
$repository = file_get_contents($repositoryPath);
route_contract(is_string($repository) && str_contains($repository, "'configured' =>")
    && str_contains($repository, "'fingerprint_suffix' =>")
    && !str_contains($repository, "'access_token' =>")
    && !str_contains($repository, "'ciphertext' =>")
    && !str_contains($repository, "'wrapped_dek' =>"),
    'settings status response is metadata-only and excludes secret material');

route_contract(str_contains($secretBlock, '$companyId = (int)($user[\'cid\'] ?? 0);'),