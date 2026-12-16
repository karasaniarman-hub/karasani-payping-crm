<?php
// ═══ درگاه پرداخت زرین‌پال — اسکلت آماده ═══
// $method, $parts, $id از index.php می‌آیند.
// با پرکردن «شناسه پذیرنده» و فعال‌کردن درگاه در تنظیمات ادمین، این موتور بدون تغییر کد کار می‌کند.
// تا وقتی درگاه فعال نشده، /payment/request با پیام «درگاه فعال نیست» پاسخ می‌دهد (چیزی نمی‌شکند).
// نکته: زرین‌پال مبالغ را «ریال» می‌گیرد؛ مبالغ ما «تومان» است → ×۱۰.

function zp_config() {
    $s = get_settings(['zarinpal_merchant_id', 'zarinpal_enabled', 'zarinpal_sandbox']);
    return [
        'merchant' => trim($s['zarinpal_merchant_id'] ?? ''),
        'enabled'  => ($s['zarinpal_enabled'] ?? '0') === '1',
        'sandbox'  => ($s['zarinpal_sandbox'] ?? '0') === '1',
    ];
}
function zp_api($sandbox)      { return $sandbox ? 'https://sandbox.zarinpal.com' : 'https://api.zarinpal.com'; }
function zp_startpay($sandbox, $authority) {
    return ($sandbox ? 'https://sandbox.zarinpal.com' : 'https://www.zarinpal.com') . '/pg/StartPay/' . $authority;
}
function zp_post($url, $payload) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$http, json_decode($resp, true)];
}

// اعمال نتیجه‌ی پرداخت موفق بر اساس purpose
function payment_apply($pay) {
    // ═══ direct-pay-v1 — خریدهای مستقیم ═══
    if (in_array($pay['purpose'] ?? '', ['capacity', 'sms'], true)) {
        if (function_exists('pd_apply')) {
            $r = pd_apply($pay);
            if (!$r['ok']) error_log('PAY_APPLY[fail] pid=' . $pay['id'] . ' ' . ($r['error'] ?? ''));
        }
        return;
    }

    if ($pay['purpose'] === 'wallet') {
        wallet_topup((int)$pay['company_id'], (int)$pay['amount'],
                     'شارژ کیف پول', null, 'topup', 'zibal:' . $pay['authority']);
    }
}


// ═══════════════════════════════════════════════════════════
//  درگاه زیبال — zibal-gateway-v1
//  زیبال مبالغ را «ریال» می‌گیرد؛ مبالغ ما «تومان» است → ×۱۰
//  مستندات: https://docs.zibal.ir
// ═══════════════════════════════════════════════════════════

function zb_config() {
    $s = get_settings(['zibal_merchant', 'zibal_enabled']);
    return [
        'merchant' => trim($s['zibal_merchant'] ?? ''),
        'enabled'  => ($s['zibal_enabled'] ?? '0') === '1',
    ];
}

/** درگاه فعال: zibal یا zarinpal */
function pay_provider() {
    $s = get_settings(['payment_provider']);
    $p = trim($s['payment_provider'] ?? '');
    return in_array($p, ['zibal', 'zarinpal'], true) ? $p : 'zarinpal';
}

function zb_post($path, $payload) {
    $ch = curl_init('https://gateway.zibal.ir/v1/' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$http, json_decode($resp, true)];
}

/** ترجمهٔ کدهای خطای زیبال به فارسی */
function zb_error($code) {
    $map = [
        102 => 'شناسه پذیرنده یافت نشد',
        103 => 'پذیرنده غیرفعال است',
        104 => 'شناسه پذیرنده نامعتبر است',
        105 => 'مبلغ باید بیشتر از ۱٬۰۰۰ ریال باشد',
        106 => 'آدرس بازگشت نامعتبر است',
        113 => 'مبلغ از سقف تراکنش بیشتر است',
        201 => 'این تراکنش قبلاً تأیید شده است',
        202 => 'تراکنش پرداخت نشده یا ناموفق بوده است',
        203 => 'شناسه پیگیری نامعتبر است',
    ];
    return $map[$code] ?? ('خطای درگاه (کد ' . $code . ')');
}


// direct-pay-v1
require_once __DIR__ . '/../pay_direct.php';

