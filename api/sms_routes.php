<?php
// ═══════════════════════════════════════════════════════════
//  مسیرهای اعتبار پیامک — به pay_direct یا payment ضمیمه می‌شود
// ═══════════════════════════════════════════════════════════

// ───────── GET /api/payment/sms-credit ─────────  وضعیت اعتبار
if ($method === 'GET' && $id === 'sms-credit') {
    $u   = require_role('manager', 'superadmin');
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $st = sms_status($cid);
    $st['presets'] = [500, 1000, 2000, 5000, 10000];
    $st['min']     = (int) get_setting('sms_min_purchase', 100);

    // آخرین تراکنش‌ها
    $q = db()->prepare("SELECT qty, balance_after, reason, amount_paid, created_at
                        FROM sms_credit_log
                        WHERE company_id = ? ORDER BY id DESC LIMIT 10");
    $q->execute([$cid]);
    $st['recent'] = $q->fetchAll();

    // مصرف ۳۰ روز اخیر
    $c = db()->prepare("SELECT COUNT(*) FROM sms_log
                        WHERE company_id = ? AND status = 'sent'
                          AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
    $c->execute([$cid]);
    $st['used_30d'] = (int)$c->fetchColumn();

    json_success($st);
}


// ───────── POST /api/payment/sms-quote ─────────  پیش‌فاکتور
if ($method === 'POST' && $id === 'sms-quote') {
    $u = require_role('manager', 'superadmin');
    $b = get_body();
    $r = sms_quote((int)($b['qty'] ?? 0));
    if (!$r['ok']) json_error($r['error']);
    json_success($r);
}
