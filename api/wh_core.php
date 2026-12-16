<?php
// ═══════════════════════════════════════════════════════════
//  هستهٔ انبار — Karasani CRM
//
//  اصل: هر تغییر موجودی فقط از wh_apply_doc می‌گذرد.
//  هیچ‌جای دیگری مستقیم wh_stock را دست نمی‌زند.
// ═══════════════════════════════════════════════════════════

const WH_PREFIX = [
    'in'       => 'E',   // ورود
    'out'      => 'X',   // خروج
    'transfer' => 'T',   // انتقال
    'produce'  => 'M',   // تولید
    'adjust'   => 'A',   // اصلاح انبارگردانی
];


/** سال شمسی جاری */
function wh_jyear(): int {
    $g = (int) date('Y');
    $m = (int) date('n');
    $d = (int) date('j');
    $j = $g - 621;
    if ($m < 3 || ($m == 3 && $d < 21)) $j--;
    return $j;
}


/**
 * تولید شمارهٔ سند یکتا.
 * قالب:  E + دو رقم سال + شش رقم سریال   →  E04000123
 */
function wh_next_no(int $cid, string $type): string {
    $px = WH_PREFIX[$type] ?? 'D';
    $yr = wh_jyear();

    $pdo = db();
    $pdo->prepare("INSERT INTO wh_counters (company_id, doc_type, yr, last_no)
                   VALUES (?, ?, ?, 1)
                   ON DUPLICATE KEY UPDATE last_no = last_no + 1")
        ->execute([$cid, $type, $yr]);

    $q = $pdo->prepare("SELECT last_no FROM wh_counters
                        WHERE company_id=? AND doc_type=? AND yr=?");
    $q->execute([$cid, $type, $yr]);
    $n = (int) $q->fetchColumn();

    return $px . substr((string)$yr, -2) . str_pad((string)$n, 6, '0', STR_PAD_LEFT);
}


/**
 * انبار پیش‌فرض یک کاربر.
 * از resolve_order_warehouse موجود استفاده می‌کند تا دو منطق موازی نشود.
 */
function wh_for_user(int $uid, int $cid): ?int {
    if (function_exists('resolve_order_warehouse')) {
        $q = db()->prepare("SELECT province FROM user_regions WHERE user_id=? ORDER BY id LIMIT 1");
        $q->execute([$uid]);
        $prov = $q->fetchColumn() ?: null;
        return resolve_order_warehouse($cid, $uid, $prov);
    }
    $st = db()->prepare("SELECT id FROM warehouses
                         WHERE company_id=? AND status='active'
                         ORDER BY is_main DESC, id LIMIT 1");
    $st->execute([$cid]);
    $w = $st->fetchColumn();
    return $w ? (int)$w : null;
}


/** موجودی یک محصول در یک انبار */
function wh_qty(int $wid, int $pid): int {
    $q = db()->prepare("SELECT qty FROM wh_stock WHERE warehouse_id=? AND product_id=?");
    $q->execute([$wid, $pid]);
    $v = $q->fetchColumn();
    return $v === false ? 0 : (int)$v;
}


/** موجودی کل محصول در همهٔ انبارهای شرکت */
function wh_total(int $cid, int $pid): int {
    $q = db()->prepare("SELECT COALESCE(SUM(qty),0) FROM wh_stock
                        WHERE company_id=? AND product_id=?");
    $q->execute([$cid, $pid]);
    return (int)$q->fetchColumn();
}


/** همگام‌سازی products.stock با مجموع انبارها */
function wh_sync_product(int $cid, int $pid): void {
    db()->prepare("UPDATE products SET stock =
                   (SELECT COALESCE(SUM(qty),0) FROM wh_stock
                    WHERE company_id=? AND product_id=?)
                   WHERE id=? AND stock <> -1")
        ->execute([$cid, $pid, $pid]);
}


/**
 * ثبت سند انبار و اعمال حرکات — تنها نقطهٔ تغییر موجودی.
 *
 * @param array $d  ['type','date','warehouse_id','warehouse_to','party_id',
 *                   'party_name','note','ref_type','ref_id','items'=>[['product_id','qty','unit_cost']]]
 * @return array    ['ok'=>bool,'doc_id'=>int,'doc_no'=>string,'error'=>?string]
 */
function wh_apply_doc(int $cid, int $uid, array $d): array {
    $type = $d['type'] ?? '';
    if (!isset(WH_PREFIX[$type])) return ['ok'=>false, 'error'=>'نوع سند نامعتبر است'];

    $items = $d['items'] ?? [];
    if (!is_array($items) || !$items) return ['ok'=>false, 'error'=>'سند بدون قلم است'];

    $wFrom = (int)($d['warehouse_id'] ?? 0);
    $wTo   = (int)($d['warehouse_to'] ?? 0);

    if (!$wFrom) return ['ok'=>false, 'error'=>'انبار مشخص نیست'];
    if ($type === 'transfer') {
        if (!$wTo) return ['ok'=>false, 'error'=>'انبار مقصد مشخص نیست'];
        if ($wTo === $wFrom) return ['ok'=>false, 'error'=>'انبار مبدأ و مقصد یکی است'];
    }

    // انبارها متعلق به همین شرکت باشند
    foreach (array_filter([$wFrom, $wTo]) as $w) {
        $c = db()->prepare("SELECT 1 FROM warehouses WHERE id=? AND company_id=? AND status='active'");
        $c->execute([$w, $cid]);
        if (!$c->fetchColumn()) return ['ok'=>false, 'error'=>'انبار یافت نشد یا غیرفعال است'];
    }

    $allowNeg = get_setting('wh_negative_stock', '0') === '1';

    // ── جهت حرکت ──
    // in/produce: افزایش در warehouse_id
    // out:        کاهش از warehouse_id
    // transfer:   کاهش از warehouse_id، افزایش در warehouse_to
    // adjust:     qty می‌تواند منفی باشد
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();

    try {
        $docNo = wh_next_no($cid, $type);

        $pdo->prepare("INSERT INTO wh_docs
            (company_id, doc_no, doc_type, doc_date, warehouse_id, warehouse_to,
             party_id, party_name, ref_type, ref_id, note, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([
                $cid, $docNo, $type,
                $d['date'] ?? date('Y-m-d'),
                $wFrom, $wTo ?: null,
                (int)($d['party_id'] ?? 0) ?: null,
                mb_substr(trim((string)($d['party_name'] ?? '')), 0, 150) ?: null,
                $d['ref_type'] ?? 'manual',
                (int)($d['ref_id'] ?? 0) ?: null,
                mb_substr(trim((string)($d['note'] ?? '')), 0, 2000) ?: null,
                $uid,
            ]);
        $docId = (int)$pdo->lastInsertId();

        $touched = [];

        foreach ($items as $it) {
            $pid  = (int)($it['product_id'] ?? 0);
            $qty  = (int)($it['qty'] ?? 0);
            $cost = isset($it['unit_cost']) ? (int)$it['unit_cost'] : null;

            if (!$pid || $qty === 0) continue;
            if ($type !== 'adjust' && $qty < 0)
                throw new Exception('تعداد نمی‌تواند منفی باشد');

            // محصول متعلق به همین شرکت
            $c = $pdo->prepare("SELECT 1 FROM products WHERE id=? AND company_id=?");
            $c->execute([$pid, $cid]);
            if (!$c->fetchColumn()) throw new Exception('محصول یافت نشد');

            $pdo->prepare("INSERT INTO wh_doc_items (doc_id, product_id, qty, unit_cost, note)
                           VALUES (?,?,?,?,?)")
                ->execute([$docId, $pid, $qty, $cost,
                           mb_substr(trim((string)($it['note'] ?? '')), 0, 200) ?: null]);

            // ── اعمال روی انبارها ──
            $ops = [];
            if ($type === 'in' || $type === 'produce') {
                $ops[] = [$wFrom, +$qty, 'in'];
            } elseif ($type === 'out') {
                $ops[] = [$wFrom, -$qty, 'out'];
            } elseif ($type === 'transfer') {
                $ops[] = [$wFrom, -$qty, 'out'];
                $ops[] = [$wTo,   +$qty, 'in'];
            } elseif ($type === 'adjust') {
                $ops[] = [$wFrom, $qty, $qty >= 0 ? 'in' : 'out'];
            }

            foreach ($ops as [$w, $delta, $mv]) {
                // قفل ردیف
                $pdo->prepare("INSERT INTO wh_stock (company_id, warehouse_id, product_id, qty)
                               VALUES (?,?,?,0)
                               ON DUPLICATE KEY UPDATE product_id = product_id")
                    ->execute([$cid, $w, $pid]);

                $lk = $pdo->prepare("SELECT qty FROM wh_stock
                                     WHERE warehouse_id=? AND product_id=? FOR UPDATE");
                $lk->execute([$w, $pid]);
                $cur = (int)$lk->fetchColumn();
                $new = $cur + $delta;

                if ($new < 0 && !$allowNeg) {
                    $pn = $pdo->prepare("SELECT name FROM products WHERE id=?");
                    $pn->execute([$pid]);
                    throw new Exception('موجودی «' . $pn->fetchColumn() .
                        '» کافی نیست (موجود: ' . $cur . '، درخواست: ' . abs($delta) . ')');
                }

                $pdo->prepare("UPDATE wh_stock SET qty=? WHERE warehouse_id=? AND product_id=?")
                    ->execute([$new, $w, $pid]);

                $pdo->prepare("INSERT INTO wh_moves
                    (company_id, warehouse_id, product_id, doc_id, move_type,
                     qty, balance_after, unit_cost, reason)
                    VALUES (?,?,?,?,?,?,?,?,?)")
                    ->execute([$cid, $w, $pid, $docId, $mv,
                               abs($delta), $new, $cost, $d['ref_type'] ?? $type]);

                $touched[$pid] = true;
            }
        }

        // همگام‌سازی products.stock
        foreach (array_keys($touched) as $pid) wh_sync_product($cid, $pid);

        if ($own) $pdo->commit();
        return ['ok'=>true, 'doc_id'=>$docId, 'doc_no'=>$docNo];

    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('WH_DOC[fail] cid=' . $cid . ' type=' . $type . ' ' . $e->getMessage());
        return ['ok'=>false, 'error'=>$e->getMessage()];
    }
}


/** ابطال سند — حرکات معکوس ثبت می‌شود، سند حذف نمی‌شود */
function wh_void_doc(int $cid, int $uid, int $docId): array {
    $q = db()->prepare("SELECT * FROM wh_docs WHERE id=? AND company_id=?");
    $q->execute([$docId, $cid]);
    $doc = $q->fetch();
    if (!$doc) return ['ok'=>false, 'error'=>'سند یافت نشد'];
    if ($doc['status'] === 'void') return ['ok'=>false, 'error'=>'این سند قبلاً باطل شده'];

    $it = db()->prepare("SELECT product_id, qty, unit_cost FROM wh_doc_items WHERE doc_id=?");
    $it->execute([$docId]);
    $items = $it->fetchAll();

    // نوع معکوس
    $rev = ['in'=>'out', 'out'=>'in', 'produce'=>'out', 'adjust'=>'adjust'];
    $type = $doc['doc_type'];

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($type === 'transfer') {
            $r = wh_apply_doc($cid, $uid, [
                'type'         => 'transfer',
                'warehouse_id' => (int)$doc['warehouse_to'],
                'warehouse_to' => (int)$doc['warehouse_id'],
                'items'        => $items,
                'ref_type'     => 'void',
                'ref_id'       => $docId,
                'note'         => 'ابطال سند ' . $doc['doc_no'],
            ]);
        } else {
            if ($type === 'adjust')
                foreach ($items as &$x) { $x['qty'] = -(int)$x['qty']; }
            unset($x);
            $r = wh_apply_doc($cid, $uid, [
                'type'         => $rev[$type] ?? 'adjust',
                'warehouse_id' => (int)$doc['warehouse_id'],
                'items'        => $items,
                'ref_type'     => 'void',
                'ref_id'       => $docId,
                'note'         => 'ابطال سند ' . $doc['doc_no'],
            ]);
        }
        if (!$r['ok']) throw new Exception($r['error']);

        $pdo->prepare("UPDATE wh_docs SET status='void' WHERE id=?")->execute([$docId]);
        $pdo->commit();
        return ['ok'=>true, 'reverse_no'=>$r['doc_no']];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok'=>false, 'error'=>$e->getMessage()];
    }
}
