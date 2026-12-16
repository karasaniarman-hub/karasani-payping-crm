<?php
// ═══════════════════════════════════════════════════════════
//  روت اپ راننده — Karasani CRM
//  متغیرهای $method, $parts, $id از index.php می‌آیند.
//  مسیرها:
//    GET  /api/driver/today                 خلاصه روز + مسیر جاری
//    GET  /api/driver/route/{rid}           جزئیات مسیر و توقف‌ها
//    GET  /api/driver/stop/{item_id}        جزئیات یک توقف + اقلام
//    POST /api/driver/route/{rid}/start     شروع مسیر
//    POST /api/driver/stop/{item_id}/start  حرکت به سمت توقف
//    POST /api/driver/stop/{item_id}/deliver  ثبت تحویل
//    POST /api/driver/stop/{item_id}/fail   ثبت عدم تحویل
//    POST /api/driver/location              ثبت موقعیت زنده
//    GET  /api/driver/orders                سفارش‌های اختصاص‌یافته (تب دوم)
//    GET  /api/driver/history?date=         تاریخچه
// ═══════════════════════════════════════════════════════════

$sub = $parts[2] ?? null;
$act = $parts[3] ?? null;

/** راننده فعلی؛ مدیر و سرپرست پخش هم برای آزمایش مجازند. */
function drv_user() {
    return require_role('driver', 'dispatcher', 'manager', 'superadmin');
}

/** بررسی مالکیت توقف: راننده فقط به توقف‌های مسیر خودش دسترسی دارد. */
function drv_own_stop(array $u, int $itemId): array {
    $q = db()->prepare(
        "SELECT di.*, dr.driver_id, dr.company_id, dr.id AS route_id, dr.route_date
         FROM delivery_items di
         JOIN delivery_routes dr ON dr.id = di.route_id
         WHERE di.id = ? LIMIT 1"
    );
    $q->execute([$itemId]);
    $row = $q->fetch();
    if (!$row) json_error('توقف یافت نشد', 404);
    if ((int)$row['company_id'] !== (int)$u['cid']) json_error('دسترسی ندارید', 403);
    if ($u['role'] === 'driver' && (int)$row['driver_id'] !== (int)$u['uid']) {
        json_error('این توقف متعلق به مسیر شما نیست', 403);
    }
    return $row;
}

/** ذخیره تصویر base64 روی دیسک و بازگرداندن مسیر نسبی. */
function drv_save_image(?string $data, string $prefix): ?string {
    if (!$data || strpos($data, 'base64,') === false) return null;
    [$meta, $b64] = explode('base64,', $data, 2);
    $ext = (stripos($meta, 'png') !== false) ? 'png' : 'jpg';
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) > 4 * 1024 * 1024) return null;

    $dir = __DIR__ . '/../../public/uploads/delivery';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $name = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (@file_put_contents($dir . '/' . $name, $bin) === false) return null;
    return 'uploads/delivery/' . $name;
}


// ───────── GET /api/driver/today ─────────
if ($method === 'GET' && $id === 'today') {
    $u    = drv_user();
    $did  = ($u['role'] === 'driver') ? (int)$u['uid'] : (int)($_GET['driver_id'] ?? $u['uid']);
    $date = $_GET['date'] ?? date('Y-m-d');

    $r = db()->prepare(
        "SELECT id, route_date, status, notes, started_at, completed_at, total_collected
         FROM delivery_routes
         WHERE company_id = ? AND driver_id = ? AND route_date = ?
         ORDER BY id DESC LIMIT 1"
    );
    $r->execute([$u['cid'], $did, $date]);
    $route = $r->fetch();

    $stats = ['total' => 0, 'delivered' => 0, 'partial' => 0, 'failed' => 0,
              'pending' => 0, 'collected' => 0];

    if ($route) {
        $s = db()->prepare(
            "SELECT status, COUNT(*) AS n, COALESCE(SUM(collected_amount),0) AS amt
             FROM delivery_items WHERE route_id = ? GROUP BY status"
        );
        $s->execute([$route['id']]);
        foreach ($s->fetchAll() as $row) {
            $stats['total'] += (int)$row['n'];
            $stats['collected'] += (int)$row['amt'];
            if (isset($stats[$row['status']])) $stats[$row['status']] += (int)$row['n'];
            elseif (in_array($row['status'], ['pending', 'packed', 'on_way'], true)) {
                $stats['pending'] += (int)$row['n'];
            }
        }
    }

    json_success(['route' => $route ?: null, 'stats' => $stats, 'date' => $date]);
}


