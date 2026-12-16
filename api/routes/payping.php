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
