<?php
// ═══ روت سرپرست انبار (Warehouse) — Karasani CRM ═══
// جریان: سفارش تأییدشده (حواله) → انبار آماده می‌کند و «تحویل به پخش» می‌زند →
//        موجودی کم می‌شود و سفارش به delivery_status='received' می‌رود (وارد بلوک بسته‌بندی پخش).
$sub = $parts[2] ?? null;

function wh_user() { return require_role('warehouse', 'manager', 'superadmin'); }
function wh_cid($u) { $c = $u['cid'] ?? null; if (!$c) json_error('شرکت یافت نشد', 404); return $c; }

// ───────── GET /api/warehouse/board ─────────
if ($method === 'GET' && $id === 'board') {
    $u = wh_user(); $cid = wh_cid($u);
    $bf = branch_filter($u, 's');
    $wf = warehouse_filter($u, 'o');
    $stmt = db()->prepare("
        SELECT o.id, o.order_no, o.delivery_status, o.voucher_no, o.created_at,
               s.name AS store_name, s.city,
               (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS items_count,
               (SELECT COALESCE(SUM(oi.qty),0) FROM order_items oi WHERE oi.order_id = o.id) AS units_count,
               (SELECT COUNT(*) FROM order_items oi JOIN products p ON p.id = oi.product_id
                 WHERE oi.order_id = o.id AND p.stock >= 0 AND p.stock < oi.qty) AS short_count
        FROM orders o JOIN stores s ON s.id = o.store_id
        WHERE o.company_id = ? AND o.status = 'confirmed'
          AND o.delivery_status IN ('pending','voucher_sent','received','packed','ready','dispatched')
          " . $bf['sql'] . " " . $wf['sql'] . "
        ORDER BY o.created_at ASC");
    $stmt->execute(array_merge([$cid], $bf['params'], $wf['params']));
    $rows = $stmt->fetchAll();

    $await = []; $done = [];
    foreach ($rows as $r) {
        if (in_array($r['delivery_status'], ['pending','voucher_sent'], true)) $await[] = $r;
        else $done[] = $r;
    }
    $ls = db()->prepare("SELECT COUNT(*) FROM products WHERE company_id=? AND stock>=0 AND stock<=5");
    $ls->execute([$cid]);
    $pt = db()->prepare("SELECT COUNT(*) FROM orders WHERE company_id=? AND received_at IS NOT NULL AND DATE(received_at)=CURDATE()");
    $pt->execute([$cid]);

    json_success([
        'awaiting' => $await, 'done' => $done,
        'awaiting_count' => count($await), 'done_count' => count($done),
        'low_stock' => (int)$ls->fetchColumn(),
        'prepared_today' => (int)$pt->fetchColumn(),
    ]);
}

// ───────── GET /api/warehouse/order/{oid} ─────────  جزئیات + موجودی هر کالا
if ($method === 'GET' && $id === 'order' && $sub) {
    $u = wh_user(); $cid = wh_cid($u); $oid = (int)$sub;
    $o = db()->prepare("SELECT o.*, s.name AS store_name, s.city, s.address AS store_address
                        FROM orders o JOIN stores s ON s.id = o.store_id
                        WHERE o.id=? AND o.company_id=? LIMIT 1");
    $o->execute([$oid, $cid]);
    $order = $o->fetch();
    if (!$order) json_error('سفارش یافت نشد', 404);

    $it = db()->prepare("SELECT oi.qty, oi.product_id, p.name AS product_name, p.sku, p.unit, p.stock
                         FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id=?");
    $it->execute([$oid]);
    $items = $it->fetchAll();
    foreach ($items as &$i) {
        $i['unlimited'] = ((int)$i['stock'] < 0);
        $i['short'] = ((int)$i['stock'] >= 0 && (int)$i['stock'] < (int)$i['qty']);
    }
    unset($i);
    $order['items'] = $items;
    json_success(['order' => $order]);
}

// ───────── POST /api/warehouse/prepare ─────────  تحویل به پخش (گروهی)  body: {ids:[]}
if ($method === 'POST' && $id === 'prepare') {
    $u = wh_user(); $cid = wh_cid($u);
    $body = get_body();
    $ids = $body['ids'] ?? [];
    if (!is_array($ids) || !count($ids)) json_error('سفارشی انتخاب نشده است');

    $done = 0; $shortages = []; $failed = [];
    foreach ($ids as $oid) {
        $oid = (int)$oid;
        $chk = db()->prepare("SELECT id, delivery_status, order_no, warehouse_id, province
                              FROM orders WHERE id=? AND company_id=? AND status='confirmed' LIMIT 1");
        $chk->execute([$oid, $cid]);
        $o = $chk->fetch();
        if (!$o || !in_array($o['delivery_status'], ['pending','voucher_sent'], true)) continue;

        // ═══ prepare-doc-v1 ═══
        // پیش از این، موجودی مستقیم با UPDATE products کم می‌شد و هیچ
        // سند انباری ثبت نمی‌شد. نتیجه: کاردکس از فروش‌ها بی‌خبر می‌ماند
        // و اولین سند انبار بعدی، wh_sync_product() آن کسر را برمی‌گرداند.
        // حالا خروج کالا به‌صورت سند «out» ثبت می‌شود تا موجودی، کاردکس
        // و products.stock همیشه با هم بخوانند.

        // انبار مبدأ: انبار خود سفارش، وگرنه انبار مناسب شرکت
        $wid = (int)($o['warehouse_id'] ?? 0);
        if (!$wid && function_exists('resolve_order_warehouse')) {
            $wid = (int)(resolve_order_warehouse($cid, 0, $o['province'] ?? null) ?: 0);
        }
        if (!$wid) {
            $failed[] = $o['order_no'] . ' (انبار مبدأ مشخص نیست)';
            continue;
        }

        $items = db()->prepare("SELECT oi.qty, oi.product_id, p.name, p.stock
                                FROM order_items oi JOIN products p ON p.id=oi.product_id
                                WHERE oi.order_id=?");
        $items->execute([$oid]);
        $rows = $items->fetchAll();

        // کالاهای «بدون کنترل موجودی» (stock = -1) از سند کنار گذاشته می‌شوند
        $docItems = [];
        foreach ($rows as $it) {
            if ((int)$it['stock'] < 0) continue;
            $docItems[] = ['product_id' => (int)$it['product_id'], 'qty' => (int)$it['qty']];
        }

        $pdo = db();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            if ($docItems) {
                $r = wh_apply_doc($cid, (int)($u['uid'] ?? 0), [
                    'type'         => 'out',
                    'warehouse_id' => $wid,
                    'ref_type'     => 'order',
                    'ref_id'       => $oid,
                    'note'         => 'تحویل به پخش — سفارش ' . $o['order_no'],
                    'items'        => $docItems,
                ]);
                if (empty($r['ok'])) {
                    // کسری واقعی موجودی: سفارش رد می‌شود، نه اینکه بی‌صدا صفر شود
                    throw new Exception($r['error'] ?? 'ثبت سند خروج ناموفق بود');
                }
            }

            $pdo->prepare("UPDATE orders SET delivery_status='received', received_at=NOW()
                           WHERE id=? AND company_id=?")->execute([$oid, $cid]);
            $pdo->prepare("UPDATE warehouse_vouchers SET status='fulfilled'
                           WHERE order_id=? AND status IN ('sent','received')")->execute([$oid]);

            if ($own) $pdo->commit();
            $done++;
        } catch (Exception $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            $failed[] = $o['order_no'] . ' — ' . $e->getMessage();
        }
    }

    $msg = $done . ' سفارش آماده و به پخش تحویل شد';
    if ($failed) $msg .= ' — ' . count($failed) . ' سفارش ثبت نشد';
    json_success([
        'done'      => $done,
        'failed'    => $failed,
        'shortages' => array_values(array_unique($shortages)),
    ], $msg);
}

// ───────── GET /api/warehouse/low-stock ─────────  کالاهای کم‌موجودی (داشبورد)
if ($method === 'GET' && $id === 'low-stock') {
    $u = wh_user(); $cid = wh_cid($u);
    $q = db()->prepare("SELECT id, name, sku, unit, stock FROM products WHERE company_id=? AND stock>=0 AND stock<=5 ORDER BY stock ASC LIMIT 50");
    $q->execute([$cid]);
    json_success(['items' => $q->fetchAll()]);
}

// wh-panel-v1 — عملیات انبار (فاز ۲)
require_once __DIR__ . '/../warehouse_ops.php';


json_error('مسیر یافت نشد', 404);

