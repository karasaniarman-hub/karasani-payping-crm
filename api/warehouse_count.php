<?php
// ═══════════════════════════════════════════════════════════
//  انبارگردانی و بارکد — Karasani CRM  (فاز ۴)
//  به warehouse_ops.php ضمیمه می‌شود.
// ═══════════════════════════════════════════════════════════

// ───────── GET /api/warehouse/ct-sheet ─────────  برگهٔ شمارش
if ($method === 'GET' && $id === 'ct-sheet') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    $wid = (int)($_GET['warehouse_id'] ?? 0);
    if (!$wid) json_error('انبار مشخص نیست');
    if (!whx_can($u, $wid)) json_error('دسترسی ندارید', 403);

    $cat = trim((string)($_GET['cat'] ?? ''));

    $sql = "SELECT s.product_id, s.qty, s.location,
                   p.name, p.sku, p.serial, p.unit,
                   c.name AS cat, pc.name AS pcat
            FROM wh_stock s
            JOIN products p ON p.id = s.product_id
            LEFT JOIN product_categories c  ON c.id = p.category_id
            LEFT JOIN product_categories pc ON pc.id = c.parent_id
            WHERE s.company_id = ? AND s.warehouse_id = ? AND p.status = 'active'";
    $params = [$cid, $wid];

    if ($cat !== '') {
        $sql .= " AND COALESCE(pc.name, c.name, '') = ?";
        $params[] = $cat;
    }
    $sql .= " ORDER BY COALESCE(pc.name, c.name, 'ی'), s.location, p.name LIMIT 3000";

    $st = db()->prepare($sql);
    $st->execute($params);

    $rows = [];
    foreach ($st->fetchAll() as $i => $r) {
        $rows[] = [
            'n'        => $i + 1,
            'pid'      => (int)$r['product_id'],
            'sku'      => $r['sku'],
            'serial'   => $r['serial'],
            'name'     => $r['name'],
            'unit'     => $r['unit'],
            'cat'      => $r['pcat'] ?: $r['cat'],
            'location' => $r['location'],
            'system'   => (int)$r['qty'],
        ];
    }

    $w = db()->prepare("SELECT name FROM warehouses WHERE id = ?");
    $w->execute([$wid]);

    json_success(['rows' => $rows, 'warehouse' => $w->fetchColumn()]);
}


// ───────── POST /api/warehouse/ct-apply ─────────  اعمال انبارگردانی
if ($method === 'POST' && $id === 'ct-apply') {
    $u   = require_role(...WH_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b   = get_body();
    $wid = (int)($b['warehouse_id'] ?? 0);
    if (!$wid) json_error('انبار مشخص نیست');
    if (!whx_can($u, $wid)) json_error('دسترسی ندارید', 403);

    $counts = $b['counts'] ?? [];
    if (!is_array($counts) || !$counts) json_error('شمارشی ثبت نشده است');

    // فقط اقلامی که مغایرت دارند
    $items = [];
    foreach ($counts as $c) {
        $pid    = (int)($c['product_id'] ?? 0);
        $actual = $c['actual'];
        if (!$pid || $actual === null || $actual === '') continue;

        $actual = (int)$actual;
        if ($actual < 0) continue;

        $sys  = wh_qty($wid, $pid);
        $diff = $actual - $sys;
        if ($diff === 0) continue;

        $items[] = ['product_id' => $pid, 'qty' => $diff,
                    'note' => 'سیستم ' . $sys . ' / شمارش ' . $actual];
    }

    if (!$items) json_success(['diff' => 0], 'مغایرتی یافت نشد — موجودی تأیید شد');

    $r = wh_apply_doc($cid, (int)$u['uid'], [
        'type'         => 'adjust',
        'date'         => $b['date'] ?? date('Y-m-d'),
        'warehouse_id' => $wid,
        'note'         => mb_substr(trim((string)($b['note'] ?? 'انبارگردانی')), 0, 500),
        'ref_type'     => 'count',
        'items'        => $items,
    ]);

    if (!$r['ok']) json_error($r['error'] ?? 'ثبت انبارگردانی ناموفق بود');

    json_success([
        'doc_id' => $r['doc_id'],
        'doc_no' => $r['doc_no'],
        'diff'   => count($items),
    ], 'انبارگردانی ثبت شد — ' . count($items) . ' مورد اصلاح شد');
}


// ───────── GET /api/warehouse/bc-list ─────────  کالاها برای چاپ بارکد
if ($method === 'GET' && $id === 'bc-list') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['rows' => []]);

    $cat = trim((string)($_GET['cat'] ?? ''));
    $q   = trim((string)($_GET['q'] ?? ''));

    $sql = "SELECT p.id, p.name, p.sku, p.serial, p.unit, p.price,
                   c.name AS cat, pc.name AS pcat
            FROM products p
            LEFT JOIN product_categories c  ON c.id = p.category_id
            LEFT JOIN product_categories pc ON pc.id = c.parent_id
            WHERE p.company_id = ? AND p.status = 'active'";
    $params = [$cid];

    if ($cat !== '') { $sql .= " AND COALESCE(pc.name, c.name, '') = ?"; $params[] = $cat; }
    if ($q !== '') {
        $sql .= " AND (p.name LIKE ? OR p.sku LIKE ? OR p.serial LIKE ?)";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }
    $sql .= " ORDER BY COALESCE(pc.name, c.name, 'ی'), p.name LIMIT 1000";

    $st = db()->prepare($sql);
    $st->execute($params);

    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = [
            'id'     => (int)$r['id'],
            'name'   => $r['name'],
            'sku'    => $r['sku'],
            'serial' => $r['serial'],
            'unit'   => $r['unit'],
            'price'  => (int)$r['price'],
            'cat'    => $r['pcat'] ?: $r['cat'],
        ];
    }
    json_success(['rows' => $rows]);
}


