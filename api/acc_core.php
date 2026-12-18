<?php
// ═══════════════════════════════════════════════════════════
//  acc_core.php — هستهٔ حسابداری   (accounting-core-v1)
//
//  · درخت حساب استاندارد، یکسان برای همهٔ مستاجرها
//  · ساخت تنبل: اولین بار که حسابداری شرکتی باز شود، اگر
//    حساب نداشته باشد درخت ساخته می‌شود. این‌طور شرکت‌های
//    موجود هم پوشش داده می‌شوند بدون پچ زدن به مسیر ثبت‌نام.
//  · سند دوطرفه با کنترل تراز
//
//  چندمستاجری: هر تابع company_id می‌گیرد و همهٔ کوئری‌ها
//  به آن مقیدند.
// ═══════════════════════════════════════════════════════════

if (!function_exists('acc_tree')) {

/**
 * درخت حساب استاندارد.
 * قالب: [کد, نام, سطح, نوع, ماهیت, کلید سیستمی]
 *
 * کدینگ بر پایهٔ ساختار رایج در نرم‌افزارهای حسابداری ایرانی:
 *   ۱ دارایی، ۲ بدهی، ۳ سرمایه، ۴ درآمد،
 *   ۵ بهای تمام‌شده، ۶ هزینه‌های عملیاتی
 *
 * حساب‌های دارای کلید سیستمی را سامانه برای سند خودکار لازم
 * دارد و حذف نمی‌شوند.
 */
function acc_tree(): array {
    return [
        // ═══ ۱ دارایی ═══
        ['1',    'دارایی',                        1, 'asset', 'debit',  null],
        ['11',   'دارایی جاری',                   2, 'asset', 'debit',  null],
        ['1101', 'صندوق',                         3, 'asset', 'debit',  'cash'],
        ['1102', 'بانک',                          3, 'asset', 'debit',  'bank'],
        ['1103', 'حساب‌های دریافتنی تجاری',       3, 'asset', 'debit',  'ar'],
        ['1104', 'اسناد دریافتنی (چک)',           3, 'asset', 'debit',  'notes_receivable'],
        ['1105', 'موجودی کالا',                   3, 'asset', 'debit',  'inventory'],
        ['1106', 'پیش‌پرداخت‌ها',                 3, 'asset', 'debit',  null],
        ['1107', 'وجوه نزد درگاه پی‌پینگ',        3, 'asset', 'debit',  'payping_clearing'],
        ['12',   'دارایی غیرجاری',                2, 'asset', 'debit',  null],
        ['1201', 'اموال و تجهیزات',               3, 'asset', 'debit',  null],
        ['1202', 'استهلاک انباشته',               3, 'asset', 'credit', null],

        // ═══ ۲ بدهی ═══
        ['2',    'بدهی',                          1, 'liability', 'credit', null],
        ['21',   'بدهی جاری',                     2, 'liability', 'credit', null],
        ['2101', 'حساب‌های پرداختنی تجاری',       3, 'liability', 'credit', 'ap'],
        ['2102', 'اسناد پرداختنی',                3, 'liability', 'credit', null],
        ['2103', 'حقوق و دستمزد پرداختنی',        3, 'liability', 'credit', 'salary_payable'],
        ['2104', 'پورسانت پرداختنی',              3, 'liability', 'credit', 'commission_payable'],
        ['2105', 'مالیات بر ارزش افزوده',         3, 'liability', 'credit', 'vat'],
        ['2106', 'پیش‌دریافت از مشتریان',         3, 'liability', 'credit', 'customer_advances'],

        // ═══ ۳ سرمایه ═══
        ['3',    'حقوق صاحبان سرمایه',            1, 'equity', 'credit', null],
        ['31',   'سرمایه',                        2, 'equity', 'credit', null],
        ['3101', 'سرمایهٔ اولیه',                 3, 'equity', 'credit', 'capital'],
        ['3102', 'سود و زیان انباشته',            3, 'equity', 'credit', 'retained'],
        ['3103', 'برداشت صاحبان سرمایه',          3, 'equity', 'debit',  null],

        // ═══ ۴ درآمد ═══
        ['4',    'درآمد',                         1, 'income', 'credit', null],
        ['41',   'درآمد عملیاتی',                 2, 'income', 'credit', null],
        ['4101', 'فروش کالا',                     3, 'income', 'credit', 'sales'],
        ['4102', 'برگشت از فروش',                 3, 'income', 'debit',  'sales_return'],
        ['4103', 'تخفیفات فروش',                  3, 'income', 'debit',  'sales_discount'],
        ['42',   'درآمد غیرعملیاتی',              2, 'income', 'credit', null],
        ['4201', 'سایر درآمدها',                  3, 'income', 'credit', null],

        // ═══ ۵ بهای تمام‌شده ═══
        ['5',    'بهای تمام‌شده',                 1, 'cogs', 'debit', null],
        ['51',   'بهای تمام‌شدهٔ کالای فروش‌رفته', 2, 'cogs', 'debit', null],
        ['5101', 'بهای تمام‌شدهٔ کالای فروش‌رفته', 3, 'cogs', 'debit', 'cogs'],

        // ═══ ۶ هزینه‌های عملیاتی ═══
        ['6',    'هزینه‌های عملیاتی',             1, 'expense', 'debit', null],
        ['61',   'هزینه‌های فروش و توزیع',        2, 'expense', 'debit', null],
        ['6101', 'هزینهٔ حمل و توزیع',            3, 'expense', 'debit', 'shipping_expense'],
        ['6102', 'پورسانت ویزیتور',               3, 'expense', 'debit', 'commission_expense'],
        ['6103', 'هزینهٔ تبلیغات',                3, 'expense', 'debit', null],
        ['6104', 'هزینهٔ سوخت و ایاب و ذهاب',     3, 'expense', 'debit', null],
        ['62',   'هزینه‌های اداری و عمومی',       2, 'expense', 'debit', null],
        ['6201', 'حقوق و دستمزد',                 3, 'expense', 'debit', 'salary_expense'],
        ['6202', 'اجاره',                         3, 'expense', 'debit', null],
        ['6203', 'آب، برق، گاز و تلفن',           3, 'expense', 'debit', null],
        ['6204', 'هزینهٔ تعمیر و نگهداری',        3, 'expense', 'debit', null],
        ['6205', 'ملزومات اداری',                 3, 'expense', 'debit', null],
        ['6206', 'هزینهٔ استهلاک',                3, 'expense', 'debit', null],
        ['6207', 'کارمزد بانکی و درگاه',          3, 'expense', 'debit', null],
        ['6208', 'هزینهٔ پیامک و نرم‌افزار',      3, 'expense', 'debit', null],
        ['63',   'هزینه‌های غیرعملیاتی',          2, 'expense', 'debit', null],
        ['6301', 'سایر هزینه‌ها',                 3, 'expense', 'debit', null],
        ['6302', 'زیان مطالبات سوخت‌شده',         3, 'expense', 'debit', 'bad_debt'],
    ];
}


/**
 * اگر شرکت درخت حساب ندارد، بسازش.
 * تنبل صدا زده می‌شود تا شرکت‌های موجود هم پوشش داده شوند.
 *
 * @return int تعداد حساب ساخته‌شده (۰ یعنی از قبل داشت)
 */
function acc_ensure_tree(int $cid): int {
    $q = db()->prepare("SELECT COUNT(*) FROM accounts WHERE company_id = ?");
    $q->execute([$cid]);
    if ((int)$q->fetchColumn() > 0) return 0;

    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("INSERT INTO accounts
                (company_id, code, name, parent_id, level, type, nature, system_key)
                VALUES (?,?,?,?,?,?,?,?)");
        $byCode = [];
        $n = 0;
        foreach (acc_tree() as $a) {
            [$code, $name, $level, $type, $nature, $sys] = $a;
            // والد از روی کد پیدا می‌شود: 1101 ← 11 ← 1
            $parent = null;
            if ($level == 2) $parent = $byCode[substr($code, 0, 1)] ?? null;
            if ($level == 3) $parent = $byCode[substr($code, 0, 2)] ?? null;
            if ($level == 4) $parent = $byCode[substr($code, 0, 4)] ?? null;

            $ins->execute([$cid, $code, $name, $parent, $level, $type, $nature, $sys]);
            $byCode[$code] = (int)$pdo->lastInsertId();
            $n++;
        }
        if ($own) $pdo->commit();
        return $n;
    } catch (Exception $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('ACC[seed_fail] cid=' . $cid . ' ' . $e->getMessage());
        json_error('ساخت درخت حساب ناموفق بود', 500);
    }
}


/** شناسهٔ حساب از روی کلید سیستمی */
function acc_by_key(int $cid, string $key): ?int {
    $q = db()->prepare("SELECT id FROM accounts
                        WHERE company_id = ? AND system_key = ? AND is_active = 1 LIMIT 1");
    $q->execute([$cid, $key]);
    $id = $q->fetchColumn();
    return $id ? (int)$id : null;
}


/** شمارهٔ سند بعدی */
function acc_next_no(int $cid): string {
    $q = db()->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(entry_no,'-',-1) AS UNSIGNED)),0)
                        FROM journal_entries WHERE company_id = ?");
    $q->execute([$cid]);
    return 'JE-' . str_pad((string)((int)$q->fetchColumn() + 1), 6, '0', STR_PAD_LEFT);
}


