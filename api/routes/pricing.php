<?php
// ═══ تعرفه عمومی — بدون احراز هویت ═══
// منبع حقیقت: جدول‌های bundles و features که از پنل ادمین مدیریت می‌شوند.

// ═══ POST /api/pricing/calculate — محاسبه‌گر هوشمند قیمت (pricing-calc-v1) ═══
// منبع حقیقت: جدول‌های bundles و features (صفحهٔ سیاست‌گذاری اشتراک)
// ═══ POST /api/pricing/calculate — محاسبه‌گر هوشمند قیمت (pricing-calc-v2) ═══
// منبع حقیقت: جدول‌های bundles و features (صفحهٔ سیاست‌گذاری اشتراک)
// هیچ عددی اینجا هاردکد نیست؛ همه از پایگاه داده خوانده می‌شود.
if ($method === 'POST' && $id === 'calculate') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    $iv = function ($v, $min = 0, $max = 100000) {
        $n = (int)$v; if ($n < $min) $n = $min; if ($n > $max) $n = $max; return $n;
    };

    $req = [
        'business_type' => (string)($body['business_type'] ?? ''),
        'visitors'      => $iv($body['visitors'] ?? 0, 0),
        'supervisors'   => $iv($body['supervisors'] ?? 0, 0),
        'products'      => $iv($body['products'] ?? 0, 0),
        'warehouses'    => $iv($body['warehouses'] ?? 0, 0),
        'drivers'       => $iv($body['drivers'] ?? 0, 0),
        'modules'       => is_array($body['modules'] ?? null) ? $body['modules'] : [],
    ];

    // ── بسته‌ها ──
    $bs = db()->query("SELECT bkey,name,category,activation_price,monthly_price,status,is_purchasable,description
                       FROM bundles WHERE is_active=1
                       ORDER BY FIELD(category,'base','operational','service'), sort_order, id")->fetchAll();
    $bundleMap = [];
    foreach ($bs as $b) $bundleMap[$b['bkey']] = $b;

    // ── قابلیت‌ها/ظرفیت‌ها ──
    $fs = db()->query("SELECT fkey,name,ftype,base_price,quota_step,base_included,is_core
                       FROM features WHERE is_active=1 ORDER BY sort_order,id")->fetchAll();
    $featMap = [];
    foreach ($fs as $f) $featMap[$f['fkey']] = $f;

    $breakdown = [];
    $activation = 0;
    $monthly    = 0;

    // ── ۱) پلن پایه (همیشه) ──
    if (isset($bundleMap['base'])) {
        $b = $bundleMap['base'];
        $activation += (int)$b['activation_price'];
        $monthly    += (int)$b['monthly_price'];
        $breakdown[] = [
            'group' => 'plan', 'key' => 'base', 'title' => $b['name'],
            'note' => $b['description'],
            'activation' => (int)$b['activation_price'],
            'monthly' => (int)$b['monthly_price'],
            'removable' => false,
        ];
    }

    // ── ۲) ماژول‌های انتخابی ──
    $selectedModules = [];
    foreach ($req['modules'] as $mk) {
        $mk = (string)$mk;
        if ($mk === 'base' || !isset($bundleMap[$mk])) continue;
        $b = $bundleMap[$mk];
        if ((int)$b['is_purchasable'] !== 1) continue;
        $selectedModules[] = $mk;
        $activation += (int)$b['activation_price'];
        $monthly    += (int)$b['monthly_price'];
        $breakdown[] = [
            'group' => 'module', 'key' => $mk, 'title' => $b['name'],
            'note' => $b['description'],
            'activation' => (int)$b['activation_price'],
            'monthly' => (int)$b['monthly_price'],
            'status' => $b['status'],
            'removable' => true,
        ];
    }

    // ── ۳) ظرفیت‌های پلکانی ──
    // قیمت هر بسته = quota_step × base_price ؛ محصول از product_pricing (مطابق موتور خرید)
    $prodPricing = null;
    try { $prodPricing = db()->query("SELECT * FROM product_pricing ORDER BY id LIMIT 1")->fetch(); }
    catch (\Throwable $e) {}

    $capacityNeed = [
        'visitor'    => $req['visitors'],
        'supervisor' => $req['supervisors'],
        'product'    => $req['products'],
        'warehouse'  => $req['warehouses'],
        'driver'     => $req['drivers'],
    ];
    $capacityOut = [];

    foreach ($capacityNeed as $fkey => $need) {
        if (!isset($featMap[$fkey])) continue;
        $f = $featMap[$fkey];
        $included = (int)$f['base_included'];
        $step     = ((int)($f['quota_step'] ?? 0) > 0) ? (int)$f['quota_step'] : 1;
        $unit     = (int)$f['base_price'];
        $packPrice = $step * $unit;

        if ($fkey === 'product' && $prodPricing) {
            $included  = (int)($prodPricing['free_limit'] ?? $included);
            $step      = max(1, (int)($prodPricing['pack_size'] ?? $step));
            $packPrice = (int)($prodPricing['pack_price'] ?? $packPrice);
        }

        $extra = max(0, $need - $included);
        $packs = $extra > 0 ? (int)ceil($extra / $step) : 0;
        $cost  = $packs * $packPrice;
        $total = $included + $packs * $step;

        $capacityOut[$fkey] = [
            'name' => $f['name'], 'requested' => $need, 'included' => $included,
            'step' => $step, 'packs' => $packs, 'pack_price' => $packPrice,
            'provided' => $total, 'cost' => $cost,
        ];

        // راننده در «بستهٔ پخش» گنجانده شده؛ هزینهٔ جداگانه گرفته نشود
        $coveredByBundle = ($fkey === 'driver' && in_array('dispatch', $selectedModules, true));
        if ($coveredByBundle) {
            $capacityOut[$fkey]['cost'] = 0;
            $capacityOut[$fkey]['covered_by'] = 'dispatch';
            if ($cost > 0) {
                $breakdown[] = [
                    'group' => 'capacity', 'key' => $fkey,
                    'title' => 'ظرفیت ' . $f['name'],
                    'note'  => 'شامل بستهٔ پخش — بدون هزینهٔ اضافه',
                    'activation' => 0, 'monthly' => 0, 'removable' => false,
                ];
            }
            $cost = 0;
        }

        if ($cost > 0) {
            $activation += $cost;
            $breakdown[] = [
                'group' => 'capacity', 'key' => $fkey,
                'title' => 'ظرفیت ' . $f['name'],
                'note'  => $packs . ' بسته × ' . $step . ' عدد (پایهٔ رایگان: ' . $included . ')',
                'activation' => $cost, 'monthly' => 0, 'removable' => false,
            ];
        }
    }

    // ── ۴) پشتیبانی سالانه: درصدی از قیمت روز بسته‌ها ──
    $supportPct = (int) get_setting('support_annual_percent', 0);
    $bundlesSum = 0;
    foreach ($breakdown as $r) {
        if (in_array($r['group'], ['plan','module'], true)) $bundlesSum += (int)$r['activation'];
    }
    $annualSupport = (int) round($bundlesSum * $supportPct / 100);

    // ── ۵) پیامک (مصرفی) ──
    $smsUnit = (int) get_setting('sms_unit_price', 0);

    json_success([
        'request'    => $req,
        'breakdown'  => $breakdown,
        'capacity'   => $capacityOut,
        'modules'    => $selectedModules,
        'activation_fee' => $activation,
        'monthly_price'  => $monthly,
        'has_monthly'    => $monthly > 0,
        'support' => [
            'percent' => $supportPct,
            'base'    => $bundlesSum,
            'amount'  => $annualSupport,
            'note'    => 'پشتیبانی سالانه ' . $supportPct . '٪ از قیمت روز بسته‌ها',
        ],
        'sms' => [
            'unit_price' => $smsUnit,
            'note' => 'هزینهٔ پیامک بر اساس مصرف محاسبه می‌شود',
        ],
        'total_first' => $activation + $monthly,
        'currency'   => 'تومان',
        'period_days'=> 30,
    ]);
}

if ($method !== 'GET' || $id) json_error('مسیر یافت نشد', 404);

// بسته‌ها (پلن پایه + ماژول‌های عملیاتی + خدمات)
$b = db()->query("SELECT bkey, name, category, activation_price, monthly_price,
                         status, is_purchasable, description, icon, sort_order
                  FROM bundles
                  WHERE is_active = 1
                  ORDER BY FIELD(category,'base','operational','service'), sort_order, id");
$bundles = $b->fetchAll();

$base = null;
$modules = [];
foreach ($bundles as $row) {
    $row['activation_price'] = (int)$row['activation_price'];
    $row['monthly_price']    = (int)$row['monthly_price'];
    $row['is_purchasable']   = (int)$row['is_purchasable'];
    if ($row['category'] === 'base') { $base = $row; }
    else { $modules[] = $row; }
}

// ظرفیت‌ها و خدمات مصرفی
$f = db()->query("SELECT fkey, name, ftype, base_price, quota_step, base_included, is_core, sort_order
                  FROM features
                  WHERE is_active = 1
                  ORDER BY sort_order, id");
$capacities = [];
$consumables = [];
foreach ($f->fetchAll() as $row) {
    $row['base_price']    = (int)$row['base_price'];
    $row['quota_step']    = $row['quota_step'] === null ? null : (int)$row['quota_step'];
    $row['base_included'] = (int)$row['base_included'];
    $row['is_core']       = (int)$row['is_core'];
    if (in_array($row['ftype'], ['quota', 'bool_quota'], true)) {
        if (!$row['is_core']) $capacities[] = $row;
    } elseif ($row['base_price'] > 0 && !$row['is_core']) {
        $consumables[] = $row;
    }
}

// هزینه پیامک از تنظیمات سیستم (در صورت وجود)
$sms = null;
try {
    $s = db()->prepare("SELECT svalue FROM system_settings WHERE skey = 'sms_unit_price' LIMIT 1");
    $s->execute();
    $v = $s->fetchColumn();
    if ($v !== false && $v !== null && $v !== '') $sms = (int)$v;
} catch (Exception $e) { /* کلید تعریف نشده */ }

json_success([
    'base'        => $base,
    'modules'     => $modules,
    'capacities'  => $capacities,
    'consumables' => $consumables,
    'sms_price'   => $sms,
    'currency'    => 'تومان',
    'period_days' => 30,
]);
