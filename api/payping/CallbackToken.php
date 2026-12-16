<?php
declare(strict_types=1);

namespace Karasani\PayPing;

final class CallbackToken
{
    /** @return array{token:string,hash:string} raw token is returned only once for ReturnUrl construction */
    public static function issue(): array
    {
        $token = bin2hex(random_bytes(32));
        return [
            'token' => $token,
            'hash' => hash('sha256', $token, true),
        ];
    }

    /** Returns the binary SHA-256 hash to compare with callback_token_hash. */
    public static function hashPresented(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            throw new \InvalidArgumentException('Malformed callback token.');
        }
        return hash('sha256', strtolower($token), true);
    }
}
