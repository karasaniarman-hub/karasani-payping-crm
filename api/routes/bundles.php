<?php
// $method, $parts, $id از index.php می‌آیند
$sub = $parts[2] ?? null;


// ═══════════════════════════════════════════════════════════
//  ظرفیت دستی — admin-quota-v1
//  فقط سوپرادمین. بدون پرداخت. هر تغییر ثبت می‌شود.
// ═══════════════════════════════════════════════════════════

const AQ_KEYS = ['visitor', 'product', 'supervisor', 'warehouse', 'driver'];

// ───────── GET /api/bundles/quota/{cid} ─────────
if ($method === 'GET' && $id === 'quota' && !empty($parts[2]) && ctype_digit((string)$parts[2])) {
    require_role('superadmin');
    $cid = (int)$parts[2];

    $out = [];
    foreach (AQ_KEYS as $k) {
        $f = db()->prepare("SELECT id, name, base_included, quota_step FROM features
                            WHERE fkey = ? LIMIT 1");
        $f->execute([$k]);
        $feat = $f->fetch();
        if (!$feat) continue;

        if ($k === 'product') {
            $c = db()->prepare("SELECT product_limit FROM companies WHERE id = ?");
            $c->execute([$cid]);
            $cur = $c->fetchColumn();
            if ($cur === false || $cur === null) {
                $pp  = db()->query("SELECT free_limit FROM product_pricing ORDER BY id LIMIT 1")->fetch();
                $cur = (int)($pp['free_limit'] ?? 10);
            }
            $used = (int) db()->query("SELECT COUNT(*) FROM products WHERE company_id = " . $cid)->fetchColumn();
        } else {
            $q = db()->prepare("SELECT quota_limit FROM company_features
                                WHERE company_id = ? AND feature_id = ? LIMIT 1");
            $q->execute([$cid, (int)$feat['id']]);
            $row = $q->fetch();
            $cur = ($row && $row['quota_limit'] !== null)
                   ? (int)$row['quota_limit'] : (int)$feat['base_included'];

            $roleMap = ['visitor'=>'visitor', 'supervisor'=>'marketing', 'driver'=>'driver'];
            if ($k === 'warehouse') {
                $used = (int) db()->query("SELECT COUNT(*) FROM warehouses WHERE company_id = " . $cid)->fetchColumn();
            } elseif (isset($roleMap[$k])) {
                $st = db()->prepare("SELECT COUNT(*) FROM users
                                     WHERE company_id = ? AND role = ? AND status = 'active'");
                $st->execute([$cid, $roleMap[$k]]);
                $used = (int)$st->fetchColumn();
            } else { $used = 0; }
        }

        $out[] = [
            'fkey'  => $k,
            'name'  => $feat['name'],
            'limit' => (int)$cur,
            'used'  => $used,
            'base'  => (int)$feat['base_included'],
            'step'  => max(1, (int)($feat['quota_step'] ?? 1)),
        ];
    }
    json_success(['quotas' => $out]);
}


// ───────── PUT /api/bundles/quota/{cid} ─────────
if ($method === 'PUT' && $id === 'quota' && !empty($parts[2]) && ctype_digit((string)$parts[2])) {
    $admin = require_role('superadmin');
    $cid   = (int)$parts[2];
    $b     = get_body();

    $chk = db()->prepare("SELECT name FROM companies WHERE id = ? LIMIT 1");
    $chk->execute([$cid]);
    $cname = $chk->fetchColumn();
    if (!$cname) json_error('شرکت یافت نشد', 404);

    $note    = mb_substr(trim((string)($b['note'] ?? '')), 0, 200);
    $quotas  = (isset($b['quotas']) && is_array($b['quotas'])) ? $b['quotas'] : [];
    if (!$quotas) json_error('داده‌ای برای ذخیره نبود');

    $pdo = db();
    $pdo->beginTransaction();
    $applied = [];
    try {
        foreach ($quotas as $fkey => $val) {
            if (!in_array($fkey, AQ_KEYS, true)) continue;
            $val = (int)$val;
            if ($val < 0)     $val = 0;
            if ($val > 100000) $val = 100000;

            if ($fkey === 'product') {
                $pdo->prepare("UPDATE companies SET product_limit = ? WHERE id = ?")
                    ->execute([$val, $cid]);
            } else {
                $f = $pdo->prepare("SELECT id FROM features WHERE fkey = ? LIMIT 1");
                $f->execute([$fkey]);
                $fid = (int)$f->fetchColumn();
                if (!$fid) continue;

                $pdo->prepare("INSERT INTO company_features (company_id, feature_id, enabled, quota_limit)
                               VALUES (?, ?, 1, ?)
                               ON DUPLICATE KEY UPDATE quota_limit = VALUES(quota_limit), enabled = 1")
                    ->execute([$cid, $fid, $val]);
            }

            // ثبت در تاریخچه با مبلغ صفر — یعنی تنظیم دستی
            $pdo->prepare("INSERT INTO capacity_purchases
                           (company_id, fkey, packs, units, amount_paid, new_limit)
                           VALUES (?, ?, 0, 0, 0, ?)")
                ->execute([$cid, $fkey, $val]);

            $applied[$fkey] = $val;
        }
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log('ADMIN_QUOTA[fail] cid=' . $cid . ' ' . $e->getMessage());
        json_error('ذخیرهٔ ظرفیت ناموفق بود: ' . $e->getMessage(), 500);
    }

    error_log(sprintf('ADMIN_QUOTA[set] company=%d by=uid:%s data=%s note=%s',
        $cid, $admin['uid'] ?? '?', json_encode($applied), $note));

    json_success(['applied' => $applied], 'ظرفیت‌ها به‌روزرسانی شد');
}


// ───────── GET /api/bundles/company/{cid} ─────────
// بسته‌های یک شرکت خاص (برای مودال دسترسی ادمین)
if ($method === 'GET' && $id === 'company') {
    require_role('superadmin');
    $cid = (int)($parts[2] ?? 0);
    if (!$cid) json_error('شناسه شرکت الزامی است');

    $bundles = db()->query("SELECT * FROM bundles WHERE is_active=1 ORDER BY sort_order")->fetchAll();
    $bf = db()->query("SELECT bf.bundle_id, f.name FROM bundle_features bf JOIN features f ON f.id=bf.feature_id")->fetchAll();
    $fmap = [];
    foreach ($bf as $r) { $fmap[$r['bundle_id']][] = $r['name']; }

    $cb = db()->prepare("SELECT bundle_id, status FROM company_bundles WHERE company_id=?");
    $cb->execute([$cid]);
    $owned = [];
    foreach ($cb->fetchAll() as $r) { $owned[$r['bundle_id']] = $r['status']; }

    $result = [];
    foreach ($bundles as $b) {
        $result[] = [
            'id'               => (int)$b['id'],
            'bkey'             => $b['bkey'],
            'name'             => $b['name'],
            'category'         => $b['category'],
            'activation_price' => (int)$b['activation_price'],
            'monthly_price'    => (int)$b['monthly_price'],
            'icon'             => $b['icon'],
            'features'         => $fmap[$b['id']] ?? [],
            'is_purchasable'   => (int)$b['is_purchasable'],
            'enabled'          => isset($owned[$b['id']]) && $owned[$b['id']]==='active' ? 1 : 0,
        ];
    }
    json_success(['company_id' => $cid, 'bundles' => $result]);
}

// ───────── PUT /api/bundles/company/{cid} ─────────
// ذخیره بسته‌های فعال یک شرکت (فعال‌سازی/غیرفعال دستی توسط ادمین)
if ($method === 'PUT' && $id === 'company') {
    require_role('superadmin');
    $cid = (int)($parts[2] ?? 0);
    if (!$cid) json_error('شناسه شرکت الزامی است');

    $body = get_body();
    $items = $body['bundles'] ?? [];
    if (!is_array($items)) json_error('داده نامعتبر');

    foreach ($items as $it) {
        $bid = (int)($it['bundle_id'] ?? 0);
        $enabled = !empty($it['enabled']);
        if (!$bid) continue;

        if ($enabled) {
            // فعال کن (اگر نبود بساز، اگر بود active کن) + ست‌کردن انقضا ۳۰ روز بعد
            db()->prepare("INSERT INTO company_bundles (company_id, bundle_id, status, activated_at, expires_at)
                           VALUES (?, ?, 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY))
                           ON DUPLICATE KEY UPDATE status='active'")
               ->execute([$cid, $bid]);
        } else {
            // غیرفعال کن (حذف رکورد)
            db()->prepare("DELETE FROM company_bundles WHERE company_id=? AND bundle_id=?")
               ->execute([$cid, $bid]);
        }
    }
    json_success([], 'بسته‌های شرکت به‌روزرسانی شد');
}

// ───────── GET /api/bundles/my ─────────
// همه بسته‌ها + وضعیت هرکدام برای شرکت جاری (برای بلوک‌های داشبورد مدیرکل)
if ($method === 'GET' && $id === 'my') {
    $user = require_role('manager');
    $company_id = $user['cid'] ?? null;
    if (!$company_id) json_error('شرکت یافت نشد', 404);

    $bundles = db()->query("SELECT * FROM bundles WHERE is_active=1 ORDER BY sort_order")->fetchAll();

    // قابلیت‌های هر بسته
    $bf = db()->query("SELECT bf.bundle_id, f.name FROM bundle_features bf JOIN features f ON f.id=bf.feature_id")->fetchAll();
    $fmap = [];
    foreach ($bf as $r) { $fmap[$r['bundle_id']][] = $r['name']; }

    // بسته‌های خریداری‌شده این شرکت
    $cb = db()->prepare("SELECT bundle_id, status FROM company_bundles WHERE company_id=?");
    $cb->execute([$company_id]);
    $owned = [];
    foreach ($cb->fetchAll() as $r) { $owned[$r['bundle_id']] = $r['status']; }

    $result = [];
    foreach ($bundles as $b) {
        $ownedStatus = $owned[$b['id']] ?? null;
        // وضعیت نمایشی: active=فعال, buyable=خریدنی و آماده, soon=به‌زودی, base=پایه رایگان
        if ($b['is_purchasable'] == 0) {
            $display = 'base';                          // پلن پایه (رایگان)
        } elseif ($ownedStatus === 'active') {
            $display = 'active';                        // خریده و فعاله
        } elseif ($b['status'] === 'available') {
            $display = 'buyable';                       // آماده، قابل خرید
        } else {
            $display = 'soon';                          // به‌زودی
        }
        $result[] = [
            'id'               => (int)$b['id'],
            'bkey'             => $b['bkey'],
            'name'             => $b['name'],
            'category'         => $b['category'],
            'activation_price' => (int)$b['activation_price'],
            'monthly_price'    => (int)$b['monthly_price'],
            'icon'             => $b['icon'],
            'features'         => $fmap[$b['id']] ?? [],
            'display'          => $display,
        ];
    }
    json_success(['bundles' => $result]);
}

// ───────── GET /api/bundles ─────────
if ($method === 'GET' && !$id) {
    require_role('superadmin');
    $bundles = db()->query("SELECT * FROM bundles WHERE is_active=1 ORDER BY sort_order")->fetchAll();
    $bf = db()->query("
        SELECT bf.bundle_id, f.fkey, f.name
        FROM bundle_features bf JOIN features f ON f.id=bf.feature_id
    ")->fetchAll();
    $map = [];
    foreach ($bf as $r) { $map[$r['bundle_id']][] = ['fkey'=>$r['fkey'], 'name'=>$r['name']]; }
    foreach ($bundles as &$b) {
        $b['features'] = $map[$b['id']] ?? [];
        $b['activation_price'] = (int)$b['activation_price'];
        $b['monthly_price'] = (int)$b['monthly_price'];
    }
    json_success(['bundles' => $bundles]);
}

// ───────── PUT /api/bundles/{id} ─────────
if ($method === 'PUT' && $id && is_numeric($id)) {
    require_role('superadmin');
    $body = get_body();
    $fields = [];
    $vals = [];
    if (isset($body['activation_price'])) { $fields[] = 'activation_price=?'; $vals[] = (int)$body['activation_price']; }
    if (isset($body['monthly_price']))    { $fields[] = 'monthly_price=?';    $vals[] = (int)$body['monthly_price']; }
    if (isset($body['status']))           { $fields[] = 'status=?';           $vals[] = $body['status']==='available'?'available':'soon'; }
    if (empty($fields)) json_error('داده‌ای برای ذخیره نبود');
    $vals[] = (int)$id;
    db()->prepare("UPDATE bundles SET ".implode(',', $fields)." WHERE id=?")->execute($vals);
    json_success([], 'بسته به‌روزرسانی شد');
}

json_error('مسیر یافت نشد', 404);
