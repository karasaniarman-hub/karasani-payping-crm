<?php
// ═══════════════════════════════════════════════════════════
//  عملیات انبار — Karasani CRM  (فاز ۲)
//  مسیر: /api/warehouse/...
// ═══════════════════════════════════════════════════════════

const WH_ROLES = ['superadmin', 'manager', 'warehouse', 'marketing', 'supervisor'];
const WH_EDIT  = ['superadmin', 'manager', 'warehouse'];

/** انبارهای در دسترس کاربر */
function whx_user_warehouses(array $u): array {
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) return [];

    // مدیرکل و سوپرادمین: همه
    if (in_array($u['role'], ['manager', 'superadmin'], true)) {
        $q = db()->prepare("SELECT id, name, wtype, is_main, province, county
                            FROM warehouses WHERE company_id=? AND status='active'
                            ORDER BY is_main DESC, name");
        $q->execute([$cid]);
        return $q->fetchAll();
    }

    // انبار اختصاص‌یافته به کاربر
    if (function_exists('user_warehouse_ids')) {
        $ids = user_warehouse_ids((int)$u['uid']);
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $q = db()->prepare("SELECT id, name, wtype, is_main, province, county
                                FROM warehouses
                                WHERE company_id=? AND status='active' AND id IN ($ph)
                                ORDER BY is_main DESC, name");
            $q->execute(array_merge([$cid], $ids));
            return $q->fetchAll();
        }
    }

    // انبار منطقهٔ کاربر
    $r = db()->prepare("SELECT province FROM user_regions WHERE user_id=? ORDER BY id LIMIT 1");
    $r->execute([(int)$u['uid']]);
    $prov = $r->fetchColumn();
    if ($prov) {
        $q = db()->prepare("SELECT id, name, wtype, is_main, province, county
                            FROM warehouses
                            WHERE company_id=? AND status='active' AND province=?
                            ORDER BY is_main DESC, name");
        $q->execute([$cid, $prov]);
        $rows = $q->fetchAll();
        if ($rows) return $rows;
    }

    // انبار اصلی
    $q = db()->prepare("SELECT id, name, wtype, is_main, province, county
                        FROM warehouses WHERE company_id=? AND status='active'
                        ORDER BY is_main DESC, id LIMIT 1");
    $q->execute([$cid]);
    return $q->fetchAll();
}

/** آیا این انبار در دسترس کاربر است */
function whx_can(array $u, int $wid): bool {
    foreach (whx_user_warehouses($u) as $w) if ((int)$w['id'] === $wid) return true;
    return false;
}


// ───────── GET /api/warehouse/init ─────────  دادهٔ اولیهٔ پنل
if ($method === 'GET' && $id === 'wh-init') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);

    $whs = whx_user_warehouses($u);

    // stock-authority-v4 — همهٔ انبارهای شرکت، فقط برای مقصد انتقال
    $aw = db()->prepare("SELECT id, name, wtype, is_main, province, county
                         FROM warehouses WHERE company_id=? AND status='active'
                         ORDER BY is_main DESC, name");
    $aw->execute([$cid]);

    json_success([
        'warehouses'     => $whs,
        'all_warehouses' => $aw->fetchAll(),
        'has_wh'         => count($whs) > 0,
        'can_edit'       => in_array($u['role'], WH_EDIT, true),
        'is_manager'     => in_array($u['role'], ['manager', 'superadmin'], true),
        'neg_stock'      => get_setting('wh_negative_stock', '0') === '1',
    ]);
}


// ───────── GET /api/warehouse/stock ─────────  موجودی
if ($method === 'GET' && $id === 'wh-stock') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['items' => []]);

    $wid = (int)($_GET['warehouse_id'] ?? 0);
    $q   = trim((string)($_GET['q'] ?? ''));
    $low = !empty($_GET['low']);          // فقط زیر حد کمینه
    // ═══ wh-zero-v1 ═══
    // پیش‌فرض: کالای صفر در انبار جاری پنهان است. رابط برای دیدنشان
    // zero=1 می‌فرستد. فقط در حالت تک‌انبار معنا دارد.
    $showZero = !empty($_GET['zero']);

    $allowed = array_column(whx_user_warehouses($u), 'id');
    if (!$allowed) json_success(['items' => [], 'no_warehouse' => true]);
    if ($wid && !in_array($wid, array_map('intval', $allowed), true))
        json_error('به این انبار دسترسی ندارید', 403);

    $ids = $wid ? [$wid] : array_map('intval', $allowed);
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    // ═══ stock-authority-v3 ═══
    // با انتخاب یک انبار مشخص، فهرست از سمت «محصولات» ساخته می‌شود تا کالایی که
    // سرپرست فروش تازه تعریف کرده (و هنوز هیچ سند انباری ندارد) هم با تعداد ۰
    // دیده شود و انباردار بتواند همان‌جا عددش را بزند.
    // در حالت «همهٔ انبارها» رفتار قبلی حفظ می‌شود؛ ماتریس محصول×انبار معنا ندارد.
    $singleWh = ($wid > 0);

    if ($singleWh) {
        // ═══ stock-authority-v4 ═══
        // تور ایمنی: کالایی که در همین انبار موجودی یا ردیف دارد همیشه دیده
        // می‌شود، حتی اگر خارج از دامنهٔ منطقه‌ای کاربر باشد. بدون این، کالای
        // منتقل‌شده از انبار منطقهٔ دیگر در انبار مقصد نامرئی می‌ماند.
        $scope = function_exists('product_scope_filter')
               ? product_scope_filter($u, 'p') : ['sql'=>'','params'=>[]];
        $scopeSql = ''; $scopeParams = [];
        if ($scope['sql'] !== '') {
            $inner = ltrim($scope['sql']);
            if (strncasecmp($inner, 'AND ', 4) === 0) $inner = substr($inner, 4);
            $scopeSql    = " AND ( $inner OR s.id IS NOT NULL )";
            $scopeParams = $scope['params'];
        }

        $sql = "SELECT s.id, ? AS warehouse_id, COALESCE(s.qty,0) AS qty,
                       COALESCE(s.initial_qty,0) AS initial_qty, s.location,
                       w.name AS warehouse_name,
                       p.id AS product_id, p.name AS product_name, p.sku, p.serial,
                       p.unit, p.image_url, p.min_qty, p.max_qty, p.price, p.product_type,
                       c.name  AS category_name,
                       p.category_id,                          -- cat-filter-v1-fix
                       c.parent_id AS parent_category_id,      -- cat-filter-v1
                       pc.name AS parent_category_name
                FROM products p
                JOIN warehouses w ON w.id = ? AND w.company_id = p.company_id
                LEFT JOIN wh_stock s
                       ON s.product_id = p.id AND s.warehouse_id = ? AND s.company_id = p.company_id
                LEFT JOIN product_categories c  ON c.id = p.category_id
                LEFT JOIN product_categories pc ON pc.id = c.parent_id
                WHERE p.company_id = ? AND p.status = 'active'";
        $params = [$wid, $wid, $wid, $cid];

        if ($scopeSql !== '') {
            $sql .= $scopeSql;
            $params = array_merge($params, $scopeParams);
        }
        if ($q !== '') {
            $sql .= " AND (p.name LIKE ? OR p.sku LIKE ? OR p.serial LIKE ?)";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }
        if ($low) $sql .= " AND p.min_qty > 0 AND COALESCE(s.qty,0) <= p.min_qty";

        // ═══ wh-zero-v1 ═══
        // کالای صفر پنهان می‌شود مگر کاربر بخواهد. «کسری موجودی» خودش
        // شامل صفرهاست، پس وقتی آن فعال است این فیلتر اعمال نمی‌شود.
        if (!$showZero && !$low) $sql .= " AND COALESCE(s.qty,0) <> 0";

        $sql .= " ORDER BY p.name LIMIT 1000";
    } else {
        $sql = "SELECT s.id, s.warehouse_id, s.qty, s.initial_qty, s.location,
                   w.name AS warehouse_name,
                   s.product_id,
                   p.name AS product_name, p.sku, p.serial, p.unit, p.image_url,
                   p.min_qty, p.max_qty, p.price, p.product_type,
                   c.name  AS category_name,
                   p.category_id,                              -- cat-filter-v1-fix
                   c.parent_id AS parent_category_id,          -- cat-filter-v1
                   pc.name AS parent_category_name
            FROM wh_stock s
            JOIN warehouses w ON w.id = s.warehouse_id
            JOIN products   p ON p.id = s.product_id
            LEFT JOIN product_categories c  ON c.id = p.category_id
            LEFT JOIN product_categories pc ON pc.id = c.parent_id
            WHERE s.company_id = ? AND s.warehouse_id IN ($ph)";
        $params = array_merge([$cid], $ids);

        if ($q !== '') {
            $sql .= " AND (p.name LIKE ? OR p.sku LIKE ? OR p.serial LIKE ?)";
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }
        if ($low) $sql .= " AND p.min_qty > 0 AND s.qty <= p.min_qty";

        $sql .= " ORDER BY p.name LIMIT 1000";
    }

    $st = db()->prepare($sql);
    $st->execute($params);

    $items = [];
    foreach ($st->fetchAll() as $r) {
        $items[] = [
            'id'         => (int)$r['id'],
            'wid'        => (int)$r['warehouse_id'],
            'wname'      => $r['warehouse_name'],
            'pid'        => (int)$r['product_id'],
            'name'       => $r['product_name'],
            'sku'        => $r['sku'],
            'serial'     => $r['serial'],
            'unit'       => $r['unit'],
            'image'      => $r['image_url'],
            'qty'        => (int)$r['qty'],
            'initial'    => (int)$r['initial_qty'],
            'location'   => $r['location'],
            'min'        => (int)$r['min_qty'],
            'max'        => $r['max_qty'] !== null ? (int)$r['max_qty'] : null,
            'type'       => $r['product_type'],
            // cat-filter-v1 — شناسه‌ها هم فرستاده می‌شوند تا فیلتر دوسطحی
            // به تطبیق نام تکیه نکند
            'category'   => $r['parent_category_name'] ?: $r['category_name'],
            'cat_id'     => $r['category_id'] ?? null,
            'cat_name'   => $r['category_name'],
            'parent_id'  => $r['parent_category_id'] ?? null,
            'parent_name'=> $r['parent_category_name'],
            'low'        => (int)$r['min_qty'] > 0 && (int)$r['qty'] <= (int)$r['min_qty'],
        ];
    }
    // ═══ wh-zero-v1 ═══
    // تعداد کالاهای صفرِ پنهان‌شده، تا رابط بتواند خبر بدهد که
    // فهرست ناقص نیست بلکه فیلتر شده است.
    $hiddenZero = 0;
    if ($singleWh && !$showZero && !$low) {
        try {
            $cq = "SELECT COUNT(*) FROM products p
                   LEFT JOIN wh_stock s ON s.product_id = p.id
                        AND s.warehouse_id = ? AND s.company_id = p.company_id
                   WHERE p.company_id = ? AND p.status = 'active'
                     AND COALESCE(s.qty,0) = 0";
            $cp = [$wid, $cid];

            // ═══ wh-zero-v1-fix ═══
            // همان قید دامنه‌ای که کوئری فهرست دارد. بدون این، شمارش
            // محصولاتی را می‌شمارد که کاربر حق دیدنشان را ندارد و عدد
            // نوار خبر بزرگ‌تر از تعداد ردیف‌هایی می‌شود که با «نمایش
            // صفرها» ظاهر می‌شوند.
            // $scopeSql شامل تور ایمنی stock-authority-v4 هم هست، پس
            // رفتار دو کوئری دقیقاً یکی می‌ماند.
            // پیش از شرط جستجو می‌آید تا جای ? ها با آرایه بخواند.
            if ($scopeSql !== '') {
                $cq .= $scopeSql;
                $cp = array_merge($cp, $scopeParams);
            }

            if ($q !== '') {
                $cq .= " AND (p.name LIKE ? OR p.sku LIKE ? OR p.serial LIKE ?)";
                $lk = '%' . $q . '%';
                array_push($cp, $lk, $lk, $lk);
            }
            $cs = db()->prepare($cq);
            $cs->execute($cp);
            $hiddenZero = (int)$cs->fetchColumn();
        } catch (Exception $e) { $hiddenZero = 0; }
    }

    json_success(['items' => $items, 'hidden_zero' => $hiddenZero]);
}


