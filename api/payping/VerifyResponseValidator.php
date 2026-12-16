<?php
declare(strict_types=1);

namespace Karasani\PayPing;

final class VerifyResponseValidator
{
    /**
     * Validate the successful Verify response against the persisted local attempt.
     * The supplied PDF's Verify response schema calls the payment code field `code`.
     * Confirm this field mapping with a real Sandbox response before release.
     * @return list<string> mismatch labels only; never return raw provider values
     */
    public static function mismatches(array $response, int $expectedAmount, string $expectedClientRefId,
                                      string $expectedPaymentCode, int $expectedPaymentRefId): array
    {
        $mismatches = [];
        if (!isset($response['amount']) || !is_numeric($response['amount'])
            || (int)$response['amount'] !== $expectedAmount) {
            $mismatches[] = 'amount';
        }
        if (!isset($response['clientRefId'])
            || !is_string($response['clientRefId'])
            || !hash_equals($expectedClientRefId, $response['clientRefId'])) {
            $mismatches[] = 'clientRefId';
        }
        if (!isset($response['paymentRefId']) || !is_numeric($response['paymentRefId'])
            || (int)$response['paymentRefId'] !== $expectedPaymentRefId) {
            $mismatches[] = 'paymentRefId';
        }
        $responseCode = $response['code'] ?? null;
        if (!is_string($responseCode) || !hash_equals($expectedPaymentCode, $responseCode)) {
            $mismatches[] = 'code';
        }
        if (isset($response['gatewayAmount'])
            && (!is_numeric($response['gatewayAmount']) || (int)$response['gatewayAmount'] < 0)) {
            $mismatches[] = 'gatewayAmount';
        }
        return $mismatches;
    }

    /**
     * For HTTP 409 / metaData.code=110, the authenticated provider response
     * confirms prior verification but does not itself carry the transaction tuple.
     * Match the locally stored callback tuple before considering reconciliation.
     */
    public static function callbackMatchesExpected(array $callback, int $expectedAmount,
                                                    string $expectedClientRefId,
                                                    string $expectedPaymentCode,
                                                    int $expectedPaymentRefId): bool
    {
        return ($callback['status'] ?? null) === 1
            && (int)($callback['amount'] ?? 0) === $expectedAmount
            && (string)($callback['clientRefId'] ?? '') === $expectedClientRefId
            && (string)($callback['paymentCode'] ?? '') === $expectedPaymentCode
            && (int)($callback['paymentRefId'] ?? 0) === $expectedPaymentRefId;
    }
}
