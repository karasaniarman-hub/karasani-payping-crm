<?php
// ═══════════════════════════════════════════════════════════
//  گزارش‌های انبار — Karasani CRM  (فاز ۳)
//  به warehouse_ops.php ضمیمه می‌شود.
// ═══════════════════════════════════════════════════════════

/** بازهٔ تاریخ از پارامترها — پیش‌فرض: ابتدای ماه تا امروز */
function whr_range(): array {
    $from = trim((string)($_GET['from'] ?? ''));
    $to   = trim((string)($_GET['to']   ?? ''));
    if ($from === '') $from = date('Y-m-01');
    if ($to   === '') $to   = date('Y-m-d');
    return [$from, $to];
}


// ───────── GET /api/warehouse/rp-stock ─────────  گزارش موجودی
if ($method === 'GET' && $id === 'rp-stock') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['rows' => []]);

    $allowed = array_map('intval', array_column(whx_user_warehouses($u), 'id'));
    if (!$allowed) json_success(['rows' => [], 'no_warehouse' => true]);

    $wid = (int)($_GET['warehouse_id'] ?? 0);
    if ($wid && !in_array($wid, $allowed, true)) json_error('دسترسی ندارید', 403);
    $ids = $wid ? [$wid] : $allowed;
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    $mode = $_GET['mode'] ?? 'all';   // all | low | zero | over

    $sql = "SELECT s.qty, s.initial_qty, s.location,
                   w.name AS wname,
                   p.id AS pid, p.name, p.sku, p.serial, p.unit,
                   p.min_qty, p.max_qty, p.price, p.product_type,
                   c.name  AS cat,
                   pc.name AS pcat
            FROM wh_stock s
            JOIN warehouses w ON w.id = s.warehouse_id
            JOIN products   p ON p.id = s.product_id
            LEFT JOIN product_categories c  ON c.id = p.category_id
            LEFT JOIN product_categories pc ON pc.id = c.parent_id
            WHERE s.company_id = ? AND s.warehouse_id IN ($ph)";
    $params = array_merge([$cid], $ids);

    if ($mode === 'low')  $sql .= " AND p.min_qty > 0 AND s.qty <= p.min_qty AND s.qty > 0";
    if ($mode === 'zero') $sql .= " AND s.qty <= 0";
    if ($mode === 'over') $sql .= " AND p.max_qty IS NOT NULL AND s.qty > p.max_qty";

    $cat = trim((string)($_GET['cat'] ?? ''));
    if ($cat !== '') {
        $sql .= " AND COALESCE(pc.name, c.name, '') = ?";
        $params[] = $cat;
    }

    $sql .= " ORDER BY COALESCE(pc.name, c.name, 'ی'), p.name LIMIT 5000";

    $st = db()->prepare($sql);
    $st->execute($params);

    $rows = []; $tQty = 0; $tVal = 0;
    foreach ($st->fetchAll() as $i => $r) {
        $q   = (int)$r['qty'];
        $val = $q * (int)$r['price'];
        $tQty += $q; $tVal += $val;
        $rows[] = [
            'n'        => $i + 1,
            'pid'      => (int)$r['pid'],
            'sku'      => $r['sku'],
            'name'     => $r['name'],
            'serial'   => $r['serial'],
            'cat'      => $r['pcat'] ?: $r['cat'],
            'subcat'   => $r['pcat'] ? $r['cat'] : null,
            'unit'     => $r['unit'],
            'wname'    => $r['wname'],
            'location' => $r['location'],
            'min'      => (int)$r['min_qty'],
            'max'      => $r['max_qty'] !== null ? (int)$r['max_qty'] : null,
            'initial'  => (int)$r['initial_qty'],
            'qty'      => $q,
            'price'    => (int)$r['price'],
            'value'    => $val,
            'low'      => (int)$r['min_qty'] > 0 && $q <= (int)$r['min_qty'],
        ];
    }

    json_success([
        'rows'  => $rows,
        'total' => ['items' => count($rows), 'qty' => $tQty, 'value' => $tVal],
        'meta'  => ['title' => 'گزارش موجودی انبار', 'date' => date('Y-m-d')],
    ]);
}


