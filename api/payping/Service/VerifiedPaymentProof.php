<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * A payment proof may only be constructed after the caller has validated
 * an authenticated PayPing Verify HTTP 200 response, or the documented
 * HTTP 409 / metaData.code=110 plus a matching persisted success callback.
 * It intentionally contains no cardholder data.
 */
final class VerifiedPaymentProof
{
    public readonly string $paidAtUtc;

    public function __construct(
        public readonly int $amount,
        public readonly int $gatewayAmount,
        public readonly string $clientRefId,
        public readonly string $paymentCode,
        public readonly int $paymentRefId,
        string $paidAtUtc,
        public readonly string $evidenceType
    ) {
        if ($amount <= 0 || $gatewayAmount < 0 || $paymentRefId <= 0) {
            throw new InvalidArgumentException('Verified payment proof contains invalid numeric values.');
        }
        if ($clientRefId === '' || $paymentCode === '') {
            throw new InvalidArgumentException('Verified payment proof identifiers are required.');
        }
        if (!in_array($evidenceType, ['verify_http_200', 'verify_409_callback_reconciled'], true)) {
            throw new InvalidArgumentException('Unsupported payment proof evidence type.');
        }
        try {
            $date = new DateTimeImmutable($paidAtUtc, new DateTimeZone('UTC'));
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Paid-at timestamp is invalid.', 0, $e);
        }
        $this->paidAtUtc = $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
