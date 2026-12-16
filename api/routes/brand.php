<?php
// GET /api/brand/{slug} — اطلاعات عمومی برند شرکت (بدون احراز هویت)
// فقط فیلدهای عمومی: id, name, logo, color

if ($method !== 'GET') {
    json_error('متد مجاز نیست', 405);
}

$slug = strtolower(trim($id ?? ''));

// قانون سختگیرانه slug: فقط a-z 0-9 خط تیره، 3 تا 30 کاراکتر
if (!preg_match('/^[a-z0-9-]{3,30}$/', $slug)) {
    json_error('یافت نشد', 404);
}

// کلمات رزرو (مسیرهای سیستم)
$reserved = ['api','app','panel','delivery','admin','assets','uploads','invoices'];
if (in_array($slug, $reserved, true)) {
    json_error('یافت نشد', 404);
}

$stmt = db()->prepare("SELECT id, name, logo, color, status FROM companies WHERE slug = ?");
$stmt->execute([$slug]);
$company = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$company) {
    json_error('یافت نشد', 404);
}

if ($company['status'] !== 'active') {
    json_error('این شرکت در حال حاضر فعال نیست', 403);
}

unset($company['status']);
json_success($company);
