<?php
// ═══════════════════════════════════════════════════════════
//  مسیرهای تولید — به warehouse_ops.php ضمیمه می‌شود
// ═══════════════════════════════════════════════════════════

const PR_EDIT = ['superadmin', 'manager', 'warehouse'];

// ───────── GET /api/warehouse/pr-init ─────────
if ($method === 'GET' && $id === 'pr-init') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);

    json_success([
        'warehouses' => whx_user_warehouses($u),
        'can_edit'   => in_array($u['role'], PR_EDIT, true),
        'labor_rate' => (int) get_setting('prod_labor_rate', 500000),
        'overhead'   => (float) get_setting('prod_overhead_pct', 20),
    ]);
}


// ───────── GET /api/warehouse/pr-boms ─────────  فهرست فرمول‌ها
if ($method === 'GET' && $id === 'pr-boms') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['boms' => []]);

    $st = db()->prepare(
        "SELECT b.*, p.name AS product_name, p.unit,
                (SELECT COUNT(*) FROM bom_items WHERE bom_id = b.id) AS n_items
         FROM bom b JOIN products p ON p.id = b.product_id
         WHERE b.company_id = ? ORDER BY b.is_active DESC, b.id DESC");
    $st->execute([$cid]);

    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'       => (int)$r['id'],
            'name'     => $r['name'],
            'pid'      => (int)$r['product_id'],
            'product'  => $r['product_name'],
            'unit'     => $r['unit'],
            'output'   => (int)$r['output_qty'],
            'items'    => (int)$r['n_items'],
            'labor'    => (int)$r['labor_rate'],
            'overhead' => (float)$r['overhead_pct'],
            'waste'    => (float)$r['waste_pct'],
            'active'   => (int)$r['is_active'] === 1,
        ];
    }
    json_success(['boms' => $out]);
}


// ───────── GET /api/warehouse/pr-bom/{id} ─────────  جزئیات فرمول
if ($method === 'GET' && $id === 'pr-bom' && !empty($parts[3]) && ctype_digit((string)$parts[3])) {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);

    $b = db()->prepare("SELECT * FROM bom WHERE id = ? AND company_id = ?");
    $b->execute([(int)$parts[3], $cid]);
    $bom = $b->fetch();
    if (!$bom) json_error('فرمول یافت نشد', 404);

    $it = db()->prepare("SELECT i.*, p.name, p.unit, p.cost_price
                         FROM bom_items i JOIN products p ON p.id = i.product_id
                         WHERE i.bom_id = ? ORDER BY i.id");
    $it->execute([(int)$parts[3]]);

    $items = [];
    foreach ($it->fetchAll() as $r) {
        $items[] = [
            'product_id' => (int)$r['product_id'],
            'name'       => $r['name'],
            'unit'       => $r['unit'],
            'qty'        => (float)$r['qty'],
            'cost'       => (int)$r['cost_price'],
            'note'       => $r['note'],
        ];
    }
    json_success(['bom' => $bom, 'items' => $items]);
}