// ───────── GET /api/warehouse/rp-kardex ─────────  کاردکس دوره‌ای
if ($method === 'GET' && $id === 'rp-kardex') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['rows' => []]);

    $allowed = array_map('intval', array_column(whx_user_warehouses($u), 'id'));
    if (!$allowed) json_success(['rows' => []]);

    $wid = (int)($_GET['warehouse_id'] ?? 0);
    if ($wid && !in_array($wid, $allowed, true)) json_error('دسترسی ندارید', 403);
    $ids = $wid ? [$wid] : $allowed;
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    [$from, $to] = whr_range();

    // موجودی ابتدای دوره = موجودی فعلی − ورودهای دوره + خروج‌های دوره
    $sql = "SELECT p.id AS pid, p.name, p.sku, p.serial, p.unit,
                   p.min_qty, p.max_qty,
                   c.name AS cat, pc.name AS pcat,
                   COALESCE(SUM(s.qty), 0) AS cur,
                   COALESCE((SELECT SUM(m.qty) FROM wh_moves m
                             WHERE m.product_id = p.id AND m.company_id = ?
                               AND m.warehouse_id IN ($ph)
                               AND m.move_type = 'in'
                               AND DATE(m.created_at) BETWEEN ? AND ?), 0) AS qin,
                   COALESCE((SELECT SUM(m.qty) FROM wh_moves m
                             WHERE m.product_id = p.id AND m.company_id = ?
                               AND m.warehouse_id IN ($ph)
                               AND m.move_type = 'out'
                               AND DATE(m.created_at) BETWEEN ? AND ?), 0) AS qout
            FROM wh_stock s
            JOIN products p ON p.id = s.product_id
            LEFT JOIN product_categories c  ON c.id = p.category_id
            LEFT JOIN product_categories pc ON pc.id = c.parent_id
            WHERE s.company_id = ? AND s.warehouse_id IN ($ph)
            GROUP BY p.id
            ORDER BY COALESCE(pc.name, c.name, 'ی'), p.name
            LIMIT 5000";

    $params = array_merge(
        [$cid], $ids, [$from, $to],
        [$cid], $ids, [$from, $to],
        [$cid], $ids
    );

    $st = db()->prepare($sql);
    $st->execute($params);

    $rows = []; $tIn = 0; $tOut = 0;
    foreach ($st->fetchAll() as $i => $r) {
        $cur  = (int)$r['cur'];
        $qin  = (int)$r['qin'];
        $qout = (int)$r['qout'];
        $open = $cur - $qin + $qout;      // موجودی ابتدای دوره
        $tIn += $qin; $tOut += $qout;

        $rows[] = [
            'n'      => $i + 1,
            'pid'    => (int)$r['pid'],
            'sku'    => $r['sku'],
            'name'   => $r['name'],
            'serial' => $r['serial'],
            'cat'    => $r['pcat'] ?: $r['cat'],
            'unit'   => $r['unit'],
            'min'    => (int)$r['min_qty'],
            'max'    => $r['max_qty'] !== null ? (int)$r['max_qty'] : null,
            'open'   => $open,
            'in'     => $qin,
            'out'    => $qout,
            'close'  => $cur,
        ];
    }

    json_success([
        'rows'  => $rows,
        'total' => ['items' => count($rows), 'in' => $tIn, 'out' => $tOut],
        'meta'  => ['title' => 'کاردکس کالاها', 'from' => $from, 'to' => $to],
    ]);
}


