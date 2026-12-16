<?php
// ═══════════════════════════════════════════════════════════
//  پرداخت مستقیم — Karasani CRM
//  در payment.php با require بارگذاری می‌شود.
//
//  اصل: مبلغ همیشه سمت سرور محاسبه می‌شود. مرورگر فقط
//  «چه چیزی» و «چند تا» را می‌گوید، نه «چقدر».
// ═══════════════════════════════════════════════════════════

const PD_KINDS = ['capacity', 'sms', 'renew'];

/**
 * محاسبهٔ مبلغ خرید — تنها منبع معتبر قیمت.
 * خروجی: ['ok'=>bool, 'amount'=>int, 'title'=>string, 'meta'=>array, 'error'=>?string]
 */
function pd_quote(string $kind, array $b, int $cid): array {
    // ═══ renew-core-v1 — تمدید اشتراک ═══
    // مبلغ از renew_quote() می‌آید که تنها منبع معتبر قیمت تمدید است.
    // مرورگر فقط تعداد ماه را می‌گوید.
    if ($kind === 'renew') {
        $months = (int)($b['months'] ?? 0);
        if ($months < 1 || $months > 24)
            return ['ok'=>false, 'error'=>'مدت تمدید باید بین ۱ تا ۲۴ ماه باشد'];

        if (!function_exists('renew_quote'))
            return ['ok'=>false, 'error'=>'هستهٔ تمدید در دسترس نیست'];

        $q = renew_quote($cid, $months);
        if (empty($q['ok'])) return ['ok'=>false, 'error'=>$q['error'] ?? 'محاسبه ناموفق بود'];

        if ((int)$q['amount'] < 1000)
            return ['ok'=>false, 'error'=>'مبلغ تمدید کمتر از حداقل مجاز درگاه است. با پشتیبانی تماس بگیرید.'];

        return [
            'ok'     => true,
            'amount' => (int)$q['amount'],
            'title'  => 'تمدید اشتراک ' . $months . ' ماهه',
            'meta'   => ['kind'=>'renew', 'months'=>$months,
                         'monthly_part'=>(int)$q['monthly_part'],
                         'support_part'=>(int)$q['support_part']],
        ];
    }

    if ($kind === 'sms') {
        $count = (int)($b['count'] ?? 0);
        if ($count < 100)    return ['ok'=>false, 'error'=>'حداقل تعداد پیامک ۱۰۰ عدد است'];
        if ($count > 200000) return ['ok'=>false, 'error'=>'حداکثر تعداد پیامک ۲۰۰٬۰۰۰ عدد است'];

        $unit = max(1, (int) get_setting('sms_unit_price', 550));
        return [
            'ok'     => true,
            'amount' => $count * $unit,
            'title'  => 'خرید ' . number_format($count) . ' پیامک',
            'meta'   => ['kind'=>'sms', 'count'=>$count, 'unit'=>$unit],
        ];
    }

    // ── ظرفیت ──
    $keys  = ['visitor', 'product', 'supervisor', 'warehouse', 'driver'];
    $fkey  = trim((string)($b['fkey'] ?? ''));
    $packs = (int)($b['packs'] ?? 1);

    if (!in_array($fkey, $keys, true)) return ['ok'=>false, 'error'=>'نوع ظرفیت نامعتبر است'];
    if ($packs < 1)    return ['ok'=>false, 'error'=>'تعداد بسته باید حداقل ۱ باشد'];
    if ($packs > 1000) return ['ok'=>false, 'error'=>'تعداد بسته بیش از حد مجاز است'];

    $fs = db()->prepare("SELECT * FROM features WHERE fkey=? AND is_active=1 LIMIT 1");
    $fs->execute([$fkey]);
    $f = $fs->fetch();
    if (!$f) return ['ok'=>false, 'error'=>'ظرفیت یافت نشد'];

    $unit = (int)$f['base_price'];
    $step = ((int)($f['quota_step'] ?? 0) > 0) ? (int)$f['quota_step'] : 1;

    if ($fkey === 'product') {
        $pp   = db()->query("SELECT * FROM product_pricing ORDER BY id LIMIT 1")->fetch();
        $step = max(1, (int)($pp['pack_size'] ?? $step));
        $packPrice = (int)($pp['pack_price'] ?? ($step * $unit));
    } else {
        $packPrice = $step * $unit;
    }

    $amount = $packs * $packPrice;
    if ($amount < 1000) return ['ok'=>false, 'error'=>'مبلغ محاسبه‌شده نامعتبر است. با پشتیبانی تماس بگیرید.'];

    return [
        'ok'     => true,
        'amount' => $amount,
        'title'  => 'خرید ' . $packs . ' بسته ' . $f['name'],
        'meta'   => ['kind'=>'capacity', 'fkey'=>$fkey, 'packs'=>$packs,
                     'step'=>$step, 'units'=>$packs * $step],
    ];
}


