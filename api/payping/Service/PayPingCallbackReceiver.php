<?php
declare(strict_types=1);

namespace Karasani\PayPing\Service;

use Karasani\PayPing\CallbackToken;
use Karasani\PayPing\PayPingCallbackParser;

/** Public callback ingress: authenticate opaque path token, persist only allow-listed data, queue Verify. */
final class PayPingCallbackReceiver
{
    public function __construct(
        private readonly PaymentCallbackRepository $repository,
        private readonly PayPingCallbackParser $parser
    ) {}

    /** @return array{status:string,duplicate?:bool,transaction_id?:int,reason?:string} */
    public function receive(string $rawToken, string $rawBody): array
    {
        $hash = CallbackToken::hashPresented($rawToken);
        $callback = $this->parser->parse($rawBody);

        return $this->repository->transaction(function () use ($hash, $callback): array {
            $tx = $this->repository->lockByCallbackTokenHash($hash);
            if (!$tx) return ['status' => 'not_found'];
            $companyId = (int)$tx['company_id'];
            $transactionId = (int)$tx['id'];

            if (($tx['status'] ?? '') === 'succeeded') {
                $inserted = $this->repository->insertNotification($companyId, $transactionId, $callback, 'ignored');
                return ['status' => 'already_succeeded', 'duplicate' => !$inserted, 'transaction_id' => $transactionId];
            }

            $positive = (int)$callback['status'] === 1;
            $tupleMatches = $positive
                && is_string($callback['clientRefId']) && is_string($callback['paymentCode'])
                && is_numeric($callback['paymentRefId']) && (int)$callback['paymentRefId'] > 0
                && is_int($callback['amount']) && $callback['amount'] === (int)$tx['amount']
                && is_int($callback['gatewayAmount']) && $callback['gatewayAmount'] >= 0
                && hash_equals((string)$tx['client_ref_id'], $callback['clientRefId'])
                && is_string($tx['payment_code'] ?? null)
                && hash_equals((string)$tx['payment_code'], $callback['paymentCode'])
                && ((int)($tx['payment_ref_id'] ?? 0) === 0
                    || (int)$tx['payment_ref_id'] === (int)$callback['paymentRefId']);

            if (!$tupleMatches) {
                $inserted = $this->repository->insertNotification($companyId, $transactionId, $callback, 'review_required');
                $this->repository->markCallbackReviewRequired(
                    $companyId, $transactionId,
                    $positive ? 'callback_tuple_mismatch' : 'callback_not_paid_unverified'
                );
                return [
                    'status' => 'review_required', 'duplicate' => !$inserted,
                    'transaction_id' => $transactionId,
                    'reason' => $positive ? 'callback_tuple_mismatch' : 'callback_not_paid_unverified',
                ];
            }

            $currentState = (string)($tx['status'] ?? '');
            $reservationState = (string)($tx['reservation_state'] ?? '');
            if (!in_array($currentState, ['created','payment_pending','verification_pending','review_required'], true)
                || $reservationState !== 'active') {
                $inserted = $this->repository->insertNotification($companyId, $transactionId, $callback, 'review_required');
                $this->repository->markCallbackReviewRequired($companyId, $transactionId, 'late_callback_after_terminal_state');
                return ['status' => 'review_required', 'duplicate' => !$inserted,
                    'transaction_id' => $transactionId, 'reason' => 'late_callback_after_terminal_state'];
            }

            $inserted = $this->repository->insertNotification($companyId, $transactionId, $callback, 'queued');
            if (!$inserted) {
                return ['status' => 'queued', 'duplicate' => true, 'transaction_id' => $transactionId];
            }
            $this->repository->queueVerification($companyId, $transactionId, (int)$callback['paymentRefId']);
            return ['status' => 'queued', 'duplicate' => false, 'transaction_id' => $transactionId];
        });
    }
}
