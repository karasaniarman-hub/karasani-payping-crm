<?php
// $method, $parts, $id az index.php miayand

if ($method === 'POST' && $id === 'request-bundle') {
    $user = require_role('manager');
    $company_id = $user['cid'] ?? null;
    if (!$company_id) json_error('شرکت یافت نشد', 404);

    $body = get_body();
    $bundle_id = (int)($body['bundle_id'] ?? 0);
    if (!$bundle_id) json_error('بسته مشخص نشده است');

    $bstmt = db()->prepare("SELECT id, name FROM bundles WHERE id=? AND is_active=1");
    $bstmt->execute([$bundle_id]);
    $bundle = $bstmt->fetch();
    if (!$bundle) json_error('بسته یافت نشد', 404);

    $chk = db()->prepare("SELECT id FROM bundle_requests WHERE company_id=? AND bundle_id=? AND status='pending'");
    $chk->execute([$company_id, $bundle_id]);
    if ($chk->fetch()) {
        json_success(['already' => true], 'درخواست شما قبلاً ثبت شده و در انتظار بررسی است');
    }

    db()->prepare("INSERT INTO bundle_requests (company_id, bundle_id, requested_by) VALUES (?, ?, ?)")
        ->execute([$company_id, $bundle_id, $user['uid']]);

    json_success(['id' => db()->lastInsertId()], 'درخواست خرید بسته ثبت شد');
}

if ($method === 'POST' && $id === 'request') {
    $user = require_role('manager');
    $company_id = $user['cid'] ?? null;
    if (!$company_id) json_error('شرکت یافت نشد', 404);

    $body = get_body();
    $fkey = trim($body['fkey'] ?? '');
    if ($fkey === '') json_error('قابلیت مشخص نشده است');

    $fstmt = db()->prepare("SELECT id, name FROM features WHERE fkey = ? AND is_active = 1");
    $fstmt->execute([$fkey]);
    $feature = $fstmt->fetch();
    if (!$feature) json_error('قابلیت یافت نشد', 404);

    $chk = db()->prepare("SELECT id FROM feature_requests WHERE company_id = ? AND feature_id = ? AND status = 'pending'");
    $chk->execute([$company_id, $feature['id']]);
    if ($chk->fetch()) {
        json_success(['already' => true], 'درخواست شما قبلاً ثبت شده و در انتظار بررسی است');
    }

    db()->prepare("INSERT INTO feature_requests (company_id, feature_id, fkey, requested_by) VALUES (?, ?, ?, ?)")
        ->execute([$company_id, $feature['id'], $fkey, $user['uid']]);

    json_success(['id' => db()->lastInsertId()], 'درخواست فعال‌سازی ثبت شد');
}

if ($method === 'POST' && $id === 'checkout') {
    $user = require_role('manager');
    $company_id = $user['cid'] ?? null;
    if (!$company_id) json_error('شرکت یافت نشد', 404);

    $s = db()->prepare("SELECT svalue FROM system_settings WHERE skey = 'zarinpal_enabled'");
    $s->execute();
    $enabled = $s->fetchColumn() === '1';
    if (!$enabled) json_error('درگاه پرداخت هنوز فعال نشده است.', 400);

    json_error('اتصال درگاه پرداخت در حال آماده‌سازی است', 501);
}

if ($method === 'GET' && $id === 'requests') {
    require_role('superadmin');
    $features = db()->query("SELECT fr.*, c.name AS company_name, f.name AS feature_name FROM feature_requests fr JOIN companies c ON c.id = fr.company_id JOIN features f ON f.id = fr.feature_id ORDER BY fr.created_at DESC")->fetchAll();
    $bundles = db()->query("SELECT br.*, c.name AS company_name, b.name AS bundle_name FROM bundle_requests br JOIN companies c ON c.id = br.company_id JOIN bundles b ON b.id = br.bundle_id ORDER BY br.created_at DESC")->fetchAll();
    json_success(['feature_requests' => $features, 'bundle_requests' => $bundles]);
}

// GET /api/billing/status — وضعیت چرخه اشتراک شرکت جاری (برای بنر پنل)
if ($method === 'GET' && $id === 'status') {
    $user = require_role('manager', 'marketing', 'supervisor', 'warehouse', 'dispatcher', 'accountant');
    $cid  = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);
    json_success(['sub' => subscription_info($cid)]);
}

json_error('مسیر یافت نشد', 404);