// ───────── GET /api/driver/route/{rid} ─────────
if ($method === 'GET' && $id === 'route' && $sub && ctype_digit((string)$sub)) {
    $u = drv_user();
    $q = db()->prepare("SELECT * FROM delivery_routes WHERE id = ? LIMIT 1");
    $q->execute([$sub]);
    $route = $q->fetch();
    if (!$route) json_error('مسیر یافت نشد', 404);
    if ((int)$route['company_id'] !== (int)$u['cid']) json_error('دسترسی ندارید', 403);
    if ($u['role'] === 'driver' && (int)$route['driver_id'] !== (int)$u['uid']) {
        json_error('این مسیر متعلق به شما نیست', 403);
    }

    $s = db()->prepare(
        "SELECT di.id, di.order_id, di.sort_order, di.status, di.started_at,
                di.delivered_at, di.collected_amount, di.payment_method,
                di.is_partial, di.fail_reason, di.notes, di.receiver_name,
                o.order_no, o.final_amount, o.payment_type, o.note AS order_note,
                s.id AS store_id, s.name AS store_name, s.address, s.phone,
                s.lat, s.lng, s.province, s.city, s.district
         FROM delivery_items di
         JOIN orders o ON o.id = di.order_id
         JOIN stores s ON s.id = o.store_id
         WHERE di.route_id = ?
         ORDER BY di.sort_order, di.id"
    );
    $s->execute([$sub]);

    json_success(['route' => $route, 'stops' => $s->fetchAll()]);
}


// ───────── GET /api/driver/stop/{item_id} ─────────
if ($method === 'GET' && $id === 'stop' && $sub && ctype_digit((string)$sub)) {
    $u    = drv_user();
    $stop = drv_own_stop($u, (int)$sub);

    $d = db()->prepare(
        "SELECT di.*, o.order_no, o.final_amount, o.total_amount, o.discount,
                o.payment_type, o.note AS order_note, o.created_at AS order_date,
                s.id AS store_id, s.name AS store_name, s.address, s.phone,
                s.owner_name, s.buyer_name, s.buyer_phone, s.lat, s.lng
         FROM delivery_items di
         JOIN orders o ON o.id = di.order_id
         JOIN stores s ON s.id = o.store_id
         WHERE di.id = ? LIMIT 1"
    );
    $d->execute([$sub]);
    $detail = $d->fetch();

    $i = db()->prepare(
        "SELECT oi.id AS order_item_id, oi.product_id, oi.qty, oi.unit_price, oi.total_price,
                p.name AS product_name, p.unit,
                COALESCE(dl.delivered_qty, oi.qty) AS delivered_qty,
                dl.reason
         FROM order_items oi
         JOIN products p ON p.id = oi.product_id
         LEFT JOIN delivery_item_lines dl
                ON dl.order_item_id = oi.id AND dl.delivery_item_id = ?
         WHERE oi.order_id = ?
         ORDER BY oi.id"
    );
    $i->execute([$sub, $stop['order_id']]);

    json_success(['stop' => $detail, 'items' => $i->fetchAll()]);
}