/**
 * ثبت سند دوطرفه.
 *
 * قاعدهٔ بنیادی حسابداری: جمع بدهکار باید با جمع بستانکار برابر
 * باشد. اگر نباشد سند اصلاً ثبت نمی‌شود — این تنها چیزی است که
 * از بی‌معنا شدن کل دفتر جلوگیری می‌کند.
 *
 * @param array $lines هر سطر: [account_id, debit, credit, description?,
 *                              store_id?, user_id?, order_id?]
 * @return int شناسهٔ سند
 */
function acc_post_entry(int $cid, int $uid, string $date, array $lines,
                        string $kind = 'normal', ?string $desc = null,
                        ?string $refType = null, ?int $refId = null,
                        string $status = 'posted', bool $throwOnError = false): int {

    $fail = function (string $message, int $code = 400) use ($throwOnError): void {
        if ($throwOnError) throw new RuntimeException($message);
        json_error($message, $code);
    };

    if (count($lines) < 2) $fail('سند باید حداقل دو سطر داشته باشد');

    $sumD = 0; $sumC = 0; $clean = [];
    foreach ($lines as $i => $l) {
        $aid = (int)($l['account_id'] ?? 0);
        $d   = (int)round((float)($l['debit']  ?? 0));
        $c   = (int)round((float)($l['credit'] ?? 0));
        if (!$aid) $fail('سطر ' . ($i + 1) . ': حساب انتخاب نشده است');
        if ($d < 0 || $c < 0) $fail('سطر ' . ($i + 1) . ': مبلغ منفی مجاز نیست');
        if ($d > 0 && $c > 0) $fail('سطر ' . ($i + 1) . ': یک سطر نمی‌تواند هم بدهکار باشد هم بستانکار');
        if ($d === 0 && $c === 0) continue;   // سطر خالی نادیده گرفته می‌شود

        // حساب باید مال همین شرکت و فعال باشد
        $q = db()->prepare("SELECT id FROM accounts
                            WHERE id = ? AND company_id = ? AND is_active = 1 LIMIT 1");
        $q->execute([$aid, $cid]);
        if (!$q->fetch()) $fail('سطر ' . ($i + 1) . ': حساب یافت نشد یا غیرفعال است', 404);

        $sumD += $d; $sumC += $c;
        $clean[] = [$aid, $d, $c,
                    trim((string)($l['description'] ?? '')) ?: null,
                    !empty($l['store_id']) ? (int)$l['store_id'] : null,
                    !empty($l['user_id'])  ? (int)$l['user_id']  : null,
                    !empty($l['order_id']) ? (int)$l['order_id'] : null];
    }

    if (count($clean) < 2) $fail('سند باید حداقل دو سطر با مبلغ داشته باشد');
    if ($sumD !== $sumC)
        $fail('سند تراز نیست: بدهکار ' . number_format($sumD)
                 . ' و بستانکار ' . number_format($sumC)
                 . ' — اختلاف ' . number_format(abs($sumD - $sumC)));
    if ($sumD === 0) $fail('مبلغ سند صفر است');

    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $no = acc_next_no($cid);
        $pdo->prepare("INSERT INTO journal_entries
                (company_id, entry_no, entry_date, kind, description, status,
                 total_debit, total_credit, ref_type, ref_id, created_by, posted_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$cid, $no, $date, $kind, $desc, $status,
                       $sumD, $sumC, $refType, $refId, $uid,
                       $status === 'posted' ? date('Y-m-d H:i:s') : null]);
        $eid = (int)$pdo->lastInsertId();

        $il = $pdo->prepare("INSERT INTO journal_lines
                (company_id, entry_id, account_id, debit, credit, description,
                 store_id, user_id, order_id, sort_order)
                VALUES (?,?,?,?,?,?,?,?,?,?)");
        foreach ($clean as $i => $c)
            $il->execute([$cid, $eid, $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $i]);

        if ($own) $pdo->commit();
        return $eid;
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        if ($throwOnError) throw $e;
        // سند تکراری خودکار: کلید یکتای ref
        if (strpos($e->getMessage(), 'uniq_je_ref') !== false)
            $fail('برای این رویداد از قبل سند صادر شده است', 409);
        error_log('ACC[post_fail] cid=' . $cid . ' ' . $e->getMessage());
        $fail('ثبت سند ناموفق بود', 500);
    }
}


/** آیا برای این رویداد سند خودکار خورده است */
function acc_has_ref(int $cid, string $refType, int $refId): bool {
    $q = db()->prepare("SELECT id FROM journal_entries
                        WHERE company_id = ? AND ref_type = ? AND ref_id = ?
                          AND status <> 'void' LIMIT 1");
    $q->execute([$cid, $refType, $refId]);
    return (bool)$q->fetch();
}

}
