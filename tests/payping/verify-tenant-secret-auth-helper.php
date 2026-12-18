<?php
declare(strict_types=1);

/**
 * Exercises the production auth helpers with signed JWTs.
 * A null cid intentionally avoids subscription DB checks; this test targets role ACL matching.
 */
if (!defined('JWT_SECRET')) define('JWT_SECRET', 'row4-auth-test-secret-not-for-production');
if (!defined('JWT_EXPIRE')) define('JWT_EXPIRE', 3600);
$GLOBALS['row4_test_headers'] = [];
if (!function_exists('getallheaders')) {
    function getallheaders(): array { return $GLOBALS['row4_test_headers']; }
}
require_once __DIR__ . '/../../api/helpers.php';

if (($argv[1] ?? '') === '--role') {
    $role = (string)($argv[2] ?? '');
    $GLOBALS['row4_test_headers'] = [
        'Authorization' => 'Bearer ' . generate_token(17, $role, null),
    ];
    require_role('manager');
    echo json_encode(['success' => true, 'role' => $role]);
    exit(0);
}

function auth_check(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$label}\n"); exit(1); }
    echo "PASS: {$label}\n";
}

$roles = ['manager' => true, 'superadmin' => false, 'supervisor' => false,
          'accountant' => false, 'visitor' => false, 'driver' => false];
foreach ($roles as $role => $allowed) {
    $cmd = [PHP_BINARY, __FILE__, '--role', $role];
    $pipes = [];
    $proc = proc_open($cmd, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Unable to start auth helper subprocess.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    $payload = json_decode($stdout, true);
    $actual = is_array($payload) && (($payload['success'] ?? false) === true);
    auth_check($actual === $allowed, "production require_role ACL for {$role}");
}
echo "VERIFY_TENANT_SECRET_AUTH_HELPER=PASS (6 roles)\n";
