<?php
// ═══════════════════════════════════════════════════════════
//  GET /api/invoices/{order_id}
//
//  invoice-link-v1 — دو حالت دسترسی:
//    ۱) کارکنان با توکن JWT  → قید company_id اجباری
//    ۲) مشتری با لینک امضاشده → بدون توکن، دادهٔ پالایش‌شده
//
//  پیش از این هیچ قید company_id نبود و هر کاربر لاگین‌شده از هر
//  شرکتی می‌توانست فاکتور و اطلاعات بانکی شرکت دیگر را بخواند.
// ═══════════════════════════════════════════════════════════

// ───────── GET /api/invoices/{order_id}/link ─────────
// invoice-link-v1 — ساخت لینک امضاشده برای یک سفارش موجود.
// کارکنان مجاز شرکت خودشان لینک می‌گیرند تا آن را باز کنند یا
// برای مشتری بفرستند، بدون اینکه توکنشان جایی برود.
if ($method === 'GET' && $id && isset($parts[2]) && $parts[2] === 'link') {
    $oid  = (int)$id;
    $user = require_role('superadmin', 'manager', 'supervisor', 'visitor',
                         'marketing', 'dispatcher', 'accountant');

    $q = db()->prepare("SELECT id, company_id, order_no FROM orders WHERE id = ? LIMIT 1");
    $q->execute([$oid]);
    $o = $q->fetch();
    if (!$o) json_error('سفارش یافت نشد', 404);

    if (($user['role'] ?? '') !== 'superadmin'
        && (int)$o['company_id'] !== (int)($user['cid'] ?? 0))
        json_error('سفارش یافت نشد', 404);

    json_success([
        'url'      => inv_public_url($oid),
        'order_no' => $o['order_no'],
    ]);
}

if ($method === 'GET' && $id) {
    $oid = (int)$id;
    if ($oid <= 0) json_error('سفارش یافت نشد', 404);

    // ── تشخیص حالت دسترسی ──
    $exp      = $_GET['exp'] ?? null;
    $sig      = $_GET['sig'] ?? null;
    $isPublic = ($sig !== null && $exp !== null);

    $user = null;
    if ($isPublic) {
        if (!function_exists('inv_verify') || !inv_verify($oid, $exp, $sig))
            json_error('لینک فاکتور نامعتبر یا منقضی شده است', 403);
    } else {
        $user = require_role('superadmin', 'manager', 'supervisor', 'visitor',
                             'marketing', 'dispatcher', 'accountant', 'warehouse');
    }

    // ── سفارش ──
    $stmt = db()->prepare("
        SELECT o.*,
               s.name as store_name, s.address as store_address,
               s.phone as store_phone, s.buyer_name, s.buyer_phone,
               s.city as store_city, s.area as store_area,
               u.full_name as visitor_name, u.phone as visitor_phone,
               c.name as company_name, c.phone as company_phone,
               c.address as company_address, c.logo as company_logo, c.bank_name, c.bank_owner,
               c.bank_account, c.bank_card, c.bank_sheba, c.color as company_color
        FROM orders o
        LEFT JOIN stores s ON s.id = o.store_id
        LEFT JOIN users u ON u.id = o.user_id
        LEFT JOIN companies c ON c.id = o.company_id
        WHERE o.id = ?
    ");
    $stmt->execute([$oid]);
    $order = $stmt->fetch();
    if (!$order) json_error('سفارش یافت نشد', 404);

    // ── مرز چندمستاجری ──
    // superadmin استثناست؛ بقیه فقط سفارش شرکت خودشان را می‌بینند.
    if (!$isPublic && ($user['role'] ?? '') !== 'superadmin') {
        if ((int)$order['company_id'] !== (int)($user['cid'] ?? 0))
            json_error('سفارش یافت نشد', 404);
    }

    // ── اقلام ──
    $stmt2 = db()->prepare("
        SELECT oi.*, p.name as product_name, p.sku, p.unit
        FROM order_items oi
        LEFT JOIN products p ON p.id = oi.product_id
        WHERE oi.order_id = ?
    ");
    $stmt2->execute([$oid]);
    $order['items'] = $stmt2->fetchAll();

    if ($isPublic) {
        // مشتری فقط اطلاعات فاکتور را می‌بیند — نه پورسانت، نه
        // شناسه‌های داخلی، نه وضعیت‌های عملیاتی.
        $order = inv_strip($order);
        json_success(['order' => $order, 'public' => true]);
    }

    // ── حالت کارکنان ──
    // پورسانت فقط برای نقش‌هایی که واقعاً به آن کار دارند.
    if (!in_array($user['role'], ['superadmin','manager','marketing','supervisor','visitor'], true)) {
        unset($order['commission']);
    }
    json_success(['order' => $order]);
}

json_error('مسیر یافت نشد', 404);
