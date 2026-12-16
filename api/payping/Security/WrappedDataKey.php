<?php
declare(strict_types=1);

namespace Karasani\PayPing\Security;

final class WrappedDataKey
{
    public function __construct(
        public readonly string $keyId,
        public readonly string $ciphertext
    ) {
        if ($keyId === '' || strlen($keyId) > 191 || $ciphertext === '') {
            throw new \InvalidArgumentException('Invalid KMS wrapped key metadata.');
        }
    }
}
