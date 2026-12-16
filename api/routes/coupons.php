<?php
// $method, $parts, $id از index.php می‌آیند

// ───────── GET /api/coupons ─────────
if ($method === 'GET' && !$id) {
    require_role('superadmin');
    $rows = db()->query("SELECT * FROM coupons ORDER BY created_at DESC")->fetchAll();
    json_success(['coupons' => $rows]);
}

// ───────── POST /api/coupons ─────────
if ($method === 'POST' && !$id) {
    require_role('superadmin');
    $body = get_body();

    $code = strtoupper(trim($body['code'] ?? ''));
    if ($code === '') json_error('کد کوپن الزامی است');
    if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) json_error('کد فقط شامل حروف لاتین، عدد، خط تیره');

    $type  = ($body['discount_type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
    $value = (int)($body['discount_value'] ?? 0);
    if ($value <= 0) json_error('مقدار تخفیف باید بیشتر از صفر باشد');
    if ($type === 'percent' && $value > 100) json_error('درصد تخفیف نمی‌تواند بیشتر از ۱۰۰ باشد');

    // یکتا بودن کد
    $chk = db()->prepare("SELECT id FROM coupons WHERE code = ?");
    $chk->execute([$code]);
    if ($chk->fetch()) json_error('این کد قبلاً ثبت شده است');

    $max_uses = isset($body['max_uses']) && $body['max_uses'] !== null && $body['max_uses'] !== ''
        ? (int)$body['max_uses'] : null;
    $expires  = !empty($body['expires_at']) ? $body['expires_at'] . ' 23:59:59' : null;

    db()->prepare("INSERT INTO coupons (code, discount_type, discount_value, max_uses, expires_at) VALUES (?, ?, ?, ?, ?)")
        ->execute([$code, $type, $value, $max_uses, $expires]);

    json_success(['id' => db()->lastInsertId()], 'کوپن ساخته شد');
}

// ───────── DELETE /api/coupons/{id} ─────────
if ($method === 'DELETE' && $id) {
    require_role('superadmin');
    db()->prepare("DELETE FROM coupons WHERE id = ?")->execute([(int)$id]);
    json_success([], 'کوپن حذف شد');
}

// ───────── PUT /api/coupons/{id} — فعال/غیرفعال ─────────
if ($method === 'PUT' && $id) {
    require_role('superadmin');
    $body = get_body();
    if (isset($body['is_active'])) {
        db()->prepare("UPDATE coupons SET is_active = ? WHERE id = ?")
            ->execute([$body['is_active'] ? 1 : 0, (int)$id]);
    }
    json_success([], 'کوپن به‌روزرسانی شد');
}

json_error('مسیر یافت نشد', 404);
