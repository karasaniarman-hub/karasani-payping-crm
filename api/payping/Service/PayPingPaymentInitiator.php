<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use Karasani\PayPing\CallbackToken;
use Karasani\PayPing\PayPingClient;
use Throwable;

/**
 * Creates one tenant-scoped payment attempt with a durable reservation before
 * making the external Create call. It intentionally never retries Create.
 */
final class PayPingPaymentInitiator
{
    public function __construct(
        private readonly PaymentInitiationRepository $repository,
        private readonly PayPingClient $client,
        private readonly TenantPayPingSecretProvider $secrets,
        private readonly string $callbackBaseUrl
    ) {
        $parts = parse_url($callbackBaseUrl);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Callback base URL must be an HTTPS URL without query or fragment.');
        }
    }

    /**
     * payerIdentity and payerName must be sourced by the CRM controller from
     * server-owned customer/order data, never trusted directly from browser input.
     *
     * @return array{status:string,transaction_id?:int,redirect_url?:string,idempotent?:bool,reason?:string}
     */
    public function start(int $companyId, int $orderId, ?int $actorUserId,
                          string $idempotencyKey, string $payerIdentity, string $payerName, ?int $requestedAmount = null): array
    {
        if ($companyId <= 0 || $orderId <= 0 || ($actorUserId !== null && $actorUserId <= 0)) {
            throw new \InvalidArgumentException('Tenant/order identifiers must be positive; optional actor ID must also be positive.');
        }
        if (!preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $idempotencyKey)) {
            throw new \InvalidArgumentException('Idempotency-Key must be 8-64 safe characters.');
        }
        if ($requestedAmount !== null && $requestedAmount <= 0) {
            throw new \\InvalidArgumentException('Requested payment amount must be a positive integer.');
        }
        if (trim($payerIdentity) === '' || trim($payerName) === '') {
            throw new \InvalidArgumentException('Server-resolved payer identity and name are required.');
        }

        $intent = $this->repository->transaction(function () use (
            $companyId, $orderId, $actorUserId, $idempotencyKey, $requestedAmount
        ): array {
            $order = $this->repository->lockOrder($companyId, $orderId);
            if (!$order) throw new PaymentInitiationException('order_not_found_in_tenant');
            if ((int)$order['company_id'] !== $companyId || (int)$order['id'] !== $orderId) {
                throw new PaymentInitiationException('tenant_order_mismatch');
            }
            if (($order['status'] ?? '') === 'cancelled') {
                throw new PaymentInitiationException('order_cancelled');
            }
            if (!in_array(($order['status'] ?? ''), ['confirmed','delivered'], true)) {
                throw new PaymentInitiationException('order_not_invoice_eligible');
            }
            // PayPing is a collection method; the CRM settlement type remains unchanged.
            // Same lock order as finalization and the patched manual settlement path:
            // order first, then store. This serializes the store-level unallocated-receipt gate.
            if (!$this->repository->lockStoreForPaymentGate($companyId, (int)$order['store_id'])) {
                throw new PaymentInitiationException('store_not_found_in_tenant');
            }

            $existing = $this->repository->findByIdempotencyKey($companyId, $idempotencyKey);
            if ($existing) {
                if ((int)$existing['order_id'] !== $orderId) {
                    throw new PaymentInitiationException('idempotency_key_reused_for_another_order');
                }
                if ($requestedAmount !== null && (int)$existing['amount'] !== $requestedAmount) {
                    throw new PaymentInitiationException('idempotency_key_reused_with_different_amount');
                }
                return ['kind' => 'existing', 'attempt' => $existing];
            }

            $settings = $this->repository->findEnabledPayPingSettings($companyId);
            if (!$settings || empty($settings['secret_ref'])) {
                throw new PaymentInitiationException('payping_not_configured_for_tenant');
            }

            // Unallocated receipts are not assigned to this order and must not block its payment.

            $invoiceAmount = (int)$order['final_amount'];
            $collected = $this->repository->sumSettlementsForOrder($companyId, $orderId);
            $reserved = $this->repository->sumActiveReservationsForOrder($companyId, $orderId);
            if ($invoiceAmount <= 0 || $collected < 0 || $reserved < 0) {
                throw new PaymentInitiationException('order_payment_capacity_invalid');
            }
            $available = $invoiceAmount - $collected - $reserved;
            if ($available <= 0) throw new PaymentInitiationException('order_has_no_payable_balance');
            $isConsignment = in_array((string)($order['payment_type'] ?? ''), ['consignment', 'امانی'], true);
            if ($requestedAmount !== null && !$isConsignment) {
                throw new PaymentInitiationException('partial_amount_only_allowed_for_consignment');
            }
            $amount = $requestedAmount ?? $available;
            if ($amount > $available) throw new PaymentInitiationException('requested_amount_exceeds_order_balance');
            if ($amount > 2147483647) throw new PaymentInitiationException('payping_amount_exceeds_int32');

            $token = CallbackToken::issue();
            $clientRefId = sprintf('KCRM-%d-%s', $companyId, bin2hex(random_bytes(8)));
            $returnUrl = rtrim($this->callbackBaseUrl, '/') . '/' . $token['token'];
            $transactionId = $this->repository->createInFlightAttempt([
                'company_id' => $companyId,
                'order_id' => $orderId,
                'provider' => 'payping',
                'secret_ref' => (string)$settings['secret_ref'],
                'secret_version' => isset($settings['secret_version']) ? (string)$settings['secret_version'] : null,
                'client_ref_id' => $clientRefId,
                'idempotency_key' => $idempotencyKey,
                'callback_token_hash' => $token['hash'],
                'amount' => $amount,
                'created_by' => $actorUserId,
                'created_actor_type' => $actorUserId === null ? 'customer' : 'user',
            ]);

            return [
                'kind' => 'new',
                'transaction_id' => $transactionId,
                'client_ref_id' => $clientRefId,
                'amount' => $amount,
                'return_url' => $returnUrl,
                'secret_ref' => (string)$settings['secret_ref'],
                'secret_version' => isset($settings['secret_version']) ? (string)$settings['secret_version'] : null,
                'order_no' => (string)$order['order_no'],
            ];
        });

        if ($intent['kind'] === 'existing') {
            $attempt = $intent['attempt'];
            if (($attempt['create_state'] ?? '') === 'created'
                && ($attempt['status'] ?? '') === 'payment_pending'
                && is_string($attempt['redirect_url'] ?? null) && $attempt['redirect_url'] !== '') {
                return [
                    'status' => 'payment_pending',
                    'transaction_id' => (int)$attempt['id'],
                    'redirect_url' => $attempt['redirect_url'],
                    'idempotent' => true,
                ];
            }
            return [
                'status' => 'manual_review',
                'transaction_id' => (int)$attempt['id'],
                'idempotent' => true,
                'reason' => 'previous_create_attempt_not_replayable',
            ];
        }

        $txId = (int)$intent['transaction_id'];
        try {
            // Secret resolution is completed before any network call. If it fails,
            // we can safely release the attempt because Create was never sent.
            $token = $this->secrets->resolveAccessToken(
                $companyId, (string)$intent['secret_ref'], $intent['secret_version']
            );
        } catch (Throwable $e) {
            $this->repository->markCreateRejected($companyId, $txId, 'tenant_secret_unavailable', 0);
            return ['status' => 'failed', 'transaction_id' => $txId, 'reason' => 'tenant_secret_unavailable'];
        }
        try {
            $response = $this->client->createPayment($token, [
                'amount' => (int)$intent['amount'],
                'returnUrl' => (string)$intent['return_url'],
                'payerIdentity' => $payerIdentity,
                'payerName' => $payerName,
                'description' => 'CRM order ' . (string)$intent['order_no'],
                'clientRefId' => (string)$intent['client_ref_id'],
            ]);
        } catch (Throwable $e) {
            // Bytes may have reached PayPing. Keep reservation and never Create again.
            $this->repository->markCreateUnknown($companyId, $txId, 'create_transport_ambiguous', 0);
            return ['status' => 'manual_review', 'transaction_id' => $txId, 'reason' => 'create_result_unknown'];
        }

        if (in_array($response->httpStatus, [400, 401, 403], true)) {
            $this->repository->markCreateRejected($companyId, $txId, 'provider_rejected_create', $response->httpStatus);
            return ['status' => 'failed', 'transaction_id' => $txId, 'reason' => 'provider_rejected_create'];
        }

        $body = $response->json ?? [];
        $paymentCode = $body['paymentCode'] ?? null;
        $redirectUrl = $body['url'] ?? null;
        $providerAmount = $body['amount'] ?? null;
        $validUrl = is_string($redirectUrl) && filter_var($redirectUrl, FILTER_VALIDATE_URL)
            && (parse_url($redirectUrl, PHP_URL_SCHEME) === 'https');
        if ($response->httpStatus !== 200 || !is_string($paymentCode) || $paymentCode === ''
            || !$validUrl || !is_numeric($providerAmount) || (int)$providerAmount !== (int)$intent['amount']) {
            $this->repository->markCreateUnknown($companyId, $txId, 'create_response_ambiguous_or_mismatched', $response->httpStatus);
            return ['status' => 'manual_review', 'transaction_id' => $txId, 'reason' => 'create_response_ambiguous_or_mismatched'];
        }

        try {
            $this->repository->markCreateCreated(
                $companyId, $txId, $paymentCode, $redirectUrl, (int)$providerAmount
            );
        } catch (Throwable $e) {
            // PayPing may already have created a payment. Keep the reservation; never repeat Create.
            $this->repository->markCreateUnknown($companyId, $txId, 'create_response_persist_failed', 200);
            return ['status' => 'manual_review', 'transaction_id' => $txId, 'reason' => 'create_response_persist_failed'];
        }

        return [
            'status' => 'payment_pending',
            'transaction_id' => $txId,
            'redirect_url' => $redirectUrl,
            'idempotent' => false,
        ];
    }
}
