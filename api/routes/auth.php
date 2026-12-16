<?php
// POST /api/auth/login
if ($method === 'POST' && $id === 'login') {
    $body = get_body();
    $username = trim($body['username'] ?? '');
    $password = $body['password'] ?? '';

    if (!$username || !$password) {
        json_error('نام کاربری و رمز عبور الزامی است');
    }

    $stmt = db()->prepare("SELECT * FROM users WHERE username = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password'])) {
        json_error('نام کاربری یا رمز عبور اشتباه است', 401);
    }
    // لاگین از صفحه برند شرکت: اگر company_id ارسال شد، کاربر باید متعلق به همان شرکت باشد
    $reqCompany = intval($body['company_id'] ?? 0);
    if ($reqCompany && intval($user['company_id']) !== $reqCompany) {
        json_error('نام کاربری یا رمز عبور اشتباه است', 401);
    }

    // بررسی اعتبار اشتراک شرکت (به‌جز سوپرادمین)
    if ($user['role'] !== 'superadmin' && $user['company_id']) {
        $lstmt = db()->prepare("SELECT c.status AS company_status, l.expires_at AS license_expires, l.status AS license_status FROM companies c LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active' WHERE c.id = ? LIMIT 1");
        $lstmt->execute([$user['company_id']]);
        $lic = $lstmt->fetch();
        $blocked = false;
        if (!$lic) { $blocked = true; }
        elseif ($lic['company_status'] === 'suspended' || $lic['company_status'] === 'expired') { $blocked = true; }
        elseif (empty($lic['license_status']) || $lic['license_status'] !== 'active') { $blocked = true; }
        elseif (empty($lic['license_expires']) || strtotime($lic['license_expires']) < time()) { $blocked = true; }
        if ($blocked) {
            $daysAgo = isset($lic['license_expires']) && $lic['license_expires'] ? (int)floor((time()-strtotime($lic['license_expires']))/86400) : 0;
            $msg = $daysAgo>0 ? $daysAgo.' روز از اشتراک شما گذشته است. جهت تمدید با پشتیبانی تماس بگیرید.' : 'اشتراک شما غیرفعال است. جهت فعال‌سازی با پشتیبانی تماس بگیرید.';
            json_error($msg, 403);
        }
    }
    // بررسی اعتبار اشتراک شرکت (به‌جز سوپرادمین)
    if ($user['role'] !== 'superadmin' && $user['company_id']) {
        $lstmt = db()->prepare("SELECT c.status AS company_status, l.expires_at AS license_expires, l.status AS license_status FROM companies c LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active' WHERE c.id = ? LIMIT 1");
        $lstmt->execute([$user['company_id']]);
        $lic = $lstmt->fetch();
        $blocked = false;
        if (!$lic) { $blocked = true; }
        elseif ($lic['company_status'] === 'suspended' || $lic['company_status'] === 'expired') { $blocked = true; }
        elseif (empty($lic['license_status']) || $lic['license_status'] !== 'active') { $blocked = true; }
        elseif (empty($lic['license_expires']) || strtotime($lic['license_expires']) < time()) { $blocked = true; }
        if ($blocked) {
            $daysAgo = isset($lic['license_expires']) && $lic['license_expires'] ? (int)floor((time()-strtotime($lic['license_expires']))/86400) : 0;
            $msg = $daysAgo>0 ? $daysAgo.' روز از اشتراک شما گذشته است. جهت تمدید با پشتیبانی تماس بگیرید.' : 'اشتراک شما غیرفعال است. جهت فعال‌سازی با پشتیبانی تماس بگیرید.';
            json_error($msg, 403);
        }
    }
    // Update last login
    db()->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);

    // Save token to DB
    $token = generate_token($user['id'], $user['role'], $user['company_id']);
    db()->prepare("INSERT INTO tokens (user_id, token, expires_at, device) VALUES (?, ?, ?, ?)")
        ->execute([$user['id'], $token, date('Y-m-d H:i:s', time() + JWT_EXPIRE), $_SERVER['HTTP_USER_AGENT'] ?? 'unknown']);

    // Get company info
    $company = null;
    if ($user['company_id']) {
        $stmt = db()->prepare("SELECT c.*, l.expires_at as license_expires, l.status as license_status, l.max_users FROM companies c LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active' WHERE c.id = ? LIMIT 1");
        $stmt->execute([$user['company_id']]);
        $company = $stmt->fetch();
    }

    json_success([
        'token'   => $token,
        'user'    => [
            'id'        => $user['id'],
            'full_name'  => $user['full_name'],
            'username'  => $user['username'],
            'role'      => $user['role'],
            'phone'     => $user['phone'],
        ],
        'company' => $company ? [
            'id'      => $company['id'],
            'name'    => $company['name'],
            'logo'    => $company['logo'],
            'color'   => $company['color'],
            'license' => $company['license_status'],
            'expires' => $company['license_expires'],
        ] : null,
    ], 'ورود موفق');
}

