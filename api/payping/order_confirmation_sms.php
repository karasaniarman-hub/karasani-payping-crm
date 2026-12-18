<?php
declare(strict_types=1);

/**
 * Enqueues one tenant-scoped PayPing link SMS after cash-order confirmation.
 * This function performs database work only: no PayPing or SMS network calls.
 * A separate, explicitly disabled worker must process queued rows.
 */
function payping_enqueue_order_confirmation_link_sms(int $companyId, int $orderId, int $actorId): void
{
    if ($companyId < 1 || $orderId < 1 || $actorId < 1) return;

    try {
        $pdo = db();
        $enabled = $pdo->prepare(
            "SELECT svalue FROM company_settings
             WHERE company_id=? AND skey='visitor_order_payping_link_sms_enabled' LIMIT 1"
        );
        $enabled->execute([$companyId]);
        if ((string)$enabled->fetchColumn() !== '1') return;

        $orderQuery = $pdo->prepare(
            "SELECT id, company_id, status, payment_type
             FROM orders WHERE id=? AND company_id=? LIMIT 1"
        );
        $orderQuery->execute([$orderId, $companyId]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        if (!$order || $order['status'] !== 'confirmed' || $order['payment_type'] !== 'cash') return;

        // Unique tenant/order claim is the durable outbox row. Duplicate confirm calls are no-ops.
        $claim = $pdo->prepare(
            "INSERT INTO order_payping_sms
                (company_id, order_id, actor_user_id, status, available_at)
             VALUES (?, ?, ?, 'queued', UTC_TIMESTAMP())"
        );
        $claim->execute([$companyId, $orderId, $actorId]);
    } catch (PDOException $e) {
        // A duplicate unique-key violation means this order is already queued/processed.
        if ((string)$e->getCode() === '23000') return;
        error_log('Post-confirmation PayPing SMS enqueue failed; order_id=' . $orderId);
    } catch (Throwable $e) {
        // Queue failure must never roll back an already confirmed order.
        error_log('Post-confirmation PayPing SMS enqueue failed; order_id=' . $orderId);
    }
}
