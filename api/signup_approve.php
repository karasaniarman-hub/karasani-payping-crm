<?php
// ═══════════════════════════════════════════════════════════
//  تأیید درخواست ثبت‌نام و ساخت خودکار شرکت
//  در signup.php با require بارگذاری می‌شود.
// ═══════════════════════════════════════════════════════════

// ───────── POST /api/signup/{id}/approve ─────────  (سوپرادمین)
if ($method === 'POST' && $id && ctype_digit((string)$id) && ($parts[2] ?? '') === 'approve') {
    require_role('superadmin');

    $rq = db()->prepare("SELECT * FROM signup_requests WHERE id = ? LIMIT 1");
    $rq->execute([(int)$id]);
    $r = $rq->fetch();
    if (!$r) json_error('درخواست یافت نشد', 404);

    if ($r['status'] === 'approved') {
        json_error('این درخواست قبلاً تأیید شده است (شرکت #' . $r['company_id'] . ')');
    }
    if ($r['status'] !== 'paid') {
        json_error('فقط درخواست‌های پرداخت‌شده قابل تأیید هستند. وضعیت فعلی: ' . $r['status']);
    }

    $slug = $r['slug'];
    if (!$slug) json_error('آدرس اختصاصی ثبت نشده است');

    // بررسی دوبارهٔ یکتایی (ممکن است در فاصلهٔ پرداخت تا تأیید گرفته شده باشد)
    $dup = db()->prepare("SELECT id FROM companies WHERE slug = ? LIMIT 1");
    $dup->execute([$slug]);
    if ($dup->fetchColumn()) {
        json_error('آدرس «' . $slug . '» اکنون در اختیار شرکت دیگری است. ابتدا آن را تغییر دهید.');
    }

    $type   = $r['company_type'] === 'real' ? 'real' : 'legal';
    $mobile = $type === 'legal' ? $r['ceo_mobile'] : $r['phone'];
    if (!$mobile) json_error('شماره موبایل مدیر ثبت نشده است');

    $manager_name = $type === 'legal'
        ? ($r['ceo_name'] ?: $r['manager_name'])
        : ($r['manager_name'] ?: $r['company_name']);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // ── ۱) شرکت ──
        $pdo->prepare("INSERT INTO companies
            (name, slug, type, national_id, company_national_id, economic_code, reg_number,
             ceo_name, ceo_national_id, ceo_mobile, phone, email, address, postal_code,
             lat, lng, color, status, sub_status)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'active', 'active')")
            ->execute([
                $r['company_name'],
                $slug,
                $type,
                $type === 'real'  ? $r['national_id']         : null,
                $type === 'legal' ? $r['company_national_id'] : null,
                $type === 'legal' ? $r['economic_code']       : null,
                $type === 'legal' ? $r['reg_number']          : null,
                $type === 'legal' ? $r['ceo_name']            : null,
                $type === 'legal' ? $r['ceo_national_id']     : null,
                $type === 'legal' ? $r['ceo_mobile']          : null,
                $r['phone'],
                $r['email'],
                $r['address'],
                $r['postal_code'],
                $r['lat'],
                $r['lng'],
                '#10B981',
            ]);
        $cid = (int)$pdo->lastInsertId();

        // ── ۲) مدیرکل ──
        $username = $slug . '_manager';
        $u = $pdo->prepare("SELECT 1 FROM users WHERE username = ? LIMIT 1");
        $u->execute([$username]);
        if ($u->fetchColumn()) $username .= '_' . $cid;

        $pdo->prepare("INSERT INTO users
            (company_id, username, password, full_name, phone, email, role, status)
            VALUES (?,?,?,?,?,?, 'manager', 'active')")
            ->execute([
                $cid,
                $username,
                password_hash(bin2hex(random_bytes(12)), PASSWORD_BCRYPT),  // ورود با پیامک
                $manager_name,
                $mobile,
                $r['email'],
            ]);
        $uid = (int)$pdo->lastInsertId();

        // ── ۳) فعال‌سازی بسته‌های خریداری‌شده ──
        $ids = json_decode((string)$r['modules'], true);
        if (!is_array($ids)) $ids = [];

        // پلن پایه همیشه فعال باشد
        $base = $pdo->query("SELECT id FROM bundles WHERE bkey='base' OR id=1 LIMIT 1")->fetchColumn();
        if ($base) $ids[] = (int)$base;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        $insB = $pdo->prepare("INSERT INTO company_bundles
            (company_id, bundle_id, status, activated_at, expires_at)
            VALUES (?, ?, 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY))
            ON DUPLICATE KEY UPDATE status='active'");
        foreach ($ids as $bid) $insB->execute([$cid, $bid]);

        // ── ۴) قابلیت‌های همان بسته‌ها ──
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $fq = $pdo->prepare("SELECT DISTINCT feature_id FROM bundle_features WHERE bundle_id IN ($ph)");
            $fq->execute($ids);
            $insF = $pdo->prepare("INSERT INTO company_features
                (company_id, feature_id, enabled, activated_at)
                VALUES (?, ?, 1, NOW())
                ON DUPLICATE KEY UPDATE enabled=1");
            foreach ($fq->fetchAll() as $row) $insF->execute([$cid, (int)$row['feature_id']]);
        }

        // ── ۵) لایسنس (در صورت وجود پلن) ──
        // ═══ no-plans-v1 — لایسنس بدون پلن ═══
        try {
            $days = max(1, (int) get_setting('license_period_days', 30));
            $mx   = max(1, (int) get_setting('license_max_users', 50));
            $key  = 'KCR-' . strtoupper(bin2hex(random_bytes(4))) . '-' . strtoupper(bin2hex(random_bytes(4)));
            $pdo->prepare("INSERT INTO licenses
                (company_id, plan_id, license_key, max_users, starts_at, expires_at)
                VALUES (?, NULL, ?, ?, NOW(), ?)")
                ->execute([$cid, $key, $mx,
                           date('Y-m-d H:i:s', strtotime('+' . $days . ' days'))]);
        } catch (Exception $e) {
            error_log('APPROVE[license_skip] ' . $e->getMessage());
        }

        // ── ۶) به‌روزرسانی درخواست ──
        $pdo->prepare("UPDATE signup_requests SET status='approved', company_id=? WHERE id=?")
            ->execute([$cid, (int)$id]);

        $pdo->commit();

    } catch (Exception $e) {
        $pdo->rollBack();
        error_log('APPROVE[fail] req=' . $id . ' ' . $e->getMessage());
        json_error('ساخت شرکت ناموفق بود: ' . $e->getMessage(), 500);
    }

    // ── ۷) پیامک اطلاع‌رسانی (خارج از تراکنش) ──
    $sms = ['sent' => false, 'error' => null];
    try {
        require_once __DIR__ . '/homa_sms.php';
        $link = 'karasanicrm.ir/' . $slug;
        $txt  = 'پنل کاراسانی شما فعال شد.' . "\n"
              . 'آدرس ورود: ' . $link . "\n"
              . 'ورود با همین شماره و کد پیامکی.';
        $res  = homa_send_sms($mobile, $txt);
        $sms['sent']  = $res['ok'];
        $sms['error'] = $res['error'] ?? null;
    } catch (Exception $e) {
        $sms['error'] = $e->getMessage();
    }

    json_success([
        'company_id' => $cid,
        'slug'       => $slug,
        'username'   => $username,
        'user_id'    => $uid,
        'bundles'    => count($ids),
        'login_url'  => 'https://karasanicrm.ir/' . $slug,
        'sms'        => $sms,
    ], 'شرکت ساخته شد و پنل فعال گردید');
}


// ───────── POST /api/signup/{id}/reject ─────────  (سوپرادمین)
if ($method === 'POST' && $id && ctype_digit((string)$id) && ($parts[2] ?? '') === 'reject') {
    require_role('superadmin');
    $b = get_body();
    $note = mb_substr(trim((string)($b['note'] ?? '')), 0, 500);

    $rq = db()->prepare("SELECT * FROM signup_requests WHERE id = ? LIMIT 1");
    $rq->execute([(int)$id]);
    $r = $rq->fetch();
    if (!$r) json_error('درخواست یافت نشد', 404);
    if ($r['status'] === 'approved') json_error('این درخواست تأیید شده و قابل رد نیست');

    // اگر پرداخت شده، وضعیت «بازگشت وجه» می‌شود تا پیگیری شود
    $new = ($r['status'] === 'paid') ? 'refunded' : 'rejected';

    db()->prepare("UPDATE signup_requests SET status=?, note=? WHERE id=?")
        ->execute([$new, $note ?: null, (int)$id]);

    json_success(['status' => $new],
        $new === 'refunded'
            ? 'درخواست رد شد. وجه پرداختی باید ظرف ۷ روز کاری بازگردانده شود.'
            : 'درخواست رد شد');
}
