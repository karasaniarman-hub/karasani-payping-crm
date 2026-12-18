<?php

// ذخیره امن لوگوی شرکت: فقط تصویر raster معتبر، بازتولیدشده به WebP.
if (!function_exists('kcrm_company_logo_store')) {
    function kcrm_company_logo_store($dataUrl): string {
        if (!is_string($dataUrl) || strlen($dataUrl) > 720000) {
            json_error('اطلاعات لوگو نامعتبر یا بیش از حد بزرگ است');
        }
        if (!preg_match('#^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/]+={0,2})$#D', $dataUrl, $m)) {
            json_error('فرمت لوگو باید PNG، JPEG یا WebP باشد');
        }
        $raw = base64_decode($m[2], true);
        if ($raw === false || strlen($raw) < 16 || strlen($raw) > 512 * 1024) {
            json_error('حجم لوگو باید حداکثر ۵۰۰ کیلوبایت باشد');
        }
        $info = @getimagesizefromstring($raw);
        $allowed = ['image/png', 'image/jpeg', 'image/webp'];
        $declaredMime = $m[1] === 'jpeg' ? 'image/jpeg' : 'image/' . $m[1];
        if (!$info || empty($info['mime']) || !in_array($info['mime'], $allowed, true) || $info['mime'] !== $declaredMime) {
            json_error('محتوای فایل با فرمت اعلام‌شده مطابقت ندارد یا تصویر معتبر نیست');
        }
        $w = (int)($info[0] ?? 0);
        $h = (int)($info[1] ?? 0);
        if ($w < 1 || $h < 1 || $w > 4096 || $h > 4096 || ($w * $h) > 12000000) {
            json_error('ابعاد تصویر لوگو مجاز نیست');
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            json_error('امکانات پردازش تصویر روی سرور در دسترس نیست', 500);
        }
        $image = @imagecreatefromstring($raw);
        if (!$image) json_error('خواندن تصویر لوگو ناموفق بود');

        $dir = realpath(__DIR__ . '/../../public/uploads');
        if (!$dir || !is_dir($dir) || !is_writable($dir)) {
            imagedestroy($image);
            json_error('مسیر ذخیره لوگو در دسترس نیست', 500);
        }
        $filename = 'company-logo_' . bin2hex(random_bytes(16)) . '.webp';
        $target = $dir . DIRECTORY_SEPARATOR . $filename;
        $tmp = tempnam($dir, '.company-logo-');
        if ($tmp === false) {
            imagedestroy($image);
            json_error('ساخت فایل موقت لوگو ناموفق بود', 500);
        }
        $ok = @imagewebp($image, $tmp, 84);
        imagedestroy($image);
        if (!$ok || !@chmod($tmp, 0644) || !@rename($tmp, $target)) {
            @unlink($tmp);
            json_error('ذخیره لوگو ناموفق بود', 500);
        }
        return '/uploads/' . $filename;
    }
}

if (!function_exists('kcrm_company_logo_remove_new')) {
    function kcrm_company_logo_remove_new(?string $relative): void {
        if (!$relative || !preg_match('#^/uploads/company-logo_[a-f0-9]{32}\.webp$#D', $relative)) return;
        $dir = realpath(__DIR__ . '/../../public/uploads');
        if ($dir) @unlink($dir . DIRECTORY_SEPARATOR . basename($relative));
    }
}

// اعتبارسنجی سختگیرانه slug (آدرس اختصاصی شرکت)
function validate_slug($slug, $exclude_id = 0) {
    $slug = strtolower(trim($slug));
    if (!preg_match('/^[a-z0-9-]{3,30}$/', $slug)) {
        json_error('آدرس اختصاصی باید ۳ تا ۳۰ کاراکتر و فقط شامل حروف لاتین کوچک، عدد و خط تیره باشد');
    }
    $reserved = ['api','app','panel','delivery','admin','assets','uploads','invoices'];
    if (in_array($slug, $reserved, true)) {
        json_error('این آدرس رزرو شده است و قابل استفاده نیست');
    }
    $stmt = db()->prepare("SELECT id FROM companies WHERE slug = ? AND id != ?");
    $stmt->execute([$slug, $exclude_id]);
    if ($stmt->fetch()) {
        json_error('این آدرس قبلاً برای شرکت دیگری ثبت شده است');
    }
    return $slug;
}

