<?php
declare(strict_types=1);

namespace Karasani\PayPing;

final class PaymentStateMachine
{
    private const TRANSITIONS = [
        'created' => ['payment_pending', 'failed', 'review_required'],
        'payment_pending' => ['verification_pending', 'failed', 'expired', 'review_required'],
        'verification_pending' => ['succeeded', 'failed', 'review_required'],
        'review_required' => ['verification_pending', 'succeeded', 'failed', 'expired'],
        'failed' => ['review_required'],
        'expired' => ['review_required'],
        'succeeded' => [],
    ];

    public static function assertTransition(string $from, string $to): void
    {
        if (!array_key_exists($from, self::TRANSITIONS)) {
            throw new \InvalidArgumentException('Unknown current payment state.');
        }
        if (!in_array($to, self::TRANSITIONS[$from], true)) {
            throw new \DomainException(sprintf('Illegal payment transition: %s -> %s', $from, $to));
        }
    }

    public static function isFinal(string $state): bool
    {
        // Per KARASANI decision, succeeded is the only irreversible final state.
        return $state === 'succeeded';
    }

    /**
     * Callback never transitions directly to succeeded.
     * A positive callback only queues verification.
     */
    public static function stateAfterCallback(string $current, int $callbackStatus, bool $fieldsMatch): string
    {
        // Never downgrade a final state, especially succeeded.
        if (self::isFinal($current)) {
            return $current;
        }
        if (in_array($current, ['failed', 'expired'], true)) {
            self::assertTransition($current, 'review_required');
            return 'review_required';
        }
        if (!$fieldsMatch) {
            if ($current === 'review_required') return $current;
            self::assertTransition($current, 'review_required');
            return 'review_required';
        }
        if ($callbackStatus === 1) {
            // Duplicate positive callbacks are idempotent.
            if ($current === 'verification_pending') return $current;
            self::assertTransition($current, 'verification_pending');
            return 'verification_pending';
        }
        if ($callbackStatus === 0) {
            // Callback is not an authoritative proof of failure; preserve the reservation.
            if ($current === 'review_required') return $current;
            self::assertTransition($current, 'review_required');
            return 'review_required';
        }
        throw new \InvalidArgumentException('Unsupported callback status.');
    }
}