// POST /api/auth/logout
if ($method === 'POST' && $id === 'logout') {
    $user = auth_user();
    $headers = getallheaders();
    $token = substr($headers['Authorization'] ?? '', 7);
    db()->prepare("DELETE FROM tokens WHERE token = ?")->execute([$token]);
    json_success([], 'خروج موفق');
}

// GET /api/auth/me
if ($method === 'GET' && $id === 'me') {
    $user = auth_user();
    $stmt = db()->prepare("SELECT id, username, full_name, phone, email, role, company_id, last_login FROM users WHERE id = ?");
    $stmt->execute([$user['uid']]);
    $u = $stmt->fetch();
    json_success(['user' => $u]);
}

// POST /api/auth/refresh
if ($method === 'POST' && $id === 'refresh') {
    $user = auth_user();
    $token = generate_token($user['uid'], $user['role'], $user['cid']);
    db()->prepare("INSERT INTO tokens (user_id, token, expires_at) VALUES (?, ?, ?)")
        ->execute([$user['uid'], $token, date('Y-m-d H:i:s', time() + JWT_EXPIRE)]);
    json_success(['token' => $token]);
}

// POST /api/auth/request-otp  — درخواست کد ورود
if ($method === 'POST' && $id === 'request-otp') {
    $body  = get_body();
    $phone = normalize_phone($body['phone'] ?? '');
    if (!$phone || strlen($phone) !== 11 || strpos($phone, '09') !== 0) {
        json_error('شماره موبایل معتبر نیست');
    }
    // کاربر فعال با این شماره (سوپرادمین از این مسیر وارد نمی‌شود)
    $reqCid = intval($body['company_id'] ?? 0);
    if ($reqCid) {
        $stmt = db()->prepare("SELECT id, full_name, role, company_id FROM users WHERE phone = ? AND status = 'active' AND role != 'superadmin' AND company_id = ? LIMIT 1");
        $stmt->execute([$phone, $reqCid]);
    } else {
        $stmt = db()->prepare("SELECT id, full_name, role, company_id FROM users WHERE phone = ? AND status = 'active' AND role != 'superadmin' LIMIT 1");
        $stmt->execute([$phone]);
    }
    $user = $stmt->fetch();
    if (!$user) {
        json_error('شما در این سیستم عضویت ندارید. جهت دریافت اشتراک با پشتیبانی تماس بگیرید.', 404);
    }
    // rate-limit: کد فعال اخیر؟
    $stmt = db()->prepare("SELECT created_at FROM otp_codes WHERE phone = ? AND created_at > (NOW() - INTERVAL ? SECOND) ORDER BY id DESC LIMIT 1");
    $stmt->execute([$phone, OTP_RESEND_SECONDS]);
    if ($stmt->fetch()) {
        json_error('کد قبلاً ارسال شده. کمی صبر کنید و دوباره تلاش کنید.', 429);
    }
    // ساخت کد
    $is_test = in_array($phone, OTP_TEST_NUMBERS);
    $code = $is_test ? OTP_TEST_CODE : str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    // حذف کدهای قبلی این شماره
    db()->prepare("DELETE FROM otp_codes WHERE phone = ?")->execute([$phone]);
    // ذخیره
    db()->prepare("INSERT INTO otp_codes (phone, code, scope, expires_at) VALUES (?, ?, 'panel', ?)")
        ->execute([$phone, $code, date('Y-m-d H:i:s', time() + OTP_EXPIRE_SECONDS)]);
    // ارسال (company_id برای صورتحساب کیف پول)
    $res = send_otp_sms($phone, $code, $user['company_id'] ?? null);
    $out = ['sent' => $res['ok'], 'expires_in' => OTP_EXPIRE_SECONDS];
    // در حالت تست، کد را برگردان تا قابل تست باشد
    if (!empty($res['test'])) { $out['test_mode'] = true; $out['dev_code'] = $code; }
    if (!$res['ok'] && empty($res['test'])) {
        // ارسال نشد (مثلا bodyId نیست) - ولی کد ساخته شده. برای دیباگ دلیل را بده
        $out['warn'] = $res['reason'];
    }
    json_success($out, 'کد ارسال شد');
}

