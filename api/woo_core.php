<?php
// ═══════════════════════════════════════════════════════════
//  woo_core.php — هستهٔ اتصال ووکامرس   (woo-connect-v1)
//
//  وظیفه‌ها:
//    · احراز هویت افزونه با کلید API (نه توکن JWT کاربر)
//    · ساخت/یافتن فروشگاه و کاربر سیستمی هر مستاجر
//    · تطبیق محصول ووکامرس با محصول کاراسانی
//    · ثبت و به‌روزرسانی مشتری سایت
//
//  چندمستاجری: هر تابع company_id می‌گیرد و همهٔ کوئری‌ها
//  به آن مقیدند. کلید API خودش تعیین‌کنندهٔ شرکت است.
// ═══════════════════════════════════════════════════════════

/** نام فروشگاه و کاربر سیستمی که سفارش‌های سایت به آن‌ها گره می‌خورند */
if (!defined('WOO_STORE_NAME')) define('WOO_STORE_NAME', 'فروشگاه اینترنتی');
if (!defined('WOO_USER_NAME'))  define('WOO_USER_NAME',  'سفارش‌های سایت');


// ───────────────────────────────────────────────
//  احراز هویت افزونه
// ───────────────────────────────────────────────

if (!function_exists('woo_auth')) {
    /**
     * افزونه با دو هدر خود را معرفی می‌کند:
     *   X-KCRM-Key    : کلید عمومی
     *   X-KCRM-Secret : کلید محرمانه
     *
     * secret به‌صورت هش ذخیره شده؛ مقایسه با password_verify.
     * در صورت شکست، اجرا همان‌جا با ۴۰۱ قطع می‌شود.
     */
    function woo_auth(): array {
        $key    = $_SERVER['HTTP_X_KCRM_KEY']    ?? '';
        $secret = $_SERVER['HTTP_X_KCRM_SECRET'] ?? '';

        if ($key === '' || $secret === '')
            json_error('کلید اتصال ارسال نشده است', 401);

        $q = db()->prepare("SELECT * FROM woo_integrations
                            WHERE api_key = ? AND status = 'active' LIMIT 1");
        $q->execute([$key]);
        $row = $q->fetch();

        // حتی وقتی کلید پیدا نشد، یک بار هش می‌سنجیم تا زمان پاسخ
        // برای کلید معتبر و نامعتبر یکسان بماند.
        $hash = $row['api_secret'] ?? '$2y$10$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidin';
        $ok   = password_verify($secret, $hash);

        if (!$row || !$ok) {
            error_log('WOO[auth_fail] key=' . substr($key, 0, 8));
            json_error('کلید اتصال نامعتبر است', 401);
        }

        // شرکت باید فعال و اشتراکش معتبر باشد
        $c = db()->prepare("SELECT id, name, status FROM companies WHERE id = ? LIMIT 1");
        $c->execute([(int)$row['company_id']]);
        $comp = $c->fetch();
        if (!$comp) json_error('شرکت یافت نشد', 404);

        if (function_exists('subscription_info')) {
            $ph = subscription_info((int)$row['company_id'])['phase'] ?? '';
            if (in_array($ph, ['expired', 'blocked'], true))
                json_error('اشتراک شرکت منقضی شده است', 403);
        }

        $row['company_name'] = $comp['name'];
        return $row;
    }
}

if (!function_exists('woo_new_credentials')) {
    /** ساخت جفت کلید تازه. secret فقط همین یک بار به‌صورت خام برمی‌گردد. */
    function woo_new_credentials(): array {
        $key    = 'kc_' . bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(24));
        return [
            'api_key'     => $key,
            'api_secret'  => $secret,                                  // نمایش یک‌باره
            'secret_hash' => password_hash($secret, PASSWORD_DEFAULT), // ذخیره‌شونده
        ];
    }
}


// ───────────────────────────────────────────────
//  فروشگاه و کاربر سیستمی
// ───────────────────────────────────────────────