// ───────── GET /api/warehouse/find ─────────  جستجوی کالا برای فرم
if ($method === 'GET' && $id === 'wh-find') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    $q   = trim((string)($_GET['q'] ?? ''));
    $wid = (int)($_GET['warehouse_id'] ?? 0);
    if (!$cid) json_success(['products' => []]);
    $showAll = !empty($_GET['all']);
    if ($q === '' && !$showAll) json_success(['products' => []]);

    $like = '%' . $q . '%';

    // ═══ stock-authority-v2 — دامنهٔ منطقه‌ای انباردار ═══
    // کالایی که همین حالا در انبار مقصد موجودی دارد همیشه دیده می‌شود،
    // حتی اگر خارج از دامنه باشد؛ وگرنه انباردار نمی‌تواند اصلاحش کند.
    $scope = function_exists('product_scope_filter')
           ? product_scope_filter($u, 'p') : ['sql'=>'','params'=>[]];
    $scopeSql = ''; $scopeParams = [];
    if ($scope['sql'] !== '') {
        $inner = ltrim($scope['sql']);
        if (strncasecmp($inner, 'AND ', 4) === 0) $inner = substr($inner, 4);
        $scopeSql = " AND ( $inner
                     OR EXISTS (SELECT 1 FROM wh_stock ws
                                WHERE ws.product_id = p.id AND ws.warehouse_id = ?) )";
        $scopeParams = array_merge($scope['params'], [$wid]);
    }

    $st = db()->prepare(
        "SELECT p.id, p.name, p.sku, p.serial, p.unit, p.price, p.product_type,
                COALESCE(pc.name, c.name) AS cat,
                COALESCE((SELECT qty FROM wh_stock
                          WHERE product_id=p.id AND warehouse_id=?), 0) AS qty
         FROM products p
         LEFT JOIN product_categories c  ON c.id = p.category_id
         LEFT JOIN product_categories pc ON pc.id = c.parent_id
         WHERE p.company_id = ? AND p.status = 'active'
           AND (? = '' OR p.name LIKE ? OR p.sku LIKE ? OR p.serial LIKE ?)
           AND (? = '' OR COALESCE(pc.name, c.name, '') = ? OR c.name = ?)
           $scopeSql
         ORDER BY COALESCE(pc.name, c.name, 'ی'), p.name LIMIT 300");   // wh-find cat filter
    $fcat = trim((string)($_GET['cat'] ?? ''));
    $st->execute(array_merge([$wid, $cid, $q, $like, $like, $like, $fcat, $fcat, $fcat], $scopeParams));

    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'   => (int)$r['id'],   'name'   => $r['name'],
            'sku'  => $r['sku'],       'serial' => $r['serial'],
            'unit' => $r['unit'],      'price'  => (int)$r['price'],
            'qty'  => (int)$r['qty'],  'type'   => $r['product_type'],
            'cat'  => $r['cat'],
        ];
    }
    json_success(['products' => $out]);
}


