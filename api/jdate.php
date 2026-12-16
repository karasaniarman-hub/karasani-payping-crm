<?php
// ═══════════════════════════════════════════════════════════
//  jdate-v1 — تبدیل تاریخ میلادی و شمسی
//
//  پیاده‌سازی خالص PHP، بدون وابستگی به افزونهٔ intl یا کتابخانهٔ
//  بیرونی — تا روی هر سروری بدون نصب چیز اضافه کار کند.
//
//  کاربرد: مبنای گزارش‌های مالی باید ماه و سال شمسی باشد،
//  نه ماه میلادی.
// ═══════════════════════════════════════════════════════════

if (!function_exists('jd_g2j')) {
    /** میلادی → شمسی. خروجی: [سال، ماه، روز] */
    function jd_g2j(int $gy, int $gm, int $gd): array {
        $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];

        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = 355666 + (365 * $gy) + ((int)(($gy2 + 3) / 4))
              - ((int)(($gy2 + 99) / 100)) + ((int)(($gy2 + 399) / 400))
              + $gd + $g_d_m[$gm - 1];

        $jy   = -1595 + (33 * ((int)($days / 12053)));
        $days %= 12053;

        $jy   += 4 * ((int)($days / 1461));
        $days %= 1461;

        if ($days > 365) {
            $jy   += (int)(($days - 1) / 365);
            $days  = ($days - 1) % 365;
        }

        if ($days < 186) {
            $jm = 1 + (int)($days / 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + (int)(($days - 186) / 30);
            $jd = 1 + (($days - 186) % 30);
        }
        return [$jy, $jm, $jd];
    }
}

if (!function_exists('jd_j2g')) {
    /** شمسی → میلادی. خروجی: [سال، ماه، روز] */
    function jd_j2g(int $jy, int $jm, int $jd): array {
        $jy1 = $jy + 1595;
        $days = -355668 + (365 * $jy1) + (((int)($jy1 / 33)) * 8)
              + ((int)((($jy1 % 33) + 3) / 4)) + $jd
              + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);

        $gy    = 400 * ((int)($days / 146097));
        $days %= 146097;

        if ($days > 36524) {
            $gy   += 100 * ((int)(--$days / 36524));
            $days %= 36524;
            if ($days >= 365) $days++;
        }

        $gy   += 4 * ((int)($days / 1461));
        $days %= 1461;

        if ($days > 365) {
            $gy   += (int)(($days - 1) / 365);
            $days  = ($days - 1) % 365;
        }

        $gd = $days + 1;
        $leap = (($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0);
        $sal_a = [0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        $gm = 0;
        while ($gm < 13 && $gd > $sal_a[$gm]) {
            $gd -= $sal_a[$gm];
            $gm++;
        }
        return [$gy, $gm, $gd];
    }
}

if (!function_exists('jd_month_start')) {
    /**
     * اولین لحظهٔ ماه شمسی جاری، به وقت میلادی.
     * برای مقایسه با ستون‌های DATETIME در کوئری‌ها.
     */
    function jd_month_start(?int $ts = null): string {
        $ts = $ts ?? time();
        [$jy, $jm, ] = jd_g2j((int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts));
        [$gy, $gm, $gd] = jd_j2g($jy, $jm, 1);
        return sprintf('%04d-%02d-%02d 00:00:00', $gy, $gm, $gd);
    }
}

if (!function_exists('jd_year_start')) {
    /** اولین لحظهٔ سال شمسی جاری (۱ فروردین)، به وقت میلادی */
    function jd_year_start(?int $ts = null): string {
        $ts = $ts ?? time();
        [$jy, , ] = jd_g2j((int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts));
        [$gy, $gm, $gd] = jd_j2g($jy, 1, 1);
        return sprintf('%04d-%02d-%02d 00:00:00', $gy, $gm, $gd);
    }
}

if (!function_exists('jd_format')) {
    /** قالب‌بندی یک تاریخ میلادی به رشتهٔ شمسی: 1405/06/05 */
    function jd_format($datetime, string $sep = '/'): string {
        $ts = is_numeric($datetime) ? (int)$datetime : strtotime((string)$datetime);
        if (!$ts) return '';
        [$jy, $jm, $jd] = jd_g2j((int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts));
        return sprintf('%04d%s%02d%s%02d', $jy, $sep, $jm, $sep, $jd);
    }
}

if (!function_exists('jd_month_name')) {
    /** نام ماه شمسی جاری */
    function jd_month_name(?int $ts = null): string {
        $names = ['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور',
                  'مهر','آبان','آذر','دی','بهمن','اسفند'];
        $ts = $ts ?? time();
        [, $jm, ] = jd_g2j((int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts));
        return $names[$jm - 1] ?? '';
    }
}