if (!function_exists('woo_system_store')) {
    /**
     * orders.store_id اجباری است و کلید خارجی به stores دارد.
     * برای هر مستاجر یک فروشگاه سیستمی ساخته می‌شود که همهٔ
     * سفارش‌های سایت به آن گره می‌خورند. اطلاعات واقعی خریدار
     * در site_customers و در ستون‌های ship_* سفارش می‌نشیند.
     */
    function woo_system_store(int $cid): int {
        $q = db()->prepare("SELECT id FROM stores
                            WHERE company_id = ? AND name = ? LIMIT 1");
        $q->execute([$cid, WOO_STORE_NAME]);
        $id = $q->fetchColumn();
        if ($id) return (int)$id;

        db()->prepare("INSERT INTO stores
                (company_id, name, owner_name, status, notes, is_complete)
                VALUES (?, ?, ?, 'active', ?, 1)")
            ->execute([$cid, WOO_STORE_NAME, WOO_STORE_NAME,
                       'فروشگاه سیستمی برای سفارش‌های ثبت‌شده در سایت — دستی تغییر ندهید']);
        return (int)db()->lastInsertId();
    }
}

if (!function_exists('woo_system_user')) {
    /**
     * orders.user_id هم اجباری است. کاربر سیستمی غیرفعال ساخته
     * می‌شود که نمی‌تواند وارد شود و پورسانتی هم نمی‌گیرد.
     */
    function woo_system_user(int $cid): int {
        $q = db()->prepare("SELECT id FROM users
                            WHERE company_id = ? AND username = ? LIMIT 1");
        $uname = 'woo_system_' . $cid;
        $q->execute([$cid, $uname]);
        $id = $q->fetchColumn();
        if ($id) return (int)$id;

        // رمز تصادفی و وضعیت inactive → امکان ورود ندارد
        // commission_factor صفر تا هرگز پورسانتی تعلق نگیرد
        $pw = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
        db()->prepare("INSERT INTO users
                (company_id, username, password, full_name, gender, role, status, commission_factor)
                VALUES (?, ?, ?, ?, 'male', 'visitor', 'inactive', 0)")
            ->execute([$cid, $uname, $pw, WOO_USER_NAME]);
        return (int)db()->lastInsertId();
    }
}


// ───────────────────────────────────────────────
//  مشتری سایت
// ───────────────────────────────────────────────

if (!function_exists('woo_norm_phone')) {
    /** یکسان‌سازی شمارهٔ موبایل — مبنای تشخیص مشتری تکراری */
    function woo_norm_phone(string $p): string {
        // ارقام فارسی و عربی به لاتین
        $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $ar = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $p  = str_replace(array_merge($fa, $ar), range(0, 9), $p);
        $p  = preg_replace('/\D/', '', $p);
        if (strpos($p, '98') === 0)  $p = '0' . substr($p, 2);
        if (strpos($p, '0') !== 0 && strlen($p) === 10) $p = '0' . $p;
        return $p;
    }
}

if (!function_exists('woo_upsert_customer')) {
    /**
     * مشتری را با شمارهٔ موبایل پیدا یا ایجاد می‌کند.
     * شماره کلید یکتای هر شرکت است، پس مشتری تکراری ساخته نمی‌شود.
     */
    function woo_upsert_customer(int $cid, array $b): int {
        $phone = woo_norm_phone((string)($b['phone'] ?? ''));
        if ($phone === '') $phone = '0000000000';   // مشتری بدون شماره

        $name = trim((string)($b['full_name'] ?? '')) ?: 'مشتری سایت';

        $q = db()->prepare("SELECT id FROM site_customers
                            WHERE company_id = ? AND phone = ? LIMIT 1");
        $q->execute([$cid, $phone]);
        $id = $q->fetchColumn();

        if ($id) {
            // اطلاعات تازه‌تر جایگزین می‌شود، ولی مقدار خالی چیزی را پاک نمی‌کند
            db()->prepare("UPDATE site_customers SET
                    full_name = ?,
                    email      = COALESCE(NULLIF(?, ''), email),
                    province   = COALESCE(NULLIF(?, ''), province),
                    city       = COALESCE(NULLIF(?, ''), city),
                    address    = COALESCE(NULLIF(?, ''), address),
                    postal_code= COALESCE(NULLIF(?, ''), postal_code),
                    woo_id     = COALESCE(?, woo_id)
                    WHERE id = ? AND company_id = ?")
                ->execute([$name,
                           (string)($b['email'] ?? ''),
                           (string)($b['province'] ?? ''),
                           (string)($b['city'] ?? ''),
                           (string)($b['address'] ?? ''),
                           (string)($b['postal_code'] ?? ''),
                           !empty($b['woo_id']) ? (int)$b['woo_id'] : null,
                           (int)$id, $cid]);
            return (int)$id;
        }

        db()->prepare("INSERT INTO site_customers
                (company_id, woo_id, full_name, phone, email,
                 province, city, address, postal_code, first_order_at)
                VALUES (?,?,?,?,?,?,?,?,?,NOW())")
            ->execute([$cid,
                       !empty($b['woo_id']) ? (int)$b['woo_id'] : null,
                       $name, $phone,
                       (string)($b['email'] ?? '') ?: null,
                       (string)($b['province'] ?? '') ?: null,
                       (string)($b['city'] ?? '') ?: null,
                       (string)($b['address'] ?? '') ?: null,
                       (string)($b['postal_code'] ?? '') ?: null]);
        return (int)db()->lastInsertId();
    }
}


// ───────────────────────────────────────────────
//  تطبیق محصول
// ───────────────────────────────────────────────

if (!function_exists('woo_match_product')) {
    /**
     * ترتیب تطبیق:
     *   ۱) نگاشت ذخیره‌شده (woo_id)  — سریع‌ترین و پایدارترین
     *   ۲) sku یکسان                 — تطبیق اولیه
     *   ۳) نام دقیقاً یکسان          — آخرین تلاش
     * اگر هیچ‌کدام نشد null برمی‌گردد و قلم «بدون تطابق» ثبت می‌شود.
     *
     * @return array|null  ردیف products
     */
    function woo_match_product(int $cid, array $item): ?array {
        $wooId = isset($item['woo_id']) ? (int)$item['woo_id'] : 0;
        $sku   = trim((string)($item['sku'] ?? ''));
        $name  = trim((string)($item['name'] ?? ''));

        // ۱) نگاشت موجود
        if ($wooId > 0) {
            $q = db()->prepare("SELECT p.* FROM woo_product_map m
                                JOIN products p ON p.id = m.product_id
                                WHERE m.company_id = ? AND m.woo_id = ?
                                  AND p.company_id = ? LIMIT 1");
            $q->execute([$cid, $wooId, $cid]);
            if ($r = $q->fetch()) return $r;
        }

        // ۲) sku
        if ($sku !== '') {
            $q = db()->prepare("SELECT * FROM products
                                WHERE company_id = ? AND sku = ? AND status = 'active'
                                LIMIT 1");
            $q->execute([$cid, $sku]);
            if ($r = $q->fetch()) {
                if ($wooId > 0) woo_remember_match($cid, (int)$r['id'], $wooId, $sku, 'sku');
                return $r;
            }
        }

        // ۳) نام دقیق
        if ($name !== '') {
            $q = db()->prepare("SELECT * FROM products
                                WHERE company_id = ? AND name = ? AND status = 'active'
                                LIMIT 1");
            $q->execute([$cid, $name]);
            if ($r = $q->fetch()) {
                if ($wooId > 0) woo_remember_match($cid, (int)$r['id'], $wooId, $sku, 'sku');
                return $r;
            }
        }

        return null;
    }
}

if (!function_exists('woo_remember_match')) {
    /** ذخیرهٔ نگاشت تا دفعهٔ بعد تطبیق فوری باشد */
    function woo_remember_match(int $cid, int $pid, int $wooId, string $sku, string $by): void {
        try {
            db()->prepare("INSERT INTO woo_product_map
                    (company_id, product_id, woo_id, woo_sku, matched_by)
                    VALUES (?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE
                        product_id = VALUES(product_id),
                        woo_sku    = VALUES(woo_sku)")
                ->execute([$cid, $pid, $wooId, $sku ?: null, $by]);
        } catch (Exception $e) { /* نگاشت حیاتی نیست */ }
    }
}


// ───────────────────────────────────────────────
//  موجودی برای ارسال به سایت
// ───────────────────────────────────────────────

if (!function_exists('woo_stock_payload')) {
    /**
     * موجودی محصولات نگاشت‌شده را برای افزونه آماده می‌کند.
     * مبنا products.stock است که خودش آینهٔ SUM(wh_stock) است.
     * مقدار -1 یعنی «بدون کنترل موجودی» → در سایت نامحدود.
     */
    function woo_stock_payload(int $cid, int $limit = 500): array {
        $q = db()->prepare("SELECT m.woo_id, m.product_id, p.sku, p.name,
                                   p.stock, p.consumer_price, p.status
                            FROM woo_product_map m
                            JOIN products p ON p.id = m.product_id AND p.company_id = m.company_id
                            WHERE m.company_id = ?
                            ORDER BY m.id LIMIT ?");
        $q->bindValue(1, $cid, PDO::PARAM_INT);
        $q->bindValue(2, $limit, PDO::PARAM_INT);
        $q->execute();

        $out = [];
        foreach ($q->fetchAll() as $r) {
            $stock = (int)$r['stock'];
            $out[] = [
                'woo_id'    => (int)$r['woo_id'],
                'sku'       => $r['sku'],
                'name'      => $r['name'],
                'manage'    => $stock >= 0,                 // آیا موجودی کنترل شود
                'qty'       => $stock >= 0 ? $stock : null,
                'in_stock'  => $stock !== 0,
                // قیمت مصرف‌کننده. اگر ثبت نشده باشد null می‌رود و
                // افزونه قیمت سایت را اصلاً دست نمی‌زند.
                'price'     => ((int)($r['consumer_price'] ?? 0)) > 0
                                 ? (int)$r['consumer_price'] : null,
                'active'    => $r['status'] === 'active',
            ];
        }
        return $out;
    }
}


// ───────────────────────────────────────────────
//  اطلاع‌رسانی سفارش سایت
// ───────────────────────────────────────────────

if (!function_exists('woo_notify_order')) {
    /**
     * پیامک به سرپرست‌های فروش که سفارش تازه‌ای از سایت رسیده.
     *
     * عمداً خارج از تراکنش ثبت سفارش صدا زده می‌شود: اگر پیامک
     * نرود یا اعتبار نباشد، سفارش نباید از دست برود.
     *
     * @return array وضعیت ارسال برای گزارش به افزونه
     */
    function woo_notify_order(int $cid, string $orderNo, string $customer,
                              int $amount, int $unmatched = 0): array {
        $out = ['sent' => 0, 'skipped' => 0, 'reason' => null];

        try {
            // گیرندگان: سرپرست فروش و مدیرکل فعال با موبایل
            $q = db()->prepare("SELECT id, full_name, phone FROM users
                                WHERE company_id = ? AND status = 'active'
                                  AND role IN ('marketing','manager')
                                  AND phone IS NOT NULL AND phone <> ''");
            $q->execute([$cid]);
            $users = $q->fetchAll();

            if (!$users) { $out['reason'] = 'گیرنده‌ای با موبایل ثبت‌شده نیست'; return $out; }

            $txt = 'سفارش جدید از سایت' . "\n"
                 . 'شماره: ' . $orderNo . "\n"
                 . ($customer !== '' ? 'مشتری: ' . $customer . "\n" : '')
                 . 'مبلغ: ' . number_format($amount) . ' تومان'
                 . ($unmatched > 0 ? "\n" . $unmatched . ' قلم نامشخص — بررسی کنید' : '')
                 . "\n" . 'در انتظار تأیید شما';

            foreach ($users as $u) {
                // اعتبار پیامک شرکت
                if (function_exists('sms_consume') && !sms_consume($cid, 1, 'woo_order')) {
                    $out['reason'] = 'اعتبار پیامک کافی نیست';
                    $out['skipped']++;
                    continue;
                }
                if (function_exists('homa_send_sms')) {
                    $r = homa_send_sms((string)$u['phone'], $txt);
                    if (!empty($r['ok'])) $out['sent']++;
                    else { $out['skipped']++; $out['reason'] = $r['error'] ?? 'ارسال ناموفق'; }
                } else {
                    $out['skipped']++;
                    $out['reason'] = 'سرویس پیامک در دسترس نیست';
                }
            }
        } catch (Exception $e) {
            error_log('WOO[notify_fail] cid=' . $cid . ' ' . $e->getMessage());
            $out['reason'] = 'خطا در اطلاع‌رسانی';
        }
        return $out;
    }
}


// ───────────────────────────────────────────────
//  کاتالوگ و نگاشت  (woo-sync-v1)
//
//  مشکلی که این بخش حل می‌کند: woo_stock_payload فقط محصولات
//  نگاشت‌شده را برمی‌گرداند، ولی woo_product_map تا رسیدن اولین
//  سفارش خالی است. یعنی روز اول همگام‌سازی هرگز شروع نمی‌شد.
//
//  راه‌حل: افزونه اول کاتالوگ کامل را می‌گیرد، با SKU تطبیق می‌دهد
//  و نگاشت را برمی‌گرداند. از آن به بعد مسیر عادی stock کار می‌کند.
// ───────────────────────────────────────────────

if (!function_exists('woo_catalog_payload')) {
    /**
     * همهٔ محصولات فعال شرکت — مستقل از اینکه نگاشت شده باشند یا نه.
     * افزونه با woo_sku در وردپرس دنبال محصول می‌گردد.
     *
     * چون قیمت و موجودی هم در همین پاسخ هست، افزونه می‌تواند در
     * همان یک رفت‌وبرگشت هم نگاشت را بسازد و هم مقادیر را بنشاند.
     */
    function woo_catalog_payload(int $cid, int $limit = 2000): array {
        $q = db()->prepare("SELECT p.id, p.sku, p.name, p.unit,
                                   p.stock, p.consumer_price, p.status,
                                   m.woo_id
                            FROM products p
                            LEFT JOIN woo_product_map m
                                   ON m.product_id = p.id AND m.company_id = p.company_id
                            WHERE p.company_id = ? AND p.status = 'active'
                            ORDER BY p.id LIMIT ?");
        $q->bindValue(1, $cid,   PDO::PARAM_INT);
        $q->bindValue(2, $limit, PDO::PARAM_INT);
        $q->execute();

        $out = [];
        foreach ($q->fetchAll() as $r) {
            $stock = (int)$r['stock'];
            $cp    = (int)($r['consumer_price'] ?? 0);
            $sku   = trim((string)($r['sku'] ?? ''));
            if ($sku === '') continue;          // بدون SKU تطبیق ممکن نیست

            $out[] = [
                'product_id' => (int)$r['id'],
                'sku'        => $sku,
                'name'       => $r['name'],
                'unit'       => $r['unit'],
                'manage'     => $stock >= 0,                        // -1 یعنی بدون کنترل موجودی
                'qty'        => $stock >= 0 ? $stock : null,
                'in_stock'   => $stock !== 0,
                'price'      => $cp > 0 ? $cp : null,               // null → قیمت سایت دست نخورد
                'woo_id'     => $r['woo_id'] !== null ? (int)$r['woo_id'] : null,
            ];
        }
        return $out;
    }
}

if (!function_exists('woo_save_map')) {
    /**
     * نگاشتی که افزونه پیدا کرده را ذخیره می‌کند.
     *
     * ورودی: آرایه‌ای از [product_id, woo_id, sku?, by?]
     *
     * چندمستاجری: هیچ product_id بدون بررسی مالکیت پذیرفته نمی‌شود.
     * ابتدا فهرست شناسه‌های مجاز همین شرکت خوانده می‌شود و هر چیز
     * بیرون از آن دور ریخته می‌شود — حتی اگر افزونه اشتباه بفرستد.
     *
     * matched_by فقط 'sku' یا 'manual' می‌پذیرد (محدودیت enum جدول).
     *
     * @return array شمارش برای گزارش به افزونه
     */
    function woo_save_map(int $cid, array $pairs): array {
        $out = ['saved' => 0, 'skipped' => 0, 'invalid' => 0];
        if (!$pairs) return $out;

        // ── پاک‌سازی ورودی ──
        $clean = [];
        foreach ($pairs as $p) {
            if (!is_array($p)) { $out['invalid']++; continue; }
            $pid   = (int)($p['product_id'] ?? 0);
            $wooId = (int)($p['woo_id'] ?? 0);
            if ($pid <= 0 || $wooId <= 0) { $out['invalid']++; continue; }

            $by = (string)($p['by'] ?? 'sku');
            if ($by !== 'manual') $by = 'sku';      // enum فقط همین دو را دارد

            $clean[] = ['pid' => $pid, 'woo' => $wooId,
                        'sku' => trim((string)($p['sku'] ?? '')), 'by' => $by];
        }
        if (!$clean) return $out;

        // ── فقط محصولات همین شرکت ──
        $ids  = array_values(array_unique(array_column($clean, 'pid')));
        $ph   = implode(',', array_fill(0, count($ids), '?'));
        $q    = db()->prepare("SELECT id FROM products
                               WHERE company_id = ? AND id IN ($ph)");
        $q->execute(array_merge([$cid], $ids));
        $own  = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        $own  = array_flip($own);

        $ins = db()->prepare("INSERT INTO woo_product_map
                (company_id, product_id, woo_id, woo_sku, matched_by, last_sync_at)
                VALUES (?,?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE
                    product_id   = VALUES(product_id),
                    woo_sku      = VALUES(woo_sku),
                    matched_by   = VALUES(matched_by),
                    last_sync_at = NOW()");

        // اگر همین محصول قبلاً به woo_id دیگری بسته شده بود، ردیف کهنه
        // باید برود؛ وگرنه موجودی به یک شناسهٔ مرده هم فرستاده می‌شود.
        // (کلید یکتا روی company_id+woo_id است، نه روی product_id)
        $del = db()->prepare("DELETE FROM woo_product_map
                              WHERE company_id = ? AND product_id = ? AND woo_id <> ?");

        foreach ($clean as $c) {
            if (!isset($own[$c['pid']])) { $out['skipped']++; continue; }
            try {
                $del->execute([$cid, $c['pid'], $c['woo']]);
                $ins->execute([$cid, $c['pid'], $c['woo'],
                               $c['sku'] !== '' ? $c['sku'] : null, $c['by']]);
                $out['saved']++;
            } catch (Exception $e) {
                error_log('WOO[map_fail] cid=' . $cid . ' pid=' . $c['pid'] . ' ' . $e->getMessage());
                $out['skipped']++;
            }
        }
        return $out;
    }
}
