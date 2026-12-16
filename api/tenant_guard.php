<?php
// ═══════════════════════════════════════════════════════════
//  محافظ جداسازی مستأجر — Karasani CRM
//
//  اصل: هیچ رکوردی از شرکت دیگر نباید خوانده یا تغییر کند،
//  حتی اگر توسعه‌دهنده company_id را در کوئری فراموش کند.
//
//  استفاده:
//      $store = tenant_row('stores', $id);        // یا null
//      tenant_require('stores', $id);              // یا 403
//      $ids = tenant_filter('products', $idList);  // فقط مال خودش
// ═══════════════════════════════════════════════════════════

/** جدول‌هایی که مستأجری‌اند و ستون company_id دارند */
const TG_TABLES = [
    'products', 'orders', 'stores', 'visits', 'users', 'warehouses',
    'product_categories', 'user_regions', 'licenses', 'payments',
    'wh_stock', 'wh_docs', 'wh_moves', 'tickets',
    'prod_orders', 'bom', 'company_features', 'company_bundles',
    'wallet_transactions', 'signup_requests', 'shipping_methods',
];

/** جدول‌هایی که از طریق والد به شرکت وصل‌اند */
const TG_VIA_PARENT = [
    'order_items'      => ['orders',      'order_id'],
    'wh_doc_items'     => ['wh_docs',     'doc_id'],
    'bom_items'        => ['bom',         'bom_id'],
    'ticket_replies'   => ['tickets',     'ticket_id'],
    'prod_consumption' => ['prod_orders', 'prod_order_id'],
];


/**
 * کاربر جاری بدون توقف اجرا.
 * auth_user() اگر توکن نباشد json_error می‌زند و خارج می‌شود؛
 * محافظ نباید چنین رفتاری داشته باشد.
 */
function tg_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;

    $u = null;
    $h = function_exists('getallheaders') ? getallheaders() : [];
    $auth = $h['Authorization'] ?? $h['authorization'] ?? '';
    if ($auth && str_starts_with($auth, 'Bearer ') && function_exists('verify_token')) {
        $d = verify_token(substr($auth, 7));
        if ($d) $u = $d;
    }
    return $u;
}


/** شناسهٔ شرکت کاربر جاری */
function tg_cid(): ?int {
    $u = tg_user();
    return ($u && !empty($u['cid'])) ? (int)$u['cid'] : null;
}


/** آیا کاربر جاری سوپرادمین است */
function tg_is_super(): bool {
    $u = tg_user();
    return $u && ($u['role'] ?? '') === 'superadmin';
}


/**
 * خواندن یک رکورد با بررسی مالکیت.
 * @return array|null  رکورد، یا null اگر یافت نشد یا مال شرکت دیگر است
 */
function tenant_row(string $table, $id, string $cols = '*'): ?array {
    $id = (int)$id;
    if ($id <= 0) return null;

    // نام جدول از فهرست سفید — جلوگیری از تزریق
    if (!in_array($table, TG_TABLES, true) && !isset(TG_VIA_PARENT[$table])) {
        error_log('TG[bad_table] ' . $table);
        return null;
    }

    $cid = tg_cid();

    // سوپرادمین محدودیت ندارد
    if (tg_is_super()) {
        $q = db()->prepare("SELECT $cols FROM `$table` WHERE id = ? LIMIT 1");
        $q->execute([$id]);
        return $q->fetch() ?: null;
    }

    if (!$cid) return null;

    // جدول با company_id مستقیم
    if (in_array($table, TG_TABLES, true)) {
        $q = db()->prepare("SELECT $cols FROM `$table` WHERE id = ? AND company_id = ? LIMIT 1");
        $q->execute([$id, $cid]);
        $row = $q->fetch();

        if (!$row) {
            // آیا اصلاً وجود دارد؟ اگر بله یعنی تلاش برای دسترسی متقابل
            $e = db()->prepare("SELECT company_id FROM `$table` WHERE id = ? LIMIT 1");
            $e->execute([$id]);
            $owner = $e->fetchColumn();
            if ($owner !== false && (int)$owner !== $cid) {
                tg_alert($table, $id, (int)$owner, $cid);
            }
            return null;
        }
        return $row;
    }

    // جدول وابسته به والد
    [$pt, $fk] = TG_VIA_PARENT[$table];
    $q = db()->prepare(
        "SELECT c.$cols FROM `$table` c
         JOIN `$pt` p ON p.id = c.`$fk`
         WHERE c.id = ? AND p.company_id = ? LIMIT 1");
    $q->execute([$id, $cid]);
    return $q->fetch() ?: null;
}


/**
 * تأیید مالکیت — اگر نخواند، اجرا متوقف و ۴۰۳ برمی‌گردد.
 * برای UPDATE و DELETE پیش از اجرا صدا زده می‌شود.
 */
function tenant_require(string $table, $id, string $msg = 'دسترسی غیرمجاز'): array {
    $row = tenant_row($table, $id);
    if (!$row) {
        if (function_exists('json_error')) json_error($msg, 403);
        http_response_code(403);
        exit(json_encode(['success' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE));
    }
    return $row;
}


/**
 * فیلتر آرایه‌ای از شناسه‌ها — فقط آن‌هایی که مال شرکت جاری‌اند.
 * برای عملیات گروهی.
 */
function tenant_filter(string $table, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($x) => $x > 0)));
    if (!$ids) return [];
    if (!in_array($table, TG_TABLES, true)) return [];
    if (tg_is_super()) return $ids;

    $cid = tg_cid();
    if (!$cid) return [];

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $q = db()->prepare("SELECT id FROM `$table` WHERE id IN ($ph) AND company_id = ?");
    $q->execute(array_merge($ids, [$cid]));
    $ok = array_map('intval', array_column($q->fetchAll(), 'id'));

    $blocked = array_diff($ids, $ok);
    if ($blocked) tg_alert($table, implode(',', $blocked), 0, $cid);

    return $ok;
}


/** ثبت تلاش دسترسی متقابل */
function tg_alert(string $table, $id, int $owner, ?int $cid): void {
    $u = tg_user();
    error_log(sprintf(
        'TG[CROSS_TENANT] table=%s id=%s owner_company=%d actor_company=%s actor_user=%s role=%s ip=%s uri=%s',
        $table, $id, $owner,
        $cid ?? '?',
        $u['uid'] ?? '?',
        $u['role'] ?? '?',
        $_SERVER['REMOTE_ADDR'] ?? '?',
        $_SERVER['REQUEST_URI'] ?? '?'
    ));

    // ثبت در دیتابیس اگر جدول هست
    try {
        db()->prepare("INSERT INTO security_log
            (company_id, user_id, event, detail, ip, uri)
            VALUES (?,?,?,?,?,?)")
            ->execute([
                $cid, $u['uid'] ?? null, 'cross_tenant',
                $table . '#' . $id . ' owner=' . $owner,
                $_SERVER['REMOTE_ADDR'] ?? null,
                mb_substr($_SERVER['REQUEST_URI'] ?? '', 0, 255),
            ]);
    } catch (Exception $e) { /* جدول نیست — فقط لاگ فایل */ }
}
