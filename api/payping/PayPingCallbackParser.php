<?php
declare(strict_types=1);

namespace Karasani\PayPing;

/** Parses the documented form-urlencoded callback without retaining card data. */
final class PayPingCallbackParser
{
    /** @return array<string,mixed> */
    public function parse(string $rawBody): array
    {
        if ($rawBody === '' || strlen($rawBody) > 65536) {
            throw new \InvalidArgumentException('Callback body is empty or too large.');
        }

        parse_str($rawBody, $form);
        if (!isset($form['status']) || (!is_string($form['status']) && !is_int($form['status']))) {
            throw new \InvalidArgumentException('Callback status is missing or malformed.');
        }
        $status = filter_var((string)$form['status'], FILTER_VALIDATE_INT);
        if ($status === false || !in_array((int)$status, [0, 1], true)) {
            throw new \InvalidArgumentException('Callback status is invalid.');
        }

        $data = $form['data'] ?? null;
        if (is_string($data)) $data = json_decode($data, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Callback data JSON is missing or invalid.');
        }

        $errorCode = null;
        if (isset($form['errorCode']) && $form['errorCode'] !== '') {
            if (!is_scalar($form['errorCode'])) throw new \InvalidArgumentException('Callback errorCode is malformed.');
            $errorCode = (string)$form['errorCode'];
            if (strlen($errorCode) > 40) throw new \InvalidArgumentException('Callback errorCode exceeds schema width.');
        }

        $clientRefId = self::boundedString($data['clientRefId'] ?? null, 64);
        $paymentCode = self::boundedString($data['paymentCode'] ?? null, 100);
        $paymentRefId = self::parsePositiveInteger($data['paymentRefId'] ?? null, PHP_INT_MAX);
        $amount = self::parsePositiveInteger($data['amount'] ?? null, 2147483647);
        $gatewayAmount = self::parseNonNegativeInteger($data['gatewayAmount'] ?? null, PHP_INT_MAX);

        $safe = [
            'status' => (int)$status,
            'errorCode' => $errorCode,
            'clientRefId' => $clientRefId,
            'paymentCode' => $paymentCode,
            'paymentRefId' => $paymentRefId === null ? null : (string)$paymentRefId,
            'amount' => $amount,
            'gatewayAmount' => $gatewayAmount,
        ];

        // Card fields are intentionally never copied into the normalized object or fingerprint.
        $canonical = json_encode($safe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $safe['payloadFingerprint'] = hash('sha256', $canonical, true);
        return $safe;
    }

    private static function boundedString(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value) || $value === '' || strlen($value) > $maxLength) return null;
        return $value;
    }

    private static function parsePositiveInteger(mixed $value, int $max): ?int
    {
        $integer = self::parseNonNegativeInteger($value, $max);
        return ($integer !== null && $integer > 0) ? $integer : null;
    }

    private static function parseNonNegativeInteger(mixed $value, int $max): ?int
    {
        if (is_int($value)) $candidate = (string)$value;
        elseif (is_string($value) && preg_match('/^\d{1,19}$/', $value)) $candidate = $value;
        else return null;

        $parsed = filter_var($candidate, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
        return $parsed === false ? null : (int)$parsed;
    }
}
