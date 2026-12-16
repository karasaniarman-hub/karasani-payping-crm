<?php
// ═══════════════════════════════════════════════════════════
//  نظارت مدیرکل — Karasani CRM
//
//  مدیرکل می‌تواند وارد پنل سرپرست‌های شرکت خودش شود.
//  توکن نظارتی نشان‌دار است تا در لاگ قابل ردیابی باشد.
// ═══════════════════════════════════════════════════════════

/** نقش‌هایی که مدیرکل می‌تواند پنلشان را ببیند */
// ═══ supervise-users-v1 — ویزیتور و راننده اضافه شدند ═══
const SV_ROLES = ['marketing', 'dispatcher', 'warehouse', 'supervisor', 'accountant',
                  'visitor', 'driver'];

/** صفحهٔ داشبورد هر نقش */
const SV_DASH = [
    'marketing'  => 'dash-sales.html',
    'dispatcher' => 'dash-dispatch.html',
    'warehouse'  => 'dash-warehouse.html',
    'supervisor' => 'dash-ads.html',
    'accountant' => 'dash-accounting.html',
    // ویزیتور و راننده اپ جدا دارند، نه صفحهٔ پنل
    'visitor'    => '/visitor/',
    'driver'     => '/driver/',
];

/**
 * ═══ supervise-users-v1 ═══
 * هر اپ کلید ذخیره‌سازی خودش را دارد. پیش از این رابط همیشه در
 * کلید پنل می‌نوشت، پس ورود به اپ ویزیتور یا راننده کار نمی‌کرد.
 *
 * نتیجهٔ جانبی: ورود به این دو اپ توکن پنل مدیرکل را دست نمی‌زند،
 * پس بازگشت با رفتن به /panel/ بدون ورود دوباره ممکن است.
 */
const SV_STORE = [
    'visitor' => ['token' => 'kcrm_app_token',
                  'user'  => 'kcrm_app_user',
                  'company' => 'kcrm_app_company'],
    'driver'  => ['token' => 'kcrm_drv_token',
                  'user'  => 'kcrm_drv_user',
                  'company' => 'kcrm_drv_company'],
];

/** کلیدهای پیش‌فرض برای نقش‌هایی که در پنل کار می‌کنند */
if (!function_exists('sv_store')) {
function sv_store(string $role): array {
    return SV_STORE[$role] ?? ['token' => 'kcrm_panel_token',
                               'user'  => 'kcrm_panel_user',
                               'company' => 'kcrm_panel_company'];
}
}


// ───────── GET /api/supervise/panels ─────────  فهرست پنل‌های قابل نظارت
if ($method === 'GET' && $id === 'panels') {
    $u   = require_role('manager', 'superadmin');
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['panels' => []]);

    // ═══ supervise-users-v1 ═══
    // فهرست کاربران هر نقش برگردانده می‌شود، نه فقط تعداد. بدون
    // این، رابط نمی‌تواند بپرسد کدام کاربر — و سرور مجبور بود
    // خودسرانه یکی را بردارد.
    $out = [];
    foreach (SV_ROLES as $r) {
        $q = db()->prepare("SELECT id, username, full_name, phone
                            FROM users
                            WHERE company_id = ? AND role = ? AND status = 'active'
                            ORDER BY full_name, id");
        $q->execute([$cid, $r]);
        $rows = $q->fetchAll();

        $list = [];
        foreach ($rows as $x) {
            $list[] = [
                'id'        => (int)$x['id'],
                'username'  => $x['username'],
                'full_name' => $x['full_name'] ?: $x['username'],
                'phone'     => $x['phone'],
            ];
        }
        $n = count($list);

        $out[] = [
            'role'  => $r,
            'label' => role_label($r),
            'dash'  => SV_DASH[$r] ?? 'dashboard.html',
            'users' => $n,          // سازگاری با رابط قدیمی
            'list'  => $list,
            'ready' => $n > 0,
        ];
    }
    json_success(['panels' => $out]);
}


