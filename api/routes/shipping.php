<?php
// ═══ روش‌های ارسال (مشترک بین ویزیتور، سرپرست فروش، انبار و پخش) ═══

// GET /api/shipping-methods — روش‌های فعال شرکت
if ($method === 'GET' && !$id) {
    $user = require_role('visitor', 'marketing', 'supervisor', 'warehouse', 'dispatcher', 'accountant', 'manager', 'superadmin');
    $cid = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);
    $st = db()->prepare("SELECT id, name, kind FROM shipping_methods
                         WHERE company_id = ? AND active = 1
                         ORDER BY sort_order, id");
    $st->execute([$cid]);
    json_success(['methods' => $st->fetchAll()]);
}

json_error('مسیر یافت نشد', 404);
