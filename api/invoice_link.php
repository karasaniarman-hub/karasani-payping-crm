<?php
// ═══════════════════════════════════════════════════════════
//  invoice-link-v1 — لینک امضاشدهٔ فاکتور
//
//  مشکلی که حل می‌کند:
//  تا امروز اپ ویزیتور توکن JWT خودش را داخل لینک فاکتور
//  می‌گذاشت و همان لینک را برای مشتری می‌فرستاد. یعنی هویت کامل
//  ویزیتور در واتساپ مشتری می‌نشست و هر کسی با آن می‌توانست
//  وارد سیستم شود.
//
//  راه‌حل: امضای HMAC مخصوص همان فاکتور.
//    · فقط خواندن همان یک فاکتور را اجازه می‌دهد
//    · تاریخ انقضا دارد
//    · هیچ جدولی لازم ندارد
//    · با تغییر JWT_SECRET همهٔ لینک‌های قبلی باطل می‌شوند
//
//  چندمستاجری: امضا به order_id گره خورده و خودِ مسیر فاکتور
//  شرکت را از روی همان سفارش می‌خواند، پس عبور از مرز ممکن نیست.
// ═══════════════════════════════════════════════════════════

if (!defined('INVOICE_LINK_TTL')) {
    define('INVOICE_LINK_TTL', 86400 * 60);   // ۶۰ روز
}

if (!function_exists('inv_sign')) {
    /** امضای یک سفارش برای یک زمان انقضای مشخص */
    function inv_sign(int $orderId, int $exp): string {
        $raw = hash_hmac('sha256', 'inv:' . $orderId . ':' . $exp, JWT_SECRET, true);
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}

if (!function_exists('inv_verify')) {
    /**
     * بررسی امضا. با hash_equals مقایسه می‌شود تا در برابر
     * حملهٔ زمان‌سنجی مقاوم باشد.
     */
    function inv_verify(int $orderId, $exp, $sig): bool {
        $exp = (int)$exp;
        $sig = (string)$sig;
        if ($orderId <= 0 || $exp <= 0 || $sig === '') return false;
        if ($exp < time()) return false;                       // منقضی
        if ($exp > time() + INVOICE_LINK_TTL + 86400) return false;  // انقضای غیرمنطقی
        return hash_equals(inv_sign($orderId, $exp), $sig);
    }
}

if (!function_exists('inv_public_url')) {
    /** ساخت لینک عمومی فاکتور — بدون هیچ توکن هویتی */
    function inv_public_url(int $orderId, ?int $ttl = null): string {
        $exp  = time() + ($ttl ?? INVOICE_LINK_TTL);
        $base = defined('APP_URL') ? rtrim(APP_URL, '/') : '';
        return $base . '/invoice.html?order=' . $orderId
             . '&exp=' . $exp . '&sig=' . inv_sign($orderId, $exp);
    }
}

if (!function_exists('inv_public_fields')) {
    /**
     * فیلدهایی که در حالت عمومی (لینک مشتری) مجازند.
     * هرچه اینجا نباشد به مشتری نمی‌رسد — از جمله پورسانت.
     */
    function inv_public_fields(): array {
        return [
            'id', 'order_no', 'created_at',
            'total_amount', 'discount', 'final_amount',
            'payment_type', 'payment_due_date',
            'check_number', 'check_date', 'check_bank',
            'shipping_cost', 'note',
            'store_name', 'store_address', 'store_phone',
            'buyer_name', 'buyer_phone', 'store_city', 'store_area',
            'visitor_name',
            'company_name', 'company_phone', 'company_address', 'company_color', 'company_logo',
            'bank_name', 'bank_owner', 'bank_account', 'bank_card', 'bank_sheba',
            'items',
        ];
    }
}

if (!function_exists('inv_strip')) {
    /** فقط فیلدهای مجاز را نگه می‌دارد */
    function inv_strip(array $order): array {
        $allow = array_flip(inv_public_fields());
        $out   = array_intersect_key($order, $allow);

        // اقلام هم پالایش می‌شوند
        if (!empty($order['items']) && is_array($order['items'])) {
            $out['items'] = array_map(function ($it) {
                return [
                    'product_name' => $it['product_name'] ?? null,
                    'sku'          => $it['sku']          ?? null,
                    'unit'         => $it['unit']         ?? null,
                    'qty'          => isset($it['qty']) ? (int)$it['qty'] : 0,
                    'unit_price'   => isset($it['unit_price']) ? (int)$it['unit_price'] : 0,
                    'total_price'  => isset($it['total_price']) ? (int)$it['total_price'] : 0,
                ];
            }, $order['items']);
        }
        return $out;
    }
}