/** اعمال خرید پس از تأیید پرداخت — فقط یک بار */
function pd_apply(array $pay): array {
    if (!empty($pay['applied_at'])) return ['ok'=>true, 'note'=>'قبلاً اعمال شده'];

    $meta = json_decode((string)($pay['meta'] ?? ''), true);
    if (!is_array($meta)) return ['ok'=>false, 'error'=>'اطلاعات خرید ناقص است'];

    $cid = (int)$pay['company_id'];
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();

    try {
        if (($meta['kind'] ?? '') === 'renew') {
            // ═══ renew-core-v1 ═══
            // تمدید پس از پرداخت موفق. renew_apply خودش payments را
            // به لایسنس جدید وصل و applied_at را ثبت می‌کند.
            $months = (int)($meta['months'] ?? 0);
            if ($months < 1) throw new Exception('مدت تمدید نامعتبر است');
            if (!function_exists('renew_apply')) throw new Exception('هستهٔ تمدید در دسترس نیست');

            $r = renew_apply($cid, $months, (int)$pay['id'], 0, 'gateway');
            if (empty($r['ok'])) throw new Exception($r['error'] ?? 'تمدید ناموفق بود');

            if ($own) $pdo->commit();
            return ['ok'=>true];

        } elseif (($meta['kind'] ?? '') === 'sms') {
            // ═══ sms-credit-v1 — اعتبار تعدادی، بدون واسطهٔ کیف پول ═══
            $__n = (int)($meta['count'] ?? 0);
            if ($__n < 1) throw new Exception('تعداد پیامک نامعتبر است');
            if (!sms_add($cid, $__n, (int)$pay['id'], (int)$pay['amount'], null)) {
                throw new Exception('افزودن اعتبار پیامک ناموفق بود');
            }

        } elseif (($meta['kind'] ?? '') === 'capacity') {
            $fkey  = $meta['fkey'];
            $units = (int)$meta['units'];

            if ($fkey === 'product') {
                $s = $pdo->prepare("SELECT product_limit FROM companies WHERE id=? FOR UPDATE");
                $s->execute([$cid]);
                $cur = (int)($s->fetchColumn() ?: 0);
                if ($cur < 1) {
                    $pp = $pdo->query("SELECT free_limit FROM product_pricing ORDER BY id LIMIT 1")->fetch();
                    $cur = (int)($pp['free_limit'] ?? 10);
                }
                $newLimit = $cur + $units;
                $pdo->prepare("UPDATE companies SET product_limit=? WHERE id=?")
                    ->execute([$newLimit, $cid]);
                $pdo->prepare("INSERT INTO product_purchases(company_id,pack_size,amount_paid,new_limit)
                               VALUES(?,?,?,?)")
                    ->execute([$cid, $units, (int)$pay['amount'], $newLimit]);
            } else {
                $fs = $pdo->prepare("SELECT id, base_included FROM features WHERE fkey=? LIMIT 1");
                $fs->execute([$fkey]);
                $f = $fs->fetch();
                if (!$f) throw new Exception('ظرفیت یافت نشد: ' . $fkey);

                $q = $pdo->prepare("SELECT quota_limit FROM company_features
                                    WHERE company_id=? AND feature_id=? FOR UPDATE");
                $q->execute([$cid, (int)$f['id']]);
                $row = $q->fetch();
                $cur = ($row && $row['quota_limit'] !== null)
                       ? (int)$row['quota_limit'] : (int)$f['base_included'];
                $newLimit = $cur + $units;

                $pdo->prepare("INSERT INTO company_features (company_id, feature_id, enabled, quota_limit)
                               VALUES (?, ?, 1, ?)
                               ON DUPLICATE KEY UPDATE quota_limit=VALUES(quota_limit), enabled=1")
                    ->execute([$cid, (int)$f['id'], $newLimit]);
            }

            $pdo->prepare("INSERT INTO capacity_purchases(company_id,fkey,packs,units,amount_paid,new_limit)
                           VALUES(?,?,?,?,?,?)")
                ->execute([$cid, $fkey, (int)$meta['packs'], $units,
                           (int)$pay['amount'], $newLimit ?? 0]);
        } else {
            throw new Exception('نوع خرید ناشناخته');
        }

        $pdo->prepare("UPDATE payments SET applied_at=NOW() WHERE id=?")->execute([(int)$pay['id']]);
        if ($own) $pdo->commit();
        return ['ok'=>true];

    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('PD_APPLY[fail] pay=' . $pay['id'] . ' ' . $e->getMessage());
        return ['ok'=>false, 'error'=>$e->getMessage()];
    }
}


// ───────── GET /api/payment/renew-info ─────────  renew-core-v1
// پیش‌نمایش تمدید برای مدیرکل — فقط شرکت خودش.
// چندمستاجری: cid از توکن گرفته می‌شود، نه از ورودی مرورگر.
if ($method === 'GET' && $id === 'renew-info') {
    $user = require_role('manager');
    $cid  = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $months = max(1, min(24, (int)($_GET['months'] ?? 1)));
    if (!function_exists('renew_quote')) json_error('هستهٔ تمدید در دسترس نیست', 500);

    $q = renew_quote((int)$cid, $months);
    if (empty($q['ok'])) json_error($q['error'] ?? 'محاسبه ناموفق بود', 400);

    $cfg = zb_config();
    $q['gateway_ready'] = ($cfg['enabled'] && $cfg['merchant'] !== '');
    json_success($q);
}


// ───────── POST /api/payment/quote ─────────  پیش‌نمایش قیمت
if ($method === 'POST' && $id === 'quote') {
    $user = require_role('manager');
    $cid  = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b    = get_body();
    $kind = trim((string)($b['kind'] ?? ''));
    if (!in_array($kind, PD_KINDS, true)) json_error('نوع خرید نامعتبر است');

    $q = pd_quote($kind, $b, (int)$cid);
    if (!$q['ok']) json_error($q['error']);

    json_success(['amount' => $q['amount'], 'title' => $q['title']]);
}


// ───────── POST /api/payment/buy ─────────  آغاز پرداخت مستقیم
if ($method === 'POST' && $id === 'buy') {
    $user = require_role('manager');
    $cid  = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $b    = get_body();
    $kind = trim((string)($b['kind'] ?? ''));
    if (!in_array($kind, PD_KINDS, true)) json_error('نوع خرید نامعتبر است');

    // ═══ مبلغ فقط اینجا محاسبه می‌شود — نه از مرورگر ═══
    $q = pd_quote($kind, $b, (int)$cid);
    if (!$q['ok']) json_error($q['error']);

    $cfg = zb_config();
    if (!$cfg['enabled'] || $cfg['merchant'] === '') {
        json_error('درگاه پرداخت فعال نیست. با پشتیبانی تماس بگیرید.', 503);
    }

    db()->prepare("INSERT INTO payments (company_id, license_id, amount, purpose, status, meta)
                   VALUES (?, 0, ?, ?, 'pending', ?)")
        ->execute([$cid, $q['amount'], $kind,
                   json_encode($q['meta'], JSON_UNESCAPED_UNICODE)]);
    $pid = (int) db()->lastInsertId();

    [$http, $res] = zb_post('request', [
        'merchant'    => $cfg['merchant'],
        'amount'      => $q['amount'] * 10,      // تومان → ریال
        'callbackUrl' => 'https://karasanicrm.ir/api/payment/zibal-verify',
        'description' => $q['title'] . ' — کاراسانی #' . $pid,
        'orderId'     => (string)$pid,
        'mobile'      => $user['phone'] ?? '',
    ]);

    $result  = $res['result']  ?? null;
    $trackId = $res['trackId'] ?? null;

    if ($result != 100 || !$trackId) {
        db()->prepare("UPDATE payments SET status='failed' WHERE id=?")->execute([$pid]);
        error_log('PD_BUY[request_fail] pid=' . $pid . ' result=' . $result);



        json_error(zb_error($result), 502);
    }

    db()->prepare("UPDATE payments SET authority=? WHERE id=?")->execute([$trackId, $pid]);

    json_success([
        'redirect' => 'https://gateway.zibal.ir/start/' . $trackId,
        'amount'   => $q['amount'],
        'title'    => $q['title'],
        'trackId'  => $trackId,
    ]);
}

// ───────── GET /api/payment/sms-status ─────────  اعتبار و قیمت پیامک
if ($method === 'GET' && $id === 'sms-status') {
    $user = require_role('manager');
    $cid  = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);

    $unit = max(1, (int) get_setting('sms_unit_price', 550));
    $bal  = wallet_balance((int)$cid);

    json_success([
        'unit_price' => $unit,
        'balance'    => $bal,
        'remaining'  => (int) floor($bal / $unit),
        'presets'    => [500, 1000, 2000, 5000],
    ]);
}

// ═══ sms-credit-v1 — مسیرهای اعتبار پیامک ═══
require_once __DIR__ . '/sms_routes.php';
