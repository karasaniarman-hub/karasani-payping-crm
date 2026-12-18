<?php
declare(strict_types=1);

/**
 * Static guard for the PayPing tenant-secret route.
 * Authenticated HTTP/PDO ACL tests remain a separate acceptance requirement.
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
route_contract(
    $secretStart !== false && $createStart !== false && $callbackStart !== false,
    'secret, create and callback route sections exist'
);

$secretEnd = strpos($route, "=== 'order'");
$secretBlock = substr($route, $secretStart, $secretEnd - $secretStart);
route_contract(
    str_contains($secretBlock, "require_role('manager')"),
    'tenant secret settings require the CRM manager role'
);
route_contract(
    !str_contains($secretBlock, "'superadmin'") && !str_contains($secretBlock, "'supervisor'"),
    'platform superadmin and supervisors are not granted tenant secret settings'
);
route_contract(
    str_contains($secretBlock, '$companyId = (int)($user[\'cid\'] ?? 0);'),
    'tenant scope is derived from the authenticated JWT company claim'
);
route_contract(
    !preg_match('/\$_(GET|POST|REQUEST).*company_id|\$body\[[\'"]company_id[\'"]\]/', $secretBlock),
    'secret settings never accept company_id from client input'
);
route_contract(
    str_contains($secretBlock, 'getSettingsStatus($companyId)'),
    'GET settings returns repository metadata status only'
);
route_contract(
    str_contains($secretBlock, "error_log('PayPing tenant secret operation failed.')")
        && !str_contains($secretBlock, 'error_log($e->')
        && !str_contains($secretBlock, 'json_error($e->getMessage()'),
    'secret operation errors use static log and response messages'
);

$repositoryPath = dirname(__DIR__, 2) . '/api/payping/Persistence/PdoTenantPayPingSecretRepository.php';
$repository = file_get_contents($repositoryPath);
route_contract(
    is_string($repository)
        && str_contains($repository, "'configured' =>")
        && str_contains($repository, "'fingerprint_suffix' =>")
        && !str_contains($repository, "'access_token' =>")
        && !str_contains($repository, "'ciphertext' =>")
        && !str_contains($repository, "'wrapped_dek' =>"),
    'settings status response is metadata-only and excludes secret material'
);


$statusStart = strpos($route, "=== 'order'");
$statusEnd = strpos($route, '// Authenticated CRM payment initiation.');
route_contract($statusStart !== false && $statusEnd !== false && $statusStart < $statusEnd,
    'read-only order payment status route exists');
$statusBlock = substr($route, $statusStart, $statusEnd - $statusStart);
route_contract(str_contains($statusBlock, "require_role('manager', 'supervisor', 'accountant', 'driver', 'visitor')"),
    'payment status route is limited to CRM operational roles');
route_contract(str_contains($statusBlock, 'dr.driver_id=?') && str_contains($statusBlock, "o.user_id=?"),
    'driver assignment and visitor order ownership are enforced');
route_contract(str_contains($statusBlock, 'WHERE o.company_id=? AND o.id=?')
    && !str_contains($statusBlock, "\$body['company_id']")
        && !str_contains($statusBlock, "\$_GET['company_id']"),
    'payment status is tenant-scoped and ignores client company identifiers');
route_contract(!str_contains($statusBlock, 'redirect_url') && !str_contains($statusBlock, 'secret_ref')
    && !str_contains($statusBlock, 'access_token'),
    'read-only status response does not query payment URLs or secret material');

echo "VERIFY_TENANT_SECRET_ROUTE_CONTRACT=PASS (12 assertions)\\n";