// ───────── POST /api/driver/route/{rid}/start ─────────
if ($method === 'POST' && $id === 'route' && $sub && $act === 'start') {
    $u = drv_user();
    $q = db()->prepare("SELECT * FROM delivery_routes WHERE id = ? LIMIT 1");
    $q->execute([$sub]);
    $route = $q->fetch();
    if (!$route) json_error('مسیر یافت نشد', 404);
    if ((int)$route['company_id'] !== (int)$u['cid']) json_error('دسترسی ندارید', 403);
    if ($u['role'] === 'driver' && (int)$route['driver_id'] !== (int)$u['uid']) {
        json_error('این مسیر متعلق به شما نیست', 403);
    }

    db()->prepare(
        "UPDATE delivery_routes
         SET status = 'in_progress', started_at = COALESCE(started_at, NOW())
         WHERE id = ?"
    )->execute([$sub]);

    json_success([], 'مسیر شروع شد');
}


// ───────── POST /api/driver/stop/{item_id}/start ─────────
if ($method === 'POST' && $id === 'stop' && $sub && $act === 'start') {
    $u = drv_user();
    drv_own_stop($u, (int)$sub);
    db()->prepare(
        "UPDATE delivery_items
         SET status = 'on_way', started_at = COALESCE(started_at, NOW())
         WHERE id = ?"
    )->execute([$sub]);
    json_success([], 'حرکت به سمت مقصد ثبت شد');
}


// ───────── POST /api/driver/stop/{item_id}/deliver ─────────
if ($method === 'POST' && $id === 'stop' && $sub && $act === 'deliver') {
    $u    = drv_user();
    $stop = drv_own_stop($u, (int)$sub);
    $b    = get_body();

    $lines     = is_array($b['lines'] ?? null) ? $b['lines'] : [];
    $collected = max(0, (int)($b['collected_amount'] ?? 0));
    $payMethod = in_array($b['payment_method'] ?? '', ['cash','card','check','credit','none'], true)
                 ? $b['payment_method'] : 'none';
    $receiver  = mb_substr(trim((string)($b['receiver_name'] ?? '')), 0, 150);
    $notes     = mb_substr(trim((string)($b['notes'] ?? '')), 0, 1000);
    $lat       = isset($b['lat']) ? (float)$b['lat'] : null;
    $lng       = isset($b['lng']) ? (float)$b['lng'] : null;

    $sig   = drv_save_image($b['signature'] ?? null, 'sig');
    $photo = drv_save_image($b['photo'] ?? null, 'photo');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // اقلام تحویل‌شده
        $isPartial = false;
        if ($lines) {
            $del = $pdo->prepare("DELETE FROM delivery_item_lines WHERE delivery_item_id = ?");
            $del->execute([$sub]);

            $ins = $pdo->prepare(
                "INSERT INTO delivery_item_lines
                 (delivery_item_id, order_item_id, product_id, ordered_qty, delivered_qty, reason)
                 VALUES (?,?,?,?,?,?)"
            );
            foreach ($lines as $ln) {
                $oid = (int)($ln['order_item_id'] ?? 0);
                if (!$oid) continue;
                $ord = max(0, (int)($ln['ordered_qty'] ?? 0));
                $dlv = max(0, min($ord, (int)($ln['delivered_qty'] ?? 0)));
                if ($dlv < $ord) $isPartial = true;
                $ins->execute([
                    $sub, $oid, (int)($ln['product_id'] ?? 0), $ord, $dlv,
                    mb_substr(trim((string)($ln['reason'] ?? '')), 0, 255) ?: null,
                ]);
            }
        }

        $status = $isPartial ? 'partial' : 'delivered';

        $pdo->prepare(
            "UPDATE delivery_items SET
                status = ?, delivered_at = NOW(), is_partial = ?,
                collected_amount = ?, payment_method = ?, receiver_name = ?,
                notes = ?, delivered_lat = ?, delivered_lng = ?,
                signature_image = COALESCE(?, signature_image),
                delivery_photo  = COALESCE(?, delivery_photo)
             WHERE id = ?"
        )->execute([
            $status, $isPartial ? 1 : 0, $collected, $payMethod,
            $receiver ?: null, $notes ?: null, $lat, $lng, $sig, $photo, $sub,
        ]);

        // همگام‌سازی وضعیت سفارش
        $pdo->prepare(
            "UPDATE orders SET delivery_status = ?, status = CASE WHEN status <> 'cancelled'
                 THEN 'delivered' ELSE status END
             WHERE id = ?"
        )->execute([$isPartial ? 'delivered' : 'delivered', $stop['order_id']]);

        // جمع وصولی مسیر + بستن مسیر در صورت اتمام همه توقف‌ها
        $pdo->prepare(
            "UPDATE delivery_routes dr
             SET dr.total_collected = (
                    SELECT COALESCE(SUM(collected_amount),0)
                    FROM delivery_items WHERE route_id = dr.id)
             WHERE dr.id = ?"
        )->execute([$stop['route_id']]);

        $left = $pdo->prepare(
            "SELECT COUNT(*) FROM delivery_items
             WHERE route_id = ? AND status NOT IN ('delivered','partial','failed','cancelled')"
        );
        $left->execute([$stop['route_id']]);
        if ((int)$left->fetchColumn() === 0) {
            $pdo->prepare(
                "UPDATE delivery_routes SET status = 'completed', completed_at = NOW() WHERE id = ?"
            )->execute([$stop['route_id']]);
        }

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('ثبت تحویل ناموفق بود: ' . $e->getMessage(), 500);
    }

    json_success(
        ['status' => $status, 'signature' => $sig, 'photo' => $photo],
        $isPartial ? 'تحویل جزئی ثبت شد' : 'تحویل با موفقیت ثبت شد'
    );
}


