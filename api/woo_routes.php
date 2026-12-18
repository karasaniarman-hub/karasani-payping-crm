<?php
// ═══════════════════════════════════════════════════════════
//  woo_routes.php — اندپوینت‌های افزونهٔ ووکامرس  (woo-connect-v2)
//
//  همهٔ مسیرها با کلید API افزونه احراز هویت می‌شوند، نه توکن JWT.
//  woo_auth() شرکت را از روی کلید تشخیص می‌دهد، پس هیچ مسیری
//  نمی‌تواند به دادهٔ شرکت دیگری برسد.
//
//  مسیرها:
//    GET  /api/woo/ping      — تست اتصال
//    GET  /api/woo/products  — فهرست محصولات برای نگاشت اولیه
//    GET  /api/woo/stock     — موجودی برای همگام‌سازی
//    POST /api/woo/order     — دریافت سفارش از سایت
//    GET  /api/woo/catalog   — کاتالوگ کامل برای نگاشت اولیه
//    POST /api/woo/map       — ثبت نگاشتی که افزونه پیدا کرده
// ═══════════════════════════════════════════════════════════


// ───────── GET /api/woo/ping ─────────
if ($method === 'GET' && $id === 'ping') {
    $w = woo_auth();
    db()->prepare("UPDATE woo_integrations SET last_sync_at = NOW() WHERE id = ?")
        ->execute([(int)$w['id']]);

    json_success([
        'company'      => $w['company_name'],
        'company_id'   => (int)$w['company_id'],
        'auto_confirm' => (int)$w['auto_confirm'] === 1,
        'sync_stock'   => (int)$w['sync_stock'] === 1,
        'server_time'  => date('Y-m-d H:i:s'),
    ], 'اتصال برقرار است');
}