// ───────── POST /api/warehouse/bc-assign ─────────  تخصیص بارکد و سریال
if ($method === 'POST' && $id === 'bc-assign') {
    $u   = require_role(...WH_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    $b   = get_body();

    $pid    = (int)($b['product_id'] ?? 0);
    $serial = trim((string)($b['serial'] ?? ''));
    $loc    = trim((string)($b['location'] ?? ''));
    $minQ   = isset($b['min_qty']) ? (int)$b['min_qty'] : null;
    $maxQ   = isset($b['max_qty']) && $b['max_qty'] !== '' ? (int)$b['max_qty'] : null;
    $wid    = (int)($b['warehouse_id'] ?? 0);

    if (!$pid) json_error('محصول مشخص نیست');

    $c = db()->prepare("SELECT 1 FROM products WHERE id=? AND company_id=?");
    $c->execute([$pid, $cid]);
    if (!$c->fetchColumn()) json_error('محصول یافت نشد', 404);

    // سریال باید در همین شرکت یکتا باشد
    if ($serial !== '') {
        $d = db()->prepare("SELECT name FROM products
                            WHERE company_id=? AND serial=? AND id<>? LIMIT 1");
        $d->execute([$cid, $serial, $pid]);
        if ($r = $d->fetch())
            json_error('این سریال برای «' . $r['name'] . '» ثبت شده است');
    }

    $up = []; $pr = [];
    if (isset($b['serial']))  { $up[] = 'serial = ?';  $pr[] = $serial ?: null; }
    if ($minQ !== null)       { $up[] = 'min_qty = ?'; $pr[] = max(0, $minQ); }
    if (isset($b['max_qty'])) { $up[] = 'max_qty = ?'; $pr[] = $maxQ; }

    if ($up) {
        $pr[] = $pid;
        db()->prepare("UPDATE products SET " . implode(', ', $up) . " WHERE id = ?")
            ->execute($pr);
    }

    // قفسه روی موجودی انبار
    if ($wid && isset($b['location'])) {
        if (!whx_can($u, $wid)) json_error('به این انبار دسترسی ندارید', 403);
        db()->prepare("INSERT INTO wh_stock (company_id, warehouse_id, product_id, qty, location)
                       VALUES (?,?,?,0,?)
                       ON DUPLICATE KEY UPDATE location = VALUES(location)")
            ->execute([$cid, $wid, $pid, $loc ?: null]);
    }

    json_success([], 'اطلاعات ذخیره شد');
}
