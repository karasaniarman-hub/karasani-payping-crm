<?php
// ═══════════════════════════════════════════════════════════
//  اعتبار پیامک تعدادی — Karasani CRM
//
//  اصل: اعتبار بر حسب «تعداد پیامک» است نه تومان.
//  خرید مستقیم از درگاه؛ هیچ کیف پول واسطی نیست.
// ═══════════════════════════════════════════════════════════

/** اعتبار فعلی — تعداد پیامک */
function sms_balance(int $cid): int {
    $q = db()->prepare("SELECT balance FROM sms_credit WHERE company_id = ?");
    $q->execute([$cid]);
    $v = $q->fetchColumn();
    return $v === false ? 0 : (int)$v;
}


/** وضعیت کامل اعتبار */
function sms_status(int $cid): array {
    $q = db()->prepare("SELECT balance, total_bought, total_used FROM sms_credit
                        WHERE company_id = ?");
    $q->execute([$cid]);
    $r = $q->fetch() ?: ['balance' => 0, 'total_bought' => 0, 'total_used' => 0];

    $low = (int) get_setting('sms_low_threshold', 20);
    return [
        'balance'    => (int)$r['balance'],
        'bought'     => (int)$r['total_bought'],
        'used'       => (int)$r['total_used'],
        'unit_price' => (int) get_setting('sms_unit_price', 550),
        'low'        => (int)$r['balance'] <= $low,
        'threshold'  => $low,
        'empty'      => (int)$r['balance'] <= 0,
    ];
}


/**
 * مصرف یک یا چند پیامک.
 * @return bool  اگر اعتبار کافی نباشد false و پیامک ارسال نمی‌شود
 */
function sms_consume(int $cid, int $qty = 1, string $reason = 'send'): bool {
    if ($qty < 1) return true;

    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();

    try {
        $pdo->prepare("INSERT INTO sms_credit (company_id, balance)
                       VALUES (?, 0) ON DUPLICATE KEY UPDATE company_id = company_id")
            ->execute([$cid]);

        $lk = $pdo->prepare("SELECT balance FROM sms_credit
                             WHERE company_id = ? FOR UPDATE");
        $lk->execute([$cid]);
        $bal = (int)$lk->fetchColumn();

        if ($bal < $qty) {
            if ($own) $pdo->rollBack();
            return false;
        }

        $new = $bal - $qty;
        $pdo->prepare("UPDATE sms_credit
                       SET balance = ?, total_used = total_used + ?
                       WHERE company_id = ?")
            ->execute([$new, $qty, $cid]);

        $pdo->prepare("INSERT INTO sms_credit_log
                       (company_id, qty, balance_after, reason)
                       VALUES (?,?,?,?)")
            ->execute([$cid, -$qty, $new, $reason]);

        if ($own) $pdo->commit();

        // هشدار کم‌بودن اعتبار
        sms_check_low($cid, $new);
        return true;

    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('SMS_CONSUME[fail] cid=' . $cid . ' ' . $e->getMessage());
        return false;
    }
}


/** افزودن اعتبار پس از پرداخت موفق */
function sms_add(int $cid, int $qty, ?int $paymentId = null,
                 ?int $amount = null, ?int $by = null): bool {
    if ($qty < 1) return false;

    $pdo = db();
    try {
        $pdo->prepare("INSERT INTO sms_credit (company_id, balance, total_bought)
                       VALUES (?,?,?)
                       ON DUPLICATE KEY UPDATE
                         balance = balance + VALUES(balance),
                         total_bought = total_bought + VALUES(total_bought),
                         low_notified_at = NULL")
            ->execute([$cid, $qty, $qty]);

        $bal = sms_balance($cid);
        $pdo->prepare("INSERT INTO sms_credit_log
                       (company_id, qty, balance_after, reason, payment_id, amount_paid, created_by)
                       VALUES (?,?,?,'purchase',?,?,?)")
            ->execute([$cid, $qty, $bal, $paymentId, $amount, $by]);

        return true;
    } catch (Exception $e) {
        error_log('SMS_ADD[fail] cid=' . $cid . ' ' . $e->getMessage());
        return false;
    }
}


/** هشدار وقتی اعتبار کم می‌شود — حداکثر روزی یک بار */
function sms_check_low(int $cid, int $balance): void {
    $th = (int) get_setting('sms_low_threshold', 20);
    if ($balance > $th) return;

    $q = db()->prepare("SELECT low_notified_at FROM sms_credit WHERE company_id = ?");
    $q->execute([$cid]);
    $last = $q->fetchColumn();

    // اگر امروز اعلان داده شده، تکرار نشود
    if ($last && strtotime($last) > time() - 86400) return;

    db()->prepare("UPDATE sms_credit SET low_notified_at = NOW() WHERE company_id = ?")
        ->execute([$cid]);

    // پیامک هشدار به مدیرکل — از اعتبار کم نمی‌شود
    $m = db()->prepare("SELECT phone, full_name FROM users
                        WHERE company_id = ? AND role = 'manager' AND status = 'active'
                        ORDER BY id LIMIT 1");
    $m->execute([$cid]);
    $mgr = $m->fetch();

    if ($mgr && !empty($mgr['phone']) && function_exists('homa_send_sms')) {
        $txt = $balance <= 0
            ? 'اعتبار پیامک شما تمام شد. برای ادامهٔ ارسال، از پنل مدیرکل شارژ کنید.'
            : 'اعتبار پیامک شما به ' . $balance . ' عدد رسید. لطفاً شارژ کنید.';
        try { homa_send_sms($mgr['phone'], $txt); } catch (Exception $e) {}
    }

    error_log('SMS_LOW cid=' . $cid . ' balance=' . $balance);
}


/** محاسبهٔ مبلغ خرید — همیشه سمت سرور */
function sms_quote(int $qty): array {
    $min  = max(1, (int) get_setting('sms_min_purchase', 100));
    $unit = max(1, (int) get_setting('sms_unit_price', 550));

    if ($qty < $min) return ['ok' => false, 'error' => 'حداقل خرید ' . $min . ' پیامک است'];
    if ($qty > 500000) return ['ok' => false, 'error' => 'حداکثر ۵۰۰٬۰۰۰ پیامک در هر خرید'];

    return [
        'ok'     => true,
        'qty'    => $qty,
        'unit'   => $unit,
        'amount' => $qty * $unit,
    ];
}
