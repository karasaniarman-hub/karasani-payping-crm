<?php
// signup-pay-v1
require_once __DIR__ . '/../signup_pay.php';
require_once __DIR__ . '/../signup_validate.php';
require_once __DIR__ . '/../signup_approve.php';  // signup-approve-v1  // signup-full-v1
// ═══ ثبت درخواست اشتراک از سایت عمومی (بدون احراز هویت) ═══

// ── مدیریت درخواست‌ها (فقط سوپرادمین) ──

// GET /api/signup/list
if ($method === 'GET' && $id === 'list') {
    require_role('superadmin');
    $st = db()->query("SELECT id, ref, company_name, company_type, manager_name, phone, email,
                              city, address, plan, addons, amount, monthly, status, note, created_at
                       FROM signup_requests ORDER BY id DESC LIMIT 500");
    json_success(['requests' => $st->fetchAll()]);
}

// PUT /api/signup/{id}  { status, note }
if ($method === 'PUT' && $id && ctype_digit((string)$id)) {
    require_role('superadmin');
    $b = get_body();
    $allowed = ['new', 'contacted', 'paid', 'rejected'];
    $status = in_array($b['status'] ?? '', $allowed, true) ? $b['status'] : 'new';
    db()->prepare("UPDATE signup_requests SET status = ?, note = ? WHERE id = ?")
        ->execute([$status, mb_substr((string)($b['note'] ?? ''), 0, 1000), (int)$id]);
    json_success([], 'وضعیت درخواست به‌روزرسانی شد');
}

// ── ثبت درخواست جدید از سایت عمومی (بدون احراز هویت) ──
if ($method !== 'POST' || $id) json_error('مسیر یافت نشد', 404);

$body = get_body();

// ═══ اعتبارسنجی کامل هویتی ═══
$v = kv_validate_signup($body);
if (!$v['ok']) json_error($v['error']);
$D = $v['data'];

$company = $D['name'];
$manager = $D['manager_name'];
$phone   = $D['mobile'];

// آدرس اختصاصی نباید تکراری باشد
$dup = db()->prepare("SELECT 1 FROM companies WHERE slug = ? LIMIT 1");
$dup->execute([$D['slug']]);
if ($dup->fetchColumn()) json_error('این آدرس اختصاصی قبلاً ثبت شده است. آدرس دیگری انتخاب کنید.');

$dup2 = db()->prepare("SELECT 1 FROM signup_requests
                       WHERE slug = ? AND status IN ('paid','approved','pending_pay') LIMIT 1");
$dup2->execute([$D['slug']]);
if ($dup2->fetchColumn()) json_error('این آدرس اختصاصی رزرو شده است. آدرس دیگری انتخاب کنید.');


// محدودیت ساده برای جلوگیری از ارسال انبوه: حداکثر ۳ درخواست از یک شماره در ۲۴ ساعت
$chk = db()->prepare("SELECT COUNT(*) FROM signup_requests WHERE phone = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)");
$chk->execute([$phone]);
if ((int)$chk->fetchColumn() >= 3) json_error('تعداد درخواست‌های شما زیاد است. لطفاً با پشتیبانی تماس بگیرید.');

$plans = ['base' => 'پلن پایه', 'pro' => 'پلن حرفه‌ای', 'ent' => 'پلن سازمانی'];
$plan  = $body['plan'] ?? 'base';
if (!isset($plans[$plan])) $plan = 'base';

// ═══ مبلغ همیشه سمت سرور محاسبه می‌شود — نه از مرورگر ═══
$picked = [];
if (isset($body['modules']) && is_array($body['modules'])) $picked = $body['modules'];
$price   = signup_calc_price($picked);
$amount  = $price['activation'];
$monthly = $price['monthly'];

$ref = 'REQ-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));

$st = db()->prepare("INSERT INTO signup_requests
    (ref, company_name, company_type, manager_name, phone, email, city, address,
     slug, postal_code, lat, lng,
     national_id, company_national_id, economic_code, reg_number,
     ceo_name, ceo_national_id, ceo_mobile,
     plan, addons, amount, monthly, ip, status)
    VALUES (?,?,?,?,?,?,?,?, ?,?,?,?, ?,?,?,?, ?,?,?, ?,?,?,?,?, 'new')");
$st->execute([
    $ref,
    $D['name'],
    $D['type'],
    $D['manager_name'],
    $D['mobile'],
    $D['email'],
    $D['city'],
    $D['address'],
    $D['slug'],
    $D['postal_code'],
    $D['lat'],
    $D['lng'],
    $D['national_id'],
    $D['company_national_id'],
    $D['economic_code'],
    $D['reg_number'],
    $D['ceo_name'],
    $D['ceo_national_id'],
    $D['ceo_mobile'],
    $plan,
    json_encode($body['addons'] ?? [], JSON_UNESCAPED_UNICODE),
    $amount,
    $monthly,
    $_SERVER['REMOTE_ADDR'] ?? null,
]);

// درگاه پرداخت هنوز فعال نشده است؛ پس از فعال‌سازی، اینجا لینک پرداخت برگردانده می‌شود.
// ذخیرهٔ شناسهٔ بسته‌های انتخابی
db()->prepare("UPDATE signup_requests SET modules = ? WHERE ref = ?")
    ->execute([json_encode($price['ids']), $ref]);

json_success([
    'ref'     => $ref,
    'amount'  => $amount,
    'monthly' => $monthly,
    'items'   => $price['names'],
    'payment_url' => 'https://karasanicrm.ir/api/signup/pay/' . $ref,
], 'درخواست شما با شماره پیگیری ' . $ref . ' ثبت شد. در حال انتقال به درگاه پرداخت…');