// order-sms-controls-v1 — تنظیمات مستقل پیامک سفارش و سرپرست فروش
if (in_array($method, ['GET', 'PUT'], true) && $id === 'order-sms-settings') {
    $user = require_role('manager');
    $cid = (int)($user['cid'] ?? 0);
    if ($cid < 1) json_error('شرکت یافت نشد', 404);

    $keys = ['visitor_order_sms_enabled', 'marketing_order_sms_enabled'];
    // Opt-in is deliberately off by default; legacy clients may omit this optional key.
    $paypingLinkKey = 'visitor_order_payping_link_sms_enabled';

    if ($method === 'GET') {
        $stmt = db()->prepare(
            "SELECT skey, svalue FROM company_settings
             WHERE company_id = ? AND skey IN (?, ?, ?)"
        );
        $stmt->execute([$cid, $keys[0], $keys[1], $paypingLinkKey]);

        $settings = [
            'visitor_order_sms_enabled' => 1,
            'marketing_order_sms_enabled' => 1,
            $paypingLinkKey => 0,
        ];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settings[$row['skey']] = ((string)$row['svalue'] === '0') ? 0 : 1;
        }
        json_success(['settings' => $settings]);
    }

    $body = get_body();
    foreach ($keys as $key) {
        if (!array_key_exists($key, $body) ||
            !in_array($body[$key], [0, 1, '0', '1'], true)) {
            json_error('مقادیر تنظیمات باید فقط ۰ یا ۱ باشند');
        }
    }

    if (array_key_exists($paypingLinkKey, $body) &&
        !in_array($body[$paypingLinkKey], [0, 1, '0', '1'], true)) {
        json_error('مقدار تنظیم لینک پرداخت باید فقط ۰ یا ۱ باشد');
    }

    $stmt = db()->prepare(
        "INSERT INTO company_settings (company_id, skey, svalue)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)"
    );
    foreach ($keys as $key) {
        $stmt->execute([$cid, $key, (string)(int)$body[$key]]);
    }
    if (array_key_exists($paypingLinkKey, $body)) {
        $stmt->execute([$cid, $paypingLinkKey, (string)(int)$body[$paypingLinkKey]]);
    }

    json_success([
        'settings' => [
            'visitor_order_sms_enabled' => (int)$body['visitor_order_sms_enabled'],
            'marketing_order_sms_enabled' => (int)$body['marketing_order_sms_enabled'],
            $paypingLinkKey => array_key_exists($paypingLinkKey, $body)
                ? (int)$body[$paypingLinkKey] : 0,
        ]
    ], 'تنظیمات پیامک سفارش ذخیره شد');
}

// POST /api/companies/{id}/test-sms  → ارسال پیامک تست
if ($method === 'POST' && $id && ($parts[2] ?? '') === 'test-sms') {
    $user = require_role('superadmin','manager');
    $body = get_body();
    $to = trim($body['to'] ?? '');
    if (!$to) json_error('شماره موبایل الزامی است');

    $stmt = db()->prepare("SELECT sms_username, sms_password, sms_line, sms_enabled FROM companies WHERE id = ?");
    $stmt->execute([$id]);
    $cfg = $stmt->fetch();
    if (!$cfg || !$cfg['sms_username'] || !$cfg['sms_password']) {
        json_error('ابتدا نام کاربری و رمز پیامک را ذخیره کنید');
    }

    $text = 'پیامک تست سیستم کاراسانی - ارسال موفق';
    $payload = http_build_query([
        'username' => $cfg['sms_username'],
        'password' => $cfg['sms_password'],
        'to'       => $to,
        'from'     => $cfg['sms_line'],
        'text'     => $text,
        'isflash'  => 'false',
    ]);
    $ch = curl_init('https://rest.payamak-panel.com/api/SendSMS/SendSMS');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    error_log("TEST-SMS to=$to code=$code resp=$resp err=$err");
    if ($code == 200) {
        json_success(['code' => $code, 'resp' => $resp], 'ارسال شد');
    } else {
        json_error('خطا در ارسال (کد '.$code.'): '.substr($resp,0,200).' '.$err);
    }
}