// ───────── GET /api/warehouse/rp-moves ─────────  گزارش ورود و خروج
if ($method === 'GET' && $id === 'rp-moves') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['rows' => []]);

    $allowed = array_map('intval', array_column(whx_user_warehouses($u), 'id'));
    if (!$allowed) json_success(['rows' => []]);

    $wid = (int)($_GET['warehouse_id'] ?? 0);
    if ($wid && !in_array($wid, $allowed, true)) json_error('دسترسی ندارید', 403);
    $ids = $wid ? [$wid] : $allowed;
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    [$from, $to] = whr_range();
    $dir = $_GET['dir'] ?? '';          // in | out | خالی

    $sql = "SELECT m.created_at, m.move_type, m.qty, m.balance_after, m.reason,
                   d.doc_no, d.doc_type, d.party_name, d.doc_date,
                   w.name AS wname,
                   p.id AS pid, p.name, p.sku, p.serial, p.unit,
                   c.name AS cat, pc.name AS pcat
            FROM wh_moves m
            LEFT JOIN wh_docs   d ON d.id = m.doc_id
            JOIN warehouses w     ON w.id = m.warehouse_id
            JOIN products   p     ON p.id = m.product_id
            LEFT JOIN product_categories c  ON c.id = p.category_id
            LEFT JOIN product_categories pc ON pc.id = c.parent_id
            WHERE m.company_id = ? AND m.warehouse_id IN ($ph)
              AND DATE(m.created_at) BETWEEN ? AND ?";
    $params = array_merge([$cid], $ids, [$from, $to]);

    if (in_array($dir, ['in', 'out'], true)) {
        $sql .= " AND m.move_type = ?";
        $params[] = $dir;
    }
    $sql .= " ORDER BY m.id DESC LIMIT 5000";

    $st = db()->prepare($sql);
    $st->execute($params);

    $rows = []; $tIn = 0; $tOut = 0;
    foreach ($st->fetchAll() as $i => $r) {
        $q = (int)$r['qty'];
        if ($r['move_type'] === 'in') $tIn += $q; else $tOut += $q;
        $rows[] = [
            'n'      => $i + 1,
            'date'   => $r['doc_date'] ?: substr((string)$r['created_at'], 0, 10),
            'doc_no' => $r['doc_no'],
            'type'   => $r['doc_type'],
            'party'  => $r['party_name'],
            'wname'  => $r['wname'],
            'pid'    => (int)$r['pid'],
            'sku'    => $r['sku'],
            'name'   => $r['name'],
            'serial' => $r['serial'],
            'cat'    => $r['pcat'] ?: $r['cat'],
            'unit'   => $r['unit'],
            'in'     => $r['move_type'] === 'in'  ? $q : 0,
            'out'    => $r['move_type'] === 'out' ? $q : 0,
            'bal'    => (int)$r['balance_after'],
        ];
    }

    json_success([
        'rows'  => $rows,
        'total' => ['items' => count($rows), 'in' => $tIn, 'out' => $tOut],
        'meta'  => ['title' => 'گزارش ورود و خروج', 'from' => $from, 'to' => $to],
    ]);
}


// ───────── GET /api/warehouse/rp-meta ─────────  دادهٔ کمکی گزارش
if ($method === 'GET' && $id === 'rp-meta') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);

    // دسته‌های موجود
    $c = db()->prepare("SELECT DISTINCT COALESCE(pc.name, c.name) AS cat
                        FROM products p
                        LEFT JOIN product_categories c  ON c.id = p.category_id
                        LEFT JOIN product_categories pc ON pc.id = c.parent_id
                        WHERE p.company_id = ? AND COALESCE(pc.name, c.name) IS NOT NULL
                        ORDER BY cat");
    $c->execute([$cid]);

    $co = db()->prepare("SELECT name, phone, address FROM companies WHERE id = ?");
    $co->execute([$cid]);

    json_success([
        'categories' => array_column($c->fetchAll(), 'cat'),
        'warehouses' => whx_user_warehouses($u),
        'company'    => $co->fetch() ?: null,
    ]);
}
