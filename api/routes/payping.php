<?php
declare(strict_types=1);

use Karasani\PayPing\PayPingCallbackParser;
use Karasani\PayPing\Persistence\PdoPaymentCallbackRepository;
use Karasani\PayPing\Service\PayPingCallbackReceiver;

header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

// Load PayPing services before either the authenticated secret API or public callback.
require_once __DIR__ . '/../payping/bootstrap.php';

// Tenant credential management: the tenant manager is derived from the verified JWT.
// company_id is never accepted from request body or query parameters.
if (in_array(($id ?? ''), ['secrets'], true) && count($parts ?? []) === 2) {
    $user = require_role('manager');
    $companyId = (int)($user['cid'] ?? 0);
    $actorId = (int)($user['uid'] ?? 0);
    if ($companyId < 1 || $actorId < 1) {
        json_error('شرکت یا کاربر معتبر نیست', 403);
    }

    try {
        $repository = new \Karasani\PayPing\Persistence\PdoTenantPayPingSecretRepository(db());

        if (($method ?? '') === 'GET') {
            json_success($repository->getSettingsStatus($companyId), 'وضعیت تنظیمات درگاه');
        }

        if (($method ?? '') === 'PUT') {
            $body = get_body();
            $accessToken = $body['access_token'] ?? null;
            if (!is_string($accessToken) || $accessToken === '') {
                json_error('کلید دسترسی معتبر ارسال نشده است', 400);
            }
            $manager = new \Karasani\PayPing\Service\TenantPayPingCredentialManager(
                $repository,
                \Karasani\PayPing\Security\KmsRuntime::service()
            );
            $result = $manager->replace($companyId, $actorId, $accessToken);
            unset($accessToken, $body);
            json_success($result, 'کلید به‌صورت رمز‌شده ذخیره شد؛ تا اعتبارسنجی جداگانه غیرفعال است');
        }

        if (($method ?? '') === 'DELETE') {
            $repository->disable($companyId, $actorId);
            json_success(['enabled' => false], 'درگاه غیرفعال شد');
        }

        json_error('روش درخواست پشتیبانی نمی‌شود', 405);
    } catch (\Throwable $e) {
        // Never expose or log credential, KMS metadata, or exception details.
        error_log('PayPing tenant secret operation failed.');
        json_error('عملیات امن تنظیم درگاه در دسترس نیست', 503);
    }
}

// Read-only payment status for the CRM driver/accounting surfaces.
// Tenant and order ownership are resolved from the verified JWT and CRM records.
if (($id ?? '') === 'order' && count($parts ?? []) === 4
    && ($parts[3] ?? '') === 'status' && ($method ?? '') === 'GET') {
    $user = require_role('manager', 'supervisor', 'accountant', 'driver', 'visitor');
    $companyId = (int)($user['cid'] ?? 0);
    $actorId = (int)($user['uid'] ?? 0);
    $orderId = (int)($parts[2] ?? 0);
    if ($companyId < 1 || $actorId < 1 || $orderId < 1) {
        json_error('سفارش معتبر نیست', 400);
    }

    $orderSql = "SELECT o.id,o.final_amount,o.payment_type,o.user_id
                 FROM orders o WHERE o.company_id=? AND o.id=?";
    $orderParams = [$companyId, $orderId];
    if (($user['role'] ?? '') === 'visitor') {
        $orderSql .= " AND o.user_id=?";
        $orderParams[] = $actorId;
    } elseif (($user['role'] ?? '') === 'driver') {
        $orderSql .= " AND EXISTS (
            SELECT 1 FROM delivery_items di
            INNER JOIN delivery_routes dr ON dr.id=di.route_id
            WHERE di.order_id=o.id AND dr.company_id=o.company_id AND dr.driver_id=?
        )";
        $orderParams[] = $actorId;
    }
    $orderSql .= " LIMIT 1";
    $orderQuery = db()->prepare($orderSql);
    $orderQuery->execute($orderParams);
    $order = $orderQuery->fetch();
    if (!$order) json_error('سفارش یافت نشد', 404);

    $settlementQuery = db()->prepare(
        "SELECT COALESCE(SUM(CASE WHEN method='credit_note' THEN ABS(amount) ELSE amount END),0)
         FROM settlements WHERE company_id=? AND order_id=?
           AND NOT (method='check' AND check_status='bounced')"
    );
    $settlementQuery->execute([$companyId, $orderId]);
    $paid = (int)$settlementQuery->fetchColumn();

    $attemptQuery = db()->prepare(
        "SELECT id,status,amount,create_state,reservation_state,created_at,updated_at
         FROM order_payment_transactions
         WHERE company_id=? AND order_id=? AND provider='payping'
         ORDER BY id DESC LIMIT 10"
    );
    $attemptQuery->execute([$companyId, $orderId]);
    $attempts = $attemptQuery->fetchAll();

    $reservedQuery = db()->prepare(
        "SELECT COALESCE(SUM(amount),0) FROM order_payment_transactions
         WHERE company_id=? AND order_id=? AND provider='payping' AND reservation_state='active'"
    );
    $reservedQuery->execute([$companyId, $orderId]);
    $reserved = (int)$reservedQuery->fetchColumn();
    $total = (int)$order['final_amount'];
    json_success([
        'order_id' => $orderId,
        'payment_type' => (string)$order['payment_type'],
        'final_amount' => $total,
        'paid_amount' => $paid,
        'remaining_amount' => max(0, $total - $paid),
        'reserved_amount' => $reserved,
        'already_paid' => $paid >= $total,
        'payping_attempts' => $attempts,
    ], 'وضعیت پرداخت سفارش');
}

