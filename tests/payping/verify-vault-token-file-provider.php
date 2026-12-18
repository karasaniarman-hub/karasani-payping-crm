<?php
declare(strict_types=1);

use Karasani\PayPing\Security\VaultTokenFileProvider;

require dirname(__DIR__, 2) . '/api/payping/Security/VaultTokenProvider.php';
require dirname(__DIR__, 2) . '/api/payping/Security/VaultTokenFileProvider.php';

function vault_token_file_check(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$label}\n"); exit(1); }
    echo "PASS: {$label}\n";
}

function vault_token_file_rejects(callable $work): bool {
    try { $work(); } catch (RuntimeException) { return true; }
    return false;
}

$dir = sys_get_temp_dir() . '/vault-token-provider-' . bin2hex(random_bytes(6));
if (!mkdir($dir, 0700)) throw new RuntimeException('Unable to create token provider fixture.');
$tokenPath = $dir . '/token';
$linkPath = $dir . '/token-link';
try {
    vault_token_file_check(vault_token_file_rejects(
        fn() => new VaultTokenFileProvider('relative/token')
    ), 'relative token sink path is rejected');

    vault_token_file_check(vault_token_file_rejects(
        fn() => (new VaultTokenFileProvider($tokenPath))->token()
    ), 'missing token sink is rejected');

    file_put_contents($tokenPath, "hvs.test-short-lived-token\n");
    chmod($tokenPath, 0600);
    $provider = new VaultTokenFileProvider($tokenPath);
    vault_token_file_check(
        $provider->token() === 'hvs.test-short-lived-token',
        'valid token is read from a restricted sink file'
    );

    file_put_contents($tokenPath, "hvs.renewed-token\n");
    vault_token_file_check(
        $provider->token() === 'hvs.renewed-token',
        'token is reread on each call to observe Agent renewal'
    );

    chmod($tokenPath, 0640);
    vault_token_file_check(vault_token_file_rejects(
        fn() => $provider->token()
    ), 'group-readable token sink is rejected');

    chmod($tokenPath, 0644);
    vault_token_file_check(vault_token_file_rejects(
        fn() => $provider->token()
    ), 'world-readable token sink is rejected');
    chmod($tokenPath, 0600);

    file_put_contents($tokenPath, "  ");
    vault_token_file_check(vault_token_file_rejects(
        fn() => $provider->token()
    ), 'empty or whitespace token is rejected');

    file_put_contents($tokenPath, str_repeat('x', 4097));
    vault_token_file_check(vault_token_file_rejects(
        fn() => $provider->token()
    ), 'oversized token sink is rejected');

    file_put_contents($tokenPath, "hvs.test-token");
    if (!symlink($tokenPath, $linkPath)) {
        throw new RuntimeException('Unable to create symlink fixture.');
    }
    vault_token_file_check(vault_token_file_rejects(
        fn() => (new VaultTokenFileProvider($linkPath))->token()
    ), 'symlink token sink is rejected');

    echo "VERIFY_VAULT_TOKEN_FILE_PROVIDER=PASS (9 assertions)\n";
} finally {
    @unlink($linkPath);
    @unlink($tokenPath);
    @rmdir($dir);
}