// ───────── POST /api/driver/stop/{item_id}/fail ─────────
if ($method === 'POST' && $id === 'stop' && $sub && $act === 'fail') {
    $u    = drv_user();
    $stop = drv_own_stop($u, (int)$sub);
    $b    = get_body();

    $reason = mb_substr(trim((string)($b['reason'] ?? '')), 0, 255);
    if ($reason === '') json_error('دلیل عدم تحویل الزامی است');

    $photo = drv_save_image($b['photo'] ?? null, 'fail');

    db()->prepare(
        "UPDATE delivery_items SET status = 'failed', fail_reason = ?,
                notes = ?, delivered_at = NOW(),
                delivery_photo = COALESCE(?, delivery_photo),
                delivered_lat = ?, delivered_lng = ?
         WHERE id = ?"
    )->execute([
        $reason,
        mb_substr(trim((string)($b['notes'] ?? '')), 0, 1000) ?: null,
        $photo,
        isset($b['lat']) ? (float)$b['lat'] : null,
        isset($b['lng']) ? (float)$b['lng'] : null,
        $sub,
    ]);

    db()->prepare("UPDATE orders SET delivery_status = 'failed' WHERE id = ?")
        ->execute([$stop['order_id']]);

    json_success([], 'عدم تحویل ثبت شد');
}