// Authenticated CRM payment initiation. The browser supplies only the order ID and idempotency key;
// payer identity/name are resolved from tenant-owned order/store records.
if (($id ?? '') === 'create' && count($parts ?? []) === 2 && ($method ?? '') === 'POST') {
    $user = require_role('manager', 'supervisor', 'visitor');
    $companyId = (int)($user['cid'] ?? 0);
    $actorId = (int)($user['uid'] ?? 0);
    $requestBody = get_body();
    $orderId = (int)($requestBody['order_id'] ?? 0);
    $requestedAmount = null;
    if (array_key_exists('amount', $requestBody)) {
        $rawAmount = $requestBody['amount'];
        if (!(is_int($rawAmount) || (is_string($rawAmount) && preg_match('/^[1-9][0-9]*$/', $rawAmount)))) {
            json_error('مبلغ پرداخت باید عدد صحیح مثبت باشد', 400);
        }
        $requestedAmount = (int)$rawAmount;
        if ($requestedAmount <= 0 || (string)$requestedAmount !== (string)$rawAmount) {
            json_error('مبلغ پرداخت معتبر نیست', 400);
        }
    }
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $idempotencyKey = (string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    foreach ($headers as $name => $value) {
        if (strtolower((string)$name) === 'idempotency-key') $idempotencyKey = (string)$value;
    }
    if ($companyId < 1 || $actorId < 1 || $orderId < 1) {
        json_error('اطلاعات سفارش معتبر نیست', 400);
    }
    if (!preg_match('/^[A-Za-z0-9._:-]{8,64}$/', $idempotencyKey)) {
        json_error('کلید یکتای درخواست معتبر نیست', 400);
    }

    try {
        $orderSql = "SELECT o.id,o.company_id,o.user_id,o.store_id,s.name AS payer_name,s.buyer_phone AS payer_identity
                     FROM orders o
                     INNER JOIN stores s ON s.id=o.store_id AND s.company_id=o.company_id
                     WHERE o.company_id=? AND o.id=?";
        $orderParams = [$companyId, $orderId];
        if (($user['role'] ?? '') === 'visitor') {
            $orderSql .= " AND o.user_id=?";
            $orderParams[] = $actorId;
        }
        $orderSql .= " LIMIT 1";
        $orderQuery = db()->prepare($orderSql);
        $orderQuery->execute($orderParams);
        $payer = $orderQuery->fetch();
        if (!$payer) json_error('سفارش یافت نشد', 404);
        $payerIdentity = preg_replace('/[^0-9+]/', '', (string)($payer['payer_identity'] ?? ''));
        $payerName = trim((string)($payer['payer_name'] ?? ''));
        if ($payerIdentity === '' || $payerName === '') {
            json_error('نام و شماره تماس خریدار باید در پرونده فروشگاه ثبت شده باشد', 422);
        }

        $initiator = new \Karasani\PayPing\Service\PayPingPaymentInitiator(
            new \Karasani\PayPing\Persistence\PdoPaymentInitiationRepository(db()),
            new \Karasani\PayPing\PayPingClient(new \Karasani\PayPing\CurlPayPingTransport()),
            new \Karasani\PayPing\Service\PdoTenantPayPingSecretProvider(
                new \Karasani\PayPing\Persistence\PdoTenantPayPingSecretRepository(db()),
                \Karasani\PayPing\Security\KmsRuntime::service()
            ),
            rtrim(APP_URL, '/') . '/api/payping/callback'
        );
        $result = $initiator->start(
            $companyId, $orderId, $actorId, $idempotencyKey, $payerIdentity, $payerName, $requestedAmount
        );
        $status = (string)($result['status'] ?? '');
        if ($status === 'failed') json_error('ساخت لینک پرداخت ناموفق بود؛ امکان تلاش مجدد با کلید جدید پس از بررسی وجود دارد', 502);
        if ($status === 'manual_review') json_success($result, 'نتیجه درخواست نیازمند بررسی است؛ درخواست جدید ایجاد نکنید');
        if ($status !== 'payment_pending') json_error('وضعیت درخواست پرداخت نامشخص است', 503);
        json_success($result, 'لینک پرداخت آماده شد');
    } catch (\Karasani\PayPing\Service\PaymentInitiationException $e) {
        $status = $e->reasonCode === 'order_not_found_in_tenant' ? 404 : 409;
        json_error('درخواست پرداخت قابل انجام نیست: ' . $e->reasonCode, $status);
    } catch (\Throwable $e) {
        error_log('PayPing payment initiation failed.');
        json_error('درخواست پرداخت موقتاً در دسترس نیست', 503);
    }
}

// Public provider callback: no JWT or user session is required.
if (($method ?? '') !== 'POST' || ($id ?? '') !== 'callback' || count($parts ?? []) !== 3) {
    json_error('مسیر یافت نشد', 404);
}

// CallbackToken uses a 256-bit hexadecimal token.
$rawToken = $parts[2] ?? '';
if (!is_string($rawToken) || !preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
    json_error('درخواست یافت نشد', 404);
}

// Accept only the provider's documented form-urlencoded callback.
$contentType = (string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '');
$mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
if ($mediaType !== 'application/x-www-form-urlencoded') {
    json_error('نوع محتوای درخواست نامعتبر است', 415);
}

// Reject oversized requests before parsing.
$contentLength = (string)($_SERVER['CONTENT_LENGTH'] ?? '');
if ($contentLength !== '' && ctype_digit($contentLength) && (float)$contentLength > 65536) {
    json_error('حجم درخواست بیش از حد مجاز است', 413);
}

// Read at most one byte beyond the allowed limit.
$rawBody = file_get_contents('php://input', false, null, 0, 65537);
if ($rawBody === false) {
    json_error('خواندن درخواست ناموفق بود', 400);
}
if (strlen($rawBody) > 65536) {
    json_error('حجم درخواست بیش از حد مجاز است', 413);
}

try {
    $receiver = new PayPingCallbackReceiver(
        new PdoPaymentCallbackRepository(db()),
        new PayPingCallbackParser()
    );

    $result = $receiver->receive($rawToken, $rawBody);
} catch (InvalidArgumentException $e) {
    // Never return parser details or callback contents to the caller.
    json_error('محتوای Callback نامعتبر است', 400);
} catch (Throwable $e) {
    // Static message only: never log token, URL, body, or provider payload.
    error_log('PayPing callback processing failed.');
    json_error('پردازش Callback موقتاً ناموفق است', 500);
}

$resultStatus = (string)($result['status'] ?? '');

if ($resultStatus === 'not_found') {
    json_error('درخواست یافت نشد', 404);
}

if (!in_array($resultStatus, [
    'queued',
    'already_succeeded',
    'review_required'
], true)) {
    error_log('PayPing callback returned an unexpected internal state.');
    json_error('پردازش Callback ناموفق بود', 500);
}

// Acknowledge persisted callbacks, including duplicate and review cases.
// Financial finalization is performed only by the Verify Worker.
json_success([
    'status' => $resultStatus,
    'duplicate' => (bool)($result['duplicate'] ?? false),
], 'Callback received');
