<?php
// $method, $parts, $id از index.php می‌آیند
// کیف پول: نمایش موجودی/تراکنش‌ها برای مدیرکل، مدیریت و شارژ دستی برای سوپرادمین.
$sub = $parts[2] ?? null;

// ───────── GET /api/wallet/my ─────────  (مدیرکل: کیف پول شرکت خودش)
if ($method === 'GET' && $id === 'my') {
    $user = require_role('manager');
    $cid  = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $balance = wallet_balance($cid);
    $price   = sms_unit_price();

    $tx = db()->prepare("SELECT type, amount, balance_after, reason, created_at
                         FROM wallet_transactions WHERE company_id = ? ORDER BY id DESC LIMIT 30");
    $tx->execute([$cid]);

    $sms = db()->prepare("SELECT kind, event_key, phone, status, cost, created_at
                          FROM sms_log WHERE company_id = ? ORDER BY id DESC LIMIT 30");
    $sms->execute([$cid]);

    // آمار ماه جاری
    $stat = db()->prepare("SELECT COUNT(*) c, COALESCE(SUM(cost),0) s
                           FROM sms_log WHERE company_id = ? AND status='sent'
                           AND created_at >= (NOW() - INTERVAL 30 DAY)");
    $stat->execute([$cid]);
    $m = $stat->fetch();

    json_success([
        'balance'      => $balance,
        'unit_price'   => $price,
        'sms_estimate' => $price > 0 ? intdiv($balance, $price) : null, // تعداد پیامک قابل ارسال با موجودی فعلی
        'month_count'  => (int)($m['c'] ?? 0),
        'month_cost'   => (int)($m['s'] ?? 0),
        'transactions' => $tx->fetchAll(),
        'sms'          => $sms->fetchAll(),
    ]);
}

// ───────── GET /api/wallet/company/{cid} ─────────  (سوپرادمین)
if ($method === 'GET' && $id === 'company' && $sub) {
    require_role('superadmin');
    $cid = (int)$sub;

    $chk = db()->prepare("SELECT id, name, wallet_balance FROM companies WHERE id = ?");
    $chk->execute([$cid]);
    $co = $chk->fetch();
    if (!$co) json_error('شرکت یافت نشد', 404);

    $tx = db()->prepare("SELECT type, amount, balance_after, reason, ref, created_at
                         FROM wallet_transactions WHERE company_id = ? ORDER BY id DESC LIMIT 50");
    $tx->execute([$cid]);

    $sms = db()->prepare("SELECT kind, event_key, phone, status, cost, created_at
                          FROM sms_log WHERE company_id = ? ORDER BY id DESC LIMIT 50");
    $sms->execute([$cid]);

    json_success([
        'company_id'   => $cid,
        'company_name' => $co['name'],
        'balance'      => (int)$co['wallet_balance'],
        'unit_price'   => sms_unit_price(),
        'transactions' => $tx->fetchAll(),
        'sms'          => $sms->fetchAll(),
    ]);
}

// ───────── POST /api/wallet/topup ─────────  (سوپرادمین: شارژ دستی)
// body: { company_id, amount, reason }
if ($method === 'POST' && $id === 'topup') {
    $admin = require_role('superadmin');
    $body  = get_body();
    $cid    = (int)($body['company_id'] ?? 0);
    $amount = (int)($body['amount'] ?? 0);
    $reason = trim($body['reason'] ?? '');
    if (!$cid)          json_error('شرکت الزامی است');
    if ($amount === 0)  json_error('مبلغ نامعتبر است');
    if ($amount > 100000000000) json_error('مبلغ بیش از حد مجاز است');

    $type = $amount > 0 ? 'topup' : 'adjust';
    if ($reason === '') $reason = $amount > 0 ? 'شارژ دستی توسط ادمین' : 'اصلاح دستی توسط ادمین';

    $res = wallet_topup($cid, $amount, $reason, $admin['uid'] ?? null, $type, 'admin');
    if (!$res['ok']) {
        json_error($res['reason'] === 'company_not_found' ? 'شرکت یافت نشد' : 'خطا در ثبت شارژ', 400);
    }
    json_success(['balance' => $res['balance']], 'کیف پول به‌روزرسانی شد');
}

json_error('مسیر یافت نشد', 404);
