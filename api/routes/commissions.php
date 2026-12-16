<?php
// ═══════════════════════════════════════════════════════════
//  commissions.php — پورسانت ویزیتورها   (commission-fix-v1)
//
//  چرا بازنویسی شد
//    نسخهٔ پیشین هفت ستون می‌خواند که در جدول وجود ندارند
//    (base_rate, target_amount, target_rate, status,
//     payment_period, custom_days). چهار مسیر از هفت مسیر با
//     خطای «Unknown column» می‌شکستند، پس محاسبهٔ پورسانت
//     هرگز کار نکرده بود.
//
//    ضمناً سه مسیر با WHERE id=? بدون قید company_id کار
//    می‌کردند: حسابدار یک مستاجر می‌توانست پورسانت مستاجر
//    دیگر را ببیند یا پرداخت‌شده علامت بزند.
//
//  مدل پورسانت (تصمیم کارفرما)
//    ساده: نوع (درصد یا مبلغ ثابت) و مقدار. هدف فروش حذف شد؛
//    پاداش از راه users.commission_factor داده می‌شود که ضریبی
//    روی پورسانت محاسبه‌شده اعمال می‌کند.
//
//  پایهٔ پورسانت (users.commission_base)
//    invoice   = مجموع فاکتورهای دوره
//    collected = مجموع وصولی‌های همان فاکتورها
//    وصولی «پرداخت کلی» بدون فاکتور در محاسبه نمی‌آید، چون
//    معلوم نیست بابت کدام فاکتور و کدام ویزیتور است.
//
//  چندمستاجری: هر کوئری قید company_id دارد، بی‌استثنا.
// ═══════════════════════════════════════════════════════════

if (!function_exists('cm_read')) {
    /** خواندن پورسانت: مدیرکل، سرپرست فروش و حسابدار */
    function cm_read() {
        return require_role('manager', 'marketing', 'accountant', 'superadmin');
    }
    /** تعریف قانون و محاسبه: سرپرست فروش و مدیرکل */
    function cm_manage() {
        return require_role('manager', 'marketing', 'superadmin');
    }
    /** پرداخت: حسابدار و مدیرکل */
    function cm_pay() {
        return require_role('accountant', 'manager', 'superadmin');
    }
    function cm_cid($u) {
        $cid = (int)($u['cid'] ?? 0);
        if (!$cid) json_error('شرکت یافت نشد', 404);
        return $cid;
    }
}


// ───────── GET /api/commissions ─────────  فهرست دوره‌ها
if ($method === 'GET' && !$id) {
    $u   = cm_read();
    $cid = cm_cid($u);
    $month  = trim((string)($_GET['month'] ?? ''));
    $userId = (int)($_GET['user_id'] ?? 0);
    $status = trim((string)($_GET['status'] ?? ''));

    $sql = "SELECT vc.*, u.full_name AS visitor_name, u.phone AS visitor_phone,
                   u.commission_base, u.commission_factor,
                   a.full_name AS approved_by_name,
                   cp.paid_at, cp.payment_type, cp.reference AS payment_ref,
                   pb.full_name AS paid_by_name
            FROM visitor_commissions vc
            LEFT JOIN users u ON u.id = vc.user_id
            LEFT JOIN users a ON a.id = vc.approved_by
            LEFT JOIN commission_payments cp
                   ON cp.commission_id = vc.id AND cp.company_id = vc.company_id
            LEFT JOIN users pb ON pb.id = cp.paid_by
            WHERE vc.company_id = ?";
    $params = [$cid];

    if ($userId) { $sql .= " AND vc.user_id = ?"; $params[] = $userId; }
    if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month)) {
        $sql .= " AND DATE_FORMAT(vc.period_start, '%Y-%m') = ?"; $params[] = $month;
    }
    if (in_array($status, ['pending', 'approved', 'paid'], true)) {
        $sql .= " AND vc.status = ?"; $params[] = $status;
    }
    $sql .= " ORDER BY vc.period_start DESC, vc.id DESC";

    $q = db()->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll();

    $sum = ['pending' => 0, 'approved' => 0, 'paid' => 0];
    foreach ($rows as $r) {
        $s = $r['status'] ?? 'pending';
        if (isset($sum[$s])) $sum[$s] += (int)$r['total_amount'];
    }
    json_success(['commissions' => $rows, 'count' => count($rows), 'totals' => $sum]);
}


