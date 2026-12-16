<?php
// ═══════════════════════════════════════════════════════════
//  اعتبارسنجی اطلاعات هویتی ثبت‌نام — Karasani CRM
//  همان قواعدی که پنل ادمین اعمال می‌کند، سمت سرور.
// ═══════════════════════════════════════════════════════════

if (!function_exists('kv_digits')) {
    /** تبدیل ارقام فارسی/عربی به لاتین و حذف غیرعدد */
    function kv_digits($s): string {
        $s = (string)$s;
        $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $ar = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
        $en = ['0','1','2','3','4','5','6','7','8','9'];
        $s = str_replace($fa, $en, $s);
        $s = str_replace($ar, $en, $s);
        return preg_replace('/\D+/', '', $s);
    }
}

if (!function_exists('kv_national_id')) {
    /**
     * اعتبارسنجی کد ملی ایرانی (۱۰ رقم با رقم کنترلی).
     * الگوریتم رسمی سازمان ثبت احوال.
     */
    function kv_national_id($code): bool {
        $c = kv_digits($code);
        if (strlen($c) !== 10) return false;
        // کدهای تکراری مثل ۰۰۰۰۰۰۰۰۰۰ معتبر نیستند
        if (preg_match('/^(\d)\1{9}$/', $c)) return false;

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int)$c[$i]) * (10 - $i);
        }
        $r = $sum % 11;
        $check = (int)$c[9];
        return ($r < 2) ? ($check === $r) : ($check === 11 - $r);
    }
}

if (!function_exists('kv_company_id')) {
    /**
     * اعتبارسنجی شناسه ملی اشخاص حقوقی (۱۱ رقم با رقم کنترلی).
     */
    function kv_company_id($code): bool {
        $c = kv_digits($code);
        if (strlen($c) !== 11) return false;
        if (preg_match('/^(\d)\1{10}$/', $c)) return false;

        $d   = (int)$c[9] + 2;
        $w   = [29, 27, 23, 19, 17, 29, 27, 23, 19, 17];
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum += ($d + (int)$c[$i]) * $w[$i];
        }
        $r = $sum % 11;
        if ($r === 10) $r = 0;
        return $r === (int)$c[10];
    }
}

if (!function_exists('kv_postal_code')) {
    /** کد پستی ۱۰ رقمی؛ رقم پنجم نباید صفر باشد و ۲ و ۰ در جایگاه‌های خاص مجاز نیست */
    function kv_postal_code($code): bool {
        $c = kv_digits($code);
        if (strlen($c) !== 10) return false;
        if (preg_match('/^(\d)\1{9}$/', $c)) return false;
        // جایگاه پنجم (اندیس ۴) در کدپستی ایران صفر نیست
        if ($c[4] === '0') return false;
        return true;
    }
}

