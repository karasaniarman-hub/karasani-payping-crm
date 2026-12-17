<?php
declare(strict_types=1);

/**
 * Sends at most one PayPing link SMS after a tenant-owned cash order is confirmed.
 * The unique DB claim is deliberately non-retryable: ambiguous provider/SMS outcomes
 * are preserved for manual review instead of risking duplicate Create or SMS calls.
 */
function payping_send_order_confirmation_link_sms(int $companyId, int $orderId, int $actorId): void
{
    if ($companyId < 1 || $orderId < 1 || $actorId < 1) return;

    $pdo = db();
    $claimId = 0;
    try {
        $enabled = $pdo->prepare(
            "SELECT svalue FROM company_settings
             WHERE company_id=? AND skey='visitor_order_payping_link_sms_enabled' LIMIT 1"
        );
        $enabled->execute([$companyId]);
        if ((string)$enabled->fetchColumn() !== '1') return;

        // Only cash orders are eligible. Credit, check and consignment remain on their existing terms.
        $orderQuery = $pdo->prepare(
            "SELECT o.id,o.company_id,o.status,o.payment_type,o.order_no,o.final_amount,
                    s.name AS store_name,s.buyer_phone,c.name AS company_name
             FROM orders o
             INNER JOIN stores s ON s.id=o.store_id AND s.company_id=o.company_id
             INNER JOIN companies c ON c.id=o.company_id
             WHERE o.id=? AND o.company_id=? LIMIT 1"
        );
        $orderQuery->execute([$orderId, $companyId]);
        $order = $orderQuery->fetch(PDO::FETCH_ASSOC);
        if (!$order || $order['status'] !== 'confirmed') return;
        if ($order['payment_type'] !== 'cash') return;

        // Unique tenant/order key serializes repeated confirm requests before any external side effect.
        $claim = $pdo->prepare(
            "INSERT INTO order_payping_sms (company_id,order_id,status) VALUES (?,?,'processing')"
        );
        try {
            $claim->execute([$companyId, $orderId]);
            $claimId = (int)$pdo->lastInsertId();
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') return; // already claimed; never replay Create/SMS
            throw $e;
        }

        $phone = function_exists('homa_normalize_mobile')
            ? homa_normalize_mobile(trim((string)$order['buyer_phone']))
            : trim((string)$order['buyer_phone']);
        if (!preg_match('/^09\d{9}$/', $phone)) {
            $pdo->prepare("UPDATE order_payping_sms SET status='skipped',error=? WHERE id=?")
                ->execute(['شماره خریدار معتبر نیست', $claimId]);
            return;
        }

        require_once __DIR__ . '/../homa_sms.php';
        $homaSettings = get_settings(['homa_enabled', 'homa_token']);
        if (($homaSettings['homa_enabled'] ?? '') !== '1'
            || trim((string)($homaSettings['homa_token'] ?? '')) === '') {
            $pdo->prepare("UPDATE order_payping_sms SET status='skipped',phone=?,error=? WHERE id=?")
                ->execute([$phone, 'سرویس هما فعال نیست یا توکن تنظیم نشده است', $claimId]);
            return;
        }
        $pdo->prepare("UPDATE order_payping_sms SET phone=? WHERE id=?")
            ->execute([$phone, $claimId]);

        require_once __DIR__ . '/bootstrap.php';
        $initiator = new \Karasani\PayPing\Service\PayPingPaymentInitiator(
            new \Karasani\PayPing\Persistence\PdoPaymentInitiationRepository($pdo),
            new \Karasani\PayPing\PayPingClient(new \Karasani\PayPing\CurlPayPingTransport()),
            new \Karasani\PayPing\Service\PdoTenantPayPingSecretProvider(
                new \Karasani\PayPing\Persistence\PdoTenantPayPingSecretRepository($pdo),
                \Karasani\PayPing\Security\KmsRuntime::service()
            ),
            rtrim(APP_URL, '/') . '/api/payping/callback'
        );
        $idempotencyKey = 'order-confirm-' . $orderId;
        $payment = $initiator->start(
            $companyId,
            $orderId,
            $actorId,
            $idempotencyKey,
            $phone,
            trim((string)$order['store_name'])
        );

        $paymentStatus = (string)($payment['status'] ?? '');
        if ($paymentStatus !== 'payment_pending'
            || !is_string($payment['redirect_url'] ?? null)
            || $payment['redirect_url'] === '') {
            $state = $paymentStatus === 'failed' ? 'failed' : 'manual_review';
            $pdo->prepare(
                "UPDATE order_payping_sms SET status=?,payment_transaction_id=?,error=? WHERE id=?"
            )->execute([
                $state,
                isset($payment['transaction_id']) ? (int)$payment['transaction_id'] : null,
                'ایجاد لینک پرداخت کامل نشد؛ برای جلوگیری از Create تکراری بررسی دستی لازم است',
                $claimId
            ]);
            return;
        }

        $pdo->prepare(
            "UPDATE order_payping_sms SET status='payment_pending',payment_transaction_id=? WHERE id=?"
        )->execute([(int)$payment['transaction_id'], $claimId]);

        $amountQuery = $pdo->prepare(
            "SELECT amount FROM order_payment_transactions
             WHERE id=? AND company_id=? AND order_id=? AND provider='payping' LIMIT 1"
        );
        $amountQuery->execute([(int)$payment['transaction_id'], $companyId, $orderId]);
        $paymentAmount = (int)$amountQuery->fetchColumn();
        if ($paymentAmount < 1) {
            $pdo->prepare("UPDATE order_payping_sms SET status='manual_review',error=? WHERE id=?")
                ->execute(['مبلغ تلاش پرداخت برای متن پیامک پیدا نشد', $claimId]);
            return;
        }

        $message = 'مسئول خرید ' . trim((string)$order['store_name']) .
            " گرامی،\nلینک پرداخت سفارش " . (string)$order['order_no'] .
            ' به مبلغ ' . number_format($paymentAmount) .
            " تومان:\n" . (string)$payment['redirect_url'] .
            "\n" . (string)$order['company_name'];
        $sms = homa_send_sms($phone, $message);
        if (!empty($sms['ok'])) {
            $pdo->prepare(
                "UPDATE order_payping_sms SET status='sent',provider_message_id=?,error=NULL WHERE id=?"
            )->execute([
                isset($sms['id']) ? (string)$sms['id'] : null,
                $claimId
            ]);
        } else {
            $state = !empty($sms['code']) ? 'failed' : 'unknown';
            $pdo->prepare("UPDATE order_payping_sms SET status=?,error=? WHERE id=?")
                ->execute([
                    $state,
                    mb_substr((string)($sms['error'] ?? 'نتیجه ارسال پیامک نامشخص است'), 0, 1000),
                    $claimId
                ]);
        }
    } catch (Throwable $e) {
        if ($claimId > 0) {
            try {
                $pdo->prepare(
                    "UPDATE order_payping_sms SET status='unknown',error=? WHERE id=? AND status IN ('processing','payment_pending')"
                )->execute(['خطا در فرایند لینک پرداخت؛ ارسال مجدد خودکار ممنوع است', $claimId]);
            } catch (Throwable $ignored) {
                // A remaining processing/payment_pending claim is non-retryable by design.
            }
        }
        error_log('Post-confirmation PayPing SMS failed; order_id=' . $orderId);
    }
}
