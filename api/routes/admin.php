<?php
require_once __DIR__ . '/../factory_reset.php';  // factory-reset-v1
// PUT /api/admin/pricing
if ($method === 'PUT' && $id === 'pricing') {
    $user = require_role('superadmin');
    $body = get_body();
    $free_limit = (int)($body['free_limit'] ?? 10);
    $pack_size  = (int)($body['pack_size']  ?? 10);
    $pack_price = (int)($body['pack_price'] ?? 50000);
    // prodprice-fix-v1 — روی همان سطری که خوانده می‌شود بنویس، نه شناسهٔ ثابت
    $row = db()->query("SELECT id FROM product_pricing ORDER BY id LIMIT 1")->fetch();
    if ($row) {
        db()->prepare("UPDATE product_pricing SET free_limit=?, pack_size=?, pack_price=? WHERE id=?")
            ->execute([$free_limit, $pack_size, $pack_price, (int)$row['id']]);
    } else {
        db()->prepare("INSERT INTO product_pricing (free_limit, pack_size, pack_price) VALUES (?,?,?)")
            ->execute([$free_limit, $pack_size, $pack_price]);
    }
    json_success(['free_limit'=>$free_limit,'pack_size'=>$pack_size,'pack_price'=>$pack_price],'تنظیمات ذخیره شد');
}

// GET /api/admin/pricing
if ($method === 'GET' && $id === 'pricing') {
    $user = require_role('superadmin');
    $pr = db()->query("SELECT * FROM product_pricing LIMIT 1")->fetch();
    json_success(['pricing'=>$pr]);
}

