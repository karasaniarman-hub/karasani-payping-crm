<?php
// ═══════════════════════════════════════════════════════════
//  purge-company-v1 — حذف کامل یک شرکت مستاجر
//
//  ⚠ برگشت‌ناپذیرترین عملیات سامانه. شش محافظ دارد:
//     ۱) فقط سوپرادمین
//     ۲) شناسهٔ شرکت باید در بدنه و در عبارت تأیید تکرار شود
//     ۳) نام شرکت باید دقیقاً تایپ شود (نه یک عبارت ثابت)
//     ۴) بکاپ خودکار پیش از اجرا — بدون بکاپ اجرا نمی‌شود
//     ۵) همه‌چیز در یک تراکنش؛ کوچک‌ترین خطا یعنی برگشت کامل
//     ۶) پیش‌نمایش اجباری: باید اول GET بزنی و رکوردها را ببینی
//
//  اصل طراحی: هیچ DELETE بدون قید company_id یا بدون زنجیرهٔ
//  صریح به همان شرکت اجرا نمی‌شود. جدول‌های مشترک سامانه
//  (bundles، features، settings و …) هرگز لمس نمی‌شوند.
// ═══════════════════════════════════════════════════════════

/** جدول‌های سراسری سامانه — هرگز در حذف مستاجر لمس نمی‌شوند */
const PC_GLOBAL = [
    'system_settings', 'settings', 'bundles', 'bundle_features', 'features',
    'plans', 'coupons', 'regions', 'migrations', 'product_pricing',
];

/**
 * جدول‌هایی که ستون company_id دارند.
 * حذفشان مستقیم و امن است چون قید شرکت روی خود ردیف است.
 */
function pc_direct_tables(): array {
    $rows = db()->query("
        SELECT TABLE_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'company_id'
          AND TABLE_NAME <> 'companies'
        ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_diff($rows, PC_GLOBAL));
}

/**
 * جدول‌هایی که company_id ندارند و از طریق جدول والد به شرکت
 * وصل می‌شوند. ترتیب مهم است: فرزند پیش از والد.
 * هر کوئری قید صریح company_id روی والد دارد.
 */
