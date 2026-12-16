<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use Karasani\PayPing\PayPingHttpResponse;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Builds a proof only from the documented Verify outcomes and a persisted callback tuple. */
final class PayPingVerifyProofFactory
{
    /**
     * HTTP 200 Verify body (the provided PDF names the payment code field `code`).
     * @param array<string,mixed> $transaction Persisted transaction row.
     */
    public function fromHttp200(PayPingHttpResponse $response, array $transaction): VerifiedPaymentProof
    {
        if ($response->httpStatus !== 200 || !is_array($response->json)) {
            throw new InvalidArgumentException('A JSON HTTP 200 Verify response is required.');
        }
        $data = $response->json;
        $expectedAmount = (int)($transaction['amount'] ?? 0);
        $expectedClientRef = (string)($transaction['client_ref_id'] ?? '');
        $expectedCode = (string)($transaction['payment_code'] ?? '');
        $expectedRefId = (int)($transaction['payment_ref_id'] ?? 0);

        $mismatches = [];
        $actualAmount = self::strictUnsignedInteger($data['amount'] ?? null);
        $actualPaymentRefId = self::strictUnsignedInteger($data['paymentRefId'] ?? null, false);
        $actualGatewayAmount = self::strictUnsignedInteger($data['gatewayAmount'] ?? null);
        if ($actualAmount === null || $actualAmount !== $expectedAmount) $mismatches[] = 'amount';
        if (!isset($data['clientRefId']) || !is_string($data['clientRefId']) || !hash_equals($expectedClientRef, $data['clientRefId'])) $mismatches[] = 'clientRefId';
        if ($actualPaymentRefId === null || $actualPaymentRefId !== $expectedRefId) $mismatches[] = 'paymentRefId';
        if (!isset($data['code']) || !is_string($data['code']) || !hash_equals($expectedCode, $data['code'])) $mismatches[] = 'code';
        if ($actualGatewayAmount === null) $mismatches[] = 'gatewayAmount';
        if ($mismatches) throw new InvalidArgumentException('Verify response does not match local transaction: ' . implode(',', $mismatches));
        if (!isset($data['payedDate']) || !is_string($data['payedDate']) || trim($data['payedDate']) === '') {
            throw new InvalidArgumentException('Verify response is missing payedDate.');
        }

        return new VerifiedPaymentProof(
            $expectedAmount,
            $actualGatewayAmount,
            $expectedClientRef,
            $expectedCode,
            $expectedRefId,
            $data['payedDate'],
            'verify_http_200'
        );
    }

    /**
     * HTTP 409 / code 110: the provider says it was already verified.
     * Because the error response is not a successful Verify body, this path
     * requires the exact persisted success-callback tuple and uses the callback
     * receive timestamp as the settlement date evidence (not as bank pay time).
     * @param array<string,mixed> $errorBody
     * @param array<string,mixed> $persistedCallback
     * @param array<string,mixed> $transaction
     */
    public function fromAlreadyVerified409(array $errorBody, array $persistedCallback,
                                            array $transaction, string $callbackReceivedAtUtc): VerifiedPaymentProof
    {
        if (self::strictUnsignedInteger($errorBody['metaData']['code'] ?? null, false) !== 110) {
            throw new InvalidArgumentException('HTTP 409 is not the documented already-verified response.');
        }
        $expected = [
            'amount' => (int)($transaction['amount'] ?? 0),
            'clientRefId' => (string)($transaction['client_ref_id'] ?? ''),
            'paymentCode' => (string)($transaction['payment_code'] ?? ''),
            'paymentRefId' => (int)($transaction['payment_ref_id'] ?? 0),
        ];
        $callbackStatus = self::strictUnsignedInteger($persistedCallback['status'] ?? null, false);
        $callbackAmount = self::strictUnsignedInteger($persistedCallback['amount'] ?? null);
        $callbackPaymentRefId = self::strictUnsignedInteger($persistedCallback['paymentRefId'] ?? null, false);
        $gatewayAmount = self::strictUnsignedInteger($persistedCallback['gatewayAmount'] ?? null);

        if ($callbackStatus !== 1
            || $callbackAmount !== $expected['amount']
            || !is_string($persistedCallback['clientRefId'] ?? null)
            || !hash_equals($expected['clientRefId'], $persistedCallback['clientRefId'])
            || !is_string($persistedCallback['paymentCode'] ?? null)
            || !hash_equals($expected['paymentCode'], $persistedCallback['paymentCode'])
            || $callbackPaymentRefId !== $expected['paymentRefId']) {
            throw new InvalidArgumentException('Persisted success callback does not match the transaction tuple.');
        }
        if ($gatewayAmount === null) {
            throw new InvalidArgumentException('Persisted callback gatewayAmount is missing or invalid.');
        }
        // Validate timestamp before allowing it to become settlement paid_at.
        try {
            $received = new DateTimeImmutable($callbackReceivedAtUtc, new DateTimeZone('UTC'));
            $receivedUtc = $received->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Callback timestamp is invalid.', 0, $e);
        }

        return new VerifiedPaymentProof(
            $expected['amount'], (int)$gatewayAmount, $expected['clientRefId'],
            $expected['paymentCode'], $expected['paymentRefId'],
            $receivedUtc, 'verify_409_callback_reconciled'
        );
    }

    /**
     * Accept exact non-negative integers or digit-only strings.
     * Reject floats, decimals, booleans, signs, whitespace and overflow.
     */
    private static function strictUnsignedInteger(mixed $value, bool $allowZero = true): ?int
    {
        if (is_int($value)) {
            if ($value < 0 || (!$allowZero && $value === 0)) {
                return null;
            }
            return $value;
        }

        if (!is_string($value) || !preg_match('/^[0-9]+$/D', $value)) {
            return null;
        }

        $digits = ltrim($value, '0');
        if ($digits === '') {
            $digits = '0';
        }

        $max = (string)PHP_INT_MAX;
        if (strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            return null;
        }

        $number = (int)$digits;
        if (!$allowZero && $number === 0) {
            return null;
        }
        return $number;
    }
}
