<?php
// ═══════════════════════════════════════════════════════════
//  renew-core-v1 — هستهٔ مشترک تمدید اشتراک
//
//  دو مسیر از این هسته استفاده می‌کنند:
//    · سوپرادمین  → تمدید اداری، بدون درگاه
//    · مدیرکل مستاجر → تمدید با پرداخت از درگاه
//
//  سیاست قیمت دو اهرم دارد و سوپرادمین بین آنها جابه‌جا می‌کند:
//    · bundles.monthly_price          → شارژ دوره‌ای
//    · support_annual_percent         → پشتیبانی سالانه (درصدی از قیمت روز)
//  با صفر شدن هرکدام، آن جزء خودکار از فاکتور حذف می‌شود.
//
//  چندمستاجری: همهٔ کوئری‌ها به company_id مقیدند.
// ═══════════════════════════════════════════════════════════

if (!function_exists('renew_active_bundles')) {
    /** بسته‌های فعال یک شرکت با قیمت روزشان */
    function renew_active_bundles(int $cid): array {
        $st = db()->prepare(
            "SELECT b.id, b.bkey, b.name, b.category,
                    b.activation_price, b.monthly_price,
                    cb.status AS cb_status, cb.expires_at AS cb_expires
             FROM company_bundles cb
             JOIN bundles b ON b.id = cb.bundle_id
             WHERE cb.company_id = ? AND b.is_active = 1
             ORDER BY FIELD(b.category,'base','operational','service'), b.sort_order, b.id");
        $st->execute([$cid]);
        return $st->fetchAll();
    }
}

if (!function_exists('renew_quote')) {
    /**
     * محاسبهٔ مبلغ تمدید — تنها منبع معتبر قیمت.
     * مرورگر فقط تعداد ماه را می‌گوید، نه مبلغ را.
     *
     * @return array{ok:bool, amount:int, months:int, monthly_part:int,
     *               support_part:int, bundles:array, current_expires:?string,
     *               new_expires:string, support_due:bool, error?:string}
     */
    function renew_quote(int $cid, int $months): array {
        $months = (int)$months;
        if ($months < 1 || $months > 24)
            return ['ok' => false, 'error' => 'مدت تمدید باید بین ۱ تا ۲۴ ماه باشد'];

        $c = db()->prepare("SELECT id, name FROM companies WHERE id = ? LIMIT 1");
        $c->execute([$cid]);
        $comp = $c->fetch();
        if (!$comp) return ['ok' => false, 'error' => 'شرکت یافت نشد'];

        $bundles = renew_active_bundles($cid);

        // ── جزء ۱: شارژ دوره‌ای ──
        $monthlySum = 0;
        foreach ($bundles as $b) $monthlySum += (int)$b['monthly_price'];
        $monthlyPart = $monthlySum * $months;

        // ── جزء ۲: پشتیبانی سالانه ──
        // درصدی از قیمت روز بسته‌ها، به نسبت مدت تمدید سرشکن می‌شود.
        // اینطوری تمدید ۱۲ ماهه دقیقاً یک دورهٔ کامل پشتیبانی است.
        $pct         = (int) get_setting('support_annual_percent', 0);
        $activSum    = 0;
        foreach ($bundles as $b) $activSum += (int)$b['activation_price'];
        $supportPart = (int) round($activSum * $pct / 100 * $months / 12);

        // ── تاریخ‌ها ──
        $info    = subscription_info($cid);
        $curExp  = $info['expires_at'] ?? null;
        $baseTs  = ($curExp && strtotime($curExp) > time()) ? strtotime($curExp) : time();
        $newExp  = date('Y-m-d H:i:s', strtotime('+' . $months . ' month', $baseTs));

        return [
            'ok'              => true,
            'company_name'    => $comp['name'],
            'months'          => $months,
            'monthly_sum'     => $monthlySum,
            'monthly_part'    => $monthlyPart,
            'support_percent' => $pct,
            'support_base'    => $activSum,
            'support_part'    => $supportPart,
            'amount'          => $monthlyPart + $supportPart,
            'bundles'         => array_map(fn($b) => [
                'bkey'       => $b['bkey'],
                'name'       => $b['name'],
                'category'   => $b['category'],
                'monthly'    => (int)$b['monthly_price'],
                'activation' => (int)$b['activation_price'],
                'status'     => $b['cb_status'],
                'expires_at' => $b['cb_expires'],
            ], $bundles),
            'current_expires' => $curExp,
            'new_expires'     => $newExp,
            'phase'           => $info['phase'] ?? null,
            'days_left'       => $info['days_left'] ?? null,
            'annual_due_at'   => $info['annual_due_at'] ?? null,
        ];
    }
}

if (!function_exists('renew_apply')) {
    /**
     * اعمال تمدید — هر سه جدول را با یک تاریخ هماهنگ جلو می‌برد.
     * بدون این هماهنگی، لایسنس تازه می‌شود ولی بسته‌های خریداری‌شده
     * منقضی می‌مانند (باگی که تا امروز وجود داشت).
     *
     * @param string $source 'admin' یا 'gateway'
     */
    function renew_apply(int $cid, int $months, ?int $payId, int $byUser, string $source = 'admin'): array {
        $months = (int)$months;
        if ($months < 1 || $months > 24)
            return ['ok' => false, 'error' => 'مدت تمدید نامعتبر است'];

        $c = db()->prepare("SELECT id FROM companies WHERE id = ? LIMIT 1");
        $c->execute([$cid]);
        if (!$c->fetchColumn()) return ['ok' => false, 'error' => 'شرکت یافت نشد'];

        // تاریخ پایه: اگر اشتراک هنوز نگذشته، از انقضای فعلی — تا روزهای
        // باقی‌مانده سوخت نشود. وگرنه از همین حالا.
        $info   = subscription_info($cid);
        $curExp = $info['expires_at'] ?? null;
        $baseTs = ($curExp && strtotime($curExp) > time()) ? strtotime($curExp) : time();
        $newExp = date('Y-m-d H:i:s', strtotime('+' . $months . ' month', $baseTs));

        $pdo = db();
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();

        try {
            // ── ۱) لایسنس ──
            // لایسنس‌های فعال قبلی منقضی می‌شوند تا هیچ‌وقت دو ردیف active
            // همزمان نماند؛ subscription_info بدون ORDER BY می‌خواند و
            // ردیف اشتباه را برمی‌داشت.
            $pdo->prepare("UPDATE licenses SET status='expired'
                           WHERE company_id = ? AND status = 'active'")
                ->execute([$cid]);

            $maxUsers = max(1, (int) get_setting('license_max_users', 50));
            $key = 'KCR-' . strtoupper(bin2hex(random_bytes(4)))
                 . '-' . strtoupper(bin2hex(random_bytes(4)));

            $pdo->prepare("INSERT INTO licenses
                    (company_id, plan_id, license_key, max_users, starts_at, expires_at, status)
                    VALUES (?, NULL, ?, ?, NOW(), ?, 'active')")
                ->execute([$cid, $key, $maxUsers, $newExp]);
            $licId = (int)$pdo->lastInsertId();

            // ── ۲) بسته‌های شرکت ──
            $pdo->prepare("UPDATE company_bundles
                           SET expires_at = ?, status = 'active'
                           WHERE company_id = ?")
                ->execute([$newExp, $cid]);

            // ── ۳) قابلیت‌های گره‌خورده به لایسنس ──
            // آنهایی که expires_at ندارند دائمی‌اند و دست نمی‌خورند.
            $pdo->prepare("UPDATE company_features
                           SET expires_at = ?
                           WHERE company_id = ? AND expires_at IS NOT NULL")
                ->execute([$newExp, $cid]);

            // ── ۴) شرکت از حالت تعلیق خارج شود ──
            $pdo->prepare("UPDATE companies SET status = 'active' WHERE id = ?")
                ->execute([$cid]);

            // ── ۵) اتصال پرداخت به لایسنس (اگر از درگاه آمده) ──
            if ($payId) {
                $pdo->prepare("UPDATE payments SET license_id = ?, applied_at = NOW()
                               WHERE id = ? AND company_id = ?")
                    ->execute([$licId, $payId, $cid]);
            }

            if ($own) $pdo->commit();

        } catch (Exception $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            error_log('RENEW[fail] cid=' . $cid . ' ' . $e->getMessage());
            return ['ok' => false, 'error' => 'تمدید ناموفق بود'];
        }

        return [
            'ok'          => true,
            'license_id'  => $licId,
            'license_key' => $key,
            'expires_at'  => $newExp,
            'months'      => $months,
            'source'      => $source,
        ];
    }
}