// ───────── POST /api/warehouse/pr-bom ─────────  ثبت یا ویرایش فرمول
if ($method === 'POST' && $id === 'pr-bom') {
    $u   = require_role(...PR_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b     = get_body();
    $bomId = (int)($b['id'] ?? 0);
    $pid   = (int)($b['product_id'] ?? 0);
    $name  = trim((string)($b['name'] ?? ''));
    $items = $b['items'] ?? [];

    if (mb_strlen($name) < 2) json_error('نام فرمول الزامی است');
    if (!$pid)                json_error('محصول نهایی را انتخاب کنید');
    if (!is_array($items) || !$items) json_error('حداقل یک ماده اولیه لازم است');

    $c = db()->prepare("SELECT 1 FROM products WHERE id=? AND company_id=?");
    $c->execute([$pid, $cid]);
    if (!$c->fetchColumn()) json_error('محصول یافت نشد');

    $out   = max(1, (int)($b['output_qty'] ?? 1));
    $rate  = max(0, (int)($b['labor_rate'] ?? 0));
    $ov    = max(0, min(500, (float)($b['overhead_pct'] ?? 0)));
    $waste = max(0, min(90,  (float)($b['waste_pct'] ?? 0)));

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($bomId) {
            $chk = $pdo->prepare("SELECT 1 FROM bom WHERE id=? AND company_id=?");
            $chk->execute([$bomId, $cid]);
            if (!$chk->fetchColumn()) throw new Exception('فرمول یافت نشد');

            $pdo->prepare("UPDATE bom SET product_id=?, name=?, output_qty=?,
                           labor_rate=?, overhead_pct=?, waste_pct=?, note=?
                           WHERE id=?")
                ->execute([$pid, mb_substr($name,0,150), $out, $rate, $ov, $waste,
                           mb_substr(trim((string)($b['note'] ?? '')),0,2000) ?: null, $bomId]);
            $pdo->prepare("DELETE FROM bom_items WHERE bom_id=?")->execute([$bomId]);
        } else {
            $pdo->prepare("INSERT INTO bom
                (company_id, product_id, name, output_qty, labor_rate, overhead_pct, waste_pct, note)
                VALUES (?,?,?,?,?,?,?,?)")
                ->execute([$cid, $pid, mb_substr($name,0,150), $out, $rate, $ov, $waste,
                           mb_substr(trim((string)($b['note'] ?? '')),0,2000) ?: null]);
            $bomId = (int)$pdo->lastInsertId();
        }

        $n = 0;
        foreach ($items as $it) {
            $ipid = (int)($it['product_id'] ?? 0);
            $iqty = (float)($it['qty'] ?? 0);
            if (!$ipid || $iqty <= 0) continue;
            if ($ipid === $pid) throw new Exception('محصول نمی‌تواند مادهٔ اولیهٔ خودش باشد');

            $pdo->prepare("INSERT INTO bom_items (bom_id, product_id, qty, note) VALUES (?,?,?,?)")
                ->execute([$bomId, $ipid, $iqty,
                           mb_substr(trim((string)($it['note'] ?? '')),0,200) ?: null]);
            $n++;
        }
        if (!$n) throw new Exception('هیچ مادهٔ معتبری ثبت نشد');

        $pdo->commit();
        json_success(['id' => $bomId], 'فرمول ذخیره شد');

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error($e->getMessage());
    }
}


// ───────── DELETE /api/warehouse/pr-bom/{id} ─────────
if ($method === 'DELETE' && $id === 'pr-bom' && !empty($parts[3]) && ctype_digit((string)$parts[3])) {
    $u   = require_role(...PR_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    $bid = (int)$parts[3];

    $c = db()->prepare("SELECT COUNT(*) FROM prod_orders WHERE bom_id=? AND status<>'canceled'");
    $c->execute([$bid]);
    if ((int)$c->fetchColumn() > 0) {
        db()->prepare("UPDATE bom SET is_active=0 WHERE id=? AND company_id=?")
            ->execute([$bid, $cid]);
        json_success([], 'فرمول غیرفعال شد (سفارش تولید دارد)');
    }

    db()->prepare("DELETE FROM bom_items WHERE bom_id=?")->execute([$bid]);
    db()->prepare("DELETE FROM bom WHERE id=? AND company_id=?")->execute([$bid, $cid]);
    json_success([], 'فرمول حذف شد');
}


// ───────── GET /api/warehouse/pr-need ─────────  نیاز مواد
if ($method === 'GET' && $id === 'pr-need') {
    $u     = require_role(...WH_ROLES);
    $cid   = (int)($u['cid'] ?? 0);
    $bomId = (int)($_GET['bom_id'] ?? 0);
    $qty   = max(1, (int)($_GET['qty'] ?? 1));
    $whRaw = (int)($_GET['wh_raw'] ?? 0);
    if (!$bomId) json_error('فرمول مشخص نیست');

    $c = db()->prepare("SELECT 1 FROM bom WHERE id=? AND company_id=?");
    $c->execute([$bomId, $cid]);
    if (!$c->fetchColumn()) json_error('فرمول یافت نشد', 404);

    $rows = pr_material_need($bomId, $qty, $whRaw);
    $short = array_filter($rows, fn($r) => $r['short'] > 0);
    $cost  = array_sum(array_map(fn($r) => $r['need'] * $r['unit_cost'], $rows));

    json_success([
        'materials'  => $rows,
        'can_make'   => count($short) === 0,
        'short_count'=> count($short),
        'cost_material' => $cost,
    ]);
}


// ───────── GET /api/warehouse/pr-orders ─────────
if ($method === 'GET' && $id === 'pr-orders') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['orders' => []]);

    $st = $_GET['status'] ?? '';
    $sql = "SELECT o.*, p.name AS product_name, p.unit, b.name AS bom_name,
                   w1.name AS wh_raw_name, w2.name AS wh_out_name,
                   u.full_name AS creator
            FROM prod_orders o
            JOIN products p ON p.id = o.product_id
            LEFT JOIN bom b  ON b.id = o.bom_id
            LEFT JOIN warehouses w1 ON w1.id = o.wh_raw
            LEFT JOIN warehouses w2 ON w2.id = o.wh_out
            LEFT JOIN users u ON u.id = o.created_by
            WHERE o.company_id = ?";
    $params = [$cid];
    if (in_array($st, ['draft','ready','running','done','canceled'], true)) {
        $sql .= " AND o.status = ?"; $params[] = $st;
    }
    $sql .= " ORDER BY o.priority DESC, o.id DESC LIMIT 300";

    $q = db()->prepare($sql);
    $q->execute($params);

    $out = [];
    foreach ($q->fetchAll() as $r) {
        $out[] = [
            'id'        => (int)$r['id'],
            'no'        => $r['order_no'],
            'product'   => $r['product_name'],
            'unit'      => $r['unit'],
            'bom'       => $r['bom_name'],
            'target'    => (int)$r['qty_target'],
            'produced'  => (int)$r['qty_produced'],
            'waste'     => (int)$r['qty_waste'],
            'status'    => $r['status'],
            'priority'  => (int)$r['priority'],
            'due'       => $r['due_date'],
            'wh_raw'    => $r['wh_raw_name'],
            'wh_out'    => $r['wh_out_name'],
            'cost_unit' => (int)$r['cost_unit'],
            'cost_total'=> (int)$r['cost_total'],
            'creator'   => $r['creator'],
            'created'   => $r['created_at'],
        ];
    }
    json_success(['orders' => $out]);
}


// ───────── POST /api/warehouse/pr-order ─────────  سفارش تولید جدید
if ($method === 'POST' && $id === 'pr-order') {
    $u   = require_role('manager', 'superadmin', 'warehouse');
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b     = get_body();
    $bomId = (int)($b['bom_id'] ?? 0);
    $qty   = (int)($b['qty'] ?? 0);
    $whRaw = (int)($b['wh_raw'] ?? 0);
    $whOut = (int)($b['wh_out'] ?? 0);

    if (!$bomId) json_error('فرمول را انتخاب کنید');
    if ($qty < 1) json_error('تعداد باید حداقل ۱ باشد');
    if (!$whRaw || !$whOut) json_error('انبار مواد و محصول را مشخص کنید');
    if (!whx_can($u, $whRaw) || !whx_can($u, $whOut))
        json_error('به این انبارها دسترسی ندارید', 403);

    $bq = db()->prepare("SELECT product_id, labor_rate, overhead_pct FROM bom
                         WHERE id=? AND company_id=? AND is_active=1");
    $bq->execute([$bomId, $cid]);
    $bom = $bq->fetch();
    if (!$bom) json_error('فرمول یافت نشد یا غیرفعال است');

    $no = pr_next_no($cid);
    db()->prepare("INSERT INTO prod_orders
        (company_id, order_no, bom_id, product_id, qty_target,
         wh_raw, wh_out, status, priority, due_date,
         labor_rate, overhead_pct, note, created_by)
        VALUES (?,?,?,?,?,?,?,'ready',?,?,?,?,?,?)")
        ->execute([
            $cid, $no, $bomId, (int)$bom['product_id'], $qty,
            $whRaw, $whOut,
            max(1, min(3, (int)($b['priority'] ?? 1))),
            $b['due_date'] ?? null,
            (int)($b['labor_rate'] ?? $bom['labor_rate']),
            (float)($b['overhead_pct'] ?? $bom['overhead_pct']),
            mb_substr(trim((string)($b['note'] ?? '')), 0, 2000) ?: null,
            (int)$u['uid'],
        ]);

    json_success(['id' => (int)db()->lastInsertId(), 'no' => $no], 'سفارش تولید ثبت شد');
}


// ───────── POST /api/warehouse/pr-run/{id} ─────────  اجرای تولید
if ($method === 'POST' && $id === 'pr-run' && !empty($parts[3]) && ctype_digit((string)$parts[3])) {
    $u   = require_role(...PR_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    $b   = get_body();

    $r = pr_execute($cid, (int)$u['uid'], (int)$parts[3], $b);
    if (!$r['ok']) json_error($r['error'] ?? 'اجرای تولید ناموفق بود');

    json_success([
        'doc_in'  => $r['doc_in'],
        'doc_out' => $r['doc_out'],
        'cost'    => $r['cost'],
    ], 'تولید ثبت شد');
}


// ───────── POST /api/warehouse/pr-cancel/{id} ─────────
if ($method === 'POST' && $id === 'pr-cancel' && !empty($parts[3]) && ctype_digit((string)$parts[3])) {
    $u   = require_role(...PR_EDIT);
    $cid = (int)($u['cid'] ?? 0);

    $q = db()->prepare("SELECT status FROM prod_orders WHERE id=? AND company_id=?");
    $q->execute([(int)$parts[3], $cid]);
    $st = $q->fetchColumn();
    if (!$st) json_error('سفارش یافت نشد', 404);
    if ($st === 'done') json_error('سفارش تکمیل‌شده قابل لغو نیست');

    db()->prepare("UPDATE prod_orders SET status='canceled' WHERE id=?")
        ->execute([(int)$parts[3]]);
    json_success([], 'سفارش لغو شد');
}


// ───────── GET /api/warehouse/pr-report ─────────  سود هر محصول
if ($method === 'GET' && $id === 'pr-report') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['rows' => []]);

    $st = db()->prepare(
        "SELECT p.id, p.name, p.unit, p.price, p.cost_price,
                COALESCE(SUM(o.qty_produced), 0) AS produced,
                COALESCE(SUM(o.cost_total), 0)   AS total_cost,
                COUNT(o.id) AS runs
         FROM products p
         LEFT JOIN prod_orders o ON o.product_id = p.id AND o.status = 'done'
         WHERE p.company_id = ? AND p.cost_price > 0
         GROUP BY p.id
         HAVING produced > 0 OR p.cost_price > 0
         ORDER BY produced DESC LIMIT 500");
    $st->execute([$cid]);

    $rows = [];
    foreach ($st->fetchAll() as $i => $r) {
        $price = (int)$r['price'];
        $cost  = (int)$r['cost_price'];
        $marg  = $price > 0 ? round(($price - $cost) / $price * 100, 1) : null;
        $rows[] = [
            'n'        => $i + 1,
            'name'     => $r['name'],
            'unit'     => $r['unit'],
            'price'    => $price,
            'cost'     => $cost,
            'profit'   => $price - $cost,
            'margin'   => $marg,
            'produced' => (int)$r['produced'],
            'runs'     => (int)$r['runs'],
            'total_cost' => (int)$r['total_cost'],
        ];
    }
    json_success(['rows' => $rows]);
}