// ═══════════════════════════════════════════════════════════
//  POST /api/warehouse/wh-setqty — stock-authority-v3
//  تعیین مستقیم تعداد یک کالا در یک انبار.
//  عدد نهایی گرفته می‌شود، اختلاف با موجودی فعلی محاسبه و به صورت
//  سند «اصلاح» ثبت می‌شود تا کاردکس و wh_moves دست‌نخورده و درست بماند.
//  هرگز مستقیم روی wh_stock یا products.stock نمی‌نویسد.
// ═══════════════════════════════════════════════════════════
if ($method === 'POST' && $id === 'wh-setqty') {
    $u   = require_role(...WH_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b   = get_body();
    $wid = (int)($b['warehouse_id'] ?? 0);
    $pid = (int)($b['product_id'] ?? 0);

    if (!$wid || !$pid)               json_error('انبار و کالا الزامی است');
    if (!isset($b['qty']))            json_error('تعداد الزامی است');
    if (!is_numeric($b['qty']))       json_error('تعداد باید عدد باشد');

    $target = (int)$b['qty'];
    if ($target < 0)                  json_error('تعداد نمی‌تواند منفی باشد');
    if ($target > 100000000)          json_error('تعداد خارج از محدودهٔ مجاز است');

    if (!whx_can($u, $wid)) json_error('به این انبار دسترسی ندارید', 403);

    // کالا باید متعلق به همین شرکت باشد — مرز چندمستاجری
    $c = db()->prepare("SELECT name FROM products WHERE id=? AND company_id=? AND status='active' LIMIT 1");
    $c->execute([$pid, $cid]);
    $pname = $c->fetchColumn();
    if (!$pname) json_error('کالا یافت نشد', 404);

    // موجودی فعلی همین انبار
    $s = db()->prepare("SELECT qty FROM wh_stock WHERE company_id=? AND warehouse_id=? AND product_id=? LIMIT 1");
    $s->execute([$cid, $wid, $pid]);
    $cur = (int)($s->fetchColumn() ?: 0);

    $delta = $target - $cur;
    if ($delta === 0) json_success(['qty' => $cur, 'changed' => false], 'تغییری لازم نبود');

    $res = wh_apply_doc($cid, (int)($u['uid'] ?? 0), [
        'type'         => 'adjust',
        'warehouse_id' => $wid,
        'ref_type'     => 'setqty',
        'note'         => 'تعیین تعداد از فهرست موجودی: ' . $cur . ' ← ' . $target,
        'items'        => [['product_id' => $pid, 'qty' => $delta]],
    ]);

    if (empty($res['ok'])) json_error($res['error'] ?? 'ثبت نشد', 400);

    json_success([
        'qty'     => $target,
        'before'  => $cur,
        'delta'   => $delta,
        'doc_no'  => $res['doc_no'] ?? null,
        'changed' => true,
    ], 'تعداد ثبت شد');
}


// ───────── POST /api/warehouse/doc ─────────  ثبت سند
if ($method === 'POST' && $id === 'wh-doc') {
    $u   = require_role(...WH_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b    = get_body();
    $type = trim((string)($b['type'] ?? ''));
    if (!in_array($type, ['in', 'out', 'transfer', 'adjust'], true))
        json_error('نوع سند نامعتبر است');

    $wFrom = (int)($b['warehouse_id'] ?? 0);
    $wTo   = (int)($b['warehouse_to'] ?? 0);

    if (!whx_can($u, $wFrom)) json_error('به انبار مبدأ دسترسی ندارید', 403);
    // ═══ stock-authority-v4 ═══
    // مقصد انتقال می‌تواند هر انبار فعال همین شرکت باشد، نه فقط انبارهای خود
    // کاربر. مرز چندمستاجری با قید company_id حفظ می‌شود.
    if ($type === 'transfer') {
        $c = db()->prepare("SELECT 1 FROM warehouses WHERE id=? AND company_id=? AND status='active'");
        $c->execute([$wTo, $cid]);
        if (!$c->fetchColumn()) json_error('انبار مقصد یافت نشد', 404);
    }

    $items = $b['items'] ?? [];
    if (!is_array($items) || !$items) json_error('حداقل یک قلم کالا لازم است');
    if (count($items) > 200) json_error('حداکثر ۲۰۰ قلم در هر سند');

    $r = wh_apply_doc($cid, (int)$u['uid'], [
        'type'         => $type,
        'date'         => $b['date'] ?? date('Y-m-d'),
        'warehouse_id' => $wFrom,
        'warehouse_to' => $wTo,
        'party_id'     => $b['party_id']   ?? null,
        'party_name'   => $b['party_name'] ?? null,
        'note'         => $b['note']       ?? null,
        'ref_type'     => 'manual',
        'items'        => $items,
    ]);

    if (!$r['ok']) json_error($r['error'] ?? 'ثبت سند ناموفق بود');

    // transfer-receipt-v1 — محمولهٔ انتقالی در انتظار تأیید تحویل مقصد
    if ($type === 'transfer') {
        db()->prepare("UPDATE wh_docs SET recv_status='pending'
                       WHERE id=? AND company_id=? AND doc_type='transfer'")
            ->execute([(int)$r['doc_id'], $cid]);
    }

    json_success(['doc_id' => $r['doc_id'], 'doc_no' => $r['doc_no']], 'سند ثبت شد');
}


// ═══════════════════════════════════════════════════════════
//  transfer-receipt-v1 — تأیید تحویل محموله‌های انتقالی
// ═══════════════════════════════════════════════════════════

/** انبارهای مجاز کاربر به صورت آرایهٔ عددی */
function whx_ids(array $u): array {
    return array_map('intval', array_column(whx_user_warehouses($u), 'id'));
}

// ───────── GET /api/warehouse/wh-inbox ─────────
// محموله‌های در انتظار تأیید (مقصد) + مغایرت‌های رسیدگی‌نشده (مبدأ)
if ($method === 'GET' && $id === 'wh-inbox') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['incoming' => [], 'issues' => []]);

    $mine = whx_ids($u);
    if (!$mine) json_success(['incoming' => [], 'issues' => [], 'no_warehouse' => true]);
    $ph = implode(',', array_fill(0, count($mine), '?'));

    $sel = "d.id, d.doc_no, d.doc_date, d.recv_status, d.note,
            d.warehouse_id AS from_id, d.warehouse_to AS to_id,
            wf.name AS from_name, wt.name AS to_name,
            u.full_name AS sender_name,
            (SELECT COUNT(*) FROM wh_doc_items i WHERE i.doc_id = d.id) AS n_items";

    // محموله‌های رسیده که هنوز تأیید نشده‌اند
    $q1 = db()->prepare("SELECT $sel
        FROM wh_docs d
        LEFT JOIN warehouses wf ON wf.id = d.warehouse_id
        LEFT JOIN warehouses wt ON wt.id = d.warehouse_to
        LEFT JOIN users u ON u.id = d.created_by
        WHERE d.company_id = ? AND d.doc_type = 'transfer'
          AND d.status = 'posted' AND d.recv_status = 'pending'
          AND d.warehouse_to IN ($ph)
        ORDER BY d.id DESC LIMIT 100");
    $q1->execute(array_merge([$cid], $mine));

    // مغایرت‌هایی که مبدأ باید رسیدگی کند
    $q2 = db()->prepare("SELECT $sel, d.recv_at
        FROM wh_docs d
        LEFT JOIN warehouses wf ON wf.id = d.warehouse_id
        LEFT JOIN warehouses wt ON wt.id = d.warehouse_to
        LEFT JOIN users u ON u.id = d.recv_by
        WHERE d.company_id = ? AND d.doc_type = 'transfer'
          AND d.recv_status IN ('short','over') AND d.src_ack = 0
          AND d.warehouse_id IN ($ph)
        ORDER BY d.id DESC LIMIT 100");
    $q2->execute(array_merge([$cid], $mine));

    $rows = fn($st) => array_map(fn($r) => [
        'id'        => (int)$r['id'],
        'doc_no'    => $r['doc_no'],
        'date'      => $r['doc_date'],
        'status'    => $r['recv_status'],
        'from_id'   => (int)$r['from_id'],
        'to_id'     => (int)$r['to_id'],
        'from_name' => $r['from_name'],
        'to_name'   => $r['to_name'],
        'who'       => $r['sender_name'],
        'n_items'   => (int)$r['n_items'],
        'note'      => $r['note'],
    ], $st->fetchAll());

    $inc = $rows($q1);
    $iss = $rows($q2);
    json_success(['incoming' => $inc, 'issues' => $iss,
                  'count' => count($inc) + count($iss)]);
}


// ───────── GET /api/warehouse/wh-shipment?doc_id=… ─────────  اقلام یک محموله
if ($method === 'GET' && $id === 'wh-shipment') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    $did = (int)($_GET['doc_id'] ?? 0);
    if (!$cid || !$did) json_error('سند مشخص نیست');

    $h = db()->prepare("SELECT d.*, wf.name AS from_name, wt.name AS to_name
                        FROM wh_docs d
                        LEFT JOIN warehouses wf ON wf.id = d.warehouse_id
                        LEFT JOIN warehouses wt ON wt.id = d.warehouse_to
                        WHERE d.id=? AND d.company_id=? AND d.doc_type='transfer' LIMIT 1");
    $h->execute([$did, $cid]);
    $doc = $h->fetch();
    if (!$doc) json_error('محموله یافت نشد', 404);

    $mine = whx_ids($u);
    $isMgr = in_array($u['role'], ['manager','superadmin'], true);
    if (!$isMgr && !in_array((int)$doc['warehouse_to'], $mine, true)
                && !in_array((int)$doc['warehouse_id'], $mine, true))
        json_error('به این محموله دسترسی ندارید', 403);

    $it = db()->prepare("SELECT i.product_id, i.qty, i.recv_qty,
                                p.name, p.sku, p.unit
                         FROM wh_doc_items i
                         JOIN products p ON p.id = i.product_id
                         WHERE i.doc_id = ? ORDER BY p.name");
    $it->execute([$did]);

    json_success([
        'doc' => [
            'id'        => (int)$doc['id'],
            'doc_no'    => $doc['doc_no'],
            'date'      => $doc['doc_date'],
            'status'    => $doc['recv_status'],
            'src_ack'   => (int)$doc['src_ack'],
            'from_id'   => (int)$doc['warehouse_id'],
            'to_id'     => (int)$doc['warehouse_to'],
            'from_name' => $doc['from_name'],
            'to_name'   => $doc['to_name'],
            'note'      => $doc['note'],
            'can_recv'  => ($isMgr || in_array((int)$doc['warehouse_to'], $mine, true))
                           && $doc['recv_status'] === 'pending',
            'can_ack'   => ($isMgr || in_array((int)$doc['warehouse_id'], $mine, true))
                           && in_array($doc['recv_status'], ['short','over'], true)
                           && (int)$doc['src_ack'] === 0,
        ],
        'items' => array_map(fn($r) => [
            'pid'  => (int)$r['product_id'],
            'name' => $r['name'],
            'sku'  => $r['sku'],
            'unit' => $r['unit'],
            'sent' => (int)$r['qty'],
            'recv' => $r['recv_qty'] === null ? null : (int)$r['recv_qty'],
        ], $it->fetchAll()),
    ]);
}


// ───────── POST /api/warehouse/wh-receive ─────────  ثبت تحویل
if ($method === 'POST' && $id === 'wh-receive') {
    $u   = require_role(...WH_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b   = get_body();
    $did = (int)($b['doc_id'] ?? 0);
    if (!$did) json_error('سند مشخص نیست');

    $h = db()->prepare("SELECT * FROM wh_docs
                        WHERE id=? AND company_id=? AND doc_type='transfer' LIMIT 1");
    $h->execute([$did, $cid]);
    $doc = $h->fetch();
    if (!$doc) json_error('محموله یافت نشد', 404);
    if ($doc['recv_status'] !== 'pending') json_error('این محموله قبلاً تعیین‌تکلیف شده است');

    $wTo = (int)$doc['warehouse_to'];
    if (!in_array($u['role'], ['manager','superadmin'], true) && !whx_can($u, $wTo))
        json_error('تأیید تحویل با انباردار مقصد است', 403);

    // اقلام سند
    $it = db()->prepare("SELECT product_id, qty FROM wh_doc_items WHERE doc_id=?");
    $it->execute([$did]);
    $sent = [];
    foreach ($it->fetchAll() as $r) $sent[(int)$r['product_id']] = (int)$r['qty'];
    if (!$sent) json_error('محموله بدون قلم است');

    // تعداد دریافتی — برای هر قلم الزامی است
    $given = [];
    foreach (($b['items'] ?? []) as $r) {
        $pid = (int)($r['product_id'] ?? 0);
        if (!isset($sent[$pid])) continue;
        if (!isset($r['recv_qty']) || !is_numeric($r['recv_qty']))
            json_error('تعداد دریافتی همهٔ اقلام را وارد کنید');
        $v = (int)$r['recv_qty'];
        if ($v < 0)         json_error('تعداد دریافتی نمی‌تواند منفی باشد');
        if ($v > 100000000) json_error('تعداد خارج از محدودهٔ مجاز است');
        $given[$pid] = $v;
    }
    if (count($given) !== count($sent))
        json_error('تعداد دریافتی همهٔ اقلام را وارد کنید');

    // اختلاف‌ها
    $diff = [];
    foreach ($sent as $pid => $q) {
        $d = $given[$pid] - $q;
        if ($d !== 0) $diff[] = ['product_id' => $pid, 'qty' => $d];
    }

    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        // ثبت تعداد دریافتی هر قلم
        $up = $pdo->prepare("UPDATE wh_doc_items SET recv_qty=? WHERE doc_id=? AND product_id=?");
        foreach ($given as $pid => $v) $up->execute([$v, $did, $pid]);

        $newStatus = 'confirmed';
        $adjNo     = null;

        if ($diff) {
            $hasShort  = false;
            foreach ($diff as $d) if ($d['qty'] < 0) $hasShort = true;
            $newStatus = $hasShort ? 'short' : 'over';

            // سند اصلاح در انبار مقصد تا موجودی با واقعیت یکی شود
            $r = wh_apply_doc($cid, (int)($u['uid'] ?? 0), [
                'type'         => 'adjust',
                'warehouse_id' => $wTo,
                'ref_type'     => 'recv_diff',
                'ref_id'       => $did,
                'note'         => 'مغایرت تحویل محمولهٔ ' . $doc['doc_no'],
                'items'        => $diff,
            ]);
            if (empty($r['ok'])) throw new Exception($r['error'] ?? 'ثبت سند اصلاح ناموفق بود');
            $adjNo = $r['doc_no'] ?? null;
        }

        $pdo->prepare("UPDATE wh_docs
                       SET recv_status=?, recv_by=?, recv_at=NOW(), src_ack=0
                       WHERE id=? AND company_id=?")
            ->execute([$newStatus, (int)($u['uid'] ?? 0), $did, $cid]);

        if ($own) $pdo->commit();
    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        json_error($e->getMessage() ?: 'ثبت تحویل ناموفق بود', 400);
    }

    $msg = $diff
        ? 'تحویل با مغایرت ثبت شد — اعلان برای انبار مبدأ ارسال شد'
        : 'تحویل بدون مغایرت تأیید شد';
    json_success(['status' => $newStatus, 'adjust_doc' => $adjNo,
                  'diff_count' => count($diff)], $msg);
}


// ───────── POST /api/warehouse/wh-ack ─────────  رسیدگی مبدأ به مغایرت
if ($method === 'POST' && $id === 'wh-ack') {
    $u   = require_role(...WH_EDIT);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b   = get_body();
    $did = (int)($b['doc_id'] ?? 0);
    if (!$did) json_error('سند مشخص نیست');

    $h = db()->prepare("SELECT * FROM wh_docs
                        WHERE id=? AND company_id=? AND doc_type='transfer' LIMIT 1");
    $h->execute([$did, $cid]);
    $doc = $h->fetch();
    if (!$doc) json_error('محموله یافت نشد', 404);
    if (!in_array($doc['recv_status'], ['short','over'], true))
        json_error('این محموله مغایرتی ندارد');
    if ((int)$doc['src_ack'] === 1) json_error('این مغایرت قبلاً رسیدگی شده است');

    if (!in_array($u['role'], ['manager','superadmin'], true)
        && !whx_can($u, (int)$doc['warehouse_id']))
        json_error('رسیدگی با انباردار مبدأ است', 403);

    db()->prepare("UPDATE wh_docs SET src_ack=1, src_ack_by=?, src_ack_at=NOW()
                   WHERE id=? AND company_id=?")
        ->execute([(int)($u['uid'] ?? 0), $did, $cid]);

    json_success([], 'مغایرت رسیدگی‌شده علامت خورد');
}



// ───────── GET /api/warehouse/docs ─────────  فهرست اسناد
if ($method === 'GET' && $id === 'wh-docs') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['docs' => []]);

    $allowed = array_map('intval', array_column(whx_user_warehouses($u), 'id'));
    if (!$allowed) json_success(['docs' => []]);
    $ph = implode(',', array_fill(0, count($allowed), '?'));

    $type = $_GET['type'] ?? '';
    $from = $_GET['from'] ?? '';
    $to   = $_GET['to']   ?? '';

    $sql = "SELECT d.*, w.name AS wname, w2.name AS wname_to,
                   u.full_name AS creator,
                   (SELECT COUNT(*) FROM wh_doc_items WHERE doc_id=d.id) AS n_items,
                   (SELECT COALESCE(SUM(qty),0) FROM wh_doc_items WHERE doc_id=d.id) AS total_qty
            FROM wh_docs d
            LEFT JOIN warehouses w  ON w.id  = d.warehouse_id
            LEFT JOIN warehouses w2 ON w2.id = d.warehouse_to
            LEFT JOIN users u       ON u.id  = d.created_by
            WHERE d.company_id = ?
              AND (d.warehouse_id IN ($ph) OR d.warehouse_to IN ($ph))";
    $params = array_merge([$cid], $allowed, $allowed);

    if (in_array($type, ['in','out','transfer','produce','adjust'], true)) {
        $sql .= " AND d.doc_type = ?"; $params[] = $type;
    }
    if ($from) { $sql .= " AND d.doc_date >= ?"; $params[] = $from; }
    if ($to)   { $sql .= " AND d.doc_date <= ?"; $params[] = $to; }

    $sql .= " ORDER BY d.id DESC LIMIT 300";
    $st = db()->prepare($sql);
    $st->execute($params);

    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'       => (int)$r['id'],
            'no'       => $r['doc_no'],
            'type'     => $r['doc_type'],
            'date'     => $r['doc_date'],
            'wname'    => $r['wname'],
            'wname_to' => $r['wname_to'],
            'party'    => $r['party_name'],
            'items'    => (int)$r['n_items'],
            'qty'      => (int)$r['total_qty'],
            'status'   => $r['status'],
            'creator'  => $r['creator'],
            'note'     => $r['note'],
        ];
    }
    json_success(['docs' => $out]);
}


// ───────── GET /api/warehouse/doc/{id} ─────────  جزئیات سند
if ($method === 'GET' && $id === 'wh-doc' && !empty($parts[3]) && ctype_digit((string)$parts[3])) {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    $did = (int)$parts[3];

    $q = db()->prepare("SELECT d.*, w.name AS wname, w2.name AS wname_to, u.full_name AS creator
                        FROM wh_docs d
                        LEFT JOIN warehouses w  ON w.id  = d.warehouse_id
                        LEFT JOIN warehouses w2 ON w2.id = d.warehouse_to
                        LEFT JOIN users u       ON u.id  = d.created_by
                        WHERE d.id=? AND d.company_id=?");
    $q->execute([$did, $cid]);
    $doc = $q->fetch();
    if (!$doc) json_error('سند یافت نشد', 404);
    if (!whx_can($u, (int)$doc['warehouse_id']) &&
        !whx_can($u, (int)$doc['warehouse_to']))
        json_error('دسترسی ندارید', 403);

    $it = db()->prepare("SELECT i.*, p.name, p.sku, p.serial, p.unit
                         FROM wh_doc_items i JOIN products p ON p.id = i.product_id
                         WHERE i.doc_id = ? ORDER BY i.id");
    $it->execute([$did]);

    $items = [];
    foreach ($it->fetchAll() as $r) {
        $items[] = [
            'name' => $r['name'], 'sku' => $r['sku'], 'serial' => $r['serial'],
            'unit' => $r['unit'], 'qty' => (int)$r['qty'],
            'cost' => $r['unit_cost'] !== null ? (int)$r['unit_cost'] : null,
            'note' => $r['note'],
        ];
    }

    // اطلاعات شرکت برای سربرگ چاپ
    $c = db()->prepare("SELECT name, phone, address FROM companies WHERE id=?");
    $c->execute([$cid]);

    json_success([
        'doc'     => [
            'id'   => (int)$doc['id'],   'no'    => $doc['doc_no'],
            'type' => $doc['doc_type'],  'date'  => $doc['doc_date'],
            'wname'=> $doc['wname'],     'wname_to' => $doc['wname_to'],
            'party'=> $doc['party_name'],'note'  => $doc['note'],
            'status'=> $doc['status'],   'creator' => $doc['creator'],
        ],
        'items'   => $items,
        'company' => $c->fetch() ?: null,
    ]);
}


// ───────── POST /api/warehouse/void/{id} ─────────  ابطال سند
if ($method === 'POST' && $id === 'wh-void' && !empty($parts[3]) && ctype_digit((string)$parts[3])) {
    $u   = require_role('manager', 'superadmin');
    $cid = (int)($u['cid'] ?? 0);
    $r = wh_void_doc($cid, (int)$u['uid'], (int)$parts[3]);
    if (!$r['ok']) json_error($r['error']);
    json_success(['reverse_no' => $r['reverse_no']], 'سند باطل شد');
}


// ───────── GET /api/warehouse/kardex ─────────  کاردکس
if ($method === 'GET' && $id === 'wh-kardex') {
    $u   = require_role(...WH_ROLES);
    $cid = (int)($u['cid'] ?? 0);
    $pid = (int)($_GET['product_id'] ?? 0);
    $wid = (int)($_GET['warehouse_id'] ?? 0);
    if (!$pid) json_error('محصول مشخص نیست');

    $allowed = array_map('intval', array_column(whx_user_warehouses($u), 'id'));
    if (!$allowed) json_success(['moves' => []]);
    $ids = $wid ? [$wid] : $allowed;
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    $from = $_GET['from'] ?? '';
    $to   = $_GET['to']   ?? '';

    $sql = "SELECT m.*, d.doc_no, d.doc_type, d.party_name, w.name AS wname
            FROM wh_moves m
            LEFT JOIN wh_docs d   ON d.id = m.doc_id
            LEFT JOIN warehouses w ON w.id = m.warehouse_id
            WHERE m.company_id=? AND m.product_id=? AND m.warehouse_id IN ($ph)";
    $params = array_merge([$cid, $pid], $ids);
    if ($from) { $sql .= " AND DATE(m.created_at) >= ?"; $params[] = $from; }
    if ($to)   { $sql .= " AND DATE(m.created_at) <= ?"; $params[] = $to; }
    $sql .= " ORDER BY m.id LIMIT 1000";

    $st = db()->prepare($sql);
    $st->execute($params);

    $moves = [];
    foreach ($st->fetchAll() as $r) {
        $moves[] = [
            'date'    => $r['created_at'],
            'doc_no'  => $r['doc_no'],
            'type'    => $r['move_type'],
            'reason'  => $r['reason'],
            'qty'     => (int)$r['qty'],
            'balance' => (int)$r['balance_after'],
            'wname'   => $r['wname'],
            'party'   => $r['party_name'],
        ];
    }

    $p = db()->prepare("SELECT name, sku, unit FROM products WHERE id=?");
    $p->execute([$pid]);
    json_success(['moves' => $moves, 'product' => $p->fetch()]);
}



// wh-reports-v1
require_once __DIR__ . '/warehouse_reports.php';

// wh-count-v1
require_once __DIR__ . '/warehouse_count.php';

// ═══ production-v1 — مسیرهای تولید (فاز ۵) ═══
require_once __DIR__ . '/prod_routes.php';