// GET /api/companies
if ($method === 'GET' && !$id) {
    $user = require_role('superadmin');
    // ═══ mgr-display-v1 — شمارهٔ ورود مدیرکل از جدول users ═══
    $stmt = db()->prepare("
        SELECT c.*,
               l.expires_at, l.status as license_status, l.max_users,
               COUNT(DISTINCT u.id) as users_count,
               (SELECT m.phone FROM users m
                WHERE m.company_id = c.id AND m.role = 'manager'
                ORDER BY m.id LIMIT 1) AS manager_phone,
               -- no-plans-cleanup-v1 — جایگزین plan_id/plan_name حذف‌شده
               (SELECT COUNT(*) FROM company_bundles cb
                WHERE cb.company_id = c.id AND cb.status = 'active') AS bundles_count,
               (SELECT GROUP_CONCAT(b.name ORDER BY b.sort_order SEPARATOR '، ')
                FROM company_bundles cb2
                JOIN bundles b ON b.id = cb2.bundle_id
                WHERE cb2.company_id = c.id AND cb2.status = 'active') AS bundles_list
        FROM companies c
        LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active'
        LEFT JOIN users u ON u.company_id = c.id AND u.status = 'active'
        GROUP BY c.id
        ORDER BY c.created_at DESC
    ");
    $stmt->execute();

    // no-plans-cleanup-v1 — درآمد واقعی ماه جاری از جدول payments
    // (جایگزین plan_price که با حذف سیستم پلن‌ها مرده بود)
    // jdate-v1 — مبنا ماه شمسی است، نه ماه میلادی.
    $mStart = function_exists('jd_month_start')
            ? jd_month_start()
            : date('Y-m-01 00:00:00');
    $rq = db()->prepare("SELECT COALESCE(SUM(amount),0) FROM payments
                         WHERE status = 'paid' AND created_at >= ?");
    $rq->execute([$mStart]);
    $rev = $rq->fetchColumn();

    json_success([
        'companies'      => $stmt->fetchAll(),
        'revenue_month'  => (int)$rev,
        'month_start'    => $mStart,
        'month_label'    => function_exists('jd_month_name') ? jd_month_name() : '',
    ]);
}

// GET /api/companies/settings — get company settings for app
if ($method === 'GET' && $id === 'settings') {
    $user = auth_user();
    if (!$user['cid']) json_error('شرکت یافت نشد', 404);
    $stmt = db()->prepare("SELECT name, phone, email, address, color, logo, map_api_key, sms_username, sms_line, sms_enabled FROM companies WHERE id = ?");
    $stmt->execute([$user['cid']]);
    $company = $stmt->fetch();
    if (!$company) json_error('شرکت یافت نشد', 404);
    // Don't expose full key — just whether it exists
    $company['has_map'] = !empty($company['map_api_key']);
    $company['map_api_key'] = !empty($company['map_api_key']) ? substr($company['map_api_key'], 0, 8).'...' : null;
    json_success(['settings' => $company]);
}

// GET /api/companies/map-key-public — کلید عمومی نقشه (برای سوپرادمین، بدون نیاز به شرکت)
if ($method === 'GET' && $id === 'map-key-public') {
    require_role('superadmin');
    $s = db()->prepare("SELECT svalue FROM system_settings WHERE skey = 'neshan_web_key'");
    $s->execute();
    $sr = $s->fetch();
    $key = ($sr && !empty($sr['svalue'])) ? $sr['svalue'] : null;
    if (!$key) json_success(['has_map' => false, 'key' => null], 'کلید نقشه تنظیم نشده');
    json_success(['has_map' => true, 'key' => $key]);
}

// GET /api/companies/map-key — get map API key for app (authenticated)
if ($method === 'GET' && $id === 'map-key') {
    $user = auth_user();
    if (!$user['cid']) json_error('شرکت یافت نشد', 404);
    // اول کلید اختصاصی شرکت، اگر نبود کلید مرکزی سیستم
    $stmt = db()->prepare("SELECT map_api_key FROM companies WHERE id = ? AND status = 'active'");
    $stmt->execute([$user['cid']]);
    $row = $stmt->fetch();
    $key = ($row && !empty($row['map_api_key'])) ? $row['map_api_key'] : null;
    if (!$key) {
        $s = db()->prepare("SELECT svalue FROM system_settings WHERE skey = 'neshan_web_key'");
        $s->execute();
        $sr = $s->fetch();
        $key = ($sr && !empty($sr['svalue'])) ? $sr['svalue'] : null;
    }
    if (!$key) {
        json_success(['has_map' => false, 'key' => null], 'کلید نقشه تنظیم نشده');
    }
    json_success(['has_map' => true, 'key' => $key]);
}

// PUT /api/admin/pricing — update product pricing (superadmin only)
if ($method === 'PUT' && $id === 'pricing') {
    $user = require_role('superadmin');
    $body = get_body();
    $free_limit = (int)($body['free_limit'] ?? 10);
    $pack_size  = (int)($body['pack_size']  ?? 10);
    $pack_price = (int)($body['pack_price'] ?? 50000);
    if($free_limit < 1 || $pack_size < 1 || $pack_price < 0)
        json_error('مقادیر نامعتبر هستند');
    db()->prepare("UPDATE product_pricing SET free_limit=?, pack_size=?, pack_price=? WHERE id=1")
        ->execute([$free_limit, $pack_size, $pack_price]);
    // Update all companies that still have default limit
    db()->prepare("UPDATE companies SET product_limit=? WHERE product_limit=?")
        ->execute([$free_limit, 10]);
    json_success(['free_limit'=>$free_limit,'pack_size'=>$pack_size,'pack_price'=>$pack_price],'تنظیمات قیمت‌گذاری ذخیره شد');
}

// GET /api/companies/{id}
if ($method === 'GET' && $id) {
    $user = require_role('superadmin', 'manager');
    $cid  = $user['role'] === 'superadmin' ? $id : $user['cid'];
    $stmt = db()->prepare("
        SELECT c.*, l.expires_at, l.status as license_status,
               l.max_users, l.license_key,
               -- no-plans-cleanup-v1 — جایگزین plan_name حذف‌شده
               (SELECT COUNT(*) FROM company_bundles cb
                WHERE cb.company_id = c.id AND cb.status = 'active') AS bundles_count,
               (SELECT GROUP_CONCAT(b.name ORDER BY b.sort_order SEPARATOR '، ')
                FROM company_bundles cb2
                JOIN bundles b ON b.id = cb2.bundle_id
                WHERE cb2.company_id = c.id AND cb2.status = 'active') AS bundles_list
        FROM companies c
        LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active'
        WHERE c.id = ?
    ");
    $stmt->execute([$cid]);
    $company = $stmt->fetch();
    if (!$company) json_error('شرکت یافت نشد', 404);
    // ═══ mgr-phone-v2 — موبایل ورود مدیرکل ═══
    $mp = db()->prepare("SELECT phone FROM users
                         WHERE company_id = ? AND role = 'manager'
                         ORDER BY id LIMIT 1");
    $mp->execute([$cid]);
    $company['manager_phone'] = $mp->fetchColumn() ?: null;

    $rs = db()->prepare("SELECT DISTINCT role FROM users WHERE company_id = ? AND status = 'active'");
    $rs->execute([$cid]);
    $roles = array_column($rs->fetchAll(), 'role');
    json_success(['company' => $company, 'sub' => subscription_info($cid), 'roles' => $roles]);
}

// POST /api/companies
if ($method === 'POST' && !$id) {
    $user = require_role('superadmin');
    $body = get_body();

    if (empty($body['name'])) json_error('نام الزامی است');
    if (empty($body['slug'])) json_error('آدرس اختصاصی (slug) الزامی است');
    $slug = validate_slug($body['slug']);

    $type = ($body['type'] ?? 'real') === 'legal' ? 'legal' : 'real';

    $login_mobile = $type === 'legal'
        ? ($body['ceo_mobile'] ?? null)
        : ($body['mobile'] ?? $body['phone'] ?? null);
    $login_mobile = $login_mobile ? normalize_phone($login_mobile) : null;
    if (!$login_mobile) json_error('شماره موبایل برای ورود مدیر الزامی است');

    $manager_name = $type === 'legal'
        ? ($body['ceo_name'] ?? ($body['name'] . ' - مدیرعامل'))
        : $body['name'];

    $pdo = db();
    $newLogoPath = null;
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO companies
            (name, slug, type, national_id, company_national_id, economic_code, reg_number,
             ceo_name, ceo_national_id, ceo_mobile, phone, email, address, postal_code, lat, lng, color)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $body['name'],
                $slug,
                $type,
                $type === 'real'  ? ($body['national_id'] ?? null) : null,
                $type === 'legal' ? ($body['company_national_id'] ?? null) : null,
                $type === 'legal' ? ($body['economic_code'] ?? null) : null,
                $type === 'legal' ? ($body['reg_number'] ?? null) : null,
                $type === 'legal' ? ($body['ceo_name'] ?? null) : null,
                $type === 'legal' ? ($body['ceo_national_id'] ?? null) : null,
                $type === 'legal' ? $login_mobile : null,
                $body['phone']       ?? null,
                $body['email']       ?? null,
                $body['address']     ?? null,
                $body['postal_code'] ?? null,
                $body['lat']         ?? null,
                $body['lng']         ?? null,
                $body['color']       ?? '#F5820A',
            ]);
        $company_id = $pdo->lastInsertId();

        if (isset($body['logo']) && $body['logo'] !== '') {
            $newLogoPath = kcrm_company_logo_store($body['logo']);
            $pdo->prepare("UPDATE companies SET logo = ? WHERE id = ?")->execute([$newLogoPath, $company_id]);
        }

        $username = $slug . '_manager';
        $pdo->prepare("INSERT INTO users (company_id, username, password, full_name, phone, role)
                       VALUES (?, ?, ?, ?, ?, 'manager')")
            ->execute([
                $company_id,
                $username,
                password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
                $manager_name,
                $login_mobile,
            ]);

        // Create license if plan provided
        // ═══ no-plans-v1 — لایسنس بدون پلن ═══
        $days = max(1, (int) get_setting('license_period_days', 30));
        $mx   = max(1, (int) get_setting('license_max_users', 50));
        $key  = 'KCR-' . strtoupper(bin2hex(random_bytes(4))) . '-' . strtoupper(bin2hex(random_bytes(4)));
        $pdo->prepare("INSERT INTO licenses
            (company_id, plan_id, license_key, max_users, starts_at, expires_at)
            VALUES (?, NULL, ?, ?, NOW(), ?)")
            ->execute([$company_id, $key, $mx,
                       date('Y-m-d H:i:s', strtotime('+' . $days . ' days'))]);

        $pdo->commit();
        json_success(['id' => $company_id, 'slug' => $slug], 'شرکت با موفقیت ایجاد شد');

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        kcrm_company_logo_remove_new($newLogoPath);
        json_error('خطا در ایجاد شرکت: ' . $e->getMessage(), 500);
    }
}

// PUT /api/companies/{id}
if ($method === 'PUT' && $id) {
    $user = require_role('superadmin', 'manager');
    $body = get_body();
    $cid  = $user['role'] === 'superadmin' ? $id : $user['cid'];
    if ($user['role'] !== 'superadmin' && array_key_exists('logo', $body)) {
        json_error('فقط سوپرادمین مجاز به تغییر لوگوی شرکت است', 403);
    }

    $bankFields = ['bank_name', 'bank_owner', 'bank_account', 'bank_card', 'bank_sheba'];
    if ($user['role'] !== 'manager') {
        foreach ($bankFields as $f) {
            if (array_key_exists($f, $body)) {
                json_error('فقط مدیرکل شرکت مجاز به ثبت اطلاعات بانکی است', 403);
            }
        }
    }

    $updates = [];
    $params  = [];
    $fields  = ['name', 'phone', 'email', 'address', 'postal_code', 'color', 'map_api_key',
                'type', 'national_id', 'company_national_id', 'economic_code', 'reg_number',
                'ceo_name', 'ceo_national_id', 'ceo_mobile', 'lat', 'lng',
                'sms_username', 'sms_password', 'sms_line', 'sms_enabled'];

    foreach ($fields as $f) {
        if (isset($body[$f])) {
            $updates[] = "$f = ?";
            $params[]  = $body[$f];
        }
    }

    // Bank details are writable by the tenant manager only.
    if ($user['role'] === 'manager') {
        foreach (['bank_name', 'bank_owner', 'bank_account', 'bank_card', 'bank_sheba'] as $f) {
            if (array_key_exists($f, $body)) {
                if ($body[$f] !== null && !is_scalar($body[$f])) {
                    json_error('مقدار اطلاعات بانکی معتبر نیست');
                }
                $updates[] = "$f = ?";
                $params[]  = $body[$f];
            }
        }
    }

    if ($user['role'] === 'superadmin' && isset($body['slug'])) {
        $updates[] = 'slug = ?';
        $params[]  = validate_slug($body['slug'], intval($cid));
    }
    if ($user['role'] === 'superadmin' && isset($body['status'])) {
        $updates[] = 'status = ?';
        $params[]  = $body['status'];
    }

    // ═══ mgr-phone-v2 — موبایل ورود مدیرکل ═══
    $mgrMobile = null;
    if (isset($body['mobile']) && trim((string)$body['mobile']) !== '') {
        $mgrMobile = normalize_phone($body['mobile']);
        if (!preg_match('/^09\d{9}$/', (string)$mgrMobile)) {
            json_error('شماره موبایل مدیرکل معتبر نیست');
        }
        $dup = db()->prepare("SELECT full_name FROM users
                              WHERE phone = ? AND role <> 'superadmin'
                                AND NOT (company_id = ? AND role = 'manager')
                              LIMIT 1");
        $dup->execute([$mgrMobile, $cid]);
        if ($d = $dup->fetch()) {
            json_error('این شماره قبلاً برای «' . $d['full_name'] . '» ثبت شده است');
        }
    }

    $newLogoPath = null;
    if ($user['role'] === 'superadmin' && array_key_exists('logo', $body)) {
        if ($body['logo'] === null || $body['logo'] === '') {
            $updates[] = 'logo = ?';
            $params[] = null;
        } else {
            $newLogoPath = kcrm_company_logo_store($body['logo']);
            $updates[] = 'logo = ?';
            $params[] = $newLogoPath;
        }
    }

    if (empty($updates) && $mgrMobile === null) {
        json_error('داده‌ای برای بروزرسانی وجود ندارد');
    }

    if (!empty($updates)) {
        $params[] = $cid;
        try {
            db()->prepare("UPDATE companies SET " . implode(', ', $updates) . " WHERE id = ?")
                ->execute($params);
        } catch (Throwable $e) {
            kcrm_company_logo_remove_new($newLogoPath);
            throw $e;
        }
    }

    // ── به‌روزرسانی کاربر مدیرکل ──
    if ($mgrMobile !== null) {
        $mq = db()->prepare("SELECT id, phone FROM users
                             WHERE company_id = ? AND role = 'manager'
                             ORDER BY id LIMIT 1");
        $mq->execute([$cid]);
        $mgr = $mq->fetch();

        if ($mgr && $mgr['phone'] !== $mgrMobile) {
            $un = 'u' . $mgrMobile;
            $uc = db()->prepare("SELECT 1 FROM users WHERE username = ? AND id <> ? LIMIT 1");
            $uc->execute([$un, (int)$mgr['id']]);
            if ($uc->fetchColumn()) $un .= '_' . substr(bin2hex(random_bytes(2)), 0, 4);

            db()->prepare("UPDATE users SET phone = ?, username = ? WHERE id = ?")
                ->execute([$mgrMobile, $un, (int)$mgr['id']]);

            error_log('MGR_PHONE company=' . $cid . ' old=' . $mgr['phone'] . ' new=' . $mgrMobile);

            try {
                db()->prepare("INSERT INTO security_log
                    (company_id, user_id, event, detail, ip, uri)
                    VALUES (?,?,?,?,?,?)")
                    ->execute([$cid, $user['uid'] ?? null, 'mgr_phone_change',
                               'از ' . $mgr['phone'] . ' به ' . $mgrMobile,
                               $_SERVER['REMOTE_ADDR'] ?? null,
                               mb_substr($_SERVER['REQUEST_URI'] ?? '', 0, 255)]);
            } catch (Exception $e) {}
        }
    }

    json_success([], 'شرکت بروزرسانی شد');
}

// GET /api/companies/{id}/renew-quote - renew-core-v1
// پیش‌نمایش تمدید: بسته‌های فعال، مبلغ، و تاریخ جدید
if ($method === 'GET' && $id && isset($parts[2]) && $parts[2] === 'renew-quote') {
    $user   = require_role('superadmin');
    $months = max(1, min(24, (int)($_GET['months'] ?? 1)));
    $q = renew_quote((int)$id, $months);
    if (empty($q['ok'])) json_error($q['error'] ?? 'محاسبه ناموفق بود', 400);
    json_success($q);
}

// POST /api/companies/{id}/renew - renew license
// ═══ renew-core-v1 ═══
// تمدید اداری توسط سوپرادمین، بدون درگاه پرداخت.
// هر سه جدول licenses و company_bundles و company_features
// با یک تاریخ هماهنگ جلو می‌روند.
if ($method === 'POST' && $id && isset($parts[2]) && $parts[2] === 'renew') {
    $user   = require_role('superadmin');
    $body   = get_body();
    $months = max(1, min(24, (int)($body['months'] ?? 1)));

    $r = renew_apply((int)$id, $months, null, (int)($user['uid'] ?? 0), 'admin');
    if (empty($r['ok'])) json_error($r['error'] ?? 'تمدید ناموفق بود', 400);

    json_success([
        'license_key' => $r['license_key'],
        'expires_at'  => $r['expires_at'],
        'months'      => $r['months'],
    ], 'اشتراک ' . $months . ' ماه تمدید شد');
}

// GET /api/companies/{id}/delete-preview — purge-company-v3
// چه چیزی حذف خواهد شد. فقط می‌شمارد، چیزی نمی‌نویسد.
if ($method === 'GET' && $id && isset($parts[2]) && $parts[2] === 'delete-preview') {
    require_role('superadmin');
    if (!function_exists('purge_company_preview')) json_error('هستهٔ حذف در دسترس نیست', 500);
    $p = purge_company_preview((int)$id);
    if (empty($p['ok'])) json_error($p['error'] ?? 'شرکت یافت نشد', 404);
    json_success($p);
}

// ═══ purge-company-v3 — حذف واقعی شرکت با تأیید کد پیامکی ═══
// پیش از این، رابط کاربری مسیر request-delete را صدا می‌زد که اصلاً
// وجود نداشت، و DELETE هم فقط شرکت را «معلق» می‌کرد نه حذف.

// POST /api/companies/{id}/request-delete
// کد ۶ رقمی به موبایل خودِ سوپرادمین فرستاده می‌شود
if ($method === 'POST' && $id && isset($parts[2]) && $parts[2] === 'request-delete') {
    $user = require_role('superadmin');
    $cid  = (int)$id;

    $c = db()->prepare("SELECT id, name FROM companies WHERE id = ? LIMIT 1");
    $c->execute([$cid]);
    $comp = $c->fetch();
    if (!$comp) json_error('شرکت یافت نشد', 404);

    // موبایل سوپرادمینِ درخواست‌دهنده
    $u = db()->prepare("SELECT phone, full_name FROM users WHERE id = ? LIMIT 1");
    $u->execute([(int)($user['uid'] ?? 0)]);
    $me = $u->fetch();
    $phone = normalize_phone($me['phone'] ?? '');
    if (!$phone) json_error('برای حساب شما موبایلی ثبت نشده است. ابتدا در پروفایل مدیر ثبتش کنید.', 400);

    // محدودیت ارسال پیاپی
    $rl = db()->prepare("SELECT created_at FROM otp_codes
                         WHERE phone = ? AND scope = 'purge'
                           AND created_at > (NOW() - INTERVAL 60 SECOND)
                         ORDER BY id DESC LIMIT 1");
    $rl->execute([$phone]);
    if ($rl->fetch()) json_error('کد قبلی هنوز معتبر است. کمی صبر کنید.', 429);

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);

    // کد قبلی این حساب برای همین کار باطل می‌شود
    db()->prepare("DELETE FROM otp_codes WHERE phone = ? AND scope = 'purge'")->execute([$phone]);
    db()->prepare("INSERT INTO otp_codes (phone, code, scope, expires_at)
                   VALUES (?, ?, 'purge', DATE_ADD(NOW(), INTERVAL 5 MINUTE))")
        ->execute([$phone, $code]);

    $res  = send_otp_sms($phone, $code, null);
    $mask = substr($phone, 0, 4) . '***' . substr($phone, -3);

    $out = ['phone_masked' => $mask, 'company' => $comp['name']];
    // در حالت شمارهٔ تست، کد در پاسخ می‌آید (همان رفتار ورود)
    if (!empty($res['test'])) $out['dev_code'] = $code;
    if (empty($res['ok']) && empty($res['test'])) {
        error_log('PURGE_CODE[sms_fail] cid=' . $cid . ' ' . ($res['error'] ?? ''));
        json_error('ارسال پیامک ناموفق بود. سرویس پیامک را بررسی کنید.', 500);
    }

    json_success($out, 'کد تأیید به ' . $mask . ' فرستاده شد');
}


// DELETE /api/companies/{id}
// حذف کامل شرکت پس از تأیید کد. هستهٔ حذف در api/purge_company.php است.
if ($method === 'DELETE' && $id) {
    $user = require_role('superadmin');
    $cid  = (int)$id;
    $body = get_body();
    $code = preg_replace('/\D/', '', (string)($body['code'] ?? ''));

    $c = db()->prepare("SELECT id, name FROM companies WHERE id = ? LIMIT 1");
    $c->execute([$cid]);
    $comp = $c->fetch();
    if (!$comp) json_error('شرکت یافت نشد', 404);

    if ((int)($user['cid'] ?? 0) === $cid)
        json_error('نمی‌توانید شرکتی را که خودتان در آن هستید حذف کنید', 400);

    // ── تأیید کد ──
    $u = db()->prepare("SELECT phone FROM users WHERE id = ? LIMIT 1");
    $u->execute([(int)($user['uid'] ?? 0)]);
    $phone = normalize_phone($u->fetchColumn() ?: '');
    if (!$phone) json_error('موبایل حساب شما ثبت نشده است', 400);

    $q = db()->prepare("SELECT * FROM otp_codes WHERE phone = ? AND scope = 'purge'
                        ORDER BY id DESC LIMIT 1");
    $q->execute([$phone]);
    $otp = $q->fetch();
    if (!$otp) json_error('ابتدا کد تأیید را درخواست کنید', 400);
    if (strtotime($otp['expires_at']) < time()) {
        db()->prepare("DELETE FROM otp_codes WHERE id = ?")->execute([$otp['id']]);
        json_error('کد منقضی شده است. دوباره درخواست کنید.', 400);
    }
    if ((int)$otp['attempts'] >= 5) {
        db()->prepare("DELETE FROM otp_codes WHERE id = ?")->execute([$otp['id']]);
        json_error('تعداد تلاش بیش از حد. کد باطل شد.', 429);
    }
    if (!hash_equals((string)$otp['code'], $code)) {
        db()->prepare("UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?")->execute([$otp['id']]);
        json_error('کد نادرست است', 400);
    }

    // کد مصرف شد — پیش از حذف، تا دوباره استفاده نشود
    db()->prepare("DELETE FROM otp_codes WHERE phone = ? AND scope = 'purge'")->execute([$phone]);

    if (!function_exists('purge_company_run'))
        json_error('هستهٔ حذف در دسترس نیست', 500);

    $r = purge_company_run($cid, (int)($user['uid'] ?? 0));
    if (empty($r['ok'])) json_error($r['error'] ?? 'حذف ناموفق بود', 500);

    json_success([
        'company_id'   => $cid,
        'company_name' => $comp['name'],
        'deleted'      => $r['deleted'],
        'total'        => $r['total'],
        'backup'       => $r['backup'],
    ], 'شرکت «' . $comp['name'] . '» و تمام داده‌هایش حذف شد');
}

json_error('مسیر یافت نشد', 404);