// ───────── GET /api/woo/products ─────────
// فهرست محصولات فعال برای نگاشت اولیه در افزونه
if ($method === 'GET' && $id === 'products') {
    $w   = woo_auth();
    $cid = (int)$w['company_id'];

    $q = db()->prepare("SELECT p.id, p.name, p.sku, p.price, p.unit, p.stock,
                               m.woo_id
                        FROM products p
                        LEFT JOIN woo_product_map m
                               ON m.product_id = p.id AND m.company_id = p.company_id
                        WHERE p.company_id = ? AND p.status = 'active'
                        ORDER BY p.name");
    $q->execute([$cid]);

    $rows = array_map(fn($r) => [
        'id'      => (int)$r['id'],
        'name'    => $r['name'],
        'sku'     => $r['sku'],
        'price'   => (int)$r['price'],
        'unit'    => $r['unit'],
        'stock'   => (int)$r['stock'],
        'woo_id'  => $r['woo_id'] !== null ? (int)$r['woo_id'] : null,
        'mapped'  => $r['woo_id'] !== null,
    ], $q->fetchAll());

    json_success(['products' => $rows, 'count' => count($rows)]);
}


// ───────── GET /api/woo/stock ─────────
// موجودی محصولات نگاشت‌شده. افزونه این را روی سایت می‌نشاند.
if ($method === 'GET' && $id === 'stock') {
    $w   = woo_auth();
    $cid = (int)$w['company_id'];

    if ((int)$w['sync_stock'] !== 1)
        json_success(['items' => [], 'sync_disabled' => true], 'همگام‌سازی موجودی خاموش است');

    $items = woo_stock_payload($cid, 2000);
    db()->prepare("UPDATE woo_integrations SET last_sync_at = NOW() WHERE id = ?")
        ->execute([(int)$w['id']]);

    json_success(['items' => $items, 'count' => count($items),
                  'synced_at' => date('Y-m-d H:i:s')]);
}


// ───────── POST /api/woo/order ─────────
// دریافت سفارش از سایت مستاجر
if ($method === 'POST' && $id === 'order') {
    $w   = woo_auth();
    $cid = (int)$w['company_id'];
    $b   = get_body();

    // ── اعتبارسنجی ورودی ──
    $wooOrderId = (int)($b['woo_order_id'] ?? 0);
    if ($wooOrderId <= 0) json_error('شمارهٔ سفارش ووکامرس ارسال نشده است');

    $items = $b['items'] ?? [];
    if (!is_array($items) || !count($items)) json_error('سفارش بدون قلم است');

    // ── سفارش تکراری: همان را برگردان، دوباره نساز ──
    // افزونه ممکن است در قطعی شبکه دوباره تلاش کند.
    $dup = db()->prepare("SELECT id, order_no FROM orders
                          WHERE company_id = ? AND woo_order_id = ? LIMIT 1");
    $dup->execute([$cid, $wooOrderId]);
    if ($prev = $dup->fetch()) {
        json_success([
            'id'        => (int)$prev['id'],
            'order_no'  => $prev['order_no'],
            'duplicate' => true,
        ], 'این سفارش قبلاً ثبت شده بود');
    }

    // ── مشتری ──
    $cust    = is_array($b['customer'] ?? null) ? $b['customer'] : [];
    $custId  = woo_upsert_customer($cid, $cust);

    // ── نوع تسویهٔ CRM و وضعیت پرداخت سایت ──
    // «online» روش تسویهٔ CRM نیست؛ وضعیت پرداخت سایت جداگانه در woo_paid نگهداری می‌شود.
    $paid    = !empty($b['paid']);
    $payType = 'cash';
    $province  = trim((string)($cust['province'] ?? '')) ?: null;

    // ── اقلام ──
    $storeId = woo_system_store($cid);
    $userId  = woo_system_user($cid);
    $rows    = [];
    $unmatched = [];
    $total   = 0;

    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $qty = (int)($it['qty'] ?? 0);
        if ($qty <= 0) continue;

        // قیمت از سایت می‌آید — پول همان گرفته شده
        $price = (int) round((float)($it['price'] ?? 0));
        $p     = woo_match_product($cid, $it);

        if (!$p) {
            // سفارش مشتری به‌خاطر یک قلم ناشناس رد نمی‌شود
            $unmatched[] = [
                'woo_id' => (int)($it['woo_id'] ?? 0),
                'sku'    => (string)($it['sku'] ?? ''),
                'name'   => (string)($it['name'] ?? 'کالای نامشخص'),
                'qty'    => $qty,
                'price'  => $price,
            ];
            continue;
        }

        $line   = $price * $qty;
        $total += $line;
        $rows[] = ['pid' => (int)$p['id'], 'qty' => $qty,
                   'price' => $price, 'line' => $line,
                   'kcrm_price' => (int)$p['price']];
    }

    if (!count($rows) && !count($unmatched))
        json_error('هیچ قلم معتبری در سفارش نبود');

    $shipping = (int) round((float)($b['shipping_cost'] ?? 0));
    $discount = (int) round((float)($b['discount'] ?? 0));
    $final    = max(0, $total - $discount) + $shipping;

    // ── یادداشت: اختلاف قیمت و اقلام ناشناس ──
    $notes = [];
    if (!empty($b['note'])) $notes[] = trim((string)$b['note']);
    foreach ($rows as $r) {
        if ($r['kcrm_price'] > 0 && $r['kcrm_price'] !== $r['price']) {
            $notes[] = 'اختلاف قیمت: سایت ' . number_format($r['price'])
                     . ' / سامانه ' . number_format($r['kcrm_price']);
        }
    }
    foreach ($unmatched as $u) {
        $notes[] = 'کالای نامشخص: ' . $u['name'] . ' × ' . $u['qty'];
    }

    // ── ثبت ──
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();

    try {
        $orderNo = generate_order_no($cid);
        $wid     = function_exists('resolve_order_warehouse')
                 ? (resolve_order_warehouse($cid, 0, $province) ?: null) : null;

        // status='draft' → تأیید سرپرست فروش الزامی است
        $pdo->prepare("INSERT INTO orders
                (company_id, user_id, store_id, order_no,
                 total_amount, discount, final_amount, shipping_cost,
                 note, province, warehouse_id, status, delivery_status,
                 payment_type, source, site_customer_id, woo_order_id, woo_paid,
                 ship_name, ship_phone, ship_address, ship_city, ship_postal)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,'draft','pending',?,'web',?,?,?,?,?,?,?,?)")
            ->execute([
                $cid, $userId, $storeId, $orderNo,
                $total, $discount, $final, $shipping,
                $notes ? implode(' | ', $notes) : null,
                $province, $wid,
                $payType, $custId, $wooOrderId, $paid ? 1 : 0,
                (string)($cust['full_name'] ?? '') ?: null,
                woo_norm_phone((string)($cust['phone'] ?? '')) ?: null,
                (string)($cust['address'] ?? '') ?: null,
                (string)($cust['city'] ?? '') ?: null,
                (string)($cust['postal_code'] ?? '') ?: null,
            ]);
        $oid = (int)$pdo->lastInsertId();

        // ═══ cost-at-sale-v1 ═══
        // بهای تمام‌شده در لحظهٔ فروش قفل می‌شود تا سود سفارش‌های
        // گذشته با تغییر بعدی قیمت خرید جابه‌جا نشود.
        $cst = $pdo->prepare("SELECT cost_price FROM products
                              WHERE id = ? AND company_id = ? LIMIT 1");
        $ins = $pdo->prepare("INSERT INTO order_items
                (order_id, product_id, qty, unit_price, total_price, cost_at_sale)
                VALUES (?,?,?,?,?,?)");
        foreach ($rows as $r) {
            $cst->execute([$r['pid'], $cid]);
            $cv = $cst->fetchColumn();
            $ins->execute([$oid, $r['pid'], $r['qty'], $r['price'], $r['line'],
                           $cv !== false ? (int)$cv : null]);
        }

        // اقلام ناشناس برای تعیین تکلیف سرپرست
        if ($unmatched) {
            $iu = $pdo->prepare("INSERT INTO woo_unmatched_items
                    (company_id, order_id, woo_id, woo_sku, name, qty, unit_price)
                    VALUES (?,?,?,?,?,?,?)");
            foreach ($unmatched as $u)
                $iu->execute([$cid, $oid, $u['woo_id'] ?: null,
                              $u['sku'] ?: null, $u['name'], $u['qty'], $u['price']]);
        }

        // آمار
        $pdo->prepare("UPDATE site_customers
                       SET orders_count = orders_count + 1,
                           total_spent  = total_spent + ?,
                           last_order_at = NOW()
                       WHERE id = ? AND company_id = ?")
            ->execute([$final, $custId, $cid]);

        $pdo->prepare("UPDATE woo_integrations
                       SET orders_count = orders_count + 1, last_order_at = NOW()
                       WHERE id = ?")
            ->execute([(int)$w['id']]);

        if ($own) $pdo->commit();

    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('WOO[order_fail] cid=' . $cid . ' woo=' . $wooOrderId . ' ' . $e->getMessage());
        json_error('ثبت سفارش ناموفق بود', 500);
    }

    // ── اطلاع‌رسانی به سرپرست فروش ──
    // بیرون از تراکنش: اگر پیامک نرود، سفارش نباید برگردد.
    $sms = woo_notify_order($cid, $orderNo, $cust['full_name'] ?? '', $final, count($unmatched));

    json_success([
        'id'          => $oid,
        'order_no'    => $orderNo,
        'total'       => $total,
        'final'       => $final,
        'items'       => count($rows),
        'unmatched'   => count($unmatched),
        'notified'    => $sms,
        'status'      => 'draft',
    ], 'سفارش ثبت شد و در انتظار تأیید سرپرست فروش است');
}


// ───────── GET /api/woo/catalog ─────────
// کاتالوگ کامل محصولات فعال، مستقل از جدول نگاشت.
//
// چرا لازم شد: مسیر /stock فقط محصولات نگاشت‌شده را می‌داد و جدول
// نگاشت تا رسیدن اولین سفارش خالی می‌ماند. یعنی همگام‌سازی روز اول
// هیچ‌وقت شروع نمی‌شد. افزونه اکنون از اینجا شروع می‌کند.
//
// عمداً به sync_stock مقید نیست: نگاشت باید حتی وقتی همگام‌سازی
// موجودی خاموش است هم بتواند ساخته شود.
if ($method === 'GET' && $id === 'catalog') {
    $w   = woo_auth();
    $cid = (int)$w['company_id'];

    $items = woo_catalog_payload($cid, 2000);

    db()->prepare("UPDATE woo_integrations SET last_sync_at = NOW() WHERE id = ?")
        ->execute([(int)$w['id']]);

    json_success([
        'items'      => $items,
        'count'      => count($items),
        'sync_stock' => (int)$w['sync_stock'] === 1,   // آیا اجازهٔ نشاندن مقادیر هست
        'synced_at'  => date('Y-m-d H:i:s'),
    ]);
}


// ───────── POST /api/woo/map ─────────
// افزونه بعد از تطبیق SKU، نگاشت را برمی‌گرداند تا دفعهٔ بعد
// مسیر /stock مستقیم کار کند.
//
// بدنه:  { "pairs": [ {"product_id":12, "woo_id":345, "sku":"A-1"}, ... ] }
if ($method === 'POST' && $id === 'map') {
    $w   = woo_auth();
    $cid = (int)$w['company_id'];
    $b   = get_body();

    $pairs = $b['pairs'] ?? $b['items'] ?? null;
    if (!is_array($pairs))
        json_error('فهرست نگاشت ارسال نشده است');

    if (count($pairs) > 2000)
        json_error('فهرست نگاشت بیش از حد بزرگ است');

    // مالکیت محصول داخل woo_save_map بررسی می‌شود؛ company_id از
    // کلید API می‌آید نه از بدنه، پس افزونه نمی‌تواند شرکت را جا بزند.
    $res = woo_save_map($cid, $pairs);

    json_success([
        'saved'   => $res['saved'],
        'skipped' => $res['skipped'],
        'invalid' => $res['invalid'],
    ], $res['saved'] . ' محصول نگاشت شد');
}


json_error('مسیر یافت نشد', 404);