if (!function_exists('kv_mobile')) {
    function kv_mobile($m): bool {
        $d = kv_digits($m);
        if (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;
        if (strlen($d) === 12 && strpos($d, '98') === 0) $d = '0' . substr($d, 2);
        return (bool)preg_match('/^09\d{9}$/', $d);
    }
}

if (!function_exists('kv_norm_mobile')) {
    function kv_norm_mobile($m): string {
        $d = kv_digits($m);
        if (strlen($d) === 13 && strpos($d, '0098') === 0) $d = '0' . substr($d, 4);
        if (strlen($d) === 12 && strpos($d, '98')   === 0) $d = '0' . substr($d, 2);
        if (strlen($d) === 10 && $d[0] === '9')            $d = '0' . $d;
        return $d;
    }
}

if (!function_exists('kv_slug')) {
    /** آدرس اختصاصی: حروف کوچک لاتین، عدد و خط تیره؛ ۳ تا ۳۰ نویسه */
    function kv_slug($s): ?string {
        $s = strtolower(trim((string)$s));
        $s = preg_replace('/[^a-z0-9\-]/', '', $s);
        $s = preg_replace('/-+/', '-', $s);
        $s = trim($s, '-');
        if (strlen($s) < 3 || strlen($s) > 30) return null;

        $reserved = ['api','app','admin','panel','visitor','driver','delivery',
                     'assets','uploads','invoices','www','mail','static','public',
                     'signup','login','pay','payment','test','demo'];
        if (in_array($s, $reserved, true)) return null;
        return $s;
    }
}

if (!function_exists('kv_validate_signup')) {
    /**
     * اعتبارسنجی کامل بدنهٔ ثبت‌نام.
     * خروجی: ['ok'=>bool, 'error'=>string|null, 'data'=>array]
     */
    function kv_validate_signup(array $b): array {
        $type = (($b['company_type'] ?? $b['type'] ?? 'legal') === 'real') ? 'real' : 'legal';
        $d = ['type' => $type];

        // ── نام شرکت ──
        $name = trim((string)($b['company'] ?? $b['name'] ?? ''));
        if (mb_strlen($name) < 2) return ['ok'=>false, 'error'=>'نام شرکت الزامی است', 'data'=>[]];
        $d['name'] = mb_substr($name, 0, 190);

        // ── آدرس اختصاصی ──
        $slug = kv_slug($b['slug'] ?? '');
        if (!$slug) {
            return ['ok'=>false,
                    'error'=>'آدرس اختصاصی نامعتبر است. فقط حروف انگلیسی کوچک، عدد و خط تیره (۳ تا ۳۰ نویسه).',
                    'data'=>[]];
        }
        $d['slug'] = $slug;

        // ── تماس ──
        $email = trim((string)($b['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok'=>false, 'error'=>'ایمیل معتبر نیست', 'data'=>[]];
        }
        $d['email']   = mb_substr($email, 0, 190);
        $d['city']    = mb_substr(trim((string)($b['city'] ?? '')), 0, 100);
        $d['address'] = mb_substr(trim((string)($b['address'] ?? '')), 0, 500);
        $d['phone']   = kv_digits($b['phone'] ?? '');

        $pc = kv_digits($b['postal_code'] ?? '');
        if ($pc !== '' && !kv_postal_code($pc)) {
            return ['ok'=>false, 'error'=>'کد پستی باید ۱۰ رقم معتبر باشد', 'data'=>[]];
        }
        $d['postal_code'] = $pc ?: null;

        $d['lat'] = isset($b['lat']) && $b['lat'] !== '' ? (float)$b['lat'] : null;
        $d['lng'] = isset($b['lng']) && $b['lng'] !== '' ? (float)$b['lng'] : null;

        if ($type === 'real') {
            // ── شخص حقیقی ──
            $mgr = trim((string)($b['manager_name'] ?? $name));
            $d['manager_name'] = mb_substr($mgr, 0, 190);

            $mob = kv_norm_mobile($b['phone'] ?? $b['mobile'] ?? '');
            if (!kv_mobile($mob)) {
                return ['ok'=>false, 'error'=>'شماره موبایل معتبر نیست', 'data'=>[]];
            }
            $d['mobile'] = $mob;

            $nid = kv_digits($b['national_id'] ?? '');
            if ($nid === '' || !kv_national_id($nid)) {
                return ['ok'=>false, 'error'=>'کد ملی معتبر نیست', 'data'=>[]];
            }
            $d['national_id'] = $nid;

            $d['company_national_id'] = null;
            $d['economic_code']       = null;
            $d['reg_number']          = null;
            $d['ceo_name']            = null;
            $d['ceo_national_id']     = null;
            $d['ceo_mobile']          = null;

        } else {
            // ── شخص حقوقی ──
            $cnid = kv_digits($b['company_national_id'] ?? '');
            if ($cnid === '' || !kv_company_id($cnid)) {
                return ['ok'=>false, 'error'=>'شناسه ملی شرکت معتبر نیست (۱۱ رقم)', 'data'=>[]];
            }
            $d['company_national_id'] = $cnid;

            $reg = kv_digits($b['reg_number'] ?? '');
            if ($reg === '') {
                return ['ok'=>false, 'error'=>'شماره ثبت الزامی است', 'data'=>[]];
            }
            $d['reg_number'] = mb_substr($reg, 0, 50);

            $eco = kv_digits($b['economic_code'] ?? '');
            $d['economic_code'] = $eco ?: null;

            $ceo = trim((string)($b['ceo_name'] ?? $b['manager_name'] ?? ''));
            if (mb_strlen($ceo) < 2) {
                return ['ok'=>false, 'error'=>'نام مدیرعامل الزامی است', 'data'=>[]];
            }
            $d['ceo_name']       = mb_substr($ceo, 0, 150);
            $d['manager_name']   = $d['ceo_name'];

            $cnat = kv_digits($b['ceo_national_id'] ?? '');
            if ($cnat === '' || !kv_national_id($cnat)) {
                return ['ok'=>false, 'error'=>'کد ملی مدیرعامل معتبر نیست', 'data'=>[]];
            }
            $d['ceo_national_id'] = $cnat;

            $cmob = kv_norm_mobile($b['ceo_mobile'] ?? '');
            if (!kv_mobile($cmob)) {
                return ['ok'=>false, 'error'=>'موبایل مدیرعامل معتبر نیست', 'data'=>[]];
            }
            $d['ceo_mobile'] = $cmob;
            $d['mobile']     = $cmob;   // شمارهٔ ورود

            $d['national_id'] = null;
        }

        return ['ok'=>true, 'error'=>null, 'data'=>$d];
    }
}
