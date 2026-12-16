<?php

// ═══ visitor-track-v1 — اعتبارسنجی ساعت ═══
if (!function_exists('kv_time')) {
    function kv_time($v): ?string {
        $v = trim((string)$v);
        if ($v === '') return null;
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $v)) return null;
        return strlen($v) === 5 ? $v . ':00' : $v;
    }
}
// ═══ visitor-track-v1 — اعتبارسنجی ساعت ═══
if (!function_exists('kv_time')) {
    function kv_time($v): ?string {
        $v = trim((string)$v);
        if ($v === '') return null;
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $v)) return null;
        return strlen($v) === 5 ? $v . ':00' : $v;
    }
}
// GET /api/users - list users

/** ذخیره تصویر base64 کاربر؛ کارت ملی در مسیر محافظت‌شده */
function kv_save_user_image(?string $data, string $kind, int $uid): ?string {
    if (!$data || strpos($data, 'base64,') === false) return null;
    [$meta, $b64] = explode('base64,', $data, 2);
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) > 4 * 1024 * 1024) return null;
    $ext = (stripos($meta, 'png') !== false) ? 'png' : 'jpg';

    // کارت ملی سند هویتی است — بیرون از ریشه وب
    $isPrivate = ($kind === 'idcard');
    $dir = $isPrivate
        ? __DIR__ . '/../../private/idcards'
        : __DIR__ . '/../../public/uploads/staff';
    if (!is_dir($dir)) @mkdir($dir, 0770, true);

    $name = $kind . '_' . $uid . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (@file_put_contents($dir . '/' . $name, $bin) === false) return null;

    return $isPrivate ? ('private/idcards/' . $name) : ('/uploads/staff/' . $name);
}

if ($method === 'GET' && !$id) {
    $user = require_role('superadmin', 'manager', 'supervisor', 'marketing', 'dispatcher');
    
    if ($user['role'] === 'superadmin') {
        // فقط مدیرعامل‌های شرکت‌ها (مستأجرها) — نه کارمندان داخلی شرکت‌ها
        $stmt = db()->prepare("SELECT u.id, u.username, u.full_name, u.father_name, u.gender, u.national_id, u.birth_date, u.landline, u.insurance_no, u.postal_code, u.address, u.hire_date, u.photo, u.phone, u.email, u.role, u.commission_factor, u.status, u.last_login, c.name as company_name FROM users u INNER JOIN companies c ON c.id = u.company_id WHERE u.role = 'manager' ORDER BY u.created_at DESC");
        $stmt->execute();
    } elseif ($user['role'] === 'marketing') {
        // سرپرست فروش: کاربران دامنهٔ خودش + کسانی که خودش ساخته + خودش
        $bf = branch_filter($user, 'ur');
        $cols = "SELECT DISTINCT u.id, u.username, u.full_name, u.father_name, u.gender, u.national_id, u.birth_date, u.landline, u.insurance_no, u.postal_code, u.address, u.hire_date, u.photo, u.phone, u.email, u.role, u.commission_factor, u.status, u.last_login
                 FROM users u LEFT JOIN user_regions ur ON ur.user_id = u.id
                 WHERE u.company_id = ? AND u.role <> 'manager'";
        if ($bf['sql'] === '') {
            // بدون محدودیت دامنه (کل کشور یا تخصیص‌نیافته): همهٔ کارکنان شرکت
            $stmt = db()->prepare($cols . " ORDER BY u.created_at DESC");
            $stmt->execute([$user['cid']]);
        } else {
            $stmt = db()->prepare($cols . " AND (u.id = ? OR ur.assigned_by = ? OR (1=1" . $bf['sql'] . ")) ORDER BY u.created_at DESC");
            $stmt->execute(array_merge([$user['cid'], $user['uid'], $user['uid']], $bf['params']));
        }
    } elseif ($user['role'] === 'dispatcher') {
        // ═══ driver-manage-v1 ═══
        // سرپرست پخش فقط رانندگان را می‌بیند، نه بقیهٔ کارکنان.
        // اگر دامنهٔ منطقه‌ای دارد، فقط رانندگان همان منطقه.
        $bf = branch_filter($user, 'ur');
        $cols = "SELECT DISTINCT u.id, u.username, u.full_name, u.father_name, u.gender,
                        u.national_id, u.birth_date, u.landline, u.insurance_no, u.postal_code,
                        u.address, u.hire_date, u.photo, u.phone, u.email, u.role,
                        u.commission_factor, u.status, u.last_login,
                        u.vehicle_type, u.plate_no, u.license_no
                 FROM users u LEFT JOIN user_regions ur ON ur.user_id = u.id
                 WHERE u.company_id = ? AND u.role = 'driver'";
        if ($bf['sql'] === '') {
            $stmt = db()->prepare($cols . " ORDER BY u.created_at DESC");
            $stmt->execute([$user['cid']]);
        } else {
            $stmt = db()->prepare($cols . " AND (ur.assigned_by = ? OR (1=1" . $bf['sql'] . ")) ORDER BY u.created_at DESC");
            $stmt->execute(array_merge([$user['cid'], $user['uid']], $bf['params']));
        }
    } else {
        $stmt = db()->prepare("SELECT id, username, full_name, father_name, gender, national_id, birth_date, landline, insurance_no, postal_code, address, hire_date, photo, phone, email, role, commission_factor, status, last_login, vehicle_type, plate_no, license_no FROM users WHERE company_id = ? ORDER BY created_at DESC");
        $stmt->execute([$user['cid']]);
    }
    json_success(['users' => $stmt->fetchAll()]);
}