// ───────── POST /api/payment/zibal-request ─────────
if ($method === 'POST' && ($id === 'zibal-request'
    || ($id === 'request' && pay_provider() === 'zibal'))) {
    $user = require_role('manager');
    $cid  = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $body    = get_body();
    $purpose = in_array(($body['purpose'] ?? 'wallet'), ['wallet'], true) ? $body['purpose'] : 'wallet';
    $amount  = (int)($body['amount'] ?? 0);
    if ($amount < 1000) json_error('مبلغ نامعتبر است (حداقل ۱۰۰۰ تومان)');

    $cfg = zb_config();
    if (!$cfg['enabled'] || $cfg['merchant'] === '') {
        json_error('درگاه پرداخت فعال نیست. با پشتیبانی تماس بگیرید.', 503);
    }

    db()->prepare("INSERT INTO payments (company_id, license_id, amount, purpose, status)
                   VALUES (?, 0, ?, ?, 'pending')")
        ->execute([$cid, $amount, $purpose]);
    $pid = (int) db()->lastInsertId();

    [$http, $res] = zb_post('request', [
        'merchant'    => $cfg['merchant'],
        'amount'      => $amount * 10,          // تومان → ریال
        'callbackUrl' => 'https://karasanicrm.ir/api/payment/zibal-verify',
        'description' => 'شارژ کیف پول کاراسانی #' . $pid,
        'orderId'     => (string)$pid,
        'mobile'      => $user['phone'] ?? '',
    ]);

    $result  = $res['result']  ?? null;
    $trackId = $res['trackId'] ?? null;

    if ($result != 100 || !$trackId) {
        db()->prepare("UPDATE payments SET status='failed' WHERE id=?")->execute([$pid]);
        error_log('ZIBAL[request] pid=' . $pid . ' result=' . $result);
        json_error(zb_error($result), 502);
    }

    db()->prepare("UPDATE payments SET authority=? WHERE id=?")->execute([$trackId, $pid]);
    json_success([
        'redirect' => 'https://gateway.zibal.ir/start/' . $trackId,
        'trackId'  => $trackId,
    ]);
}


// ───────── GET /api/payment/zibal-verify ─────────  (بازگشت از درگاه — عمومی)
if ($method === 'GET' && $id === 'zibal-verify') {
    $trackId = $_GET['trackId'] ?? '';
    $success = $_GET['success'] ?? '';
    $redir   = 'https://karasanicrm.ir/panel/wallet.html';   // پیش‌فرض

    if ($trackId === '') { header('Location: ' . $redir . '?pay=failed'); exit; }

    $st = db()->prepare("SELECT * FROM payments WHERE authority=? LIMIT 1");
    $st->execute([$trackId]);
    $pay = $st->fetch();
    if (!$pay) { header('Location: ' . $redir . '?pay=failed'); exit; }

    // ═══ direct-pay-v1 — بازگشت به صفحهٔ مرتبط ═══
    // مقصد بازگشت پیامک اعمال شد
    if (($pay['purpose'] ?? '') === 'sms') {
        $redir = 'https://karasanicrm.ir/panel/dash-manager.html';
    }
    if (($pay['purpose'] ?? '') === 'capacity') {
        $m = json_decode((string)($pay['meta'] ?? ''), true);
        $redir = (is_array($m) && ($m['fkey'] ?? '') === 'product')
            ? 'https://karasanicrm.ir/panel/products.html'
            : 'https://karasanicrm.ir/panel/dash-manager.html';
    }
    if ($pay['status'] === 'paid') { header('Location: ' . $redir . '?pay=success'); exit; }

    if ($success !== '1') {
        db()->prepare("UPDATE payments SET status='failed' WHERE id=?")->execute([$pay['id']]);
        header('Location: ' . $redir . '?pay=canceled'); exit;
    }

    // تأیید سمت سرور — هرگز به پارامترهای بازگشتی اعتماد نمی‌کنیم
    $cfg = zb_config();
    [$http, $res] = zb_post('verify', [
        'merchant' => $cfg['merchant'],
        'trackId'  => $trackId,
    ]);

    $result = $res['result'] ?? null;

    // ۱۰۰ = تأیید موفق، ۲۰۱ = قبلاً تأیید شده
    if ($result == 100 || $result == 201) {
        // بررسی تطابق مبلغ — جلوگیری از دستکاری
        $paidRial = (int)($res['amount'] ?? 0);
        $expected = (int)$pay['amount'] * 10;
        if ($paidRial > 0 && $paidRial !== $expected) {
            error_log('ZIBAL[amount_mismatch] pid=' . $pay['id'] .
                      ' expected=' . $expected . ' got=' . $paidRial);
            db()->prepare("UPDATE payments SET status='failed' WHERE id=?")->execute([$pay['id']]);
            header('Location: ' . $redir . '?pay=failed'); exit;
        }

        $ref = $res['refNumber'] ?? null;
        db()->prepare("UPDATE payments SET status='paid', ref_id=? WHERE id=?")
            ->execute([$ref, $pay['id']]);
        payment_apply($pay);
        header('Location: ' . $redir . '?pay=success&ref=' . urlencode((string)$ref)); exit;
    }

    error_log('ZIBAL[verify_fail] pid=' . $pay['id'] . ' result=' . $result);
    db()->prepare("UPDATE payments SET status='failed' WHERE id=?")->execute([$pay['id']]);
    header('Location: ' . $redir . '?pay=failed'); exit;
}


// ───────── GET /api/payment/gateway ─────────  درگاه فعال کدام است
if ($method === 'GET' && $id === 'gateway') {
    require_role('manager', 'superadmin');
    $p = pay_provider();
    $ok = ($p === 'zibal') ? zb_config()['enabled'] : zp_config()['enabled'];
    json_success(['provider' => $p, 'enabled' => $ok]);
}

// ───────── POST /api/payment/request ─────────  (مدیرکل)  body: { purpose, amount }
if ($method === 'POST' && $id === 'request') {
    $user = require_role('manager');
    $cid  = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $body    = get_body();
    $purpose = in_array(($body['purpose'] ?? 'wallet'), ['wallet'], true) ? $body['purpose'] : 'wallet';
    $amount  = (int)($body['amount'] ?? 0);
    if ($amount < 1000) json_error('مبلغ نامعتبر است (حداقل ۱۰۰۰ تومان)');

    $cfg = zp_config();
    if (!$cfg['enabled'] || $cfg['merchant'] === '') {
        // درگاه هنوز فعال نشده — اسکلت آماده است ولی کلید اتصال خالی است
        json_error('درگاه پرداخت هنوز فعال نشده است. لطفاً بعداً تلاش کنید یا با پشتیبانی تماس بگیرید.', 503);
    }

    db()->prepare("INSERT INTO payments (company_id, license_id, amount, purpose, status) VALUES (?, 0, ?, ?, 'pending')")
        ->execute([$cid, $amount, $purpose]);
    $pid = (int) db()->lastInsertId();

    $callback = 'https://karasanicrm.ir/api/payment/verify';
    [$http, $res] = zp_post(zp_api($cfg['sandbox']) . '/pg/v4/payment/request.json', [
        'merchant_id'  => $cfg['merchant'],
        'amount'       => $amount * 10, // تومان → ریال
        'callback_url' => $callback,
        'description'  => 'شارژ کیف پول کاراسانی #' . $pid,
    ]);
    $authority = $res['data']['authority'] ?? null;
    $code      = $res['data']['code'] ?? null;
    if ($code != 100 || !$authority) {
        db()->prepare("UPDATE payments SET status='failed' WHERE id=?")->execute([$pid]);
        $msg = $res['errors']['message'] ?? 'خطا در ایجاد تراکنش درگاه';
        json_error($msg, 502);
    }
    db()->prepare("UPDATE payments SET authority=? WHERE id=?")->execute([$authority, $pid]);
    json_success(['redirect' => zp_startpay($cfg['sandbox'], $authority), 'authority' => $authority]);
}

// ───────── GET /api/payment/verify ─────────  (بازگشت از درگاه — عمومی)  ?Authority=&Status=
if ($method === 'GET' && $id === 'verify') {
    $authority = $_GET['Authority'] ?? '';
    $status    = $_GET['Status'] ?? '';
    $redir     = 'https://karasanicrm.ir/panel/wallet.html';

    if ($authority === '') { header('Location: ' . $redir . '?pay=failed'); exit; }

    $st = db()->prepare("SELECT * FROM payments WHERE authority=? LIMIT 1");
    $st->execute([$authority]);
    $pay = $st->fetch();
    if (!$pay) { header('Location: ' . $redir . '?pay=failed'); exit; }
    if ($pay['status'] === 'paid') { header('Location: ' . $redir . '?pay=success'); exit; }

    if ($status !== 'OK') {
        db()->prepare("UPDATE payments SET status='failed' WHERE id=?")->execute([$pay['id']]);
        header('Location: ' . $redir . '?pay=canceled'); exit;
    }

    $cfg = zp_config();
    [$http, $res] = zp_post(zp_api($cfg['sandbox']) . '/pg/v4/payment/verify.json', [
        'merchant_id' => $cfg['merchant'],
        'amount'      => (int)$pay['amount'] * 10,
        'authority'   => $authority,
    ]);
    $code = $res['data']['code'] ?? null;
    if ($code == 100 || $code == 101) {
        $ref = $res['data']['ref_id'] ?? null;
        db()->prepare("UPDATE payments SET status='paid', ref_id=? WHERE id=?")->execute([$ref, $pay['id']]);
        payment_apply($pay);
        header('Location: ' . $redir . '?pay=success&ref=' . urlencode((string)$ref)); exit;
    }
    db()->prepare("UPDATE payments SET status='failed' WHERE id=?")->execute([$pay['id']]);
    header('Location: ' . $redir . '?pay=failed'); exit;
}

json_error('مسیر یافت نشد', 404);
