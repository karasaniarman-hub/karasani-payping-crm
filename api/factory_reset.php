<?php
// ═══════════════════════════════════════════════════════════
//  بازگشت به تنظیمات کارخانه — Karasani CRM
//  در admin.php با require بارگذاری می‌شود.
//
//  ⚠ عملیات برگشت‌ناپذیر. سه محافظ دارد:
//     ۱) فقط سوپرادمین
//     ۲) عبارت تأیید باید دقیق تایپ شود
//     ۳) بکاپ خودکار پیش از اجرا
// ═══════════════════════════════════════════════════════════

const FR_PHRASE_OPERATIONAL = 'RESET';
const FR_PHRASE_FULL        = 'RESET-ALL';

/** جدول‌هایی که هرگز پاک نمی‌شوند — تعریف محصول و پیکربندی سامانه */
const FR_PROTECTED = [
    'system_settings', 'bundles', 'bundle_features', 'features',
    'plans', 'coupons', 'regions', 'sms_templates', 'migrations',
];

/** کشف جدول‌هایی که ستون company_id دارند */
function fr_company_tables(): array {
    $rows = db()->query("
        SELECT TABLE_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'company_id'
          AND TABLE_NAME <> 'companies'
        ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_diff($rows, FR_PROTECTED));
}

/** حذف‌های غیرمستقیم که ستون company_id ندارند */
function fr_indirect(): array {
    return [
        'order_items' => "DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders)",
        'delivery_item_lines' => "DELETE FROM delivery_item_lines",
        'delivery_items' => "DELETE FROM delivery_items",
        'warehouse_stock' => "DELETE FROM warehouse_stock",
        'product_pricing' => "DELETE FROM product_pricing",
        'user_regions' => "DELETE FROM user_regions WHERE user_id IN (SELECT id FROM users WHERE role <> 'superadmin')",
        'tokens' => "DELETE FROM tokens WHERE user_id IN (SELECT id FROM users WHERE role <> 'superadmin')",
        'otp_codes' => "DELETE FROM otp_codes",
    ];
}

/** تلاش برای بکاپ خودکار */
function fr_backup(): array {
    $dir = '/root';
    if (!is_dir($dir) || !is_writable($dir)) $dir = sys_get_temp_dir();
    $file = $dir . '/kcrm-before-reset-' . date('Ymd-His') . '.sql.gz';

    if (!function_exists('shell_exec') ||
        in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
        return ['ok' => false, 'file' => null, 'error' => 'shell_exec غیرفعال است — بکاپ دستی لازم است'];
    }

    $cfg  = @parse_ini_file(__DIR__ . '/../.env');
    $user = $cfg['DB_USER'] ?? 'kcrm';
    $pass = $cfg['DB_PASS'] ?? '';
    $name = $cfg['DB_NAME'] ?? 'karasanicrm';

    $cmd = sprintf('mysqldump -u %s -p%s --no-tablespaces --single-transaction %s 2>/dev/null | gzip > %s',
        escapeshellarg($user), escapeshellarg($pass), escapeshellarg($name), escapeshellarg($file));
    @shell_exec($cmd);

    if (is_file($file) && filesize($file) > 2048) {
        return ['ok' => true, 'file' => $file, 'size' => filesize($file), 'error' => null];
    }
    return ['ok' => false, 'file' => null, 'error' => 'ساخت بکاپ ناموفق بود'];
}


