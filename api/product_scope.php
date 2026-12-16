<?php
// ═══════════════════════════════════════════════════════════
//  stock-authority-v2 — دامنهٔ دید محصولات برای انباردار
//
//  انباردار تابع همان منطقه‌ای است که سرپرست فروشِ آن ناحیه دارد.
//  محصول برای انباردار دیده می‌شود اگر یکی از اینها برقرار باشد:
//     · انباردار هیچ منطقه‌ای نداشته باشد        → همه‌چیز (سازگاری با نصب فعلی)
//     · انباردار all_provinces داشته باشد        → همه‌چیز
//     · محصول created_by نداشته باشد (قدیمی)     → دیده می‌شود
//     · سازندهٔ محصول مدیرکل/سوپرادمین باشد      → دیده می‌شود
//     · سازندهٔ محصول all_provinces داشته باشد   → دیده می‌شود
//     · استان سازنده با استان انباردار مشترک باشد
//
//  چندمستاجری: این فیلتر جایگزین قید company_id نیست، مکمل آن است.
//  همیشه باید در کنار «company_id = ?» به کار برود.
//
//  عمداً region_filter() دست نخورده است — آن تابع در سفارش‌ها، بازدیدها،
//  پخش و انبار صدا زده می‌شود و تغییرش دامنهٔ شکست بزرگی دارد.
// ═══════════════════════════════════════════════════════════

if (!function_exists('product_scope_provinces')) {
    /** استان‌های تخصیص‌یافته به کاربر — با کش درون‌درخواستی */
    function product_scope_provinces(int $uid): array {
        static $cache = [];
        if ($uid <= 0) return [];
        if (isset($cache[$uid])) return $cache[$uid];
        $st = db()->prepare("SELECT DISTINCT province FROM user_regions
                             WHERE user_id = ? AND province IS NOT NULL AND province <> ''");
        $st->execute([$uid]);
        return $cache[$uid] = array_values(array_filter(
            array_column($st->fetchAll(), 'province')
        ));
    }
}

if (!function_exists('product_scope_filter')) {
    /**
     * قطعهٔ WHERE برای محدود کردن فهرست محصولات به دامنهٔ کاربر.
     * فقط نقش warehouse محدود می‌شود؛ بقیهٔ نقش‌ها بدون تغییر می‌مانند.
     *
     * @param array  $user  خروجی auth_user()
     * @param string $alias نام مستعار جدول products در کوئری
     * @return array{sql:string, params:array}
     */
    function product_scope_filter(array $user, string $alias = 'p'): array {
        $none = ['sql' => '', 'params' => []];

        $role = $user['role'] ?? '';
        if ($role !== 'warehouse') return $none;      // فقط انباردار

        $uid = (int)($user['uid'] ?? 0);
        if ($uid <= 0) return $none;

        // دسترسی کل کشور
        if (function_exists('user_is_nationwide') && user_is_nationwide($uid)) return $none;

        $provs = product_scope_provinces($uid);
        if (!$provs) return $none;                    // بدون منطقه = بدون محدودیت

        // alias فقط از کد خودمان می‌آید، ولی محض احتیاط پاک‌سازی می‌شود
        $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias);
        if ($a === '') $a = 'p';

        $ph  = implode(',', array_fill(0, count($provs), '?'));
        $sql = " AND (
                    {$a}.created_by IS NULL
                    OR EXISTS (
                        SELECT 1 FROM users cu
                        WHERE cu.id = {$a}.created_by
                          AND cu.company_id = {$a}.company_id
                          AND (cu.all_provinces = 1 OR cu.role IN ('manager','superadmin'))
                    )
                    OR EXISTS (
                        SELECT 1 FROM user_regions cr
                        WHERE cr.user_id = {$a}.created_by
                          AND cr.province IN ($ph)
                    )
                 )";

        return ['sql' => $sql, 'params' => $provs];
    }
}
