<?php
// ═══════════════════════════════════════════════════════════
//  پرداخت ثبت‌نام — Karasani CRM
//  در signup.php با require بارگذاری می‌شود.
//
//  اصل امنیتی: مبلغ همیشه سمت سرور از جدول bundles محاسبه
//  می‌شود. هرگز به مبلغی که مرورگر می‌فرستد اعتماد نمی‌کنیم.
// ═══════════════════════════════════════════════════════════

/**
 * محاسبهٔ مبلغ از روی بسته‌های انتخابی.
 * ورودی: آرایه‌ای از شناسه یا bkey بسته‌ها
 * خروجی: ['activation'=>int, 'monthly'=>int, 'ids'=>[], 'names'=>[]]
 */
function signup_calc_price(array $picked): array {
    // پلن پایه همیشه هست
    $q = db()->query("SELECT id, bkey, name, activation_price, monthly_price
                      FROM bundles WHERE is_active = 1");
    $all = $q->fetchAll();

    $byId  = [];
    $byKey = [];
    foreach ($all as $b) {
        $byId[(int)$b['id']]  = $b;
        $byKey[$b['bkey']]    = $b;
    }

    $chosen = [];

    // پلن پایه اجباری
    foreach ($all as $b) {
        if ($b['bkey'] === 'base' || (int)$b['id'] === 1) { $chosen[(int)$b['id']] = $b; break; }
    }

    foreach ($picked as $p) {
        $p = is_scalar($p) ? trim((string)$p) : '';
        if ($p === '') continue;
        $b = null;
        if (ctype_digit($p) && isset($byId[(int)$p]))      $b = $byId[(int)$p];
        elseif (isset($byKey[$p]))                          $b = $byKey[$p];
        if (!$b) continue;
        if ((int)($b['is_purchasable'] ?? 1) === 0 && $b['bkey'] !== 'base') continue;
        $chosen[(int)$b['id']] = $b;
    }

    $act = 0; $mon = 0; $names = [];
    foreach ($chosen as $b) {
        $act += (int)$b['activation_price'];
        $mon += (int)$b['monthly_price'];
        $names[] = $b['name'];
    }

    return [
        'activation' => $act,
        'monthly'    => $mon,
        'ids'        => array_keys($chosen),
        'names'      => $names,
    ];
}


// ───────── GET /api/signup/pay/{ref} ─────────  آغاز پرداخت (عمومی)
if ($method === 'GET' && $id === 'pay' && !empty($parts[2])) {
    $ref = preg_replace('/[^A-Za-z0-9\-]/', '', (string)$parts[2]);
    $site = 'https://karasanicrm.ir';

    $st = db()->prepare("SELECT * FROM signup_requests WHERE ref = ? LIMIT 1");
    $st->execute([$ref]);
    $r = $st->fetch();

    if (!$r) { header('Location: ' . $site . '/pay-result.html?st=notfound'); exit; }
    if ($r['status'] === 'paid' || $r['status'] === 'approved') {
        header('Location: ' . $site . '/pay-result.html?st=already&ref=' . urlencode($ref)); exit;
    }

    $amount = (int)$r['amount'];
    if ($amount < 1000) { header('Location: ' . $site . '/pay-result.html?st=badamount'); exit; }

    // تنظیمات درگاه
    $s = get_settings(['zibal_merchant', 'zibal_enabled']);
    $merchant = trim($s['zibal_merchant'] ?? '');
    $enabled  = ($s['zibal_enabled'] ?? '0') === '1';
    if (!$enabled || $merchant === '') {
        header('Location: ' . $site . '/pay-result.html?st=gateway_off&ref=' . urlencode($ref)); exit;
    }

    $ch = curl_init('https://gateway.zibal.ir/v1/request');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'merchant'    => $merchant,
            'amount'      => $amount * 10,   // تومان → ریال
            'callbackUrl' => $site . '/api/signup/pay-verify',
            'description' => 'خرید اشتراک کاراسانی — ' . $ref,
            'orderId'     => $ref,
            'mobile'      => $r['phone'],
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $j = json_decode($resp, true);

    $result  = $j['result']  ?? null;
    $trackId = $j['trackId'] ?? null;

    if ($result != 100 || !$trackId) {
        error_log('SIGNUP_PAY[request_fail] ref=' . $ref . ' result=' . $result);
        header('Location: ' . $site . '/pay-result.html?st=failed&ref=' . urlencode($ref)); exit;
    }

    db()->prepare("UPDATE signup_requests SET authority = ?, status = 'pending_pay' WHERE id = ?")
        ->execute([$trackId, $r['id']]);

    header('Location: https://gateway.zibal.ir/start/' . $trackId);
    exit;
}


// ───────── GET /api/signup/pay-verify ─────────  بازگشت از درگاه (عمومی)
if ($method === 'GET' && $id === 'pay-verify') {
    $trackId = $_GET['trackId'] ?? '';
    $success = $_GET['success'] ?? '';
    $site    = 'https://karasanicrm.ir';

    if ($trackId === '') { header('Location: ' . $site . '/pay-result.html?st=failed'); exit; }

    $st = db()->prepare("SELECT * FROM signup_requests WHERE authority = ? LIMIT 1");
    $st->execute([$trackId]);
    $r = $st->fetch();
    if (!$r) { header('Location: ' . $site . '/pay-result.html?st=notfound'); exit; }

    $ref = $r['ref'];
    if ($r['status'] === 'paid' || $r['status'] === 'approved') {
        header('Location: ' . $site . '/pay-result.html?st=ok&ref=' . urlencode($ref)); exit;
    }

    if ($success !== '1') {
        db()->prepare("UPDATE signup_requests SET status = 'canceled' WHERE id = ?")->execute([$r['id']]);
        header('Location: ' . $site . '/pay-result.html?st=canceled&ref=' . urlencode($ref)); exit;
    }

    // تأیید سمت سرور — به پارامترهای بازگشتی اعتماد نمی‌کنیم
    $s = get_settings(['zibal_merchant']);
    $ch = curl_init('https://gateway.zibal.ir/v1/verify');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'merchant' => trim($s['zibal_merchant'] ?? ''),
            'trackId'  => $trackId,
        ]),
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $j = json_decode($resp, true);
    $result = $j['result'] ?? null;

    if ($result == 100 || $result == 201) {
        // تطابق مبلغ — جلوگیری از دستکاری
        $paidRial = (int)($j['amount'] ?? 0);
        $expected = (int)$r['amount'] * 10;
        if ($paidRial > 0 && $paidRial !== $expected) {
            error_log('SIGNUP_PAY[amount_mismatch] ref=' . $ref .
                      ' expected=' . $expected . ' got=' . $paidRial);
            header('Location: ' . $site . '/pay-result.html?st=failed&ref=' . urlencode($ref)); exit;
        }

        $bankRef = $j['refNumber'] ?? null;
        db()->prepare("UPDATE signup_requests
                       SET status = 'paid', pay_ref = ?, paid_at = NOW() WHERE id = ?")
            ->execute([$bankRef, $r['id']]);

        header('Location: ' . $site . '/pay-result.html?st=ok&ref=' . urlencode($ref) .
               '&bank=' . urlencode((string)$bankRef));
        exit;
    }

    error_log('SIGNUP_PAY[verify_fail] ref=' . $ref . ' result=' . $result);
    db()->prepare("UPDATE signup_requests SET status = 'canceled' WHERE id = ?")->execute([$r['id']]);
    header('Location: ' . $site . '/pay-result.html?st=failed&ref=' . urlencode($ref));
    exit;
}