// ───────── GET /api/admin/factory-reset ─────────  پیش‌نمایش
if ($method === 'GET' && $id === 'factory-reset') {
    require_role('superadmin');

    $tabs = fr_company_tables();
    $rep  = ['companies' => [], 'tables' => [], 'total' => 0, 'users' => 0];

    foreach (db()->query("SELECT id, name, slug, status FROM companies ORDER BY id") as $c) {
        $rep['companies'][] = $c;
    }

    foreach ($tabs as $t) {
        try {
            $n = (int)db()->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
            if ($n > 0) { $rep['tables'][$t] = $n; $rep['total'] += $n; }
        } catch (Exception $e) {}
    }
    foreach (fr_indirect() as $t => $sql) {
        try {
            $cnt = preg_replace('/^DELETE FROM/i', 'SELECT COUNT(*) FROM', $sql);
            $n = (int)db()->query($cnt)->fetchColumn();
            if ($n > 0) { $rep['tables'][$t] = ($rep['tables'][$t] ?? 0) + $n; $rep['total'] += $n; }
        } catch (Exception $e) {}
    }

    $rep['users'] = (int)db()->query("SELECT COUNT(*) FROM users WHERE role <> 'superadmin'")->fetchColumn();
    $rep['protected'] = FR_PROTECTED;
    $rep['phrase_operational'] = FR_PHRASE_OPERATIONAL;
    $rep['phrase_full']        = FR_PHRASE_FULL;

    json_success($rep);
}


// ───────── POST /api/admin/factory-reset ─────────  اجرا
if ($method === 'POST' && $id === 'factory-reset') {
    $user = require_role('superadmin');
    $b    = get_body();

    $scope   = ($b['scope'] ?? '') === 'full' ? 'full' : 'operational';
    $typed   = trim((string)($b['confirm'] ?? ''));
    $expect  = $scope === 'full' ? FR_PHRASE_FULL : FR_PHRASE_OPERATIONAL;

    // ── محافظ ۱: عبارت تأیید ──
    if ($typed !== $expect) {
        json_error('عبارت تأیید نادرست است. باید دقیقاً «' . $expect . '» تایپ شود.', 400);
    }

    // ── محافظ ۲: بکاپ ──
    $backup = fr_backup();
    if (!$backup['ok'] && empty($b['skip_backup'])) {
        json_error('بکاپ خودکار ناموفق بود (' . $backup['error'] . '). ' .
                   'ابتدا دستی بکاپ بگیرید، سپس دوباره تلاش کنید.', 500);
    }

    $pdo  = db();
    $tabs = fr_company_tables();
    $done = [];

    $pdo->beginTransaction();
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        // غیرمستقیم‌ها اول
        foreach (fr_indirect() as $t => $sql) {
            try { $n = $pdo->exec($sql); if ($n) $done[$t] = $n; }
            catch (Exception $e) { /* جدول نیست */ }
        }

        // جدول‌های دارای company_id
        foreach ($tabs as $t) {
            if ($t === 'users') continue;               // جداگانه، تا سوپرادمین بماند
            try { $n = $pdo->exec("DELETE FROM `$t`"); if ($n) $done[$t] = $n; }
            catch (Exception $e) { /* رد */ }
        }

        // کاربران — سوپرادمین محفوظ
        $n = $pdo->exec("DELETE FROM users WHERE role <> 'superadmin'");
        if ($n) $done['users'] = $n;

        if ($scope === 'full') {
            $n = $pdo->exec("DELETE FROM companies");
            if ($n) $done['companies'] = $n;
            // شمارنده‌ها از نو
            foreach (['companies', 'users', 'stores', 'products', 'orders', 'visits'] as $t) {
                try { $pdo->exec("ALTER TABLE `$t` AUTO_INCREMENT = 1"); } catch (Exception $e) {}
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $pdo->commit();

    } catch (Exception $e) {
        $pdo->rollBack();
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Exception $e2) {}
        error_log('FACTORY_RESET[fail] ' . $e->getMessage());
        json_error('پاک‌سازی ناموفق بود — همه‌چیز برگشت: ' . $e->getMessage(), 500);
    }

    error_log(sprintf('FACTORY_RESET[done] scope=%s by=uid:%s records=%d backup=%s',
        $scope, $user['uid'] ?? '?', array_sum($done), $backup['file'] ?? 'none'));

    json_success([
        'scope'   => $scope,
        'deleted' => $done,
        'total'   => array_sum($done),
        'backup'  => $backup['file'],
        'remaining' => [
            'companies' => (int)$pdo->query("SELECT COUNT(*) FROM companies")->fetchColumn(),
            'users'     => (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(),
        ],
    ], $scope === 'full' ? 'سامانه به تنظیمات کارخانه بازگشت' : 'داده‌های عملیاتی پاک شد');
}