// ───────── POST /api/driver/location ─────────
if ($method === 'POST' && $id === 'location') {
    $u = drv_user();
    $b = get_body();

    // پشتیبانی از ارسال دسته‌ای (حالت آفلاین)
    $points = isset($b['points']) && is_array($b['points']) ? $b['points'] : [$b];
    $saved  = 0;

    $ins = db()->prepare(
        "INSERT INTO driver_locations
         (company_id, driver_id, route_id, lat, lng, accuracy, speed, heading, battery, recorded_at)
         VALUES (?,?,?,?,?,?,?,?,?,?)"
    );

    $last = null;
    foreach ($points as $p) {
        if (!isset($p['lat'], $p['lng'])) continue;
        $lat = (float)$p['lat'];
        $lng = (float)$p['lng'];
        if ($lat === 0.0 && $lng === 0.0) continue;

        $when = $p['recorded_at'] ?? date('Y-m-d H:i:s');
        $ts   = strtotime((string)$when);
        $when = $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');

        $ins->execute([
            $u['cid'], $u['uid'],
            isset($p['route_id']) ? (int)$p['route_id'] : null,
            $lat, $lng,
            isset($p['accuracy']) ? (int)$p['accuracy'] : null,
            isset($p['speed'])    ? (int)$p['speed']    : null,
            isset($p['heading'])  ? (int)$p['heading']  : null,
            isset($p['battery'])  ? (int)$p['battery']  : null,
            $when,
        ]);
        $saved++;
        $last = [$lat, $lng, $p['speed'] ?? null, $p['battery'] ?? null,
                 $when, isset($p['route_id']) ? (int)$p['route_id'] : null];
    }

    if ($last) {
        db()->prepare(
            "INSERT INTO driver_last_location
             (driver_id, company_id, route_id, lat, lng, speed, battery, recorded_at)
             VALUES (?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               company_id = VALUES(company_id), route_id = VALUES(route_id),
               lat = VALUES(lat), lng = VALUES(lng), speed = VALUES(speed),
               battery = VALUES(battery), recorded_at = VALUES(recorded_at)"
        )->execute([
            $u['uid'], $u['cid'], $last[5], $last[0], $last[1],
            $last[2] !== null ? (int)$last[2] : null,
            $last[3] !== null ? (int)$last[3] : null,
            $last[4],
        ]);
    }

    json_success(['saved' => $saved]);
}


// ───────── GET /api/driver/orders ─────────
if ($method === 'GET' && $id === 'orders') {
    $u   = drv_user();
    $did = ($u['role'] === 'driver') ? (int)$u['uid'] : (int)($_GET['driver_id'] ?? $u['uid']);

    $q = db()->prepare(
        "SELECT di.id AS stop_id, di.status, di.sort_order, di.delivered_at,
                di.collected_amount, di.is_partial,
                o.id AS order_id, o.order_no, o.final_amount, o.payment_type,
                s.name AS store_name, s.address, s.phone, s.lat, s.lng,
                dr.id AS route_id, dr.route_date
         FROM delivery_items di
         JOIN delivery_routes dr ON dr.id = di.route_id
         JOIN orders o ON o.id = di.order_id
         JOIN stores s ON s.id = o.store_id
         WHERE dr.company_id = ? AND dr.driver_id = ?
           AND dr.route_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
         ORDER BY dr.route_date DESC, di.sort_order, di.id"
    );
    $q->execute([$u['cid'], $did]);
    json_success(['orders' => $q->fetchAll()]);
}


// ───────── GET /api/driver/history ─────────
if ($method === 'GET' && $id === 'history') {
    $u    = drv_user();
    $did  = ($u['role'] === 'driver') ? (int)$u['uid'] : (int)($_GET['driver_id'] ?? $u['uid']);
    $from = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
    $to   = $_GET['to']   ?? date('Y-m-d');

    $q = db()->prepare(
        "SELECT dr.route_date,
                COUNT(di.id) AS stops,
                SUM(di.status = 'delivered') AS delivered,
                SUM(di.status = 'partial')   AS partial,
                SUM(di.status = 'failed')    AS failed,
                COALESCE(SUM(di.collected_amount),0) AS collected
         FROM delivery_routes dr
         LEFT JOIN delivery_items di ON di.route_id = dr.id
         WHERE dr.company_id = ? AND dr.driver_id = ?
           AND dr.route_date BETWEEN ? AND ?
         GROUP BY dr.route_date
         ORDER BY dr.route_date DESC"
    );
    $q->execute([$u['cid'], $did, $from, $to]);
    json_success(['history' => $q->fetchAll()]);
}


json_error('مسیر یافت نشد', 404);