// POST /api/auth/verify-otp  — تایید کد و ورود
if ($method === 'POST' && $id === 'verify-otp') {
    $body  = get_body();
    $phone = normalize_phone($body['phone'] ?? '');
    $code  = preg_replace('/[^0-9]/', '', $body['code'] ?? '');
    if (!$phone || !$code) {
        json_error('شماره و کد الزامی است');
    }
    // کد فعال
    $stmt = db()->prepare("SELECT * FROM otp_codes WHERE phone = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$phone]);
    $otp = $stmt->fetch();
    if (!$otp) {
        json_error('کدی برای این شماره یافت نشد. دوباره درخواست دهید.', 404);
    }
    if (strtotime($otp['expires_at']) < time()) {
        json_error('کد منقضی شده. دوباره درخواست دهید.', 410);
    }
    if ($otp['attempts'] >= OTP_MAX_ATTEMPTS) {
        json_error('تعداد تلاش بیش از حد. دوباره درخواست دهید.', 429);
    }
    if (!hash_equals($otp['code'], $code)) {
        db()->prepare("UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?")->execute([$otp['id']]);
        json_error('کد اشتباه است', 401);
    }
    // کاربر
    $stmt = db()->prepare("SELECT * FROM users WHERE phone = ? AND status = 'active' AND role != 'superadmin' LIMIT 1");
    $stmt->execute([$phone]);
    $user = $stmt->fetch();
    if (!$user) {
        json_error('کاربر یافت نشد', 404);
    }
    // چک اشتراک شرکت
    if ($user['role'] !== 'superadmin' && $user['company_id']) {
        $lstmt = db()->prepare("SELECT c.status AS company_status, l.expires_at AS license_expires, l.status AS license_status FROM companies c LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active' WHERE c.id = ? LIMIT 1");
        $lstmt->execute([$user['company_id']]);
        $lic = $lstmt->fetch();
        $blocked = false;
        if (!$lic) { $blocked = true; }
        elseif ($lic['company_status'] === 'suspended' || $lic['company_status'] === 'expired') { $blocked = true; }
        elseif (empty($lic['license_status']) || $lic['license_status'] !== 'active') { $blocked = true; }
        elseif (empty($lic['license_expires']) || strtotime($lic['license_expires']) < time()) { $blocked = true; }
        if ($blocked) {
            $daysAgo = isset($lic['license_expires']) && $lic['license_expires'] ? (int)floor((time()-strtotime($lic['license_expires']))/86400) : 0;
            $msg = $daysAgo>0 ? $daysAgo.' روز از اشتراک شما گذشته است. جهت تمدید با پشتیبانی تماس بگیرید.' : 'اشتراک شما غیرفعال است. جهت فعال‌سازی با پشتیبانی تماس بگیرید.';
            json_error($msg, 403);
        }
    }
    // مصرف کد
    db()->prepare("DELETE FROM otp_codes WHERE phone = ?")->execute([$phone]);
    db()->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
    // توکن
    $token = generate_token($user['id'], $user['role'], $user['company_id']);
    db()->prepare("INSERT INTO tokens (user_id, token, expires_at, device) VALUES (?, ?, ?, ?)")
        ->execute([$user['id'], $token, date('Y-m-d H:i:s', time() + JWT_EXPIRE), $_SERVER['HTTP_USER_AGENT'] ?? 'unknown']);
    // شرکت
    $company = null;
    if ($user['company_id']) {
        $stmt = db()->prepare("SELECT c.*, l.expires_at as license_expires, l.status as license_status, l.max_users FROM companies c LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active' WHERE c.id = ? LIMIT 1");
        $stmt->execute([$user['company_id']]);
        $company = $stmt->fetch();
    }
    json_success([
        'token'   => $token,
        'user'    => [
            'id'        => $user['id'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'role'      => $user['role'],
            'phone'     => $user['phone'],
        ],
        'company' => $company ? [
            'id'      => $company['id'],
            'name'    => $company['name'],
            'logo'    => $company['logo'],
            'color'   => $company['color'],
            'license' => $company['license_status'],
            'expires' => $company['license_expires'],
        ] : null,
    ], 'ورود موفق');
}

json_error('مسیر یافت نشد', 404);
