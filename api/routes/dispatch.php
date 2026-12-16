<?php
// ═══ روت سرپرست پخش (Dispatch) — Karasani CRM ═══
// جریان: تأییدشده سرپرست فروش → حواله ارسال‌شده → دریافت از انبار → بسته‌بندی → آماده ارسال (انتخاب نحوه ارسال) → ارسال‌شده
// + رد/برگشت به سرپرست فروش. $method, $parts, $id از index.php.
$sub = $parts[2] ?? null;
$act = $parts[3] ?? null;

function dispatch_user() { return require_role('dispatcher', 'manager', 'superadmin'); }
function dispatch_cid($user) { $cid = $user['cid'] ?? null; if (!$cid) json_error('شرکت یافت نشد', 404); return $cid; }

$ACTIVE = ['pending','voucher_sent','received','packed','ready','dispatched'];

// ───────── GET /api/dispatch/board ─────────
if ($method === 'GET' && $id === 'board') {
    $user = dispatch_user();
    $cid  = dispatch_cid($user);
    $bf   = branch_filter($user, 's');
    $wf = warehouse_filter($user, 'o');
    $stmt = db()->prepare("
        SELECT o.id, o.order_no, o.final_amount, o.delivery_status, o.warehouse_id,
               o.shipping_method_id, o.packaging, o.shipping_ref, o.driver_id, o.voucher_no,
               o.created_at, o.note,
               s.name AS store_name, s.address AS store_address, s.phone AS store_phone,
               s.buyer_name, s.city,
               (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS items_count,
               (SELECT COALESCE(SUM(oi.qty),0) FROM order_items oi WHERE oi.order_id = o.id) AS units_count,
               sm.name AS method_name, sm.kind AS method_kind, dr.full_name AS driver_name
        FROM orders o
        JOIN stores s ON s.id = o.store_id
        LEFT JOIN shipping_methods sm ON sm.id = o.shipping_method_id
        LEFT JOIN users dr ON dr.id = o.driver_id
        WHERE o.company_id = ? AND o.status = 'confirmed'
          AND o.delivery_status IN ('pending','voucher_sent','received','packed','ready','dispatched')
          " . $bf['sql'] . " " . $wf['sql'] . "
        ORDER BY o.created_at ASC");
    $stmt->execute(array_merge([$cid], $bf['params'], $wf['params']));
    $rows = $stmt->fetchAll();

    $board = ['pending'=>[],'voucher_sent'=>[],'received'=>[],'packed'=>[],'ready'=>[],'dispatched'=>[]];
    foreach ($rows as $r) if (isset($board[$r['delivery_status']])) $board[$r['delivery_status']][] = $r;
    $counts = [];
    foreach ($board as $k => $v) $counts[$k] = count($v);

    $today = db()->prepare("SELECT
        SUM(CASE WHEN delivery_status='dispatched' AND DATE(dispatched_at)=CURDATE() THEN 1 ELSE 0 END) AS dispatched_today,
        SUM(CASE WHEN delivery_status='returned'   AND DATE(returned_at)=CURDATE()   THEN 1 ELSE 0 END) AS returned_today
        FROM orders WHERE company_id=?");
    $today->execute([$cid]);
    $t = $today->fetch();
    json_success(['board'=>$board,'counts'=>$counts,
                  'dispatched_today'=>(int)($t['dispatched_today']??0),
                  'returned_today'=>(int)($t['returned_today']??0)]);
}

// ───────── GET /api/dispatch/order/{oid} ─────────  جزئیات سفارش + اقلام + حواله
if ($method === 'GET' && $id === 'order' && $sub) {
    $user = dispatch_user();
    $cid  = dispatch_cid($user);
    $oid  = (int)$sub;
    $o = db()->prepare("
        SELECT o.*, s.name AS store_name, s.address AS store_address, s.phone AS store_phone,
               s.buyer_name, s.buyer_phone, s.city,
               sm.name AS method_name, dr.full_name AS driver_name, dr.phone AS driver_phone,
               w.name AS warehouse_name
        FROM orders o
        JOIN stores s ON s.id = o.store_id
        LEFT JOIN shipping_methods sm ON sm.id = o.shipping_method_id
        LEFT JOIN users dr ON dr.id = o.driver_id
        LEFT JOIN warehouses w ON w.id = o.warehouse_id
        WHERE o.id = ? AND o.company_id = ? LIMIT 1");
    $o->execute([$oid, $cid]);
    $order = $o->fetch();
    if (!$order) json_error('سفارش یافت نشد', 404);
    $it = db()->prepare("SELECT oi.qty, oi.unit_price, oi.total_price, p.name AS product_name, p.sku, p.unit
                         FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ?");
    $it->execute([$oid]);
    $order['items'] = $it->fetchAll();
    $v = db()->prepare("SELECT voucher_no, status, created_at FROM warehouse_vouchers WHERE order_id=? ORDER BY id DESC LIMIT 1");
    $v->execute([$oid]);
    $order['voucher'] = $v->fetch() ?: null;
    json_success(['order' => $order]);
}

// ───────── روش‌های ارسال ─────────
if ($method === 'GET' && $id === 'methods') {
    $user = dispatch_user(); $cid = dispatch_cid($user);
    $m = db()->prepare("SELECT id, name, kind, active FROM shipping_methods WHERE company_id=? ORDER BY sort_order, id");
    $m->execute([$cid]);
    json_success(['methods' => $m->fetchAll()]);
}
if ($method === 'POST' && $id === 'methods') {
    $user = dispatch_user(); $cid = dispatch_cid($user);
    $body = get_body(); $name = trim($body['name'] ?? '');
    $kind = ($body['kind'] ?? 'external') === 'driver' ? 'driver' : 'external';
    if ($name === '') json_error('نام روش الزامی است');
    $so = db()->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM shipping_methods WHERE company_id=?");
    $so->execute([$cid]);
    db()->prepare("INSERT INTO shipping_methods (company_id,name,kind,sort_order) VALUES (?,?,?,?)")
        ->execute([$cid, $name, $kind, (int)$so->fetchColumn()]);
    json_success(['id' => (int)db()->lastInsertId()], 'روش ارسال اضافه شد');
}
if ($method === 'PUT' && $id === 'methods' && $sub) {
    $user = dispatch_user(); $cid = dispatch_cid($user);
    $body = get_body(); $fields = []; $params = [];
    if (isset($body['active'])) { $fields[] = 'active = ?'; $params[] = $body['active'] ? 1 : 0; }
    if (isset($body['name']) && trim($body['name']) !== '') { $fields[] = 'name = ?'; $params[] = trim($body['name']); }
    if (!$fields) json_error('چیزی برای تغییر نیست');
    $params[] = (int)$sub; $params[] = $cid;
    db()->prepare("UPDATE shipping_methods SET " . implode(',', $fields) . " WHERE id=? AND company_id=?")->execute($params);
    json_success([], 'به‌روزرسانی شد');
}

// ───────── راننده‌ها ─────────
if ($method === 'GET' && $id === 'drivers') {
    $user = dispatch_user(); $cid = dispatch_cid($user);
    $d = db()->prepare("SELECT id, full_name, phone FROM users WHERE company_id=? AND role='driver' AND status='active' ORDER BY full_name");
    $d->execute([$cid]);
    json_success(['drivers' => $d->fetchAll()]);
}

// ───────── اکشن‌های چرخه: POST /api/dispatch/order/{oid}/{action} ─────────
if ($method === 'POST' && $id === 'order' && $sub && $act) {
    $user = dispatch_user();
    $cid  = dispatch_cid($user);
    $oid  = (int)$sub;
    $body = get_body();

    $chk = db()->prepare("SELECT id, delivery_status, voucher_no FROM orders WHERE id=? AND company_id=? AND status='confirmed' LIMIT 1");
    $chk->execute([$oid, $cid]);
    $order = $chk->fetch();
    if (!$order) json_error('سفارش یافت نشد', 404);
    $cur = $order['delivery_status'];

    if ($act === 'send_voucher') {
        $vno = $order['voucher_no'];
        if (!$vno) {
            $vno = 'HV-' . $oid;
            $ex = db()->prepare("SELECT id FROM warehouse_vouchers WHERE order_id=? LIMIT 1");
            $ex->execute([$oid]);
            if (!$ex->fetch()) {
                db()->prepare("INSERT INTO warehouse_vouchers (company_id, order_id, voucher_no, status, created_by) VALUES (?,?,?, 'sent', ?)")
                    ->execute([$cid, $oid, $vno, $user['uid'] ?? null]);
            }
        }
        db()->prepare("UPDATE orders SET delivery_status='voucher_sent', voucher_no=?, voucher_sent_at=NOW() WHERE id=?")
            ->execute([$vno, $oid]);
        json_success(['voucher_no' => $vno], 'حواله برای انبار ارسال شد');
    }

    if ($act === 'receive') {
        db()->prepare("UPDATE orders SET delivery_status='received', received_at=NOW() WHERE id=?")->execute([$oid]);
        json_success([], 'دریافت از انبار ثبت شد');
    }

    if ($act === 'pack') {
        $packaging = trim($body['packaging'] ?? '');
        db()->prepare("UPDATE orders SET delivery_status='packed', packed_at=NOW(), packaging=COALESCE(NULLIF(?, ''), packaging) WHERE id=?")
            ->execute([$packaging, $oid]);
        json_success([], 'بسته‌بندی ثبت شد');
    }

    if ($act === 'ready') {
        $mid = (int)($body['shipping_method_id'] ?? 0);
        if (!$mid) json_error('نحوه ارسال را انتخاب کنید');
        $ms = db()->prepare("SELECT id, kind FROM shipping_methods WHERE id=? AND company_id=? AND active=1 LIMIT 1");
        $ms->execute([$mid, $cid]);
        $m = $ms->fetch();
        if (!$m) json_error('روش ارسال نامعتبر است', 404);
        // ═══ dispatch-routing-v1 ═══
        // راننده در این گام اختیاری است. نوع driver یعنی «با ناوگان
        // خودمان می‌رود»، نه «همین حالا راننده را دستی بگو». تعیین
        // راننده کار مسیربندی است که بار را بین همه تقسیم می‌کند.
        // اگر سرپرست بخواهد رانندهٔ خاصی را قفل کند، باز هم می‌تواند.
        $driver_id = null;
        if ($m['kind'] === 'driver') {
            $driver_id = (int)($body['driver_id'] ?? 0);
            if ($driver_id) {
                $dv = db()->prepare("SELECT id FROM users WHERE id=? AND company_id=? AND role='driver' AND status='active'");
                $dv->execute([$driver_id, $cid]);
                if (!$dv->fetch()) json_error('راننده نامعتبر است', 404);
            } else {
                $driver_id = null;   // خالی بماند تا مسیربندی تعیین کند
            }
        }
        $ref  = trim($body['shipping_ref'] ?? '');
        $cost = (int)($body['shipping_cost'] ?? 0);
        db()->prepare("UPDATE orders SET delivery_status='ready', ready_at=NOW(),
                       shipping_method_id=?, driver_id=?, shipping_ref=?, shipping_cost=? WHERE id=?")
            ->execute([$mid, $driver_id, $ref !== '' ? $ref : null, max(0, $cost), $oid]);
        json_success([], 'آماده ارسال شد');
    }

    if ($act === 'ship') {
        // ═══ dispatch-routing-v1 ═══
        // سفارشی که با ناوگان خودمان می‌رود بدون راننده نباید ارسال
        // شود؛ در اپ راننده ظاهر نمی‌شد و عملاً گم می‌شد.
        $sc = db()->prepare("SELECT o.driver_id, sm.kind
                             FROM orders o LEFT JOIN shipping_methods sm ON sm.id = o.shipping_method_id
                             WHERE o.id = ? AND o.company_id = ? LIMIT 1");
        $sc->execute([$oid, $cid]);
        $srow = $sc->fetch();
        if ($srow && ($srow['kind'] ?? '') === 'driver' && !(int)($srow['driver_id'] ?? 0)) {
            json_error('این سفارش با راننده ارسال می‌شود ولی هنوز رانندهٔ آن تعیین نشده است. از صفحهٔ مسیربندی تخصیص دهید.', 409);
        }
        db()->prepare("UPDATE orders SET delivery_status='dispatched', dispatched_at=NOW() WHERE id=?")->execute([$oid]);
        json_success([], 'سفارش ارسال شد');
    }

    if ($act === 'reject') {
        if (!in_array($cur, ['pending','voucher_sent','received','packed','ready'], true)) json_error('امکان رد این سفارش نیست');
        $reason = trim($body['reason'] ?? '');
        db()->prepare("UPDATE orders SET delivery_status='returned', returned_at=NOW(), return_reason=? WHERE id=?")
            ->execute([$reason !== '' ? $reason : null, $oid]);
        db()->prepare("UPDATE warehouse_vouchers SET status='canceled' WHERE order_id=? AND status='sent'")->execute([$oid]);
        json_success([], 'سفارش رد و به سرپرست فروش برگشت داده شد');
    }

    if ($act === 'revert') {
        $back = ['voucher_sent'=>'pending','received'=>'voucher_sent','packed'=>'received','ready'=>'packed','dispatched'=>'ready'];
        if (!isset($back[$cur])) json_error('امکان بازگشت نیست');
        db()->prepare("UPDATE orders SET delivery_status=? WHERE id=?")->execute([$back[$cur], $oid]);
        json_success([], 'یک گام بازگشت انجام شد');
    }

    json_error('اکشن نامعتبر است', 400);
}

// ───────── POST /api/dispatch/bulk ─────────  انتقال گروهی به مرحله بعد
if ($method === 'POST' && $id === 'bulk') {
    $user = dispatch_user();
    $cid  = dispatch_cid($user);
    $body = get_body();
    $ids  = array_values(array_filter(array_map('intval', $body['ids'] ?? [])));
    $action = $body['action'] ?? '';
    if (!$ids) json_error('سفارشی انتخاب نشده است');
    if (!in_array($action, ['receive', 'ready', 'ship'], true)) json_error('اقدام نامعتبر است');

    $mid = 0; $driver_id = null; $ref = null; $cost = 0;
    if ($action === 'ready') {
        $mid = (int)($body['shipping_method_id'] ?? 0);
        if (!$mid) json_error('نحوه ارسال را انتخاب کنید');
        $ms = db()->prepare("SELECT id, kind FROM shipping_methods WHERE id=? AND company_id=? AND active=1 LIMIT 1");
        $ms->execute([$mid, $cid]);
        $m = $ms->fetch();
        if (!$m) json_error('روش ارسال نامعتبر است', 404);
        // ═══ dispatch-routing-v2 ═══
        // مثل اکشن تکی، راننده اینجا هم اختیاری است. تعیین راننده
        // کار مسیربندی است که بار را بین همه تقسیم می‌کند.
        if ($m['kind'] === 'driver') {
            $driver_id = (int)($body['driver_id'] ?? 0);
            if ($driver_id) {
                $dv = db()->prepare("SELECT id FROM users WHERE id=? AND company_id=? AND role='driver' AND status='active'");
                $dv->execute([$driver_id, $cid]);
                if (!$dv->fetch()) json_error('راننده نامعتبر است', 404);
            } else {
                $driver_id = null;
            }
        }
        $r = trim($body['shipping_ref'] ?? ''); $ref = $r !== '' ? $r : null;
        $cost = max(0, (int)($body['shipping_cost'] ?? 0));
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $chk = db()->prepare("SELECT id FROM orders WHERE id IN ($ph) AND company_id=? AND status='confirmed'");
    $chk->execute(array_merge($ids, [$cid]));
    $valid = array_column($chk->fetchAll(), 'id');
    if (!$valid) json_error('سفارش معتبری یافت نشد', 404);

    // ═══ dispatch-routing-v2 ═══
    // سفارشی که با ناوگان خودمان می‌رود بدون راننده نباید ارسال شود؛
    // در اپ راننده ظاهر نمی‌شود و عملاً گم می‌شود.
    if ($action === 'ship') {
        $ph2 = implode(',', array_fill(0, count($valid), '?'));
        $nd  = db()->prepare("SELECT o.order_no FROM orders o
                              JOIN shipping_methods sm ON sm.id = o.shipping_method_id
                              WHERE o.id IN ($ph2) AND o.company_id = ?
                                AND sm.kind = 'driver'
                                AND (o.driver_id IS NULL OR o.driver_id = 0)");
        $nd->execute(array_merge($valid, [$cid]));
        $miss = array_column($nd->fetchAll(), 'order_no');
        if ($miss) {
            json_error(count($miss) . ' سفارش با راننده ارسال می‌شود ولی هنوز رانندهٔ آن‌ها تعیین نشده است ('
                . implode('، ', array_slice($miss, 0, 5))
                . (count($miss) > 5 ? ' و ...' : '')
                . '). از صفحهٔ مسیربندی تخصیص دهید.', 409);
        }
    }

    $done = 0;
    foreach ($valid as $oid) {
        if ($action === 'receive') {
            db()->prepare("UPDATE orders SET delivery_status='received', received_at=NOW() WHERE id=?")->execute([$oid]);
        } elseif ($action === 'ready') {
            db()->prepare("UPDATE orders SET delivery_status='ready', ready_at=NOW(), shipping_method_id=?, driver_id=?, shipping_ref=?, shipping_cost=? WHERE id=?")
                ->execute([$mid, $driver_id, $ref, $cost, $oid]);
        } elseif ($action === 'ship') {
            db()->prepare("UPDATE orders SET delivery_status='dispatched', dispatched_at=NOW() WHERE id=?")->execute([$oid]);
        }
        $done++;
    }
    json_success(['count' => $done], $done . ' سفارش به مرحله بعد منتقل شد');
}

// ═══ dispatch-routing-v2 ═══
// اینجا نسخهٔ دومی از مسیر POST /api/dispatch/bulk بود که هرگز
// اجرا نمی‌شد: بلوک بالاتر با json_success اجرا را قطع می‌کند.
// حذف شد. نسخهٔ زنده کارآمدتر هم هست — یک کوئری IN(...) به‌جای
// یک کوئری در حلقه برای هر سفارش.

// ───────── GET /api/dispatch/routing?date=&warehouse_id= ─────────  دادهٔ مسیربندی روز
if ($method === 'GET' && $id === 'routing') {
    $user = dispatch_user();
    $cid  = dispatch_cid($user);
    $date = $_GET['date'] ?? date('Y-m-d');
    $wid  = (int)($_GET['warehouse_id'] ?? 0);
    $bf   = branch_filter($user, 's');

    $wh = null;
    if ($wid) {
        $w = db()->prepare("SELECT id, name, lat, lng FROM warehouses WHERE id=? AND company_id=? LIMIT 1");
        $w->execute([$wid, $cid]);
        $wh = $w->fetch() ?: null;
    }

    // سفارش‌های آمادهٔ ارسال (هستهٔ مسیربندی)
    $sql = "SELECT o.id, o.order_no, o.final_amount, o.warehouse_id, o.driver_id,
                   s.name AS store_name, s.address, s.buyer_phone, s.phone,
                   s.lat, s.lng, s.district, s.county,
                   sm.name AS shipping_name, sm.kind AS shipping_kind
            FROM orders o JOIN stores s ON s.id = o.store_id
            LEFT JOIN shipping_methods sm ON sm.id = o.shipping_method_id
            WHERE o.company_id = ? AND o.status='confirmed' AND o.delivery_status = 'ready'
              AND (sm.kind = 'driver' OR o.shipping_method_id IS NULL) " . $bf['sql'];
    $params = array_merge([$cid], $bf['params']);
    if ($wid) { $sql .= " AND o.warehouse_id = ?"; $params[] = $wid; }
    $sql .= " ORDER BY o.ready_at ASC";
    $os = db()->prepare($sql);
    $os->execute($params);
    $orders = $os->fetchAll();

    $dv = db()->prepare("SELECT id, full_name, phone FROM users WHERE company_id=? AND role='driver' AND status='active' ORDER BY full_name");
    $dv->execute([$cid]);

    // مسیرهای ثبت‌شدهٔ همان روز
    $rt = db()->prepare("SELECT r.id, r.driver_id, r.status, i.order_id, i.sort_order
                         FROM delivery_routes r LEFT JOIN delivery_items i ON i.route_id = r.id
                         WHERE r.company_id=? AND r.route_date=? ORDER BY r.driver_id, i.sort_order");
    $rt->execute([$cid, $date]);
    $existing = [];
    foreach ($rt->fetchAll() as $r) {
        $d = (int)$r['driver_id'];
        if (!isset($existing[$d])) $existing[$d] = ['route_id' => (int)$r['id'], 'status' => $r['status'], 'order_ids' => []];
        if ($r['order_id']) $existing[$d]['order_ids'][] = (int)$r['order_id'];
    }

    json_success([
        'warehouse' => $wh,
        'orders'    => $orders,
        'drivers'   => $dv->fetchAll(),
        'existing'  => $existing,
        'date'      => $date,
    ]);
}

// ───────── POST /api/dispatch/routing ─────────  ذخیره/نهایی‌سازی مسیرها
// body: { date, assignments:[{driver_id, order_ids:[...]}], finalize:bool }
if ($method === 'POST' && $id === 'routing') {
    $user = dispatch_user();
    $cid  = dispatch_cid($user);
    $body = get_body();
    $date = trim($body['date'] ?? date('Y-m-d'));
    $asg  = $body['assignments'] ?? [];
    $fin  = !empty($body['finalize']);
    if (!is_array($asg) || !count($asg)) json_error('هیچ تخصیصی ارسال نشده است');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // پاک‌سازی مسیرهای قبلی همان روز برای رانندگان درگیر
        $dids = array_values(array_filter(array_map(fn($a) => (int)($a['driver_id'] ?? 0), $asg)));
        if ($dids) {
            $ph = implode(',', array_fill(0, count($dids), '?'));
            $old = $pdo->prepare("SELECT id FROM delivery_routes WHERE company_id=? AND route_date=? AND driver_id IN ($ph)");
            $old->execute(array_merge([$cid, $date], $dids));
            foreach ($old->fetchAll() as $o) {
                $pdo->prepare("DELETE FROM delivery_items WHERE route_id=?")->execute([$o['id']]);
                $pdo->prepare("DELETE FROM delivery_routes WHERE id=?")->execute([$o['id']]);
            }
        }

        $stops = 0;
        foreach ($asg as $a) {
            $did = (int)($a['driver_id'] ?? 0);
            $ids = $a['order_ids'] ?? [];
            if (!$did || !is_array($ids) || !count($ids)) continue;

            $pdo->prepare("INSERT INTO delivery_routes (company_id, driver_id, dispatcher_id, route_date, status)
                           VALUES (?,?,?,?,?)")
                ->execute([$cid, $did, $user['uid'] ?? null, $date, $fin ? 'assigned' : 'pending']);
            $rid = (int)$pdo->lastInsertId();

            $sort = 0;
            foreach ($ids as $oid) {
                $oid = (int)$oid;
                $chk = $pdo->prepare("SELECT id FROM orders WHERE id=? AND company_id=? LIMIT 1");
                $chk->execute([$oid, $cid]);
                if (!$chk->fetch()) continue;
                $pdo->prepare("INSERT INTO delivery_items (route_id, order_id, sort_order) VALUES (?,?,?)")
                    ->execute([$rid, $oid, $sort++]);
                $pdo->prepare("UPDATE orders SET driver_id=? WHERE id=?")->execute([$did, $oid]);
                if ($fin) {
                    $pdo->prepare("UPDATE orders SET delivery_status='dispatched', dispatched_at=NOW() WHERE id=?")
                        ->execute([$oid]);
                }
                $stops++;
            }
        }
        $pdo->commit();
        json_success(['stops' => $stops], $fin ? 'مسیرها تأیید و سفارش‌ها ارسال شد' : 'مسیرها ذخیره شد');
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('خطا در ذخیره مسیر: ' . $e->getMessage());
    }
}

json_error('مسیر یافت نشد', 404);
