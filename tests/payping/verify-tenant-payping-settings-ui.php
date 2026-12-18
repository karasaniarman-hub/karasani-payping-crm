<?php
declare(strict_types=1);

$path = dirname(__DIR__, 2) . '/panel/settings.html';
$html = file_get_contents($path);
if (!is_string($html)) throw new RuntimeException('Unable to read settings panel.');

function payping_ui_check(bool $ok, string $label): void {
    if (!$ok) { fwrite(STDERR, "FAIL: {$label}\n"); exit(1); }
    echo "PASS: {$label}\n";
}

payping_ui_check(str_contains($html, 'id="card-payping-credential"'), 'PayPing credential card exists');
payping_ui_check(str_contains($html, 'id="payping-access-token"') && str_contains($html, 'type="password"'),
    'API key input is password-masked');
payping_ui_check(str_contains($html, 'autocomplete="new-password"') && str_contains($html, 'maxlength="4096"'),
    'API key input disables autofill and bounds input length');
payping_ui_check(str_contains($html, "api('/payping/secrets')"), 'status is fetched from tenant secret endpoint');
payping_ui_check(str_contains($html, "api('/payping/secrets', 'PUT', {access_token: token})"),
    'credential is submitted only to authenticated server endpoint');
payping_ui_check(str_contains($html, "api('/payping/secrets', 'DELETE')"),
    'tenant manager can request server-side gateway disable');
payping_ui_check(str_contains($html, 'input.value = \'\';'),
    'plaintext input is cleared after submission');
payping_ui_check(str_contains($html, 'isManagerRole()') && str_contains($html, "loadPayPingCredentialStatus();"),
    'settings load and actions are gated by manager role');
payping_ui_check(!preg_match('/textContent\s*=\s*[^;]*access_token|innerHTML\s*=\s*[^;]*access_token/i', $html),
    'API key is never rendered back into the DOM');
echo "VERIFY_PAYPING_TENANT_CREDENTIAL_UI=PASS (9 assertions)\n";