// GET /api/users/{id}
// GET /api/users/{id}/scope — استان‌ها و انبارهای کاربر + هشدار انحصار نرم
if ($method === 'GET' && $id && ($parts[2] ?? '') === 'scope') {
    $user = require_role('superadmin', 'manager', 'marketing', 'supervisor', 'dispatcher');
    // ═══ driver-manage-v1 ═══
    // سرپرست پخش فقط رانندهٔ شرکت خودش را لمس می‌کند.
    // بدون این، با فرستادن id دلخواه می‌شد هر کارمندی را ویرایش/حذف کرد.
    // ═══ tenant-gap-v1 ═══
    // محافظ زیر پیش‌تر فقط برای dispatcher اجرا می‌شد. برای manager،
    // marketing و supervisor هیچ بررسی شرکتی نبود، پس مدیرکل یک
    // شرکت می‌توانست کاربر شرکت دیگر را ویرایش یا حذف کند.
    // سوپرادمین استثناست: به همهٔ شرکت‌ها دسترسی دارد.
    if ($user['role'] !== 'superadmin') {
        $__t = db()->prepare("SELECT role, company_id FROM users WHERE id = ? LIMIT 1");
        $__t->execute([$id]);
        $__row = $__t->fetch();
        if (!$__row) json_error('کاربر یافت نشد', 404);
        // «یافت نشد» و نه «دسترسی غیرمجاز»، تا وجود کاربر در شرکت
        // دیگر لو نرود
        if ((int)$__row['company_id'] !== (int)($user['cid'] ?? 0))
            json_error('کاربر یافت نشد', 404);
        // سرپرست پخش فقط رانندگان را لمس می‌کند
        if ($user['role'] === 'dispatcher' && $__row['role'] !== 'driver')
            json_error('شما فقط به رانندگان دسترسی دارید', 403);
    }

    $p = db()->prepare("SELECT province, county, district FROM user_regions WHERE user_id=?");
    $p->execute([$id]);
    $w = db()->prepare("SELECT warehouse_id FROM user_warehouses WHERE user_id=?");
    $w->execute([$id]);
    $n = db()->prepare("SELECT all_provinces FROM users WHERE id=? LIMIT 1");
    $n->execute([$id]);
    json_success([
        'provinces'     => $p->fetchAll(),
        'warehouses'    => array_map('intval', array_column($w->fetchAll(), 'warehouse_id')),
        'all_provinces' => (int)$n->fetchColumn(),
    ]);
}

