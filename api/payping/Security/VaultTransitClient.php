<?php
declare(strict_types=1);

namespace Karasani\\PayPing\\Security;

use RuntimeException;

/**
 * Minimal, fail-closed Vault Transit HTTP client.
 * TLS verification is mandatory; redirects and response bodies are bounded.
 */
final class VaultTransitClient
{
    public function __construct(
        private readonly string $address,
        private readonly string $caFile,
        private readonly VaultTokenProvider $tokens,
        private readonly int $timeoutSeconds = 5
    ) {
        $parts = parse_url($address);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || !is_file($caFile) || !is_readable($caFile)
            || $timeoutSeconds < 1 || $timeoutSeconds > 15) {
            throw new RuntimeException('Vault Transit client configuration is invalid.');
        }
    }

    public function encrypt(string $keyName, string $plaintext): string
    {
        $data = $this->request($keyName, 'encrypt', ['plaintext' => base64_encode($plaintext)]);
        $ciphertext = $data['ciphertext'] ?? null;
        if (!is_string($ciphertext) || !preg_match('/^vault:v[1-9][0-9]*:.+$/', $ciphertext)) {
            throw new RuntimeException('Vault Transit encrypt response is invalid.');
        }
        return $ciphertext;
    }

    public function decrypt(string $keyName, string $ciphertext): string
    {
        if (!preg_match('/^vault:v[1-9][0-9]*:.+$/', $ciphertext)) {
            throw new RuntimeException('Vault Transit ciphertext is invalid.');
        }
        $data = $this->request($keyName, 'decrypt', ['ciphertext' => $ciphertext]);
        $encoded = $data['plaintext'] ?? null;
        if (!is_string($encoded)) {
            throw new RuntimeException('Vault Transit decrypt response is invalid.');
        }
        $plaintext = base64_decode($encoded, true);
        if (!is_string($plaintext) || $plaintext === '') {
            throw new RuntimeException('Vault Transit plaintext is invalid.');
        }
        return $plaintext;
    }

    private function request(string $keyName, string $operation, array $payload): array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/', $keyName)) {
            throw new RuntimeException('Vault Transit key name is invalid.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Vault Transit transport is unavailable.');
        }
        $token = $this->tokens->token();
        if ($token === '' || strlen($token) > 4096 || preg_match('/[\\r\\n\\x00]/', $token)) {
            throw new RuntimeException('Vault workload identity is unavailable.');
        }
        $url = rtrim($this->address, '/') . '/v1/transit/' . $operation . '/' . rawurlencode($keyName);
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $response = '';
        $overflow = false;
        $ch = curl_init($url);
        if ($ch === false) throw new RuntimeException('Vault Transit transport is unavailable.');
        try {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Vault-Token: ' . $token],
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_CONNECTTIMEOUT => min(3, $this->timeoutSeconds),
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CAINFO => $this->caFile,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$overflow): int {
                    if (strlen($response) + strlen($chunk) > 65536) {
                        $overflow = true;
                        return 0;
                    }
                    $response .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($ok === false || $overflow || $status < 200 || $status >= 300) {
                throw new RuntimeException('Vault Transit request failed.');
            }
        } finally {
            curl_close($ch);
            if (function_exists('sodium_memzero')) sodium_memzero($token);
        }
        try {
            $decoded = json_decode($response, true, 16, JSON_THROW_ON_ERROR);
        } catch (\\JsonException) {
            throw new RuntimeException('Vault Transit response is invalid.');
        }
        if (!is_array($decoded) || !is_array($decoded['data'] ?? null)) {
            throw new RuntimeException('Vault Transit response is invalid.');
        }
        return $decoded['data'];
    }
}
