<?php
declare(strict_types=1);

namespace Karasani\PayPing;

final class PayPingClient
{
    public function __construct(private readonly PayPingTransport $transport) {}

    /**
     * @param array<string,mixed> $payload
     * Required by KARASANI: amount, returnUrl, payerIdentity, payerName, clientRefId.
     */
    public function createPayment(string $accessToken, array $payload): PayPingHttpResponse
    {
        foreach (['amount', 'returnUrl', 'payerIdentity', 'payerName', 'clientRefId'] as $required) {
            if (!array_key_exists($required, $payload) || $payload[$required] === '' || $payload[$required] === null) {
                throw new \InvalidArgumentException('Missing required Create Payment field: ' . $required);
            }
        }
        $amount = $payload['amount'];
        if (!is_int($amount) || $amount <= 0 || $amount > 2147483647) {
            throw new \InvalidArgumentException('PayPing amount must be a positive int32 in Toman.');
        }
        if (!is_string($payload['returnUrl']) || !str_starts_with($payload['returnUrl'], 'https://')) {
            throw new \InvalidArgumentException('returnUrl must use HTTPS.');
        }
        foreach (['payerIdentity', 'payerName'] as $field) {
            if (!is_string($payload[$field]) || trim($payload[$field]) === '') {
                throw new \InvalidArgumentException($field . ' must be a non-empty string.');
            }
        }
        if (!is_string($payload['clientRefId']) || !preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $payload['clientRefId'])) {
            throw new \InvalidArgumentException('clientRefId format is invalid.');
        }

        $cleanPayload = [
            'amount' => $amount,
            'returnUrl' => $payload['returnUrl'],
            'payerIdentity' => trim($payload['payerIdentity']),
            'payerName' => trim($payload['payerName']),
            'clientRefId' => $payload['clientRefId'],
        ];
        if (isset($payload['description']) && is_string($payload['description'])) {
            $cleanPayload['description'] = function_exists('mb_substr')
                ? mb_substr($payload['description'], 0, 250)
                : substr($payload['description'], 0, 1000);
        }

        // No split/refund/block fields are accepted in this CRM scope.
        // The CRM amount is already Toman. Do not multiply by 10.
        return self::sanitizeResponse($this->transport->send('POST', '/v3/pay', $accessToken, $cleanPayload));
    }

    public function verifyPayment(string $accessToken, int $paymentRefId, string $paymentCode, int $amountToman): PayPingHttpResponse
    {
        if ($paymentRefId <= 0 || trim($paymentCode) === '') {
            throw new \InvalidArgumentException('Verify requires paymentRefId and paymentCode.');
        }
        if ($amountToman <= 0 || $amountToman > 2147483647) {
            throw new \InvalidArgumentException('Verify amount must be a positive int32 in Toman.');
        }

        return self::sanitizeResponse($this->transport->send('POST', '/v3/pay/verify', $accessToken, [
            'paymentRefId' => $paymentRefId,
            'paymentCode' => $paymentCode,
            'amount' => $amountToman,
        ]));
    }


    private static function sanitizeResponse(PayPingHttpResponse $response): PayPingHttpResponse
    {
        if ($response->json === null) return $response;
        $clean = self::removeCardFields($response->json);
        return new PayPingHttpResponse($response->httpStatus, $clean, $response->transportError);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private static function removeCardFields(array $data): array
    {
        foreach ($data as $key => $value) {
            if (in_array(strtolower((string)$key), ['cardnumber', 'cardhashpan'], true)) {
                unset($data[$key]);
                continue;
            }
            if (is_array($value)) $data[$key] = self::removeCardFields($value);
        }
        return $data;
    }

    public static function isVerifyPending(PayPingHttpResponse $response): bool
    {
        return in_array($response->httpStatus, [202, 502], true);
    }

    public static function isAlreadyVerified(PayPingHttpResponse $response): bool
    {
        return $response->httpStatus === 409
            && (int)($response->json['metaData']['code'] ?? 0) === 110;
    }
}