// ───────── GET /api/commissions/rules ─────────
if ($method === 'GET' && $id === 'rules') {
    $u   = cm_read();
    $cid = cm_cid($u);

    // همهٔ ویزیتورهای فعال، همراه قانونشان اگر دارند
    $q = db()->prepare("SELECT us.id AS user_id, us.full_name AS visitor_name,
                               us.phone, us.commission_base, us.commission_factor,
                               cr.id AS rule_id, cr.type, cr.value, cr.min_amount
                        FROM users us
                        LEFT JOIN commission_rules cr
                               ON cr.user_id = us.id AND cr.company_id = us.company_id
                        WHERE us.company_id = ? AND us.role = 'visitor' AND us.status = 'active'
                        ORDER BY us.full_name");
    $q->execute([$cid]);
    json_success(['rules' => $q->fetchAll()]);
}


// ───────── POST /api/commissions/rules ─────────
if ($method === 'POST' && $id === 'rules') {
    $u   = cm_manage();
    $cid = cm_cid($u);
    $b   = get_body();

    $uid = (int)($b['user_id'] ?? 0);
    if (!$uid) json_error('ویزیتور الزامی است');

    // ویزیتور باید متعلق به همین شرکت باشد
    $v = db()->prepare("SELECT id FROM users
                        WHERE id = ? AND company_id = ? AND role = 'visitor' LIMIT 1");
    $v->execute([$uid, $cid]);
    if (!$v->fetch()) json_error('ویزیتور یافت نشد', 404);

    $type = trim((string)($b['type'] ?? 'percent'));
    if (!in_array($type, ['percent', 'fixed'], true)) json_error('نوع پورسانت نامعتبر است');

    $val = (float)($b['value'] ?? 0);
    if ($val < 0) json_error('مقدار نمی‌تواند منفی باشد');
    if ($type === 'percent' && $val > 100) json_error('درصد نمی‌تواند بیش از ۱۰۰ باشد');

    $min = max(0, (int)($b['min_amount'] ?? 0));

    // جدول کلید یکتا روی (company_id,user_id) ندارد، پس دستی
    $e = db()->prepare("SELECT id FROM commission_rules
                        WHERE company_id = ? AND user_id = ? LIMIT 1");
    $e->execute([$cid, $uid]);
    $rid = $e->fetchColumn();

    if ($rid) {
        db()->prepare("UPDATE commission_rules SET type = ?, value = ?, min_amount = ?
                       WHERE id = ? AND company_id = ?")
            ->execute([$type, $val, $min, (int)$rid, $cid]);
    } else {
        db()->prepare("INSERT INTO commission_rules (company_id, user_id, type, value, min_amount)
                       VALUES (?,?,?,?,?)")
            ->execute([$cid, $uid, $type, $val, $min]);
        $rid = db()->lastInsertId();
    }

    // پایهٔ پورسانت روی خود کاربر نگه داشته می‌شود
    $base = trim((string)($b['commission_base'] ?? ''));
    if (in_array($base, ['invoice', 'collected'], true)) {
        db()->prepare("UPDATE users SET commission_base = ? WHERE id = ? AND company_id = ?")
            ->execute([$base, $uid, $cid]);
    }
    $factor = $b['commission_factor'] ?? null;
    if ($factor !== null && $factor !== '') {
        $f = (float)$factor;
        if ($f < 0 || $f > 9.99) json_error('ضریب پاداش باید بین ۰ تا ۹.۹۹ باشد');
        db()->prepare("UPDATE users SET commission_factor = ? WHERE id = ? AND company_id = ?")
            ->execute([$f, $uid, $cid]);
    }

    json_success(['id' => (int)$rid], 'قانون پورسانت ذخیره شد');
}


// ───────── POST /api/commissions/calculate ─────────
if ($method === 'POST' && $id === 'calculate') {
    $u   = cm_manage();
    $cid = cm_cid($u);
    $b   = get_body();

    $uid   = (int)($b['user_id'] ?? 0);
    $start = trim((string)($b['period_start'] ?? date('Y-m-01')));
    $end   = trim((string)($b['period_end']   ?? date('Y-m-t')));
    if (!$uid) json_error('ویزیتور الزامی است');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end))
        json_error('بازهٔ زمانی نامعتبر است');
    if ($start > $end) json_error('شروع دوره بعد از پایان آن است');

    $v = db()->prepare("SELECT id, full_name, commission_base, commission_factor
                        FROM users WHERE id = ? AND company_id = ? AND role = 'visitor' LIMIT 1");
    $v->execute([$uid, $cid]);
    $vis = $v->fetch();
    if (!$vis) json_error('ویزیتور یافت نشد', 404);

    $r = db()->prepare("SELECT type, value, min_amount FROM commission_rules
                        WHERE company_id = ? AND user_id = ? LIMIT 1");
    $r->execute([$cid, $uid]);
    $rule = $r->fetch();
    if (!$rule) json_error('قانون پورسانتی برای این ویزیتور تعریف نشده است', 404);

    $base = $vis['commission_base'] ?? 'invoice';

    if ($base === 'collected') {
        // مبنای وصولی: فقط وصولی‌هایی که به فاکتور مشخصی گره خورده‌اند.
        // «پرداخت کلی» بدون فاکتور شمرده نمی‌شود، چون معلوم نیست بابت
        // کدام فاکتور و در نتیجه کدام ویزیتور است.
        // چک برگشتی هم وصولی حساب نمی‌شود.
        $s = db()->prepare("SELECT COALESCE(SUM(st.amount), 0)
                            FROM settlements st
                            JOIN orders o ON o.id = st.order_id AND o.company_id = st.company_id
                            WHERE st.company_id = ? AND o.user_id = ?
                              AND st.paid_at BETWEEN ? AND ?
                              AND NOT (st.method = 'check' AND st.check_status = 'bounced')");
        $s->execute([$cid, $uid, $start, $end]);
    } else {
        $s = db()->prepare("SELECT COALESCE(SUM(final_amount), 0)
                            FROM orders
                            WHERE company_id = ? AND user_id = ?
                              AND status IN ('confirmed', 'delivered')
                              AND DATE(created_at) BETWEEN ? AND ?");
        $s->execute([$cid, $uid, $start, $end]);
    }
    $total = (int)$s->fetchColumn();

    // حداقل فروش برای تعلق پورسانت
    $min = (int)($rule['min_amount'] ?? 0);
    $below = ($min > 0 && $total < $min);

    if ($below) {
        $amount = 0; $rate = 0;
    } elseif ($rule['type'] === 'fixed') {
        $amount = (int)round((float)$rule['value']);
        $rate   = 0;
    } else {
        $rate   = (float)$rule['value'];
        $amount = (int)round($total * $rate / 100);
    }

    // ضریب پاداش سرپرست فروش
    $factor = (float)($vis['commission_factor'] ?? 1);
    if ($factor <= 0) $factor = 1;
    $amount = (int)round($amount * $factor);

    // دورهٔ تکراری به‌روزرسانی می‌شود، نه دوباره ساخته
    $e = db()->prepare("SELECT id, bonus_amount, status FROM visitor_commissions
                        WHERE company_id = ? AND user_id = ? AND period_start = ? AND period_end = ?
                        LIMIT 1");
    $e->execute([$cid, $uid, $start, $end]);
    $prev = $e->fetch();

    if ($prev && $prev['status'] === 'paid')
        json_error('این دوره پرداخت شده است و دوباره محاسبه نمی‌شود', 409);

    $bonus = (int)($prev['bonus_amount'] ?? 0);

    if ($prev) {
        db()->prepare("UPDATE visitor_commissions
                       SET total_sales = ?, commission_rate = ?, commission_amount = ?,
                           total_amount = ? + bonus_amount
                       WHERE id = ? AND company_id = ?")
            ->execute([$total, $rate, $amount, $amount, (int)$prev['id'], $cid]);
        $cmid = (int)$prev['id'];
    } else {
        db()->prepare("INSERT INTO visitor_commissions
                (company_id, user_id, period_start, period_end,
                 total_sales, commission_rate, commission_amount, total_amount)
                VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$cid, $uid, $start, $end, $total, $rate, $amount, $amount]);
        $cmid = (int)db()->lastInsertId();
    }

    json_success([
        'id'                => $cmid,
        'visitor_name'      => $vis['full_name'],
        'base'              => $base,
        'total_sales'       => $total,
        'commission_rate'   => $rate,
        'commission_type'   => $rule['type'],
        'commission_factor' => $factor,
        'commission_amount' => $amount,
        'bonus_amount'      => $bonus,
        'total_amount'      => $amount + $bonus,
        'below_min'         => $below,
        'min_amount'        => $min,
        'period_start'      => $start,
        'period_end'        => $end,
    ], $below ? 'فروش دوره کمتر از حداقل تعیین‌شده است — پورسانت صفر' : 'پورسانت محاسبه شد');
}


// ───────── PUT /api/commissions/{id}/approve ─────────
if ($method === 'PUT' && $id && ($parts[2] ?? '') === 'approve') {
    $u   = cm_manage();
    $cid = cm_cid($u);
    $b   = get_body();
    $cmid = (int)$id;

    $q = db()->prepare("SELECT id, commission_amount, status FROM visitor_commissions
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $q->execute([$cmid, $cid]);
    $row = $q->fetch();
    if (!$row) json_error('پورسانت یافت نشد', 404);
    if ($row['status'] === 'paid') json_error('این پورسانت پرداخت شده است', 409);

    $bonus = (int)($b['bonus_amount'] ?? 0);
    if ($bonus < 0) json_error('پاداش نمی‌تواند منفی باشد');
    $total = (int)$row['commission_amount'] + $bonus;

    db()->prepare("UPDATE visitor_commissions
                   SET bonus_amount = ?, bonus_note = ?, total_amount = ?,
                       status = 'approved', approved_by = ?, approved_at = NOW()
                   WHERE id = ? AND company_id = ?")
        ->execute([$bonus, trim((string)($b['bonus_note'] ?? '')) ?: null,
                   $total, (int)($u['uid'] ?? 0), $cmid, $cid]);

    json_success(['id' => $cmid, 'total_amount' => $total], 'پورسانت تأیید شد');
}


// ───────── POST /api/commissions/{id}/pay ─────────
if ($method === 'POST' && $id && ($parts[2] ?? '') === 'pay') {
    $u   = cm_pay();
    $cid = cm_cid($u);
    $b   = get_body();
    $cmid = (int)$id;

    // قید company_id — بدون آن، یک مستاجر پورسانت مستاجر دیگر را
    // پرداخت‌شده علامت می‌زد
    $q = db()->prepare("SELECT id, user_id, total_amount, status
                        FROM visitor_commissions
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $q->execute([$cmid, $cid]);
    $c = $q->fetch();
    if (!$c) json_error('پورسانت یافت نشد', 404);
    if ($c['status'] === 'paid')     json_error('این پورسانت قبلاً پرداخت شده است', 409);
    if ($c['status'] !== 'approved') json_error('پورسانت هنوز تأیید نشده است', 409);

    $ptype = trim((string)($b['payment_type'] ?? 'transfer'));
    if (!in_array($ptype, ['cash', 'transfer', 'check'], true))
        json_error('نوع پرداخت نامعتبر است');

    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO commission_payments
                (company_id, commission_id, user_id, amount, payment_type, reference, note, paid_by)
                VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$cid, $cmid, (int)$c['user_id'], (int)$c['total_amount'], $ptype,
                       trim((string)($b['reference'] ?? '')) ?: null,
                       trim((string)($b['note'] ?? '')) ?: null,
                       (int)($u['uid'] ?? 0)]);

        $pdo->prepare("UPDATE visitor_commissions SET status = 'paid'
                       WHERE id = ? AND company_id = ?")
            ->execute([$cmid, $cid]);
        if ($own) $pdo->commit();
    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('CM[pay_fail] cid=' . $cid . ' id=' . $cmid . ' ' . $e->getMessage());
        json_error('ثبت پرداخت ناموفق بود', 500);
    }

    // ═══ accounting-auto-v1 ═══
    // سند در لحظهٔ پرداخت خورده می‌شود نه محاسبه — محاسبه ممکن است
    // بازنگری شود ولی پرداخت یک‌بار است. هر ویزیتور سند جدا می‌گیرد.
    $__f = __DIR__ . '/../acc_auto.php';
    if (is_file($__f)) {
        require_once $__f;
        if (function_exists('acc_auto_commission_paid'))
            acc_auto_commission_paid($cid, $cmid, (int)($u['uid'] ?? 0));
    }

    json_success(['id' => $cmid, 'amount' => (int)$c['total_amount']], 'پرداخت ثبت شد');
}


// ───────── GET /api/commissions/{id} ─────────
if ($method === 'GET' && $id && empty($parts[2])) {
    $u   = cm_read();
    $cid = cm_cid($u);
    $cmid = (int)$id;

    $q = db()->prepare("SELECT vc.*, u.full_name AS visitor_name, u.phone AS visitor_phone,
                               u.commission_base, u.commission_factor,
                               a.full_name AS approved_by_name
                        FROM visitor_commissions vc
                        LEFT JOIN users u ON u.id = vc.user_id
                        LEFT JOIN users a ON a.id = vc.approved_by
                        WHERE vc.id = ? AND vc.company_id = ? LIMIT 1");
    $q->execute([$cmid, $cid]);
    $c = $q->fetch();
    if (!$c) json_error('پورسانت یافت نشد', 404);

    $p = db()->prepare("SELECT cp.*, pb.full_name AS paid_by_name
                        FROM commission_payments cp
                        LEFT JOIN users pb ON pb.id = cp.paid_by
                        WHERE cp.commission_id = ? AND cp.company_id = ? LIMIT 1");
    $p->execute([$cmid, $cid]);
    $c['payment'] = $p->fetch() ?: null;

    json_success(['commission' => $c]);
}


json_error('مسیر یافت نشد', 404);
