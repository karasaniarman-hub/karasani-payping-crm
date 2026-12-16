<?php
function json_response($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_error($message, $code = 400) {
    json_response(['success' => false, 'error' => $message], $code);
}

function json_success($data = [], $message = '') {
    json_response(array_merge(['success' => true, 'message' => $message], $data));
}

function generate_token($user_id, $role, $company_id = null) {
    $header = base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $payload = base64_encode(json_encode([
        'uid'  => $user_id,
        'role' => $role,
        'cid'  => $company_id,
        'jti'  => bin2hex(random_bytes(8)),
        'iat'  => time(),
        'exp'  => time() + JWT_EXPIRE,
    ]));
    $sig = base64_encode(hash_hmac('sha256', "$header.$payload", JWT_SECRET, true));
    return "$header.$payload.$sig";
}

function verify_token($token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$header, $payload, $sig] = $parts;
    $valid = base64_encode(hash_hmac('sha256', "$header.$payload", JWT_SECRET, true));
    if (!hash_equals($valid, $sig)) return null;
    $data = json_decode(base64_decode($payload), true);
    if (!$data || $data['exp'] < time()) return null;
    return $data;
}

function company_license_ok($company_id) {
    static $cache = [];
    if (isset($cache[$company_id])) return $cache[$company_id];
    $stmt = db()->prepare("SELECT c.status AS cstatus, l.expires_at AS lexp, l.status AS lstatus FROM companies c LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active' WHERE c.id = ? LIMIT 1");
    $stmt->execute([$company_id]);
    $r = $stmt->fetch();
    $ok = true;
    if (!$r) { $ok = false; }
    elseif ($r['cstatus'] === 'suspended' || $r['cstatus'] === 'expired') { $ok = false; }
    elseif (empty($r['lstatus']) || $r['lstatus'] !== 'active') { $ok = false; }
    elseif (empty($r['lexp']) || strtotime($r['lexp']) < time()) { $ok = false; }
    $cache[$company_id] = $ok;
    return $ok;
}
// اطلاعات کامل چرخه اشتراک یک شرکت (برای enforcement زنده، کرون و نمایش).
// فاز: active | grace | frozen | expired | blocked
function subscription_info($company_id) {
    static $cache = [];
    if (isset($cache[$company_id])) return $cache[$company_id];
    $grace  = max(0, (int) get_setting('grace_period_days', 3));
    $freeze = max(0, (int) get_setting('freeze_days', 7));
    $out = ['phase' => 'blocked', 'expires_at' => null, 'days_left' => null,
            'grace_days' => $grace, 'freeze_days' => $freeze,
            'phase_ends_at' => null, 'annual_due_at' => null];

    $stmt = db()->prepare("SELECT c.status AS cstatus, c.created_at AS ccreated,
                                  l.expires_at AS lexp, l.status AS lstatus
                           FROM companies c
                           LEFT JOIN licenses l ON l.company_id = c.id AND l.status = 'active'
                           WHERE c.id = ? LIMIT 1");
    $stmt->execute([$company_id]);
    $r = $stmt->fetch();
    if (!$r) return $cache[$company_id] = $out;

    // لنگر پشتیبانی سالانه = قدیمی‌ترین شروع اشتراک (روز خرید) یا تاریخ ثبت شرکت
    $anchorStmt = db()->prepare("SELECT MIN(starts_at) FROM licenses WHERE company_id = ?");
    $anchorStmt->execute([$company_id]);
    $anchor = $anchorStmt->fetchColumn() ?: $r['ccreated'];
    if ($anchor) $out['annual_due_at'] = date('Y-m-d H:i:s', strtotime('+365 days', strtotime($anchor)));

    if ($r['cstatus'] === 'suspended' || $r['cstatus'] === 'expired') { return $cache[$company_id] = $out; } // blocked
    if (empty($r['lstatus']) || $r['lstatus'] !== 'active' || empty($r['lexp'])) { return $cache[$company_id] = $out; } // blocked

    $exp = strtotime($r['lexp']);
    $now = time();
    $out['expires_at'] = $r['lexp'];
    $out['days_left']  = (int) ceil(($exp - $now) / 86400);
    $graceEnd  = $exp + $grace * 86400;
    $freezeEnd = $graceEnd + $freeze * 86400;

    if ($now < $exp)            { $out['phase'] = 'active';  $out['phase_ends_at'] = $r['lexp']; }
    elseif ($now < $graceEnd)   { $out['phase'] = 'grace';   $out['phase_ends_at'] = date('Y-m-d H:i:s', $graceEnd); }
    elseif ($now < $freezeEnd)  { $out['phase'] = 'frozen';  $out['phase_ends_at'] = date('Y-m-d H:i:s', $freezeEnd); }
    else                        { $out['phase'] = 'expired'; }
    return $cache[$company_id] = $out;
}

// وضعیت دسترسی برای enforcement: ok | readonly | blocked
function company_access_state($company_id) {
    $phase = subscription_info($company_id)['phase'];
    if ($phase === 'frozen') return 'readonly';
    if ($phase === 'expired' || $phase === 'blocked') return 'blocked';
    return 'ok'; // active | grace
}

function auth_user() {
    $headers = getallheaders();
    $auth = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    if (!$auth || !str_starts_with($auth, 'Bearer ')) {
        json_error('توکن معتبر نیست', 401);
    }
    $token = substr($auth, 7);
    $data = verify_token($token);
    if (!$data) json_error('توکن منقضی شده', 401);
    // بررسی وضعیت اشتراک شرکت (چرخه قطع تدریجی) — به‌جز سوپرادمین
    if (($data['role'] ?? '') !== 'superadmin' && !empty($data['cid'])) {
        $state = company_access_state($data['cid']);
        if ($state === 'blocked') {
            json_error('اشتراک شرکت شما منقضی یا غیرفعال شده است. لطفاً با پشتیبانی تماس بگیرید.', 403);
        }
        if ($state === 'readonly') {
            $m = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
            if (!in_array($m, ['GET', 'HEAD', 'OPTIONS'], true)) {
                json_error('اشتراک شما در حالت فریز (فقط مشاهده) است. برای انجام تغییرات، لطفاً اشتراک را تمدید کنید.', 403);
            }
        }
    }
    return $data;
}

function require_role(...$roles) {
    $user = auth_user();
    if (!in_array($user['role'], $roles)) {
        json_error('دسترسی غیرمجاز', 403);
    }
    return $user;
}

function get_body() {
    return json_decode(file_get_contents('php://input'), true) ?? [];
}

function generate_order_no($company_id) {
    return 'ORD-' . $company_id . '-' . date('ymd') . '-' . rand(1000, 9999);
}

function paginate($query, $params, $page = 1, $per_page = 20) {
    $page     = max(1, (int)$page);
    $per_page = min(100, (int)$per_page);
    $offset   = ($page - 1) * $per_page;
    $stmt = db()->prepare($query . " LIMIT $per_page OFFSET $offset");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// ===== فیلتر منطقه‌ای =====
// قطعه WHERE برای محدود کردن فروشگاه‌ها به مناطق کاربر برمی‌گرداند.
// $alias = نام مستعار جدول stores در کوئری (مثلاً 's' یا 'stores')
// خروجی: ['sql'=>'...', 'params'=>[...]]  (sql با AND شروع می‌شود یا خالی)
// ═══ مدل شعبهٔ استانی ═══
// تخصیص‌های منطقه‌ای کاربر (سلسله‌مراتبی: استان › شهرستان › منطقه)
function user_scopes($uid) {
    static $cache = [];
    if (!$uid) return [];
    if (isset($cache[$uid])) return $cache[$uid];
    $st = db()->prepare("SELECT province, county, district FROM user_regions WHERE user_id = ? AND province IS NOT NULL AND province <> ''");
    $st->execute([$uid]);
    $rows = $st->fetchAll();
    if (!$rows) {
        $p = db()->prepare("SELECT province FROM users WHERE id = ? LIMIT 1");
        $p->execute([$uid]);
        $one = trim((string)($p->fetchColumn() ?: ''));
        if ($one !== '') $rows = [['province' => $one, 'county' => null, 'district' => null]];
    }
    return $cache[$uid] = $rows;
}

// استان‌های کاربر (برای نمایش/سازگاری)
function user_provinces($uid) {
    $out = [];
    foreach (user_scopes($uid) as $r) $out[] = $r['province'];
    return array_values(array_unique($out));
}

// آیا کاربر دسترسی کل کشور دارد؟
function user_is_nationwide($uid) {
    static $cache = [];
    if (!$uid) return false;
    if (isset($cache[$uid])) return $cache[$uid];
    $st = db()->prepare("SELECT all_provinces FROM users WHERE id = ? LIMIT 1");
    $st->execute([$uid]);
    return $cache[$uid] = ((int)$st->fetchColumn() === 1);
}

// انبارهای تخصیص‌یافته به کاربر (سرپرست انبار/پخش)
function user_warehouse_ids($uid) {
    static $cache = [];
    if (!$uid) return [];
    if (isset($cache[$uid])) return $cache[$uid];
    $st = db()->prepare("SELECT warehouse_id FROM user_warehouses WHERE user_id = ?");
    $st->execute([$uid]);
    $list = array_map('intval', array_column($st->fetchAll(), 'warehouse_id'));
    if (!$list) {
        $p = db()->prepare("SELECT warehouse_id FROM users WHERE id = ? LIMIT 1");
        $p->execute([$uid]);
        $one = (int)($p->fetchColumn() ?: 0);
        if ($one) $list = [$one];
    }
    return $cache[$uid] = $list;
}

// فیلتر شعبه (سلسله‌مراتبی). مدیرکل/سوپرادمین و «کل کشور»: بدون محدودیت.
// کاربرِ بدون تخصیص: بدون محدودیت (تا کاری قطع نشود).
// $alias باید جدولی باشد که province/county/district دارد (معمولاً stores).
function branch_filter($user, $alias = 's') {
    $role = $user['role'] ?? '';
    if (in_array($role, ['superadmin', 'manager'], true)) return ['sql' => '', 'params' => []];
    $uid = $user['uid'] ?? ($user['id'] ?? null);
    if (user_is_nationwide($uid)) return ['sql' => '', 'params' => []];
    $scopes = user_scopes($uid);
    if (!$scopes) return ['sql' => '', 'params' => []];

    $groups = []; $params = [];
    foreach ($scopes as $s) {
        $cond = "{$alias}.province = ?";
        $params[] = $s['province'];
        if (!empty($s['county'])) {
            $cond .= " AND {$alias}.county = ?";
            $params[] = $s['county'];
            if (!empty($s['district'])) {
                $cond .= " AND {$alias}.district = ?";
                $params[] = $s['district'];
            }
        }
        $groups[] = "({$cond})";
    }
    return ['sql' => ' AND (' . implode(' OR ', $groups) . ')', 'params' => $params];
}

// فیلتر انبار (برای سرپرست انبار و پخش وقتی چند انبار وجود دارد)
function warehouse_filter($user, $alias = 'o') {
    $role = $user['role'] ?? '';
    if (in_array($role, ['superadmin', 'manager'], true)) return ['sql' => '', 'params' => []];
    $uid = $user['uid'] ?? ($user['id'] ?? null);
    $list = user_warehouse_ids($uid);
    if (!$list) return ['sql' => '', 'params' => []];
    $ph = implode(',', array_fill(0, count($list), '?'));
    return ['sql' => " AND {$alias}.warehouse_id IN ({$ph})", 'params' => $list];
}

// مسیریابی سفارش به انبار: انبارِ ویزیتور → انبارِ استان → انبار اصلی
function resolve_order_warehouse($company_id, $visitor_uid, $province) {
    $ws = user_warehouse_ids($visitor_uid);
    if ($ws) return $ws[0];
    if ($province) {
        $st = db()->prepare("SELECT id FROM warehouses WHERE company_id=? AND province=? AND status='active' ORDER BY is_main DESC, id LIMIT 1");
        $st->execute([$company_id, $province]);
        $w = $st->fetchColumn();
        if ($w) return (int)$w;
    }
    $st = db()->prepare("SELECT id FROM warehouses WHERE company_id=? AND status='active' ORDER BY is_main DESC, id LIMIT 1");
    $st->execute([$company_id]);
    $w = $st->fetchColumn();
    return $w ? (int)$w : null;
}

function region_filter($user, $alias = 's') {
    $role = $user['role'];
    // مدیرکل و superadmin: بدون محدودیت منطقه‌ای
    if (in_array($role, ['superadmin','manager','supervisor','warehouse','dispatcher','accountant'])) {
        return ['sql' => '', 'params' => []];
    }
    // region-nationwide-v1 — دسترسی کل کشور (all_provinces) بر مناطق اولویت دارد
    if (function_exists('user_is_nationwide') && user_is_nationwide($user['uid'])) {
        return ['sql' => '', 'params' => []];
    }

    // marketing و visitor: محدود به مناطق تخصیص‌یافته
    $stmt = db()->prepare("SELECT province, county, district FROM user_regions WHERE user_id = ?");
    $stmt->execute([$user['uid']]);
    $regions = $stmt->fetchAll();

    // بدون منطقه = هیچ‌چیز نبیند
    if (!$regions) {
        return ['sql' => " AND 1=0 ", 'params' => []];
    }

    $clauses = [];
    $params = [];
    foreach ($regions as $r) {
        $parts = ["$alias.province = ?"];
        $params[] = $r['province'];
        if (!empty($r['county'])) {
            $parts[] = "$alias.county = ?";
            $params[] = $r['county'];
            if (!empty($r['district'])) {
                $parts[] = "$alias.district = ?";
                $params[] = $r['district'];
            }
        }
        $clauses[] = '(' . implode(' AND ', $parts) . ')';
    }
    return ['sql' => ' AND (' . implode(' OR ', $clauses) . ')', 'params' => $params];
}

// ============ تنظیمات سیستمی (system_settings) ============
function get_settings($keys) {
    if (empty($keys)) return [];
    $ph = implode(',', array_fill(0, count($keys), '?'));
    $s = db()->prepare("SELECT skey, svalue FROM system_settings WHERE skey IN ($ph)");
    $s->execute(array_values($keys));
    $out = [];
    foreach ($s->fetchAll() as $r) $out[$r['skey']] = $r['svalue'];
    return $out;
}
function get_setting($key, $default = null) {
    $s = db()->prepare("SELECT svalue FROM system_settings WHERE skey = ? LIMIT 1");
    $s->execute([$key]);
    $v = $s->fetchColumn();
    return ($v === false || $v === null) ? $default : $v;
}
function sms_unit_price() { return max(0, (int) get_setting('sms_unit_price', 0)); }

// ============ کیف پول (Wallet) ============
function wallet_balance($company_id) {
    $s = db()->prepare("SELECT wallet_balance FROM companies WHERE id = ?");
    $s->execute([$company_id]);
    $v = $s->fetchColumn();
    return $v === false ? 0 : (int) $v;
}

// کسر از کیف پول. اگر allow_negative=false و موجودی کافی نباشد، کسر نمی‌شود.
function wallet_charge($company_id, $amount, $reason = '', $ref = null, $allow_negative = false) {
    $amount = (int) $amount;
    if ($amount <= 0) return ['ok' => true, 'balance' => wallet_balance($company_id), 'charged' => 0];
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $s = $pdo->prepare("SELECT wallet_balance FROM companies WHERE id = ? FOR UPDATE");
        $s->execute([$company_id]);
        $row = $s->fetch();
        if (!$row) { if ($own) $pdo->rollBack(); return ['ok' => false, 'balance' => 0, 'charged' => 0, 'reason' => 'company_not_found']; }
        $bal = (int) $row['wallet_balance'];
        if (!$allow_negative && $bal < $amount) {
            if ($own) $pdo->commit();
            return ['ok' => false, 'balance' => $bal, 'charged' => 0, 'reason' => 'insufficient'];
        }
        $newBal = $bal - $amount;
        $pdo->prepare("UPDATE companies SET wallet_balance = ? WHERE id = ?")->execute([$newBal, $company_id]);
        $pdo->prepare("INSERT INTO wallet_transactions (company_id, type, amount, balance_after, reason, ref) VALUES (?, 'charge', ?, ?, ?, ?)")
            ->execute([$company_id, -$amount, $newBal, $reason, $ref]);
        if ($own) $pdo->commit();
        return ['ok' => true, 'balance' => $newBal, 'charged' => $amount];
    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('wallet_charge fail: ' . $e->getMessage());
        return ['ok' => false, 'balance' => wallet_balance($company_id), 'charged' => 0, 'reason' => 'error'];
    }
}

// افزایش کیف پول (شارژ دستی ادمین یا درگاه). type: topup | adjust
function wallet_topup($company_id, $amount, $reason = '', $created_by = null, $type = 'topup', $ref = null) {
    $amount = (int) $amount;
    if ($amount === 0) return ['ok' => false, 'reason' => 'zero'];
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $s = $pdo->prepare("SELECT wallet_balance FROM companies WHERE id = ? FOR UPDATE");
        $s->execute([$company_id]);
        $row = $s->fetch();
        if (!$row) { if ($own) $pdo->rollBack(); return ['ok' => false, 'reason' => 'company_not_found']; }
        $newBal = (int) $row['wallet_balance'] + $amount;
        $pdo->prepare("UPDATE companies SET wallet_balance = ? WHERE id = ?")->execute([$newBal, $company_id]);
        $pdo->prepare("INSERT INTO wallet_transactions (company_id, type, amount, balance_after, reason, ref, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$company_id, $type, $amount, $newBal, $reason, $ref, $created_by]);
        if ($own) $pdo->commit();
        return ['ok' => true, 'balance' => $newBal];
    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('wallet_topup fail: ' . $e->getMessage());
        return ['ok' => false, 'reason' => 'error'];
    }
}

function sms_log_insert($company_id, $kind, $event_key, $phone, $status, $cost = 0, $provider_code = null) {
    try {
        db()->prepare("INSERT INTO sms_log (company_id, kind, event_key, phone, status, cost, provider_code) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$company_id, $kind, $event_key, $phone, $status, (int) $cost, $provider_code]);
    } catch (Exception $e) { error_log('sms_log fail: ' . $e->getMessage()); }
}

// ===== ارسال پیامک سفارش/اطلاع‌رسانی =====
// مدل: اکانت مرکزی پلتفرم + خط اختصاصی شرکت (sms_line) + کسر هزینه از کیف پول شرکت.
function send_order_sms($company_id, $event_key, $to, $vars = []) {
    // ═══ sms-credit-v1-guard — بدون اعتبار ارسال نشود ═══
    if ($company_id && sms_balance((int)$company_id) < 1) {
        sms_log_insert($company_id, 'order', $event_key ?? '', $to ?? '', 'no_balance', 0, 0);
        return ['ok' => false, 'reason' => 'no_credit',
                'error' => 'اعتبار پیامک تمام شده است'];
    }

    // خط اختصاصی و فعال‌بودن پیامک شرکت
    $stmt = db()->prepare("SELECT sms_line, sms_enabled FROM companies WHERE id = ?");
    $stmt->execute([$company_id]);
    $cfg = $stmt->fetch();
    if (!$cfg || !$cfg['sms_enabled'] || empty($cfg['sms_line'])) {
        return ['ok' => false, 'reason' => 'sms_not_configured'];
    }
    $to = normalize_phone($to);
    if (!$to) return ['ok' => false, 'reason' => 'no_recipient'];

    // متن رویداد
    $stmt = db()->prepare("SELECT template, enabled FROM sms_templates WHERE company_id = ? AND event_key = ?");
    $stmt->execute([$company_id, $event_key]);
    $tpl = $stmt->fetch();
    if (!$tpl || !$tpl['enabled'] || trim($tpl['template']) === '') {
        return ['ok' => false, 'reason' => 'no_template'];
    }
    $text = $tpl['template'];
    foreach ($vars as $k => $v) $text = str_replace('{' . $k . '}', $v, $text);

    // اکانت مرکزی پلتفرم
    $central = get_settings(['sms_central_username', 'sms_central_password', 'sms_central_enabled']);
    if (empty($central['sms_central_enabled']) || $central['sms_central_enabled'] !== '1'
        || empty($central['sms_central_username']) || empty($central['sms_central_password'])) {
        sms_log_insert($company_id, 'order', $event_key, $to, 'failed', 0, null);
        return ['ok' => false, 'reason' => 'central_sms_not_configured'];
    }

    // بررسی موجودی کیف پول (پیامک سفارش بدون موجودی ارسال نمی‌شود)
    $price = sms_unit_price();
    if ($price > 0 && wallet_balance($company_id) < $price) {
        sms_log_insert($company_id, 'order', $event_key, $to, 'no_balance', 0, null);
        return ['ok' => false, 'reason' => 'insufficient_balance'];
    }

    // ارسال با خط اختصاصی شرکت
    $payload = http_build_query([
        'username' => $central['sms_central_username'],
        'password' => $central['sms_central_password'],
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
    error_log("SMS[$event_key] to=$to code=$code resp=$resp err=$err");

    if ($code == 200) {
        // ═══ sms-credit-v1-order — کسر از اعتبار تعدادی ═══
        sms_consume((int)$company_id, 1, 'order:' . $event_key);
        sms_log_insert($company_id, 'order', $event_key, $to, 'sent', $price, $code);
        return ['ok' => true, 'code' => $code, 'resp' => $resp, 'text' => $text];
    }
    sms_log_insert($company_id, 'order', $event_key, $to, 'failed', 0, $code);
    return ['ok' => false, 'code' => $code, 'resp' => $resp, 'err' => $err];
}


// ============ سیستم OTP (کد یکبارمصرف ورود) ============
define('OTP_TEST_NUMBERS', ['09120000101', '09120000102', '09120000103', '09120000104', '09120000105', '09120000106', '09120000111', '09120000112', '09120000113', '09120000114', '09120000115', '09120000116', '09120000121', '09120000122']);
define('OTP_TEST_CODE', '123456');
define('OTP_EXPIRE_SECONDS', 120);
define('OTP_RESEND_SECONDS', 90);
define('OTP_MAX_ATTEMPTS', 5);

function normalize_phone($phone) {
    $p = preg_replace('/[^0-9۰-۹٠-٩]/u', '', $phone);
    $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    $ar = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    $en = ['0','1','2','3','4','5','6','7','8','9'];
    $p = str_replace($fa, $en, $p);
    $p = str_replace($ar, $en, $p);
    if (strpos($p, '0098') === 0) $p = '0' . substr($p, 4);
    elseif (strpos($p, '98') === 0 && strlen($p) === 12) $p = '0' . substr($p, 2);
    elseif (strpos($p, '9') === 0 && strlen($p) === 10) $p = '0' . $p;
    return $p;
}

function send_otp_sms($to, $code, $company_id = null) {
    $to = normalize_phone($to);
    if (in_array($to, OTP_TEST_NUMBERS)) {
        error_log("OTP[TEST] to=$to code=$code (test number - no sms)");
        if ($company_id) sms_log_insert($company_id, 'otp', 'login', $to, 'test', 0, null);
        return ['ok' => true, 'reason' => 'test_number', 'test' => true];
    }
    // ═══ homa-otp-v1 — ارسال از طریق هما ═══
    $hs = db()->prepare("SELECT skey, svalue FROM system_settings
                         WHERE skey IN ('homa_enabled','homa_token')");
    $hs->execute();
    $hcfg = [];
    foreach ($hs->fetchAll() as $row) $hcfg[$row['skey']] = $row['svalue'];

    if (!empty($hcfg['homa_enabled']) && $hcfg['homa_enabled'] === '1'
        && !empty($hcfg['homa_token'])) {

        require_once __DIR__ . '/homa_sms.php';
        $text = 'کد ورود شما به کاراسانی: ' . $code;
        $r = homa_send_sms($to, $text);

        if (function_exists('sms_log_insert') && $company_id) {
            sms_log_insert($company_id, 'otp', 'login', $to,
                           $r['ok'] ? 'sent' : 'failed', 1, $r['id'] ?? null);
        }

        if ($r['ok']) {
            return ['ok' => true, 'reason' => 'homa', 'test' => false,
                    'message_id' => $r['id']];
        }
        error_log("OTP[homa_fail] to=$to code={$r['code']} err={$r['error']}");
        return ['ok' => false, 'reason' => 'homa_failed', 'test' => false,
                'error' => $r['error']];
    }

    $s = db()->prepare("SELECT skey, svalue FROM system_settings WHERE skey IN ('sms_central_username','sms_central_password','sms_central_line','sms_central_enabled','sms_otp_bodyid')");
    $s->execute();
    $cfg = [];
    foreach ($s->fetchAll() as $row) $cfg[$row['skey']] = $row['svalue'];
    if (empty($cfg['sms_central_enabled']) || $cfg['sms_central_enabled'] !== '1') {
        error_log("OTP[skip] to=$to code=$code (central sms disabled)");
        return ['ok' => false, 'reason' => 'central_sms_disabled', 'test' => false];
    }
    if (empty($cfg['sms_central_username']) || empty($cfg['sms_central_password'])) {
        return ['ok' => false, 'reason' => 'central_sms_not_configured', 'test' => false];
    }
    if (empty($cfg['sms_otp_bodyid'])) {
        error_log("OTP[no_bodyid] to=$to code=$code");
        return ['ok' => false, 'reason' => 'no_bodyid', 'test' => false];
    }
    $payload = http_build_query([
        'username' => $cfg['sms_central_username'],
        'password' => $cfg['sms_central_password'],
        'text'     => $code,
        'to'       => $to,
        'bodyId'   => $cfg['sms_otp_bodyid'],
    ]);
    $ch = curl_init('https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $resp = curl_exec($ch);
    $code_http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    error_log("OTP[send] to=$to http=$code_http resp=$resp err=$err");

    $ok = ($code_http === 200);
    // OTP همیشه ارسال می‌شود (ورود حیاتی است)؛ در صورت موفقیت هزینه از کیف پول شرکت کم می‌شود (حتی اگر منفی شود).
    if ($company_id) {
        if ($ok) {
            // ═══ sms-credit-v1-otp — OTP همیشه ارسال می‌شود ولی از اعتبار کم می‌کند ═══
            $price = sms_unit_price();
            sms_consume((int)$company_id, 1, 'otp:login');
            sms_log_insert($company_id, 'otp', 'login', $to, 'sent', $price, $code_http);
        } else {
            sms_log_insert($company_id, 'otp', 'login', $to, 'failed', 0, $code_http);
        }
    }
    return ['ok' => $ok, 'reason' => 'sent', 'test' => false, 'resp' => $resp];
}

// ═══ discount-v1 — تخفیف محصول ═══

/** آیا تخفیف این محصول همین الان فعال است */
function product_discount_active(array $p): bool {
    $d = (float)($p['discount_percent'] ?? 0);
    if ($d <= 0) return false;

    $now = time();
    $from = !empty($p['discount_from']) ? strtotime($p['discount_from']) : null;
    $to   = !empty($p['discount_to'])   ? strtotime($p['discount_to'])   : null;

    if ($from && $now < $from) return false;
    if ($to   && $now > $to)   return false;
    return true;
}

/** قیمت مؤثر پس از تخفیف — تنها منبع معتبر قیمت */
function product_price_now(array $p): int {
    $base = (int)($p['price'] ?? 0);
    if (!product_discount_active($p)) return $base;
    $d = (float)$p['discount_percent'];
    return (int) round($base * (1 - $d / 100));
}

// wh-wire-v1
require_once __DIR__ . '/wh_core.php';

// production-v1
require_once __DIR__ . '/prod_core.php';

// tenant-guard-v1
require_once __DIR__ . '/tenant_guard.php';

// ═══ supervise-v1 — چه نقشی چه نقشی می‌سازد ═══
const ROLE_CAN_CREATE = [
    'superadmin' => ['manager', 'marketing', 'supervisor', 'warehouse',
                     'dispatcher', 'accountant', 'visitor', 'driver'],
    'manager'    => ['marketing', 'dispatcher', 'warehouse',
                     'accountant', 'supervisor'],
    'marketing'  => ['visitor'],
    'dispatcher' => ['driver'],
];

function can_create_role(string $actor, string $target): bool {
    return in_array($target, ROLE_CAN_CREATE[$actor] ?? [], true);
}

function creatable_roles(string $actor): array {
    return ROLE_CAN_CREATE[$actor] ?? [];
}

function role_label(string $r): string {
    return [
        'superadmin' => 'سوپرادمین',      'manager'    => 'مدیرکل',
        'marketing'  => 'سرپرست فروش',    'supervisor' => 'سرپرست تبلیغات',
        'warehouse'  => 'سرپرست انبار',   'dispatcher' => 'سرپرست پخش',
        'accountant' => 'سرپرست حسابداری','visitor'    => 'ویزیتور',
        'driver'     => 'راننده',
    ][$r] ?? $r;
}

// sms-credit-v1
require_once __DIR__ . '/sms_credit.php';

// visitor-track-v1
require_once __DIR__ . '/visitor_track.php';

// stock-authority-v2 — دامنهٔ دید محصولات برای انباردار
require_once __DIR__ . '/product_scope.php';

// renew-core-v1 — هستهٔ مشترک تمدید اشتراک
require_once __DIR__ . '/renew_core.php';

// jdate-v1 — تبدیل تاریخ شمسی برای گزارش‌های مالی
require_once __DIR__ . '/jdate.php';

// invoice-link-v1 — لینک امضاشدهٔ فاکتور
require_once __DIR__ . '/invoice_link.php';

// purge-company-v3 — هستهٔ حذف کامل شرکت
require_once __DIR__ . '/purge_company.php';

// woo-connect-v1 — هستهٔ اتصال ووکامرس
require_once __DIR__ . '/woo_core.php';