// GET /api/users/province-owners — کدام استان قبلاً سرپرست دارد (انحصار نرم)
if ($method === 'GET' && $id === 'province-owners') {
    $user = require_role('superadmin', 'manager');
    $q = db()->prepare("SELECT ur.province, u.id AS user_id, u.full_name
                        FROM user_regions ur JOIN users u ON u.id = ur.user_id
                        WHERE ur.company_id = ? AND u.role = 'marketing' AND u.status = 'active'");
    $q->execute([$user['cid']]);
    json_success(['owners' => $q->fetchAll()]);
}

if ($method === 'GET' && $id) {
    $user = require_role('superadmin', 'manager', 'supervisor', 'marketing', 'dispatcher');
    $stmt = db()->prepare("SELECT id, username, full_name, father_name, gender, national_id, birth_date, landline, insurance_no, postal_code, address, hire_date, photo, phone, email, role, commission_factor, status, last_login, company_id FROM users WHERE id = ?");
    $stmt->execute([$id]);
    $u = $stmt->fetch();
    if (!$u) json_error('کاربر یافت نشد', 404);
    if ($user['role'] === 'marketing') {
        $chk = db()->prepare("SELECT 1 FROM user_regions WHERE user_id = ? AND assigned_by = ? LIMIT 1");
        $chk->execute([$id, $user['uid']]);
        if (!$chk->fetch() && $id != $user['uid']) json_error('این کاربر در محدوده‌ی شما نیست', 403);
    }
    json_success(['user' => $u]);
}

// POST /api/users - create user
if ($method === 'POST' && !$id) {
    // ═══ user-otp-fields-v1 — ورود با پیامک، بدون نام کاربری و رمز ═══
    $user = require_role('superadmin', 'manager', 'marketing', 'supervisor', 'dispatcher');
    $body = get_body();

    require_once __DIR__ . '/../signup_validate.php';   // kv_* helpers

    // ── الزامی ──
    $full = trim((string)($body['full_name'] ?? ''));
    if (mb_strlen($full) < 2) json_error('نام و نام خانوادگی الزامی است');

    $role = trim((string)($body['role'] ?? ''));
    if ($role === '') json_error('نقش کاربر الزامی است');
    // ═══ supervise-v1 — فقط نقش‌های مجاز ═══
    if (!can_create_role($user['role'], $role)) {
        $__ok = array_map('role_label', creatable_roles($user['role']));
        json_error($__ok
            ? 'شما فقط می‌توانید این نقش‌ها را تعریف کنید: ' . implode('، ', $__ok)
            : 'شما مجاز به تعریف کاربر نیستید', 403);
    }

    $phone = kv_norm_mobile($body['phone'] ?? '');
    if (!kv_mobile($phone)) json_error('شماره موبایل معتبر نیست');

    // ── شماره باید یکتا باشد؛ کلید ورود است ──
    $dup = db()->prepare("SELECT id, full_name FROM users
                          WHERE phone = ? AND role <> 'superadmin' LIMIT 1");
    $dup->execute([$phone]);
    if ($d = $dup->fetch()) {
        json_error('این شماره قبلاً برای «' . $d['full_name'] . '» ثبت شده است. ' .
                   'شماره موبایل کلید ورود است و نمی‌تواند تکراری باشد.');
    }

    // ── اختیاری ولی اعتبارسنجی‌شده ──
    $nid = kv_digits($body['national_id'] ?? '');
    if ($nid !== '' && !kv_national_id($nid)) json_error('کد ملی معتبر نیست');

    $email = trim((string)($body['email'] ?? ''));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('ایمیل معتبر نیست');
    }

    $pc = kv_digits($body['postal_code'] ?? '');
    if ($pc !== '' && strlen($pc) !== 10) json_error('کد پستی باید ۱۰ رقم باشد');

    $gender = in_array(($body['gender'] ?? ''), ['male','female'], true) ? $body['gender'] : null;
    $birth  = trim((string)($body['birth_date'] ?? '')) ?: null;
    $hire   = trim((string)($body['hire_date']  ?? '')) ?: null;

    // ── شرکت ──
    $company_id = $user['role'] === 'superadmin'
        ? ($body['company_id'] ?? null)
        : $user['cid'];

    // ── سقف کاربر ──
    if ($company_id) {
        $stmt = db()->prepare("SELECT l.max_users, COUNT(u.id) as current_users
                               FROM licenses l
                               LEFT JOIN users u ON u.company_id = l.company_id AND u.status = 'active'
                               WHERE l.company_id = ? AND l.status = 'active'
                               GROUP BY l.id LIMIT 1");
        $stmt->execute([$company_id]);
        $limit = $stmt->fetch();
        if ($limit && $limit['current_users'] >= $limit['max_users']) {
            json_error('به حداکثر تعداد کاربر مجاز رسیده‌اید.');
        }
    }

    // ── نام کاربری خودکار از شماره؛ کاربر هرگز نمی‌بیندش ──
    $username = 'u' . $phone;
    $chk = db()->prepare("SELECT 1 FROM users WHERE username = ? LIMIT 1");
    $chk->execute([$username]);
    if ($chk->fetchColumn()) $username .= '_' . substr(bin2hex(random_bytes(2)), 0, 4);

    db()->prepare("INSERT INTO users
        (company_id, username, password, full_name, father_name, gender,
         national_id, birth_date, phone, landline, insurance_no, email, address, postal_code,
         hire_date, role, commission_factor, all_provinces,
         work_start, work_end, visit_target,
         vehicle_type, plate_no, license_no, status)
        VALUES (?,?,?,?,?,?, ?,?,?,?,?,?,?,?, ?,?,?,?, ?,?,?, ?,?,?, 'active')")
        ->execute([
            $company_id,
            $username,
            password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT),  // ورود با پیامک
            mb_substr($full, 0, 100),
            mb_substr(trim((string)($body['father_name'] ?? '')), 0, 100) ?: null,
            $gender,
            $nid ?: null,
            $birth,
            $phone,
            kv_digits($body['landline'] ?? '') ?: null,
            kv_digits($body['insurance_no'] ?? '') ?: null,
            $email ?: null,
            mb_substr(trim((string)($body['address'] ?? '')), 0, 500) ?: null,
            $pc ?: null,
            $hire,
            $role,
            (float)($body['commission_factor'] ?? 1.00),
            (int)($body['all_provinces'] ?? 0),
            kv_time($body['work_start'] ?? null),
            kv_time($body['work_end'] ?? null),
            isset($body['visit_target']) && $body['visit_target'] !== ''
                ? max(0, (int)$body['visit_target']) : null,
            // ═══ driver-manage-v1 — فیلدهای خودرو، فقط برای راننده ═══
            ($role === 'driver' && in_array(($body['vehicle_type'] ?? ''),
                ['motorcycle','pickup','nissan','truck'], true))
                ? $body['vehicle_type'] : null,
            $role === 'driver'
                ? (mb_substr(trim((string)($body['plate_no'] ?? '')), 0, 20) ?: null) : null,
            $role === 'driver'
                ? (mb_substr(trim((string)($body['license_no'] ?? '')), 0, 30) ?: null) : null,
        ]);

    $new_id = (int)db()->lastInsertId();
    save_user_scope($new_id, $company_id, $body, $user['uid'] ?? null);

    json_success(['id' => $new_id], 'کاربر با موفقیت ایجاد شد');
}

// ذخیرهٔ استان‌ها و انبارهای تخصیص‌یافته به کاربر
function save_user_scope($uid, $company_id, $body, $assigned_by) {
    if (isset($body['provinces']) && is_array($body['provinces'])) {
        // مالکیت قبلی حفظ شود تا کاربر از لیست سرپرستِ سازنده حذف نشود
        $prev = db()->prepare("SELECT assigned_by FROM user_regions WHERE user_id = ? AND assigned_by IS NOT NULL LIMIT 1");
        $prev->execute([$uid]);
        $prevOwner = $prev->fetchColumn();
        if ($prevOwner) $assigned_by = (int)$prevOwner;

        db()->prepare("DELETE FROM user_regions WHERE user_id = ?")->execute([$uid]);
        $ins = db()->prepare("INSERT INTO user_regions (user_id, company_id, province, county, district, assigned_by) VALUES (?,?,?,?,?,?)");
        $firstProv = '';
        foreach ($body['provinces'] as $p) {
            // هر آیتم می‌تواند رشته (استان) یا آبجکت {province, county, district} باشد
            if (is_array($p)) {
                $prov = trim((string)($p['province'] ?? ''));
                $cty  = trim((string)($p['county'] ?? ''));
                $dis  = trim((string)($p['district'] ?? ''));
            } else {
                $prov = trim((string)$p); $cty = ''; $dis = '';
            }
            if ($prov === '') continue;
            if ($firstProv === '') $firstProv = $prov;
            $ins->execute([$uid, $company_id, $prov, $cty !== '' ? $cty : null, $dis !== '' ? $dis : null, $assigned_by]);
        }
        db()->prepare("UPDATE users SET province = ? WHERE id = ?")->execute([$firstProv !== '' ? $firstProv : null, $uid]);
    }
    if (isset($body['warehouses']) && is_array($body['warehouses'])) {
        db()->prepare("DELETE FROM user_warehouses WHERE user_id = ?")->execute([$uid]);
        $ins = db()->prepare("INSERT IGNORE INTO user_warehouses (user_id, company_id, warehouse_id, assigned_by) VALUES (?,?,?,?)");
        foreach ($body['warehouses'] as $w) {
            $w = (int)$w;
            if ($w) $ins->execute([$uid, $company_id, $w, $assigned_by]);
        }
        $firstW = (int)($body['warehouses'][0] ?? 0);
        db()->prepare("UPDATE users SET warehouse_id = ? WHERE id = ?")->execute([$firstW ?: null, $uid]);
    }
}

// PUT /api/users/{id}
if ($method === 'PUT' && $id) {
    $user = require_role('superadmin', 'manager', 'marketing', 'supervisor', 'dispatcher');
    // ═══ driver-manage-v1 ═══
    // سرپرست پخش فقط رانندهٔ شرکت خودش را لمس می‌کند.
    // بدون این، با فرستادن id دلخواه می‌شد هر کارمندی را ویرایش/حذف کرد.
    // ═══ tenant-gap-v1 ═══
    // محافظ زیر پیش‌تر فقط برای dispatcher اجرا می‌شد. برای manager،
    // marketing و supervisor هیچ بررسی شرکتی نبود، پس مدیرکل یک
    // شرکت می‌توانست کاربر شرکت دیگر را ویرایش یا حذف کند.
    // سوپرادمین استثناست: به همهٔ شرکت‌ها دسترسی دارد.
    if ($user['role'] !== 'superadmin') {
        $__t = db()->prepare("SELECT role, company_id FROM users WHERE id = ? LIMIT 1");
        $__t->execute([$id]);
        $__row = $__t->fetch();
        if (!$__row) json_error('کاربر یافت نشد', 404);
        // «یافت نشد» و نه «دسترسی غیرمجاز»، تا وجود کاربر در شرکت
        // دیگر لو نرود
        if ((int)$__row['company_id'] !== (int)($user['cid'] ?? 0))
            json_error('کاربر یافت نشد', 404);
        // سرپرست پخش فقط رانندگان را لمس می‌کند
        if ($user['role'] === 'dispatcher' && $__row['role'] !== 'driver')
            json_error('شما فقط به رانندگان دسترسی دارید', 403);
    }

    // ═══ supervise-edit — تغییر نقش هم محدود است ═══
    $__nr = trim((string)(get_body()['role'] ?? ''));
    if ($__nr !== '' && !can_create_role($user['role'], $__nr)) {
        json_error('شما مجاز به تعیین این نقش نیستید', 403);
    }
    $body = get_body();
    $updates = [];
    $params  = [];

    // ═══ unified-put — همان فیلدهای فرم افزودن ═══
    require_once __DIR__ . '/../signup_validate.php';

    if (!empty($body['phone'])) {
        $ph = kv_norm_mobile($body['phone']);
        if (!kv_mobile($ph)) json_error('شماره موبایل معتبر نیست');
        $d = db()->prepare("SELECT full_name FROM users
                            WHERE phone = ? AND id <> ? AND role <> 'superadmin' LIMIT 1");
        $d->execute([$ph, $id]);
        if ($r = $d->fetch()) {
            json_error('این شماره برای «' . $r['full_name'] . '» ثبت شده است.');
        }
        $updates[] = 'phone = ?'; $params[] = $ph;
    }

    if (!empty($body['national_id'])) {
        $nid = kv_digits($body['national_id']);
        if (!kv_national_id($nid)) json_error('کد ملی معتبر نیست');
        $updates[] = 'national_id = ?'; $params[] = $nid;
    }

    if (!empty($body['email'])) {
        if (!filter_var($body['email'], FILTER_VALIDATE_EMAIL)) json_error('ایمیل معتبر نیست');
        $updates[] = 'email = ?'; $params[] = $body['email'];
    }

    $simple = [
        'full_name'    => 'full_name',
        'father_name'  => 'father_name',
        'role'         => 'role',
        'status'       => 'status',
        'gender'       => 'gender',
        'birth_date'   => 'birth_date',
        'hire_date'    => 'hire_date',
        'address'      => 'address',
    ];
    foreach ($simple as $k => $col) {
        if (isset($body[$k]) && $body[$k] !== '') {
            $updates[] = "$col = ?"; $params[] = $body[$k];
        }
    }

    // ═══ driver-manage-v1 — فیلدهای خودرو در ویرایش ═══
    if (isset($body['vehicle_type'])) {
        $vt = (string)$body['vehicle_type'];
        $updates[] = 'vehicle_type = ?';
        $params[]  = in_array($vt, ['motorcycle','pickup','nissan','truck'], true) ? $vt : null;
    }
    foreach (['plate_no' => 20, 'license_no' => 30] as $k => $len) {
        if (isset($body[$k])) {
            $updates[] = "$k = ?";
            $params[]  = mb_substr(trim((string)$body[$k]), 0, $len) ?: null;
        }
    }

    foreach (['landline', 'insurance_no', 'postal_code'] as $k) {
        if (isset($body[$k])) {
            $v = kv_digits($body[$k]);
            $updates[] = "$k = ?"; $params[] = $v ?: null;
        }
    }

    if (isset($body['commission_factor'])) {
        $updates[] = 'commission_factor = ?'; $params[] = (float)$body['commission_factor'];
    }
    // سرپرست فروش می‌تواند all_provinces ویزیتور خودش را تغییر دهد
    if (isset($body['all_provinces'])) {
        $updates[] = 'all_provinces = ?'; $params[] = !empty($body['all_provinces']) ? 1 : 0;
    }

    // تصاویر جدید (اختیاری)
    if (function_exists('kv_save_user_image')) {
        $ph2 = kv_save_user_image($body['photo'] ?? null, 'photo', (int)$id);
        $ic2 = kv_save_user_image($body['id_card_photo'] ?? null, 'idcard', (int)$id);
        if ($ph2) { $updates[] = 'photo = ?';         $params[] = $ph2; }
        if ($ic2) { $updates[] = 'id_card_photo = ?'; $params[] = $ic2; }
    }

    $hasScope = isset($body['provinces']) || isset($body['warehouses']);
    if (empty($updates) && !$hasScope) json_error('هیچ داده‌ای برای بروزرسانی وجود ندارد');

    if ($updates) {
        $params[] = $id;
        db()->prepare("UPDATE users SET " . implode(', ', $updates) . " WHERE id = ?")->execute($params);
    }
    if ($hasScope) {
        $cidQ = db()->prepare("SELECT company_id FROM users WHERE id = ? LIMIT 1");
        $cidQ->execute([$id]);
        save_user_scope((int)$id, (int)$cidQ->fetchColumn(), $body, $user['uid'] ?? null);
    }
    json_success([], 'کاربر با موفقیت بروزرسانی شد');
}


// DELETE /api/users/{id}
if ($method === 'DELETE' && $id) {
    $user = require_role('superadmin', 'manager', 'marketing', 'supervisor', 'dispatcher');
    // ═══ driver-manage-v1 ═══
    // سرپرست پخش فقط رانندهٔ شرکت خودش را لمس می‌کند.
    // بدون این، با فرستادن id دلخواه می‌شد هر کارمندی را ویرایش/حذف کرد.
    // ═══ tenant-gap-v1 ═══
    // محافظ زیر پیش‌تر فقط برای dispatcher اجرا می‌شد. برای manager،
    // marketing و supervisor هیچ بررسی شرکتی نبود، پس مدیرکل یک
    // شرکت می‌توانست کاربر شرکت دیگر را ویرایش یا حذف کند.
    // سوپرادمین استثناست: به همهٔ شرکت‌ها دسترسی دارد.
    if ($user['role'] !== 'superadmin') {
        $__t = db()->prepare("SELECT role, company_id FROM users WHERE id = ? LIMIT 1");
        $__t->execute([$id]);
        $__row = $__t->fetch();
        if (!$__row) json_error('کاربر یافت نشد', 404);
        // «یافت نشد» و نه «دسترسی غیرمجاز»، تا وجود کاربر در شرکت
        // دیگر لو نرود
        if ((int)$__row['company_id'] !== (int)($user['cid'] ?? 0))
            json_error('کاربر یافت نشد', 404);
        // سرپرست پخش فقط رانندگان را لمس می‌کند
        if ($user['role'] === 'dispatcher' && $__row['role'] !== 'driver')
            json_error('شما فقط به رانندگان دسترسی دارید', 403);
    }


    // حذف کاربری که سابقهٔ کاری دارد، رکوردهای مرتبط را یتیم می‌کند
    $refs = [
        'visits'              => 'بازدید',
        'orders'              => 'سفارش',
        'commission_payments' => 'پرداخت پورسانت',
        'delivery_routes'     => 'مسیر توزیع',
    ];
    $found = [];
    foreach ($refs as $tbl => $label) {
        try {
            $q = db()->prepare("SELECT COUNT(*) FROM `$tbl` WHERE user_id = ?");
            $q->execute([$id]);
            $n = (int)$q->fetchColumn();
            if ($n > 0) $found[] = $label . ': ' . $n;
        } catch (Exception $e) {
            // جدول یا ستون وجود ندارد — نادیده گرفته می‌شود
        }
    }
    if ($found) {
        json_error('این کاربر سابقهٔ کاری دارد (' . implode('، ', $found) .
                   ') و قابل حذف نیست. برای قطع دسترسی، او را غیرفعال کنید.', 409);
    }

    db()->prepare("DELETE FROM tokens WHERE user_id = ?")->execute([$id]);
    db()->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    json_success([], 'کاربر با موفقیت حذف شد');
}

json_error('مسیر یافت نشد', 404);
