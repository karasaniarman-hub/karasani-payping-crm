<?php
// ═══════════════════════════════════════════════════════════
//  هستهٔ تولید — Karasani CRM  (فاز ۵)
//
//  اصل: بهای تمام‌شده در لحظهٔ تولید قفل می‌شود.
//  اگر فردا قیمت مواد بالا برود، بهای تولید دیروز عوض نمی‌شود.
// ═══════════════════════════════════════════════════════════

/** شمارهٔ سفارش تولید */
function pr_next_no(int $cid): string {
    $yr = wh_jyear();
    $pdo = db();
    $pdo->prepare("INSERT INTO wh_counters (company_id, doc_type, yr, last_no)
                   VALUES (?, 'prod', ?, 1)
                   ON DUPLICATE KEY UPDATE last_no = last_no + 1")
        ->execute([$cid, $yr]);
    $q = $pdo->prepare("SELECT last_no FROM wh_counters
                        WHERE company_id=? AND doc_type='prod' AND yr=?");
    $q->execute([$cid, $yr]);
    return 'P' . substr((string)$yr, -2) . str_pad((string)$q->fetchColumn(), 6, '0', STR_PAD_LEFT);
}


/**
 * محاسبهٔ نیاز مواد برای یک سفارش تولید.
 * @return array [['product_id','name','unit','need','have','short'], ...]
 */
function pr_material_need(int $bomId, int $qty, int $whRaw): array {
    $b = db()->prepare("SELECT output_qty, waste_pct FROM bom WHERE id = ?");
    $b->execute([$bomId]);
    $bom = $b->fetch();
    if (!$bom) return [];

    $out   = max(1, (int)$bom['output_qty']);
    $waste = (float)$bom['waste_pct'];
    $ratio = $qty / $out;

    $it = db()->prepare("SELECT i.product_id, i.qty, p.name, p.unit, p.cost_price
                         FROM bom_items i JOIN products p ON p.id = i.product_id
                         WHERE i.bom_id = ? ORDER BY i.id");
    $it->execute([$bomId]);

    $rows = [];
    foreach ($it->fetchAll() as $r) {
        // مقدار پایه × نسبت × ضریب ضایعات
        $need = (float)$r['qty'] * $ratio * (1 + $waste / 100);
        $need = (int) ceil($need);
        $have = $whRaw ? wh_qty($whRaw, (int)$r['product_id']) : 0;

        $rows[] = [
            'product_id' => (int)$r['product_id'],
            'name'       => $r['name'],
            'unit'       => $r['unit'],
            'need'       => $need,
            'have'       => $have,
            'short'      => max(0, $need - $have),
            'unit_cost'  => (int)$r['cost_price'],
        ];
    }
    return $rows;
}


/** به‌روزرسانی بهای تمام‌شده با میانگین موزون */
function pr_update_cost(int $cid, int $pid, int $newQty, int $newCost): void {
    if ($newQty <= 0) return;

    $q = db()->prepare("SELECT cost_price FROM products WHERE id = ? AND company_id = ?");
    $q->execute([$pid, $cid]);
    $oldCost = (int)($q->fetchColumn() ?: 0);
    $oldQty  = max(0, wh_total($cid, $pid) - $newQty);

    // میانگین موزون
    $total = $oldQty + $newQty;
    $avg   = $total > 0
        ? (int) round(($oldQty * $oldCost + $newQty * $newCost) / $total)
        : $newCost;

    db()->prepare("UPDATE products SET cost_price = ? WHERE id = ?")
        ->execute([$avg, $pid]);
}


/**
 * اجرای سفارش تولید — مواد کم و محصول اضافه می‌شود.
 *
 * @param array $d ['workers','hours','labor_rate','overhead_pct',
 *                  'qty_produced','qty_waste','consumption'=>[['product_id','qty_used']]]
 */
function pr_execute(int $cid, int $uid, int $orderId, array $d): array {
    $q = db()->prepare("SELECT * FROM prod_orders WHERE id = ? AND company_id = ?");
    $q->execute([$orderId, $cid]);
    $o = $q->fetch();
    if (!$o)                       return ['ok'=>false, 'error'=>'سفارش تولید یافت نشد'];
    if ($o['status'] === 'done')   return ['ok'=>false, 'error'=>'این سفارش قبلاً تکمیل شده'];
    if ($o['status'] === 'canceled') return ['ok'=>false, 'error'=>'این سفارش لغو شده است'];

    $produced = (int)($d['qty_produced'] ?? 0);
    $wasteQty = (int)($d['qty_waste'] ?? 0);
    if ($produced <= 0) return ['ok'=>false, 'error'=>'تعداد تولید باید بیشتر از صفر باشد'];

    $whRaw = (int)($o['wh_raw'] ?: 0);
    $whOut = (int)($o['wh_out'] ?: 0);
    if (!$whRaw || !$whOut) return ['ok'=>false, 'error'=>'انبار مواد یا محصول مشخص نیست'];

    // ── مصرف واقعی؛ اگر داده نشده، از فرمول ──
    $cons = $d['consumption'] ?? [];
    if (!is_array($cons) || !$cons) {
        $cons = [];
        foreach (pr_material_need((int)$o['bom_id'], $produced, $whRaw) as $m) {
            $cons[] = ['product_id' => $m['product_id'], 'qty_used' => $m['need']];
        }
    }
    if (!$cons) return ['ok'=>false, 'error'=>'فرمول ماده‌ای ندارد'];

    $workers = max(0, (int)($d['workers'] ?? 0));
    $hours   = max(0, (float)($d['hours'] ?? 0));
    $rate    = (int)($d['labor_rate'] ?? $o['labor_rate'] ?? 0);
    $ovPct   = (float)($d['overhead_pct'] ?? $o['overhead_pct'] ?? 0);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // ── ۱) خروج مواد اولیه ──
        $outItems = [];
        $costMaterial = 0;
        foreach ($cons as $c) {
            $pid = (int)($c['product_id'] ?? 0);
            $use = (int) ceil((float)($c['qty_used'] ?? 0));
            if (!$pid || $use <= 0) continue;

            $pc = $pdo->prepare("SELECT cost_price FROM products WHERE id = ?");
            $pc->execute([$pid]);
            $unitCost = (int)($pc->fetchColumn() ?: 0);

            $costMaterial += $use * $unitCost;
            $outItems[] = ['product_id' => $pid, 'qty' => $use, 'unit_cost' => $unitCost];

            $pdo->prepare("INSERT INTO prod_consumption
                (prod_order_id, product_id, qty_planned, qty_used, unit_cost, total_cost)
                VALUES (?,?,?,?,?,?)")
                ->execute([$orderId, $pid, $use, $use, $unitCost, $use * $unitCost]);
        }
        if (!$outItems) throw new Exception('ماده‌ای برای مصرف نیست');

        $rOut = wh_apply_doc($cid, $uid, [
            'type'         => 'out',
            'warehouse_id' => $whRaw,
            'party_name'   => 'تولید ' . $o['order_no'],
            'note'         => 'مصرف مواد اولیه',
            'ref_type'     => 'production',
            'ref_id'       => $orderId,
            'items'        => $outItems,
        ]);
        if (!$rOut['ok']) throw new Exception($rOut['error']);

        // ── ۲) بهای تمام‌شده ──
        $costLabor    = (int) round($workers * $hours * $rate);
        $costOverhead = (int) round($costLabor * $ovPct / 100);
        $costTotal    = $costMaterial + $costLabor + $costOverhead;
        $costUnit     = $produced > 0 ? (int) round($costTotal / $produced) : 0;

        // ── ۳) ورود محصول نهایی ──
        $rIn = wh_apply_doc($cid, $uid, [
            'type'         => 'produce',
            'warehouse_id' => $whOut,
            'party_name'   => 'تولید ' . $o['order_no'],
            'note'         => 'ورود محصول تولیدشده',
            'ref_type'     => 'production',
            'ref_id'       => $orderId,
            'items'        => [[
                'product_id' => (int)$o['product_id'],
                'qty'        => $produced,
                'unit_cost'  => $costUnit,
            ]],
        ]);
        if (!$rIn['ok']) throw new Exception($rIn['error']);

        // ── ۴) میانگین موزون بهای محصول ──
        pr_update_cost($cid, (int)$o['product_id'], $produced, $costUnit);

        // ── ۵) بستن سفارش ──
        $pdo->prepare("UPDATE prod_orders SET
                status='done', qty_produced=?, qty_waste=?,
                workers=?, labor_rate=?, overhead_pct=?,
                cost_material=?, cost_labor=?, cost_overhead=?,
                cost_total=?, cost_unit=?,
                doc_out=?, doc_in=?, finished_at=NOW()
              WHERE id=?")
            ->execute([$produced, $wasteQty, $workers, $rate, $ovPct,
                       $costMaterial, $costLabor, $costOverhead,
                       $costTotal, $costUnit,
                       $rOut['doc_id'], $rIn['doc_id'], $orderId]);

        $pdo->commit();
        return [
            'ok'    => true,
            'doc_in'  => $rIn['doc_no'],
            'doc_out' => $rOut['doc_no'],
            'cost'  => [
                'material' => $costMaterial,
                'labor'    => $costLabor,
                'overhead' => $costOverhead,
                'total'    => $costTotal,
                'unit'     => $costUnit,
            ],
        ];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('PROD[fail] order=' . $orderId . ' ' . $e->getMessage());
        return ['ok'=>false, 'error'=>$e->getMessage()];
    }
}
