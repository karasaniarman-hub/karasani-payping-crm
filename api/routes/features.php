<?php
// $method, $parts, $id از index.php می‌آیند (مثل بقیه روت‌ها)
$sub = $parts[2] ?? null;

// ───────── GET /api/features/catalog ─────────
// کاتالوگ همه‌ی قابلیت‌های تعریف‌شده (برای صفحه‌ی سیاست‌گذاری و مدیریت دسترسی)
if ($method === 'GET' && $id === 'catalog') {
    require_role('superadmin');
    $rows = db()->query("SELECT * FROM features WHERE is_active=1 ORDER BY sort_order")->fetchAll();
    json_success(['features' => $rows]);
}

// ───────── GET /api/features/company/{company_id} ─────────
// قابلیت‌های یک شرکت خاص (کاتالوگ + وضعیت فعلی هر کدام برای این شرکت)
if ($method === 'GET' && $id === 'company' && $sub) {
    require_role('superadmin');
    $company_id = (int)$sub;

    $catalog = db()->query("SELECT * FROM features WHERE is_active=1 ORDER BY sort_order")->fetchAll();

    $stmt = db()->prepare("SELECT feature_id, enabled, quota_limit, expires_at FROM company_features WHERE company_id = ?");
    $stmt->execute([$company_id]);
    $owned = [];
    foreach ($stmt->fetchAll() as $r) $owned[$r['feature_id']] = $r;

    // ترکیب کاتالوگ با وضعیت شرکت
    $result = [];
    foreach ($catalog as $f) {
        $has = $owned[$f['id']] ?? null;
        $result[] = [
            'id'            => (int)$f['id'],
            'fkey'          => $f['fkey'],
            'name'          => $f['name'],
            'ftype'         => $f['ftype'],
            'base_price'    => (int)$f['base_price'],
            'quota_step'    => $f['quota_step'] !== null ? (int)$f['quota_step'] : null,
            'base_included' => (int)$f['base_included'],
            'is_core'       => (int)$f['is_core'],
            'icon'          => $f['icon'],
            'enabled'       => $has ? (int)$has['enabled'] : 0,
            'quota_limit'   => $has && $has['quota_limit'] !== null ? (int)$has['quota_limit'] : null,
            'expires_at'    => $has['expires_at'] ?? null,
        ];
    }
    json_success(['company_id' => $company_id, 'features' => $result]);
}

// ───────── PUT /api/features/company/{company_id} ─────────
// ذخیره‌ی تغییرات دسترسی یک شرکت
// body: { features: [ {feature_id, enabled, quota_limit}, ... ] }
if ($method === 'PUT' && $id === 'company' && $sub) {
    require_role('superadmin');
    $company_id = (int)$sub;
    $body = get_body();
    $items = $body['features'] ?? [];
    if (!is_array($items)) json_error('داده نامعتبر است');

    // بررسی وجود شرکت
    $chk = db()->prepare("SELECT id FROM companies WHERE id = ?");
    $chk->execute([$company_id]);
    if (!$chk->fetch()) json_error('شرکت یافت نشد', 404);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($items as $it) {
            $fid     = (int)($it['feature_id'] ?? 0);
            $enabled = !empty($it['enabled']) ? 1 : 0;
            $quota   = isset($it['quota_limit']) && $it['quota_limit'] !== null ? (int)$it['quota_limit'] : null;
            if (!$fid) continue;

            // upsert
            $pdo->prepare("
                INSERT INTO company_features (company_id, feature_id, enabled, quota_limit)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), quota_limit = VALUES(quota_limit)
            ")->execute([$company_id, $fid, $enabled, $quota]);
        }
        $pdo->commit();
        json_success([], 'دسترسی‌های شرکت به‌روزرسانی شد');
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('خطا در ذخیره: ' . $e->getMessage(), 500);
    }
}

// ───────── PUT /api/features/pricing ─────────
// به‌روزرسانی قیمت/تنظیمات یک قابلیت (صفحه‌ی سیاست‌گذاری اشتراک)
// body: { id, base_price, quota_step, base_included }
if ($method === 'PUT' && $id === 'pricing') {
    require_role('superadmin');
    $body = get_body();
    $fid = (int)($body['id'] ?? 0);
    if (!$fid) json_error('شناسه قابلیت الزامی است');

    $bp   = (int)($body['base_price'] ?? 0);
    $step = isset($body['quota_step']) && $body['quota_step'] !== '' ? (int)$body['quota_step'] : null;
    $inc  = (int)($body['base_included'] ?? 0);

    db()->prepare("UPDATE features SET base_price = ?, quota_step = ?, base_included = ? WHERE id = ?")
        ->execute([$bp, $step, $inc, $fid]);

    // prodprice-sync-v1 — همگام‌سازی قیمت محصول با جدول product_pricing
    // (موتور خرید و محاسبه‌گر قیمت محصول را از آنجا می‌خوانند)
    try {
        $fk = db()->prepare("SELECT fkey FROM features WHERE id = ? LIMIT 1");
        $fk->execute([$fid]);
        if ($fk->fetchColumn() === 'product') {
            $packSize  = ($step !== null && $step > 0) ? $step : 1;
            $packPrice = $packSize * $bp;
            $row = db()->query("SELECT id FROM product_pricing ORDER BY id LIMIT 1")->fetch();
            if ($row) {
                db()->prepare("UPDATE product_pricing SET free_limit=?, pack_size=?, pack_price=? WHERE id=?")
                    ->execute([$inc, $packSize, $packPrice, (int)$row['id']]);
            } else {
                db()->prepare("INSERT INTO product_pricing (free_limit, pack_size, pack_price) VALUES (?,?,?)")
                    ->execute([$inc, $packSize, $packPrice]);
            }
        }
    } catch (\Throwable $e) { /* همگام‌سازی اختیاری است */ }
    json_success([], 'قیمت‌گذاری به‌روزرسانی شد');
}

json_error('مسیر یافت نشد', 404);
