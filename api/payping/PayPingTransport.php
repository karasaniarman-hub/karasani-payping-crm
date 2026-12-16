<?php
declare(strict_types=1);

namespace Karasani\PayPing;

final class PayPingHttpResponse
{
    /** @param array<string,mixed>|null $json */
    public function __construct(
        public readonly int $httpStatus,
        public readonly ?array $json,
        public readonly ?string $transportError = null
    ) {}
}

interface PayPingTransport
{
    /** @param array<string,mixed>|null $jsonBody */
    public function send(string $method, string $path, string $bearerToken, ?array $jsonBody = null): PayPingHttpResponse;
}

/** Production HTTP transport. Never logs token, request body, or response body. */
final class CurlPayPingTransport implements PayPingTransport
{
    private string $baseUrl;

    public function __construct(string $baseUrl = 'https://api.payping.ir')
    {
        $parts = parse_url($baseUrl);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new \InvalidArgumentException('PayPing base URL must use HTTPS.');
        }
        if (strtolower($parts['host']) !== 'api.payping.ir') {
            throw new \InvalidArgumentException('Unexpected PayPing API host.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function send(string $method, string $path, string $bearerToken, ?array $jsonBody = null): PayPingHttpResponse
    {
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new \InvalidArgumentException('Unsupported HTTP method.');
        }
        if (!preg_match('#^/v3/[A-Za-z0-9_/{}/.-]+$#', $path)) {
            throw new \InvalidArgumentException('Invalid PayPing API path.');
        }
        if (trim($bearerToken) === '' || preg_match('/[\r\n]/', $bearerToken)) {
            throw new \InvalidArgumentException('Missing or invalid PayPing access token.');
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP cURL extension is required.');
        }

        $ch = curl_init($this->baseUrl . $path);
        if ($ch === false) {
            throw new \RuntimeException('Could not initialize cURL.');
        }

        $headers = [
            'Authorization: Bearer ' . $bearerToken,
            'Accept: application/json',
        ];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'POST') {
            $encoded = json_encode($jsonBody ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $options[CURLOPT_POSTFIELDS] = $encoded;
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }

        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            // Return transport state only; the caller must treat Create timeout as ambiguous.
            return new PayPingHttpResponse(0, null, $error !== '' ? 'transport_error' : 'transport_failure');
        }

        $decoded = json_decode((string)$body, true);
        return new PayPingHttpResponse($status, is_array($decoded) ? $decoded : null);
    }
}