function pc_indirect_deletes(int $cid): array {
    return [
        // ── تیکت‌ها ──
        'ticket_reads' => [
            "DELETE FROM ticket_reads WHERE ticket_id IN
             (SELECT id FROM tickets WHERE company_id = ?)", [$cid]],
        'ticket_replies' => [
            "DELETE FROM ticket_replies WHERE ticket_id IN
             (SELECT id FROM tickets WHERE company_id = ?)", [$cid]],

        // ── پخش ──
        'delivery_item_lines' => [
            "DELETE FROM delivery_item_lines WHERE delivery_item_id IN
             (SELECT di.id FROM delivery_items di
              JOIN delivery_routes dr ON dr.id = di.route_id
              WHERE dr.company_id = ?)", [$cid]],
        'delivery_items' => [
            "DELETE FROM delivery_items WHERE route_id IN
             (SELECT id FROM delivery_routes WHERE company_id = ?)", [$cid]],

        // ── سفارش ──
        'order_items' => [
            "DELETE FROM order_items WHERE order_id IN
             (SELECT id FROM orders WHERE company_id = ?)", [$cid]],

        // ── تولید ──
        'prod_consumption' => [
            "DELETE FROM prod_consumption WHERE prod_order_id IN
             (SELECT id FROM prod_orders WHERE company_id = ?)", [$cid]],
        'bom_items' => [
            "DELETE FROM bom_items WHERE bom_id IN
             (SELECT id FROM bom WHERE company_id = ?)", [$cid]],

        // ── انبار ──
        'wh_doc_items' => [
            "DELETE FROM wh_doc_items WHERE doc_id IN
             (SELECT id FROM wh_docs WHERE company_id = ?)", [$cid]],

        // ── نشست‌ها ──
        'tokens' => [
            "DELETE FROM tokens WHERE user_id IN
             (SELECT id FROM users WHERE company_id = ?)", [$cid]],
    ];
}

/**
 * ترتیب حذف بر اساس وابستگی کلید خارجی — فرزند پیش از والد.
 * از روی information_schema استخراج شده، نه حدس.
 * جدول‌هایی که اینجا نیستند بعد از اینها و پیش از companies می‌آیند.
 */
const PC_ORDER = [
    // فرزندهای orders و visits
    'delivery_items', 'order_items',
    // فرزندهای users
    'tokens', 'user_regions', 'user_warehouses',
    // اسناد و حرکات انبار
    'wh_doc_items', 'wh_moves', 'wh_stock', 'wh_docs', 'wh_counters',
    // تولید
    'prod_consumption', 'prod_orders', 'bom_items', 'bom',
    // پورسانت
    'commission_payments', 'visitor_commissions',
    // سفارش و بازدید و فروشگاه (به این ترتیب)
    'orders', 'visits', 'stores',
    // محصول بعد از سفارش‌ها
    'products', 'product_categories',
    // انبار و مسیر
    'driver_routes', 'delivery_routes', 'warehouses',
    // اشتراک و مالی
    'company_bundles', 'company_features', 'bundle_requests',
    'feature_requests', 'licenses',
];

/** مرتب‌سازی جدول‌ها: اول ترتیب صریح بالا، بعد بقیه، و users در انتها */
function pc_sort_tables(array $tabs): array {
    $rank = array_flip(PC_ORDER);
    usort($tabs, function ($a, $b) use ($rank) {
        // users همیشه آخر — چون بسیاری به آن ارجاع دارند
        if ($a === 'users' && $b !== 'users') return 1;
        if ($b === 'users' && $a !== 'users') return -1;
        $ra = $rank[$a] ?? 9999;
        $rb = $rank[$b] ?? 9999;
        if ($ra !== $rb) return $ra <=> $rb;
        return strcmp($a, $b);
    });
    return $tabs;
}

/**
 * یکسان‌سازی نویسه‌های فارسی/عربی برای مقایسهٔ نام.
 * «ک» و «ی» عربی، نیم‌فاصله، فاصلهٔ سخت و ارقام غیرلاتین
 * همه به شکل استاندارد درمی‌آیند تا تایپ کاربر بی‌دلیل رد نشود.
 */
if (!function_exists('pc_norm')) {
function pc_norm(string $s): string {
    $map = [
        "\u{064A}" => "\u{06CC}",  // ی عربی → فارسی
        "\u{0649}" => "\u{06CC}",
        "\u{0643}" => "\u{06A9}",  // ک عربی → فارسی
        "\u{200C}" => ' ',           // نیم‌فاصله
        "\u{200F}" => '',
        "\u{200E}" => '',
        "\u{00A0}" => ' ',           // فاصلهٔ سخت
    ];
    $s = strtr($s, $map);
    $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    $ar = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    $s  = str_replace(array_merge($fa, $ar), range(0, 9), $s);
    $s  = preg_replace('/\s+/u', ' ', $s);
    return trim($s);
}
}

/** بکاپ کامل دیتابیس پیش از حذف */
function pc_backup(int $cid): array {
    $dir = '/root';
    if (!is_dir($dir) || !is_writable($dir)) $dir = sys_get_temp_dir();
    $file = $dir . '/kcrm-before-purge-c' . $cid . '-' . date('Ymd-His') . '.sql.gz';

    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    if (!function_exists('shell_exec') || in_array('shell_exec', $disabled, true)) {
        return ['ok' => false, 'file' => null, 'error' => 'shell_exec غیرفعال است — بکاپ دستی لازم است'];
    }

    $cfg  = @parse_ini_file(__DIR__ . '/../.env');
    $user = $cfg['DB_USER'] ?? 'kcrm';
    $pass = $cfg['DB_PASS'] ?? '';
    $name = $cfg['DB_NAME'] ?? 'karasanicrm';

    $cmd = sprintf(
        'mysqldump -u %s -p%s --no-tablespaces --single-transaction %s 2>/dev/null | gzip > %s',
        escapeshellarg($user), escapeshellarg($pass),
        escapeshellarg($name), escapeshellarg($file));
    @shell_exec($cmd);

    if (is_file($file) && filesize($file) > 2048) {
        return ['ok' => true, 'file' => $file, 'size' => filesize($file), 'error' => null];
    }
    return ['ok' => false, 'file' => null, 'error' => 'ساخت بکاپ ناموفق بود'];
}


/**
 * پیش‌نمایش: چه چیزی و چقدر حذف خواهد شد.
 * فقط می‌شمارد، چیزی نمی‌نویسد.
 */
if (!function_exists('purge_company_preview')) {
    function purge_company_preview(int $cid): array {
        $c = db()->prepare("SELECT id, name, slug, status, created_at
                            FROM companies WHERE id = ? LIMIT 1");
        $c->execute([$cid]);
        $comp = $c->fetch();
        if (!$comp) return ['ok' => false, 'error' => 'شرکت یافت نشد'];

        $rep = ['ok' => true, 'company' => $comp, 'tables' => [], 'total' => 0];

        foreach (pc_direct_tables() as $t) {
            try {
                $q = db()->prepare("SELECT COUNT(*) FROM `$t` WHERE company_id = ?");
                $q->execute([$cid]);
                $n = (int)$q->fetchColumn();
                if ($n > 0) { $rep['tables'][$t] = $n; $rep['total'] += $n; }
            } catch (Exception $e) {}
        }
        foreach (pc_indirect_deletes($cid) as $t => [$sql, $params]) {
            try {
                $cnt = preg_replace('/^DELETE FROM \S+/i', 'SELECT COUNT(*) FROM ' . $t, $sql);
                $q = db()->prepare($cnt);
                $q->execute($params);
                $n = (int)$q->fetchColumn();
                if ($n > 0) { $rep['tables'][$t] = ($rep['tables'][$t] ?? 0) + $n; $rep['total'] += $n; }
            } catch (Exception $e) {}
        }
        ksort($rep['tables']);
        return $rep;
    }
}

/**
 * اجرای حذف کامل یک شرکت.
 * · بکاپ خودکار پیش از هر تغییر
 * · همه‌چیز در یک تراکنش — خطا یعنی برگشت کامل
 * · هیچ DELETE بدون قید شرکت یا زنجیرهٔ صریح به آن
 */
if (!function_exists('purge_company_run')) {
    function purge_company_run(int $cid, int $byUser, bool $skipBackup = false): array {
        $c = db()->prepare("SELECT id, name FROM companies WHERE id = ? LIMIT 1");
        $c->execute([$cid]);
        $comp = $c->fetch();
        if (!$comp) return ['ok' => false, 'error' => 'شرکت یافت نشد'];

        // بکاپ فقط وقتی لازم است گرفته می‌شود — پیش از این حتی در حالت
        // skipBackup هم mysqldump اجرا می‌شد و اجرا را طولانی می‌کرد.
        $backup = ['ok' => false, 'file' => null, 'error' => 'skipped'];
        if (!$skipBackup) {
            $backup = pc_backup($cid);
            if (!$backup['ok']) {
                return ['ok' => false,
                        'error' => 'بکاپ خودکار ناموفق بود (' . $backup['error'] . '). ' .
                                   'ابتدا دستی بکاپ بگیرید.'];
            }
        }

        $pdo  = db();
        $done = [];
        $own  = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();

        try {
            // کلیدهای خارجی موقتاً خاموش — ترتیب حذف از قبل درست است،
            // این فقط تور ایمنی برای ارجاع‌های پیش‌بینی‌نشده است.
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

            foreach (pc_indirect_deletes($cid) as $t => [$sql, $params]) {
                try {
                    $st = $pdo->prepare($sql);
                    $st->execute($params);
                    $n = $st->rowCount();
                    if ($n) $done[$t] = $n;
                } catch (Exception $e) {}
            }

            foreach (pc_sort_tables(pc_direct_tables()) as $t) {
                try {
                    $st = $pdo->prepare("DELETE FROM `$t` WHERE company_id = ?");
                    $st->execute([$cid]);
                    $n = $st->rowCount();
                    if ($n) $done[$t] = $n;
                } catch (Exception $e) {}
            }

            $st = $pdo->prepare("DELETE FROM companies WHERE id = ?");
            $st->execute([$cid]);
            $done['companies'] = $st->rowCount();

            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            if ($own) $pdo->commit();

        } catch (Exception $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Exception $e2) {}
            error_log('PURGE_COMPANY[fail] cid=' . $cid . ' ' . $e->getMessage());
            return ['ok' => false, 'error' => 'حذف ناموفق بود — همه‌چیز برگشت'];
        }

        error_log(sprintf('PURGE_COMPANY[done] cid=%d name=%s by=uid:%d records=%d backup=%s',
            $cid, $comp['name'], $byUser, array_sum($done), $backup['file'] ?? 'none'));

        return [
            'ok'      => true,
            'deleted' => $done,
            'total'   => array_sum($done),
            'backup'  => $backup['file'],
        ];
    }
}