// ───────── POST /api/supervise/enter ─────────  ورود به پنل سرپرست
if ($method === 'POST' && $id === 'enter') {
    $u   = require_role('manager', 'superadmin');
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b    = get_body();
    $role = trim((string)($b['role'] ?? ''));

    if (!in_array($role, SV_ROLES, true)) json_error('نقش نامعتبر است');

    // ═══ supervise-users-v1 ═══
    // اگر user_id آمد، همان کاربر — با بررسی شرکت و نقش و فعال
    // بودن در یک کوئری. اگر نیامد و بیش از یک کاربر بود، خطا
    // می‌دهیم به جای انتخاب خودسرانه.
    $uidWant = (int)($b['user_id'] ?? 0);

    if ($uidWant > 0) {
        $q = db()->prepare("SELECT id, username, full_name, phone
                            FROM users
                            WHERE id = ? AND company_id = ? AND role = ?
                              AND status = 'active' LIMIT 1");
        $q->execute([$uidWant, $cid, $role]);
        $t = $q->fetch();
        // پیام «یافت نشد» عمدی است تا وجود کاربر شرکت دیگر لو نرود
        if (!$t) json_error('کاربر یافت نشد', 404);
    } else {
        $q = db()->prepare("SELECT id, username, full_name, phone
                            FROM users
                            WHERE company_id = ? AND role = ? AND status = 'active'
                            ORDER BY full_name, id");
        $q->execute([$cid, $role]);
        $all = $q->fetchAll();
        if (count($all) > 1)
            json_error('چند کاربر با نقش «' . role_label($role)
                     . '» هست؛ یکی را انتخاب کنید', 409);
        $t = $all ? $all[0] : null;
    }

    if (!$t) json_error('کاربر فعالی با نقش «' . role_label($role) . '» تعریف نشده است', 404);

    // توکن نظارتی
    $token = generate_token((int)$t['id'], $role, $cid);

    // ثبت در لاگ امنیتی
    try {
        db()->prepare("INSERT INTO security_log
            (company_id, user_id, event, detail, ip, uri)
            VALUES (?,?,?,?,?,?)")
            ->execute([
                $cid, (int)$u['uid'], 'supervise',
                'مدیرکل وارد پنل ' . role_label($role) . ' شد (کاربر #' . $t['id'] . ')',
                $_SERVER['REMOTE_ADDR'] ?? null,
                mb_substr($_SERVER['REQUEST_URI'] ?? '', 0, 255),
            ]);
    } catch (Exception $e) { /* جدول نیست */ }

    error_log(sprintf('SUPERVISE manager=%s company=%d → role=%s user=%d',
        $u['uid'], $cid, $role, $t['id']));

    json_success([
        'token' => $token,
        'user'  => [
            'id'   => (int)$t['id'],  'uid'  => (int)$t['id'],
            'username'  => $t['username'],
            'full_name' => $t['full_name'] ?: $t['username'],
            'phone' => $t['phone'],   'role' => $role,
            'cid'   => $cid,
            'supervised_by' => (int)$u['uid'],
        ],
        'dash'  => SV_DASH[$role] ?? 'dashboard.html',
        'store' => sv_store($role),     // supervise-users-v1
        'label' => role_label($role),
    ], 'ورود به پنل ' . role_label($role));
}


// ───────── GET /api/supervise/apps ─────────  لینک دانلود اپ‌ها
if ($method === 'GET' && $id === 'apps') {
    $u = require_role('manager', 'superadmin', 'marketing', 'dispatcher');

    json_success(['apps' => [
        [
            'key'   => 'visitor',
            'label' => 'اپلیکیشن ویزیتور',
            'desc'  => 'ثبت سفارش، بازدید و مسیریابی',
            'web'   => '/visitor/',
            'apk'   => get_setting('apk_visitor_url', ''),
        ],
        [
            'key'   => 'driver',
            'label' => 'اپلیکیشن راننده',
            'desc'  => 'مسیر تحویل و ثبت تحویل کالا',
            'web'   => '/driver/',
            'apk'   => get_setting('apk_driver_url', ''),
        ],
        // woo-connect-v3 — افزونهٔ اتصال فروشگاه اینترنتی
        [
            'key'   => 'woo',
            'label' => 'افزونهٔ ووکامرس',
            'desc'  => 'اتصال فروشگاه اینترنتی به سامانه',
            'web'   => '/panel/wooconnect.html',
            'apk'   => '/downloads/karasani-connect.zip',
        ],
    ]]);
}
