<?php
// ═══════════════════════════════════════════════════════════
//  woo_panel.php — مسیرهای پنل برای اتصال ووکامرس (woo-connect-v3)
//
//  برخلاف woo_routes.php که با کلید API افزونه کار می‌کند،
//  این مسیرها با توکن JWT کاربر پنل احراز هویت می‌شوند.
//
//  مسیرها:
//    GET    /api/woo-admin/status     — وضعیت اتصال شرکت
//    POST   /api/woo-admin/setup      — ساخت یا بازتولید کلید
//    PUT    /api/woo-admin/settings   — تنظیمات اتصال
//    DELETE /api/woo-admin/disable    — قطع اتصال
//    GET    /api/woo-admin/customers  — مشتریان سایت
//    GET    /api/woo-admin/unmatched  — اقلام بدون تطابق
//    POST   /api/woo-admin/resolve    — تعیین تکلیف قلم نامشخص
//
//  چندمستاجری: cid همیشه از توکن گرفته می‌شود، نه از ورودی.
// ═══════════════════════════════════════════════════════════


// ───────── GET /api/woo-admin/status ─────────
if ($method === 'GET' && $id === 'status') {
    $user = require_role('manager', 'marketing', 'superadmin');
    $cid  = (int)($user['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $q = db()->prepare("SELECT id, site_url, api_key, status, auto_confirm, sync_stock,
                               last_order_at, last_sync_at, orders_count, created_at
                        FROM woo_integrations WHERE company_id = ? LIMIT 1");
    $q->execute([$cid]);
    $row = $q->fetch();

    // آمار
    $st = db()->prepare("SELECT
            (SELECT COUNT(*) FROM site_customers WHERE company_id = ?)                      AS customers,
            (SELECT COUNT(*) FROM orders WHERE company_id = ? AND source = 'web')           AS orders,
            (SELECT COUNT(*) FROM orders WHERE company_id = ? AND source = 'web' AND status = 'draft') AS pending,
            (SELECT COUNT(*) FROM woo_product_map WHERE company_id = ?)                     AS mapped,
            (SELECT COUNT(*) FROM woo_unmatched_items WHERE company_id = ? AND resolved = 0) AS unmatched");
    $st->execute([$cid, $cid, $cid, $cid, $cid]);

    json_success([
        'connected' => (bool)$row,
        'integration' => $row ? [
            'site_url'      => $row['site_url'],
            'api_key'       => $row['api_key'],
            'status'        => $row['status'],
            'auto_confirm'  => (int)$row['auto_confirm'] === 1,
            'sync_stock'    => (int)$row['sync_stock'] === 1,
            'last_order_at' => $row['last_order_at'],
            'last_sync_at'  => $row['last_sync_at'],
            'orders_count'  => (int)$row['orders_count'],
        ] : null,
        'stats' => $st->fetch(),
    ]);
}


// ───────── POST /api/woo-admin/setup ─────────
// ساخت اتصال تازه یا بازتولید کلید. کلید محرمانه فقط همین
// یک بار برمی‌گردد و بعد از آن فقط هش نگه‌داری می‌شود.
if ($method === 'POST' && $id === 'setup') {
    $user = require_role('manager', 'superadmin');
    $cid  = (int)($user['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b   = get_body();
    $url = trim((string)($b['site_url'] ?? ''));
    if ($url === '') json_error('آدرس سایت را وارد کنید');
    if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
    if (!filter_var($url, FILTER_VALIDATE_URL)) json_error('آدرس سایت معتبر نیست');
    $url = rtrim($url, '/');

    $cr = woo_new_credentials();

    $q = db()->prepare("SELECT id FROM woo_integrations WHERE company_id = ? LIMIT 1");
    $q->execute([$cid]);
    $exists = $q->fetchColumn();

    if ($exists) {
        db()->prepare("UPDATE woo_integrations
                       SET site_url = ?, api_key = ?, api_secret = ?, status = 'active'
                       WHERE id = ? AND company_id = ?")
            ->execute([$url, $cr['api_key'], $cr['secret_hash'], (int)$exists, $cid]);
        $msg = 'کلید جدید ساخته شد — کلید قبلی از این لحظه بی‌اعتبار است';
    } else {
        db()->prepare("INSERT INTO woo_integrations
                       (company_id, site_url, api_key, api_secret)
                       VALUES (?,?,?,?)")
            ->execute([$cid, $url, $cr['api_key'], $cr['secret_hash']]);
        $msg = 'اتصال ساخته شد';
    }

    error_log('WOO[setup] cid=' . $cid . ' by=uid:' . ($user['uid'] ?? '?'));

    json_success([
        'site_url'   => $url,
        'api_key'    => $cr['api_key'],
        'api_secret' => $cr['api_secret'],   // تنها بار نمایش
        'endpoint'   => 'https://karasanicrm.ir/api/woo',
    ], $msg);
}


// ───────── PUT /api/woo-admin/settings ─────────
if ($method === 'PUT' && $id === 'settings') {
    $user = require_role('manager', 'superadmin');
    $cid  = (int)($user['cid'] ?? 0);
    $b    = get_body();

    $q = db()->prepare("SELECT id FROM woo_integrations WHERE company_id = ? LIMIT 1");
    $q->execute([$cid]);
    $iid = $q->fetchColumn();
    if (!$iid) json_error('ابتدا اتصال را بسازید', 404);

    $up = []; $pr = [];
    if (isset($b['auto_confirm'])) { $up[] = 'auto_confirm = ?'; $pr[] = !empty($b['auto_confirm']) ? 1 : 0; }
    if (isset($b['sync_stock']))   { $up[] = 'sync_stock = ?';   $pr[] = !empty($b['sync_stock'])   ? 1 : 0; }
    if (isset($b['site_url'])) {
        $url = trim((string)$b['site_url']);
        if ($url !== '') {
            if (!preg_match('~^https?://~i', $url)) $url = 'https://' . $url;
            if (!filter_var($url, FILTER_VALIDATE_URL)) json_error('آدرس سایت معتبر نیست');
            $up[] = 'site_url = ?'; $pr[] = rtrim($url, '/');
        }
    }
    if (!$up) json_error('داده‌ای برای تغییر نیست');

    $pr[] = (int)$iid; $pr[] = $cid;
    db()->prepare("UPDATE woo_integrations SET " . implode(',', $up)
                . " WHERE id = ? AND company_id = ?")->execute($pr);

    json_success([], 'تنظیمات ذخیره شد');
}


// ───────── DELETE /api/woo-admin/disable ─────────
if ($method === 'DELETE' && $id === 'disable') {
    $user = require_role('manager', 'superadmin');
    $cid  = (int)($user['cid'] ?? 0);

    db()->prepare("UPDATE woo_integrations SET status = 'disabled' WHERE company_id = ?")
        ->execute([$cid]);
    error_log('WOO[disabled] cid=' . $cid . ' by=uid:' . ($user['uid'] ?? '?'));

    json_success([], 'اتصال قطع شد — سایت دیگر نمی‌تواند سفارش بفرستد');
}


// ───────── GET /api/woo-admin/customers ─────────
if ($method === 'GET' && $id === 'customers') {
    $user = require_role('manager', 'marketing', 'superadmin');
    $cid  = (int)($user['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $where = ['company_id = ?']; $params = [$cid];

    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(full_name LIKE ? OR phone LIKE ? OR city LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }
    if (!empty($_GET['province'])) { $where[] = 'province = ?'; $params[] = $_GET['province']; }

    $sql = "SELECT id, full_name, phone, email, province, city, address,
                   orders_count, total_spent, first_order_at, last_order_at
            FROM site_customers WHERE " . implode(' AND ', $where)
         . " ORDER BY last_order_at DESC, id DESC LIMIT 500";
    $st = db()->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    $sum = db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(total_spent),0) AS spent
                          FROM site_customers WHERE company_id = ?");
    $sum->execute([$cid]);

    json_success(['customers' => $rows, 'summary' => $sum->fetch()]);
}


// ───────── GET /api/woo-admin/unmatched ─────────
// اقلامی که در سفارش سایت آمدند ولی محصول متناظرشان پیدا نشد
if ($method === 'GET' && $id === 'unmatched') {
    $user = require_role('manager', 'marketing', 'superadmin');
    $cid  = (int)($user['cid'] ?? 0);

    $st = db()->prepare("SELECT u.*, o.order_no
                         FROM woo_unmatched_items u
                         LEFT JOIN orders o ON o.id = u.order_id
                         WHERE u.company_id = ? AND u.resolved = 0
                         ORDER BY u.id DESC LIMIT 200");
    $st->execute([$cid]);
    json_success(['items' => $st->fetchAll()]);
}


// ───────── POST /api/woo-admin/resolve ─────────
// قلم نامشخص را به یک محصول نگاشت می‌کند تا دفعهٔ بعد خودکار تطبیق شود
if ($method === 'POST' && $id === 'resolve') {
    $user = require_role('manager', 'marketing', 'superadmin');
    $cid  = (int)($user['cid'] ?? 0);
    $b    = get_body();

    $uid = (int)($b['unmatched_id'] ?? 0);
    $pid = (int)($b['product_id'] ?? 0);
    if (!$uid) json_error('قلم مشخص نیست');

    $q = db()->prepare("SELECT * FROM woo_unmatched_items
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $q->execute([$uid, $cid]);
    $item = $q->fetch();
    if (!$item) json_error('قلم یافت نشد', 404);

    // فقط علامت‌گذاری بدون نگاشت
    if (!$pid) {
        db()->prepare("UPDATE woo_unmatched_items SET resolved = 1
                       WHERE id = ? AND company_id = ?")->execute([$uid, $cid]);
        json_success([], 'قلم بررسی‌شده علامت خورد');
    }

    // محصول باید مال همین شرکت باشد
    $p = db()->prepare("SELECT id, sku FROM products
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $p->execute([$pid, $cid]);
    $prod = $p->fetch();
    if (!$prod) json_error('محصول یافت نشد', 404);

    if (!empty($item['woo_id'])) {
        woo_remember_match($cid, (int)$prod['id'], (int)$item['woo_id'],
                           (string)($item['woo_sku'] ?? ''), 'manual');
    }
    db()->prepare("UPDATE woo_unmatched_items SET resolved = 1
                   WHERE id = ? AND company_id = ?")->execute([$uid, $cid]);

    json_success([], 'نگاشت ثبت شد — از این پس خودکار تطبیق می‌شود');
}

json_error('مسیر یافت نشد', 404);