// GET /api/admin/settings — خواندن تنظیمات سیستمی (superadmin)
if ($method === 'GET' && $id === 'settings') {
    $user = require_role('superadmin');
    $rows = db()->query("SELECT skey, svalue FROM system_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    json_success(['settings' => $rows]);
}
// PUT /api/admin/settings — ذخیره یک یا چند تنظیم سیستمی (superadmin)
if ($method === 'PUT' && $id === 'settings') {
    $user = require_role('superadmin');
    $body = get_body();
    $allowed = ['neshan_web_key', 'neshan_service_key',
                'zarinpal_merchant_id', 'zarinpal_enabled', 'zarinpal_sandbox',
                'support_annual_percent', 'grace_period_days',
                'sms_unit_price',
                'freeze_days',
                'sms_central_username', 'sms_central_password', 'sms_central_line',
                'sms_central_enabled', 'sms_otp_bodyid',
                'homa_token', 'homa_sender_id', 'homa_server_type',
                'homa_enabled', 'sms_provider',
                'zibal_merchant', 'zibal_enabled', 'payment_provider'];
    $saved = [];
    foreach ($allowed as $k) {
        if (array_key_exists($k, $body)) {
            $v = trim($body[$k]);
            // نرمال‌سازی مقادیر عددی (کلمپ در بازه مجاز)
            if ($k === 'support_annual_percent') { $v = (string) max(0, min(100, (int)$v)); }
            if ($k === 'grace_period_days')      { $v = (string) max(0, min(365, (int)$v)); }
            if ($k === 'freeze_days')            { $v = (string) max(0, min(365, (int)$v)); }
            if ($k === 'sms_unit_price')         { $v = (string) max(0, (int)$v); }
            db()->prepare("INSERT INTO system_settings (skey, svalue) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)")
               ->execute([$k, $v]);
            $saved[] = $k;
        }
    }
    if (empty($saved)) json_error('داده‌ای برای ذخیره نبود');
    json_success(['saved' => $saved], 'تنظیمات ذخیره شد');
}

// ═══ homa-sms-admin-v1 — endpointهای پیامک هما ═══

// GET /api/admin/sms/verify — بررسی توکن و اعتبار
if ($method === 'GET' && $id === 'sms' && ($parts[2] ?? '') === 'verify') {
    require_role('superadmin');
    require_once __DIR__ . '/../homa_sms.php';

    $v = homa_check_token();
    if (!$v['ok']) json_error($v['error'], 400);

    $scopes = $v['data']['scopes'] ?? [];
    $out = [
        'verify' => [
            'portalCode' => $v['data']['portalCode'] ?? null,
            'canSend'    => in_array('messaging:send', $scopes, true),
        ],
        'credit' => [],
    ];
    $c = homa_credit();
    if ($c['ok']) $out['credit'] = $c['data'];
    json_success($out);
}

// GET /api/admin/sms/numbers — فهرست خطوط ارسال
if ($method === 'GET' && $id === 'sms' && ($parts[2] ?? '') === 'numbers') {
    require_role('superadmin');
    require_once __DIR__ . '/../homa_sms.php';

    $token = homa_setting('homa_token');
    if (!$token) json_error('توکن هما تنظیم نشده است', 400);

    $ch = curl_init('https://www.HomaCRM.com/api/v1/external/messaging/numbers');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_HTTPHEADER     => ['Authorization: ' . $token, 'Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $j = json_decode($raw, true);

    if (!is_array($j) || empty($j['success'])) {
        json_error($j['error']['message'] ?? 'دریافت خطوط ناموفق بود', 400);
    }

    $rows = [];
    foreach ((array)($j['data'] ?? []) as $r) {
        if (!is_array($r)) continue;
        $rows[] = [
            'id'     => $r['id'] ?? $r['senderId'] ?? null,
            'number' => $r['number'] ?? $r['title'] ?? '—',
        ];
    }
    json_success(['numbers' => $rows]);
}

// POST /api/admin/sms/test — ارسال پیامک آزمایشی
if ($method === 'POST' && $id === 'sms' && ($parts[2] ?? '') === 'test') {
    require_role('superadmin');
    require_once __DIR__ . '/../homa_sms.php';

    $b = get_body();
    $mobile = trim((string)($b['mobile'] ?? ''));
    if ($mobile === '') json_error('شماره موبایل الزامی است');

    $code = random_int(100000, 999999);
    $r = homa_send_sms($mobile, 'کد آزمایشی کاراسانی: ' . $code);

    if (!$r['ok']) json_error($r['error'], 400);
    json_success(['messageId' => $r['id'], 'code' => $code], 'ارسال شد');
}


// ═══ admin-user-pick-v1 ═══
// فهرست کاربران فعال هر نقش، تا رابط بتواند بپرسد کدام کاربر.
// بدون این، سرور مجبور بود خودسرانه یکی را بردارد.
if ($method === 'GET' && $id === 'staff') {
    require_role('superadmin');
    $company_id = (int)($parts[2] ?? 0);
    if (!$company_id) json_error('شناسه شرکت الزامی است');

    $q = db()->prepare("SELECT id, role, username, full_name, phone
                        FROM users
                        WHERE company_id = ? AND status = 'active'
                        ORDER BY role, full_name, id");
    $q->execute([$company_id]);

    $out = [];
    foreach ($q->fetchAll() as $u) {
        $r = $u['role'];
        if (!isset($out[$r])) $out[$r] = [];
        $out[$r][] = [
            'id'        => (int)$u['id'],
            'username'  => $u['username'],
            'full_name' => $u['full_name'] ?: $u['username'],
            'phone'     => $u['phone'],
        ];
    }
    json_success(['staff' => (object)$out]);
}


if ($method === 'POST' && $id === 'impersonate') {
    require_role('superadmin');
    $company_id = (int)($parts[2] ?? 0);
    if (!$company_id) json_error('شناسه شرکت الزامی است');
    $body = get_body();
    $role = trim($body['role'] ?? 'manager');
    $allowedRoles = ['manager', 'marketing', 'supervisor', 'warehouse', 'dispatcher', 'accountant', 'visitor', 'driver'];
    if (!in_array($role, $allowedRoles, true)) json_error('نقش نامعتبر است');
    // ═══ admin-user-pick-v1 ═══
    // اگر user_id آمد همان کاربر، با بررسی شرکت و نقش و فعال بودن
    // در یک کوئری. اگر نیامد و بیش از یک کاربر بود، خطا می‌دهیم
    // به جای برداشتن قدیمی‌ترین.
    $sel = "SELECT u.*, c.name AS company_name, c.slug, c.color, c.logo
            FROM users u JOIN companies c ON c.id = u.company_id
            WHERE u.company_id = ? AND u.role = ? AND u.status = 'active'";

    $uidWant = (int)($body['user_id'] ?? 0);

    if ($uidWant > 0) {
        $stmt = db()->prepare($sel . " AND u.id = ? LIMIT 1");
        $stmt->execute([$company_id, $role, $uidWant]);
        $target = $stmt->fetch();
        // «یافت نشد» عمدی است تا وجود کاربر شرکت دیگر لو نرود
        if (!$target) json_error('کاربر یافت نشد', 404);
    } else {
        $stmt = db()->prepare($sel . " ORDER BY u.full_name, u.id");
        $stmt->execute([$company_id, $role]);
        $all = $stmt->fetchAll();
        if (count($all) > 1)
            json_error('چند کاربر فعال با این نقش هست؛ یکی را انتخاب کنید', 409);
        $target = $all ? $all[0] : null;
    }

    if (!$target) json_error('کاربر فعالی با این نقش در این شرکت یافت نشد', 404);
    $token = generate_token($target['id'], $role, $company_id);
    $user = ['id'=>$target['id'],'uid'=>$target['id'],'username'=>$target['username'],'full_name'=>($target['full_name']?:$target['username']),'phone'=>$target['phone'],'role'=>$role,'cid'=>$company_id];
    $company = ['id'=>$company_id,'name'=>$target['company_name'],'slug'=>$target['slug'],'color'=>($target['color']?:'#10B981'),'logo'=>$target['logo']];
    json_success(['token'=>$token,'user'=>$user,'company'=>$company,'slug'=>$target['slug'],'role'=>$role], 'توکن ورود ساخته شد');
}
json_error('مسیر یافت نشد', 404);
