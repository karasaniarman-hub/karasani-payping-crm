<?php
// $method, $parts, $id از index.php می‌آیند
// جریان خرید ظرفیت پلکانی برای مدیرکل — ۵ ظرفیت:
//   visitor(ویزیتور)، product(محصول)، supervisor(سرپرست فروش=نقش marketing)، warehouse(انبار)، driver(راننده)
// مدل: قیمت «هر واحد»، خرید در گام‌های quota_step، افزایش مستقیم سقف (بدون تأیید ادمین).
// نکته: محصول از مسیر موجود خودش (companies.product_limit + product_pricing) می‌خواند/می‌خرد؛
//        بقیه از company_features.quota_limit (که «سقف کل» است: پایه + خریداری‌شده).

$CAPACITY_KEYS = ['visitor', 'product', 'supervisor', 'warehouse', 'driver'];

// شمارش «مصرف فعلی» هر ظرفیت
function capacity_current_usage($company_id, $fkey) {
    $sql = null;
    if     ($fkey === 'product')    $sql = "SELECT COUNT(*) FROM products   WHERE company_id=? AND status='active'";
    elseif ($fkey === 'visitor')    $sql = "SELECT COUNT(*) FROM users      WHERE company_id=? AND role='visitor'   AND status='active'";
    elseif ($fkey === 'supervisor') $sql = "SELECT COUNT(*) FROM users      WHERE company_id=? AND role='marketing' AND status='active'";
    elseif ($fkey === 'warehouse')  $sql = "SELECT COUNT(*) FROM warehouses WHERE company_id=? AND status='active'";
    elseif ($fkey === 'driver')     $sql = "SELECT COUNT(*) FROM users      WHERE company_id=? AND role='driver'    AND status='active'";
    if (!$sql) return 0;
    $s = db()->prepare($sql);
    $s->execute([$company_id]);
    return (int)$s->fetchColumn();
}

// ───────── GET /api/capacity/my ─────────
// وضعیت هر ۵ ظرفیت برای شرکت جاری (نمایش در پنل مدیرکل)
if ($method === 'GET' && $id === 'my') {
    $user = require_role('manager');
    $company_id = $user['cid'] ?? null;
    if (!$company_id) json_error('شرکت یافت نشد', 404);

    $ph = implode(',', array_fill(0, count($CAPACITY_KEYS), '?'));
    $stmt = db()->prepare("SELECT * FROM features WHERE fkey IN ($ph) AND is_active=1");
    $stmt->execute($CAPACITY_KEYS);
    $featsByKey = [];
    foreach ($stmt->fetchAll() as $r) $featsByKey[$r['fkey']] = $r;

    // سقف کل خریداری‌شده (company_features.quota_limit = پایه + خریداری‌شده)
    $cf = db()->prepare("SELECT feature_id, quota_limit FROM company_features WHERE company_id=?");
    $cf->execute([$company_id]);
    $ownedQuota = [];
    foreach ($cf->fetchAll() as $r) $ownedQuota[(int)$r['feature_id']] = $r['quota_limit'];

    // منبع محصول (legacy)
    $pp = db()->query("SELECT * FROM product_pricing ORDER BY id LIMIT 1")->fetch();

    $result = [];
    foreach ($CAPACITY_KEYS as $fkey) {
        $f = $featsByKey[$fkey] ?? null;
        if (!$f) continue;

        $unitPrice = (int)$f['base_price'];
        $step = ($f['quota_step'] !== null && (int)$f['quota_step'] > 0) ? (int)$f['quota_step'] : 1;
        $base = (int)$f['base_included'];

        if ($fkey === 'product') {
            // سازگار با صفحه محصولات
            $s = db()->prepare("SELECT product_limit FROM companies WHERE id=?");
            $s->execute([$company_id]);
            $limit = (int)($s->fetchColumn() ?: 0);
            $base  = (int)($pp['free_limit'] ?? $base);
            $step  = (int)($pp['pack_size']  ?? $step); if ($step < 1) $step = 1;
            $packPrice = (int)($pp['pack_price'] ?? ($step * $unitPrice));
            if ($limit < 1) $limit = $base;
        } else {
            $fid   = (int)$f['id'];
            $quota = (array_key_exists($fid, $ownedQuota) && $ownedQuota[$fid] !== null) ? (int)$ownedQuota[$fid] : null;
            $limit = ($quota !== null) ? $quota : $base;   // quota_limit = سقف کل
            $packPrice = $step * $unitPrice;               // قیمت هر واحد × اندازه بسته
        }

        $purchased = max(0, $limit - $base);
        $current   = capacity_current_usage($company_id, $fkey);
        $result[] = [
            'fkey'       => $fkey,
            'name'       => $f['name'],
            'icon'       => $f['icon'],
            'base'       => $base,
            'purchased'  => $purchased,
            'limit'      => $limit,
            'current'    => $current,
            'remaining'  => max(0, $limit - $current),
            'unit_price' => $unitPrice,
            'pack_size'  => $step,
            'pack_price' => $packPrice,
        ];
    }
    json_success(['capacities' => $result]);
}

