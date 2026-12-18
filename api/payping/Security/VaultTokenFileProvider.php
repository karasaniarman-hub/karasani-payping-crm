<?php
declare(strict_types=1);

namespace Karasani\\PayPing\\Security;

use RuntimeException;

/**
 * Reads the current short-lived token from a Vault Agent sink file.
 *
 * The sink path is supplied by the host runtime; the token is never configured
 * through source code or an environment variable. The file must be a regular,
 * readable, non-symlink file and must not be readable by "other" or writable
 * by group/other. A fresh read on every call allows Vault Agent token renewal.
 */
final class VaultTokenFileProvider implements VaultTokenProvider
{
    public function __construct(private readonly string $tokenFile)
    {
        if ($tokenFile === '' || $tokenFile[0] !== '/' || str_contains($tokenFile, "\0")) {
            throw new RuntimeException('Vault token sink configuration is invalid.');
        }
    }

    public function token(): string
    {
        clearstatcache(true, $this->tokenFile);
        if (is_link($this->tokenFile) || !is_file($this->tokenFile) || !is_readable($this->tokenFile)) {
            throw new RuntimeException('Vault workload identity is unavailable.');
        }

        $permissions = @fileperms($this->tokenFile);
        if (!is_int($permissions)
            || ($permissions & 0007) !== 0
            || ($permissions & 0022) !== 0) {
            throw new RuntimeException('Vault token sink permissions are unsafe.');
        }

        $size = @filesize($this->tokenFile);
        if (!is_int($size) || $size < 1 || $size > 4096) {
            throw new RuntimeException('Vault workload identity is unavailable.');
        }

        $contents = @file_get_contents($this->tokenFile);
        if (!is_string($contents) || strlen($contents) > 4096) {
            throw new RuntimeException('Vault workload identity is unavailable.');
        }

        $token = trim($contents, "\r\n");
        if ($token === '' || preg_match('/[\\s\\x00-\\x1F\\x7F]/', $token)) {
            throw new RuntimeException('Vault workload identity is unavailable.');
        }

        return $token;
    }
}
