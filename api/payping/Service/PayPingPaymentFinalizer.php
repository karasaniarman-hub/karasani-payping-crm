<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use Karasani\PayPing\Accounting\PaymentJournalPolicy;
use DomainException;
use Throwable;

/**
 * Atomically finalizes a provider-verified payment. This class never calls
 * PayPing and never trusts a browser callback directly. The caller must pass
 * a VerifiedPaymentProof built by a Verify response validator.
 */
final class PayPingPaymentFinalizer implements PaymentFinalizer
{
    public function __construct(private readonly PaymentFinalizationRepository $repository) {}

    /**
     * @return array{status:string,transaction_id:int,settlement_id?:int,allocation_id?:int,journal_id?:int,idempotent?:bool,reason?:string}
     */
    public function finalize(int $companyId, int $transactionId, VerifiedPaymentProof $proof): array
    {
        if ($companyId <= 0 || $transactionId <= 0) {
            throw new \InvalidArgumentException('Tenant and transaction identifiers must be positive.');
        }

        try {
            return $this->repository->transaction(function () use ($companyId, $transactionId, $proof): array {
                $tx = $this->repository->lockPaymentTransaction($companyId, $transactionId);
                if (!$tx) {
                    throw new DomainException('Payment transaction was not found inside the tenant.');
                }

                if (($tx['provider'] ?? 'payping') !== 'payping') {
                    throw new DomainException('Payment transaction provider is outside this finalizer scope.');
                }

                if ((int)$tx['amount'] !== $proof->amount
                    || (int)($tx['payment_ref_id'] ?? 0) !== $proof->paymentRefId
                    || !is_string($tx['client_ref_id'] ?? null)
                    || !hash_equals((string)$tx['client_ref_id'], $proof->clientRefId)
                    || !is_string($tx['payment_code'] ?? null)
                    || !hash_equals((string)$tx['payment_code'], $proof->paymentCode)) {
                    throw new PayPingReviewRequired('provider_tuple_mismatch');
                }

                if (($tx['status'] ?? '') === 'succeeded') {
                    $existing = $this->repository->findAllocationForTransaction($companyId, $transactionId);
                    if (!$existing || empty($existing['journal_id'])) {
                        throw new DomainException('Succeeded transaction is missing its allocation or posted journal; integrity review required.');
                    }
                    return [
                        'status' => 'succeeded',
                        'transaction_id' => $transactionId,
                        'settlement_id' => (int)$existing['settlement_id'],
                        'allocation_id' => (int)$existing['id'],
                        'journal_id' => isset($existing['journal_id']) ? (int)$existing['journal_id'] : null,
                        'idempotent' => true,
                    ];
                }

                if (!in_array(($tx['status'] ?? ''), ['verification_pending', 'review_required'], true)) {
                    throw new DomainException('Payment is not in a verifiable state.');
                }
                if (($tx['reservation_state'] ?? '') !== 'active') {
                    throw new PayPingReviewRequired('reservation_not_active');
                }
                if (empty($tx['callback_first_received_at'])) {
                    throw new PayPingReviewRequired('callback_evidence_missing');
                }
                if (!$this->repository->hasMatchingSuccessCallback(
                    $companyId, $transactionId, $proof->clientRefId, $proof->paymentCode,
                    $proof->paymentRefId, $proof->amount
                )) {
                    throw new PayPingReviewRequired('matching_success_callback_missing');
                }

                $orderId = (int)$tx['order_id'];
                $order = $this->repository->lockOrder($companyId, $orderId);
                if (!$order) {
                    throw new PayPingReviewRequired('order_not_found_in_tenant');
                }
                if ((int)$order['company_id'] !== $companyId || (int)$order['id'] !== $orderId) {
                    throw new PayPingReviewRequired('tenant_order_mismatch');
                }
                if (($order['status'] ?? '') === 'cancelled') {
                    throw new PayPingReviewRequired('order_cancelled_after_payment_start');
                }
                if (!$this->repository->lockStoreForPaymentGate($companyId, (int)$order['store_id'])) {
                    throw new PayPingReviewRequired('store_not_found_in_tenant');
                }
                // Unallocated receipts are unrelated to this invoice and do not block finalization.

                $invoiceAmount = (int)$order['final_amount'];
                $paymentAmount = (int)$tx['amount'];
                if ($invoiceAmount <= 0 || $paymentAmount <= 0) {
                    throw new PayPingReviewRequired('invalid_order_or_payment_amount');
                }

                $collected = $this->repository->sumSettlementsForOrder($companyId, $orderId);
                $reserved = $this->repository->sumOtherActiveReservations($companyId, $orderId, $transactionId);
                if ($collected < 0 || $reserved < 0) {
                    throw new DomainException('Negative collection or reservation aggregate.');
                }
                $available = max(0, $invoiceAmount - $collected - $reserved);
                if ($paymentAmount > $available) {
                    throw new PayPingReviewRequired('order_overpayment_or_competing_reservation');
                }

                $keys = [];
                foreach (['payping_clearing', 'ar', 'customer_advances'] as $key) {
                    $keys[$key] = $this->repository->findSystemAccount($companyId, $key);
                }
                try {
                    $policy = PaymentJournalPolicy::resolve($order, $keys);
                } catch (DomainException $e) {
                    throw new PayPingReviewRequired('account_mapping_missing_or_incompatible');
                }

                $settlementId = $this->repository->createPayPingSettlement($tx, $order, $proof);
                $allocationId = $this->repository->createAllocation($tx, $settlementId);
                $journalId = $this->repository->createPayPingJournal(
                    $tx,
                    $order,
                    $settlementId,
                    $policy['debit_account_id'],
                    $policy['credit_account_id'],
                    $policy['credit_system_key'],
                    $proof
                );
                $this->repository->markSucceeded($companyId, $transactionId, $proof);

                return [
                    'status' => 'succeeded',
                    'transaction_id' => $transactionId,
                    'settlement_id' => $settlementId,
                    'allocation_id' => $allocationId,
                    'journal_id' => $journalId,
                    'idempotent' => false,
                ];
            });
        } catch (PayPingReviewRequired $e) {
            // Business conflict is persisted separately after the atomic finalization rolls back.
            $this->repository->markReviewRequired($companyId, $transactionId, $e->reasonCode);
            return [
                'status' => 'review_required',
                'transaction_id' => $transactionId,
                'reason' => $e->reasonCode,
            ];
        }
    }
}