// ───────── POST /api/capacity/buy ─────────
// body: { fkey, packs } — افزایش مستقیم سقف (placeholder پیش از درگاه پرداخت)
if ($method === 'POST' && $id === 'buy') {
    $user = require_role('manager');
    // ═══ close-free-cap-v1 — این مسیر بسته شد ═══
    // ظرفیت فقط پس از پرداخت واقعی افزوده می‌شود.
    // مسیر معتبر: POST /api/payment/buy  با body: {kind:'capacity', fkey, packs}
    json_error('این روش خرید دیگر فعال نیست. لطفاً صفحه را تازه کنید و دوباره تلاش کنید.', 410);
    $company_id = $user['cid'] ?? null;
    if (!$company_id) json_error('شرکت یافت نشد', 404);

    $body  = get_body();
    $fkey  = trim($body['fkey'] ?? '');
    $packs = (int)($body['packs'] ?? 1);
    if ($packs < 1)    json_error('تعداد بسته باید حداقل ۱ باشد');
    if ($packs > 1000) json_error('تعداد بسته بیش از حد مجاز است');
    if (!in_array($fkey, $CAPACITY_KEYS, true)) json_error('ظرفیت نامعتبر است');

    $fs = db()->prepare("SELECT * FROM features WHERE fkey=? AND is_active=1 LIMIT 1");
    $fs->execute([$fkey]);
    $f = $fs->fetch();
    if (!$f) json_error('ظرفیت یافت نشد', 404);

    $unitPrice = (int)$f['base_price'];
    $step = ($f['quota_step'] !== null && (int)$f['quota_step'] > 0) ? (int)$f['quota_step'] : 1;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($fkey === 'product') {
            // مسیر موجود محصول
            $pp  = db()->query("SELECT * FROM product_pricing ORDER BY id LIMIT 1")->fetch();
            $ps  = (int)($pp['pack_size']  ?? $step); if ($ps < 1) $ps = 1;
            $ppz = (int)($pp['pack_price'] ?? ($ps * $unitPrice));
            $base = (int)($pp['free_limit'] ?? (int)$f['base_included']);

            $s = $pdo->prepare("SELECT product_limit FROM companies WHERE id=?");
            $s->execute([$company_id]);
            $cur = (int)($s->fetchColumn() ?: 0);
            if ($cur < 1) $cur = $base;

            $addUnits = $packs * $ps;
            $newLimit = $cur + $addUnits;
            $paid     = $packs * $ppz;

            $pdo->prepare("UPDATE companies SET product_limit=? WHERE id=?")->execute([$newLimit, $company_id]);
            $pdo->prepare("INSERT INTO product_purchases(company_id,pack_size,amount_paid,new_limit) VALUES(?,?,?,?)")
                ->execute([$company_id, $addUnits, $paid, $newLimit]);
        } else {
            // مسیر عمومی: quota_limit = سقف کل (پایه + خریداری‌شده)
            $base = (int)$f['base_included'];
            $addUnits = $packs * $step;
            $paid     = $addUnits * $unitPrice;

            $q = $pdo->prepare("SELECT quota_limit FROM company_features WHERE company_id=? AND feature_id=?");
            $q->execute([$company_id, (int)$f['id']]);
            $row = $q->fetch();
            $currentTotal = ($row && $row['quota_limit'] !== null) ? (int)$row['quota_limit'] : $base;
            $newLimit = $currentTotal + $addUnits;

            $pdo->prepare("INSERT INTO company_features (company_id, feature_id, enabled, quota_limit)
                           VALUES (?, ?, 1, ?)
                           ON DUPLICATE KEY UPDATE quota_limit = VALUES(quota_limit), enabled = 1")
                ->execute([$company_id, (int)$f['id'], $newLimit]);
        }

        $pdo->prepare("INSERT INTO capacity_purchases(company_id,fkey,packs,units,amount_paid,new_limit) VALUES(?,?,?,?,?,?)")
            ->execute([$company_id, $fkey, $packs, $addUnits, $paid, $newLimit]);

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('خطا در ثبت خرید: ' . $e->getMessage(), 500);
    }

    json_success([
        'fkey'       => $fkey,
        'packs'      => $packs,
        'added'      => $addUnits,
        'new_limit'  => $newLimit,
        'total_paid' => $paid,
    ], $packs . ' بسته ظرفیت اضافه شد');
}

json_error('مسیر یافت نشد', 404);
