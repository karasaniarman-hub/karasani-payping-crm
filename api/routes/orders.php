<?php
// GET /api/orders
if ($method === 'GET' && !$id) {
    $user   = require_role('superadmin', 'manager', 'supervisor', 'visitor','marketing','warehouse','dispatcher');
    $where  = [];
    $params = [];

    if ($user['role'] === 'visitor') {
        $where[]  = 'o.user_id = ?';
        $params[] = $user['uid'];
    } elseif ($user['role'] !== 'superadmin') {
        $where[]  = 'o.company_id = ?';
        $params[] = $user['cid'];
    }

    if (!empty($_GET['status']))   { $where[] = 'o.status = ?';           $params[] = $_GET['status']; }
    if (!empty($_GET['store_id'])) { $where[] = 'o.store_id = ?';         $params[] = $_GET['store_id']; }
    if (!empty($_GET['date']))     { $where[] = 'DATE(o.created_at) = ?'; $params[] = $_GET['date']; }

    $rf = branch_filter($user, 's');
    $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    if ($rf['sql']) { $whereSQL = ($whereSQL ?: 'WHERE 1=1') . $rf['sql']; $params = array_merge($params, $rf['params']); }

    $stmt = db()->prepare("
        SELECT o.*, 
               u.full_name as visitor_name,
               s.name as store_name, s.area as store_area,
               s.city as store_city, s.county as store_county, s.district as store_district,
               s.lat as store_lat, s.lng as store_lng,
               sm.name as shipping_name, sm.kind as shipping_kind
        FROM orders o
        LEFT JOIN users u ON u.id = o.user_id
        LEFT JOIN stores s ON s.id = o.store_id
        LEFT JOIN shipping_methods sm ON sm.id = o.shipping_method_id
        $whereSQL
        ORDER BY o.created_at DESC
        LIMIT 100
    ");
    $stmt->execute($params);
    $orders = $stmt->fetchAll();

    // Get items for each order
    foreach ($orders as &$order) {
        $stmt2 = db()->prepare("
            SELECT oi.*, p.name as product_name, p.sku, p.unit
            FROM order_items oi
            LEFT JOIN products p ON p.id = oi.product_id
            WHERE oi.order_id = ?
        ");
        $stmt2->execute([$order['id']]);
        $order['items'] = $stmt2->fetchAll();
    }

    json_success(['orders' => $orders]);
}

// GET /api/orders/{id}
if ($method === 'GET' && $id) {
    $user = require_role('superadmin', 'manager', 'supervisor', 'visitor','marketing','warehouse','dispatcher');

    $detailWhere = ['o.id = ?'];
    $detailParams = [$id];

    if ($user['role'] === 'visitor') {
        $detailWhere[] = 'o.user_id = ?';
        $detailParams[] = (int)$user['uid'];
    } elseif ($user['role'] !== 'superadmin') {
        $detailWhere[] = 'o.company_id = ?';
        $detailParams[] = (int)$user['cid'];
    }

    $detailBranch = branch_filter($user, 's');
    if (!empty($detailBranch['sql'])) {
        $detailWhere[] = ltrim(preg_replace('/^\s*AND\s+/i', '', $detailBranch['sql']));
        $detailParams = array_merge($detailParams, $detailBranch['params']);
    }

    $stmt = db()->prepare("
        SELECT o.*, u.full_name as visitor_name,
               s.name as store_name, s.phone as store_phone, s.address as store_address
        FROM orders o
        LEFT JOIN users u ON u.id = o.user_id
        LEFT JOIN stores s ON s.id = o.store_id AND s.company_id = o.company_id
        WHERE " . implode(' AND ', $detailWhere) . "
    ");
    $stmt->execute($detailParams);
    $order = $stmt->fetch();
    if (!$order) json_error('سفارش یافت نشد', 404);

    $stmt2 = db()->prepare("
        SELECT oi.*, p.name as product_name, p.sku, p.unit, p.image
        FROM order_items oi
        LEFT JOIN products p ON p.id = oi.product_id
        WHERE oi.order_id = ?
    ");
    $stmt2->execute([$id]);
    $order['items'] = $stmt2->fetchAll();

    json_success(['order' => $order]);
}

// POST /api/orders - create order
if ($method === 'POST' && !$id) {
    $user = require_role('visitor', 'supervisor', 'manager','marketing');
    $body = get_body();

    if (empty($body['store_id'])) json_error('شناسه فروشگاه الزامی است');
    if (empty($body['items']) || !is_array($body['items'])) json_error('آیتم‌های سفارش الزامی است');

    // Calculate totals
    $total = 0;
    $items = [];

    foreach ($body['items'] as $item) {
        if (empty($item['product_id']) || empty($item['qty'])) continue;

        $stmt = db()->prepare("SELECT id, price, name, discount_percent, discount_from, discount_to
                               FROM products WHERE id = ? AND company_id = ? AND status = 'active'");
        $stmt->execute([$item['product_id'], $user['cid']]);
        $product = $stmt->fetch();
        if (!$product) continue;

        // ═══ discount-v1 — قیمت همیشه سمت سرور محاسبه می‌شود ═══
        // مقدار unit_price ارسالی مرورگر عمداً نادیده گرفته می‌شود.
        $unit_price  = product_price_now($product);
        $total_price = $unit_price * $item['qty'];
        $total      += $total_price;

        $items[] = [
            'product_id'  => $product['id'],
            'qty'         => (int)$item['qty'],
            'unit_price'  => $unit_price,
            'total_price' => $total_price,
        ];
    }

    if (empty($items)) json_error('هیچ آیتم معتبری در سفارش وجود ندارد');

    // ═══ order-idempotency-v1 ═══
    // شناسهٔ یکتای تلاش ثبت از سمت گوشی. اگر همین شناسه قبلاً ثبت شده،
    // سفارش موجود برگردانده می‌شود تا قطعی لحظه‌ای اینترنت سفارش دوتایی نسازد.
    $clientRef = trim((string)($body['client_ref'] ?? ''));
    if ($clientRef !== '') {
        if (!preg_match('/^[A-Za-z0-9\-_]{8,40}$/', $clientRef)) {
            $clientRef = '';                       // نامعتبر → نادیده گرفته می‌شود
        } else {
            $dup = db()->prepare("SELECT id, order_no, total_amount, discount, final_amount
                                  FROM orders
                                  WHERE company_id = ? AND client_ref = ? LIMIT 1");
            $dup->execute([$user['cid'], $clientRef]);
            if ($prev = $dup->fetch()) {
                $ic = db()->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ?");
                $ic->execute([(int)$prev['id']]);
                json_success([
                    'id'          => (int)$prev['id'],
                    'order_no'    => $prev['order_no'],
                    'total'       => (int)$prev['total_amount'],
                    'discount'    => (int)$prev['discount'],
                    'final'       => (int)$prev['final_amount'],
                    'commission'  => 0,
                    'items_count' => (int)$ic->fetchColumn(),
                    'duplicate'   => true,
                    'invoice_url' => function_exists('inv_public_url')
                                   ? inv_public_url((int)$prev['id']) : null,
                ], 'این سفارش قبلاً ثبت شده بود');
            }
        }
    }


    $pdo = db();
    // استانِ سفارش از فروشگاه (واحد شعبه)
    tenant_require('stores', $body['store_id'] ?? 0, 'فروشگاه یافت نشد');   // tenant-guard-v1
    $pst = $pdo->prepare("SELECT province FROM stores WHERE id = ? LIMIT 1");
    $pst->execute([$body['store_id']]);
    $order_province = $pst->fetchColumn() ?: null;
    // مسیریابی سفارش به انبار (ویزیتور → استان → انبار اصلی)
    $order_warehouse = resolve_order_warehouse($user['cid'], $user['uid'], $order_province);

    // روش ارسال مورد نظر مشتری (ترجیح ویزیتور — قابل تغییر توسط سرپرست فروش و پخش)
    $ship_mid = (int)($body['shipping_method_id'] ?? 0);
    if ($ship_mid) {
        $sm = db()->prepare("SELECT id FROM shipping_methods WHERE id=? AND company_id=? AND active=1 LIMIT 1");
        $sm->execute([$ship_mid, $user['cid']]);
        if (!$sm->fetch()) $ship_mid = 0;
    }

    // Validate and persist the payment method selected at order creation.
    $paymentType = strtolower(trim((string)($body['payment_type'] ?? 'cash')));
    $allowedPaymentTypes = ['cash', 'credit', 'check', 'consignment', 'online'];

    if (!in_array($paymentType, $allowedPaymentTypes, true)) {
        json_error('نوع پرداخت نامعتبر است');
    }

    $discountRaw = $body['discount'] ?? 0;
    if (!is_numeric($discountRaw) || (float)$discountRaw !== (float)(int)$discountRaw) {
        json_error('تخفیف سفارش باید عدد صحیح باشد');
    }

    $discount = (int)$discountRaw;
    if ($discount < 0 || $discount > $total) {
        json_error('مبلغ تخفیف خارج از محدوده مجاز است');
    }

    $final_amount = $total - $discount;
    if ($final_amount <= 0) {
        json_error('مبلغ نهایی سفارش باید بیشتر از صفر باشد');
    }

    $order_no = generate_order_no($user['cid']);

    if ($paymentType === 'online') {
        if ($discount !== 0) {
            json_error('پرداخت آنلاین برای سفارش دارای تخفیف تا زمان تعریف سیاست تخفیف سمت سرور فعال نیست', 409);
        }

        try {
            $payping = db()->prepare(
                "SELECT 1 FROM tenant_payment_provider_settings
                 WHERE company_id = ? AND provider = 'payping' AND enabled = 1
                   AND secret_ref IS NOT NULL AND secret_ref <> ''
                 LIMIT 1"
            );
            $payping->execute([(int)$user['cid']]);
            $paypingConfigured = (bool)$payping->fetchColumn();
        } catch (Throwable $e) {
            error_log('ORDER[payping_config] cid=' . (int)$user['cid'] . ' ' . get_class($e));
            json_error('تنظیمات پرداخت آنلاین در دسترس نیست', 503);
        }

        if (!$paypingConfigured) {
            json_error('درگاه PayPing برای این شرکت پیکربندی نشده است', 409);
        }
    }

    $paymentDueDate = null;

    if (in_array($paymentType, ['credit', 'consignment'], true)) {
        $rawPaymentDate = trim((string)($body['payment_due_date'] ?? ''));
        $parsedPaymentDate = DateTime::createFromFormat('!Y-m-d', $rawPaymentDate);
        $dateErrors = DateTime::getLastErrors();

        if (
            !$parsedPaymentDate ||
            ($dateErrors !== false &&
                ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) ||
            $parsedPaymentDate->format('Y-m-d') !== $rawPaymentDate
        ) {
            json_error('تاریخ تسویه یا امانت نامعتبر است');
        }

        $paymentDueDate = $rawPaymentDate;
    }

    $pdo->beginTransaction();

    try {
        $pdo->prepare("INSERT INTO orders (company_id, visit_id, user_id, store_id, order_no, total_amount, discount, final_amount, note, payment_type, payment_due_date, province, warehouse_id, shipping_method_id, client_ref, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft')")
            ->execute([
                $user['cid'],
                $body['visit_id'] ?? null,
                $user['uid'],
                $body['store_id'],
                $order_no,
                $total,
                $discount,
                $final_amount,
                $body['note'] ?? null,
                $paymentType,
                $paymentDueDate,
                $order_province,
                $order_warehouse,
                $ship_mid ?: null,
                $clientRef !== '' ? $clientRef : null,   // order-idempotency-v1
            ]);

        $order_id = $pdo->lastInsertId();

        // ═══ cost-at-sale-v1 ═══
        // بهای تمام‌شده در لحظهٔ فروش قفل می‌شود. بدون این، تغییر
        // بعدی قیمت خرید، سود سفارش‌های گذشته را هم عوض می‌کرد.
        $__cost = $pdo->prepare("SELECT cost_price FROM products
                                 WHERE id = ? AND company_id = ? LIMIT 1");
        $__ins = $pdo->prepare("INSERT INTO order_items
                (order_id, product_id, qty, unit_price, total_price, cost_at_sale)
                VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($items as $item) {
            $__cost->execute([$item['product_id'], $user['cid']]);
            $__c = $__cost->fetchColumn();
            $__ins->execute([$order_id, $item['product_id'], $item['qty'],
                             $item['unit_price'], $item['total_price'],
                             $__c !== false ? (int)$__c : null]);
        }

        // Calculate commission
        $stmt = db()->prepare("SELECT * FROM commission_rules WHERE company_id = ? AND (user_id = ? OR user_id IS NULL) ORDER BY user_id DESC LIMIT 1");
        $stmt->execute([$user['cid'], $user['uid']]);
        $rule = $stmt->fetch();
        $commission = 0;
        if ($rule) {
            $commission = $rule['type'] === 'percent'
                ? ($final_amount * $rule['value'] / 100)
                : $rule['value'];
        }

        $pdo->commit();

        // invoice-link-v1: generate the same signed URL for response and SMS.
        $invoiceUrl = function_exists('inv_public_url')
            ? inv_public_url((int)$order_id) : null;

        // مستقل‌سازی تنظیمات پیامک سفارش؛ پیش‌فرض روشن برای حفظ رفتار فعلی.
        $orderSmsSettings = [
            'visitor_order_sms_enabled' => '1',
            'marketing_order_sms_enabled' => '1'
        ];
        try {
            $settingsQuery = $pdo->prepare(
                "SELECT skey, svalue FROM company_settings
                 WHERE company_id = ?
                   AND skey IN ('visitor_order_sms_enabled', 'marketing_order_sms_enabled')"
            );
            $settingsQuery->execute([(int)$user['cid']]);
            foreach ($settingsQuery->fetchAll(PDO::FETCH_ASSOC) as $settingRow) {
                if (array_key_exists($settingRow['skey'], $orderSmsSettings)) {
                    $orderSmsSettings[$settingRow['skey']] = (string)$settingRow['svalue'];
                }
            }
        } catch (Throwable $settingsException) {
            // خطای تنظیمات نباید پاسخ ثبت سفارش را مختل کند.
            error_log('Order SMS settings read failed; order_id=' . (int)$order_id);
        }

        // order-invoice-sms-v1: visitor only, new orders only.
        // Claim the unique order_id BEFORE contacting Homa to prevent retries.
        if (
            ($user['role'] ?? '') === 'visitor' &&
            ($orderSmsSettings['visitor_order_sms_enabled'] ?? '1') === '1'
        ) {
            $smsClaimed = false;

            try {
                $claim = $pdo->prepare(
                    "INSERT INTO order_invoice_sms (order_id, company_id, status)
                     VALUES (?, ?, 'processing')"
                );
                $claim->execute([(int)$order_id, (int)$user['cid']]);
                $smsClaimed = true;

                $storePhoneQuery = $pdo->prepare(
                    "SELECT buyer_phone FROM stores
                     WHERE id = ? AND company_id = ? LIMIT 1"
                );
                $storePhoneQuery->execute([
                    (int)$body['store_id'],
                    (int)$user['cid']
                ]);
                $buyerPhone = trim((string)$storePhoneQuery->fetchColumn());

                if ($buyerPhone === '') {
                    $pdo->prepare(
                        "UPDATE order_invoice_sms
                         SET status = 'skipped', error = ?
                         WHERE order_id = ? AND company_id = ?"
                    )->execute([
                        'شماره خریدار ثبت نشده است',
                        (int)$order_id,
                        (int)$user['cid']
                    ]);
                } else {
                    require_once __DIR__ . '/../homa_sms.php';

                    $homaSettings = get_settings(['homa_enabled', 'homa_token']);
                    $homaEnabled = ($homaSettings['homa_enabled'] ?? '') === '1';
                    $homaTokenSet = trim((string)($homaSettings['homa_token'] ?? '')) !== '';

                    $normalizedPhone = homa_normalize_mobile($buyerPhone);

                    if (!$homaEnabled || !$homaTokenSet) {
                        $pdo->prepare(
                            "UPDATE order_invoice_sms
                             SET phone = ?, status = 'skipped', error = ?
                             WHERE order_id = ? AND company_id = ?"
                        )->execute([
                            $normalizedPhone,
                            'سرویس هما فعال نیست یا توکن تنظیم نشده است',
                            (int)$order_id,
                            (int)$user['cid']
                        ]);
                    } elseif (!preg_match('/^09\d{9}$/', $normalizedPhone)) {
                        $pdo->prepare(
                            "UPDATE order_invoice_sms
                             SET phone = ?, status = 'skipped', error = ?
                             WHERE order_id = ? AND company_id = ?"
                        )->execute([
                            $normalizedPhone,
                            'شماره خریدار معتبر نیست',
                            (int)$order_id,
                            (int)$user['cid']
                        ]);
                    } elseif (!$invoiceUrl) {
                        $pdo->prepare(
                            "UPDATE order_invoice_sms
                             SET phone = ?, status = 'skipped', error = ?
                             WHERE order_id = ? AND company_id = ?"
                        )->execute([
                            $normalizedPhone,
                            'لینک فاکتور تولید نشد',
                            (int)$order_id,
                            (int)$user['cid']
                        ]);
                    } else {
                        $pdo->prepare(
                            "UPDATE order_invoice_sms
                             SET phone = ?
                             WHERE order_id = ? AND company_id = ?"
                        )->execute([
                            $normalizedPhone,
                            (int)$order_id,
                            (int)$user['cid']
                        ]);

                        // Build tenant-scoped invoice SMS text; Homa delivery logic remains unchanged.
                        $smsOrderQuery = $pdo->prepare(
                            "SELECT o.order_no, o.final_amount, o.payment_type,
                                    o.payment_due_date, o.created_at,
                                    u.full_name, u.gender,
                                    s.name AS store_name,
                                    c.name AS company_name
                             FROM orders o
                             INNER JOIN users u
                               ON u.id = o.user_id AND u.company_id = o.company_id
                             INNER JOIN stores s
                               ON s.id = o.store_id AND s.company_id = o.company_id
                             INNER JOIN companies c ON c.id = o.company_id
                             WHERE o.id = ? AND o.company_id = ?
                             LIMIT 1"
                        );
                        $smsOrderQuery->execute([(int)$order_id, (int)$user['cid']]);
                        $smsOrder = $smsOrderQuery->fetch(PDO::FETCH_ASSOC);

                        if (!$smsOrder) {
                            throw new RuntimeException('اطلاعات سفارش برای ساخت متن پیامک پیدا نشد');
                        }

                        $gender = strtolower(trim((string)($smsOrder['gender'] ?? '')));
                        $visitorTitle = $gender === 'male' ? 'آقا' :
                            ($gender === 'female' ? 'خانم' : '');
                        $visitorName = trim(
                            $visitorTitle . ' ' . (string)($smsOrder['full_name'] ?? '')
                        );

                        $smsDate = jd_format($smsOrder['created_at'] ?? '');
                        $smsAmount = number_format((int)$smsOrder['final_amount']);
                        $paymentLine = '';

                        if (in_array($smsOrder['payment_type'], ['credit', 'consignment'], true)) {
                            $dueDate = jd_format($smsOrder['payment_due_date'] ?? '');
                            if ($dueDate !== '') {
                                $paymentLine = 'تاریخ تسویه: ' . $dueDate;
                            }
                        } elseif ($smsOrder['payment_type'] === 'check') {
                            $paymentLine = 'هنگام تحویل کالا چک دریافت می‌شود.';
                        }

                        $smsText = 'مسئول خرید ' . (string)$smsOrder['store_name'] . " گرامی،\n\n" .
                            'سفارش شما به شماره فاکتور ' . (string)$smsOrder['order_no'] .
                            ' توسط ' . $visitorName .
                            ' به مبلغ ' . $smsAmount . ' تومان در تاریخ ' . $smsDate .
                            ' ثبت گردید.';

                        if ($paymentLine !== '') {
                            $smsText .= "\n\n" . $paymentLine;
                        }

                        $smsText .= "\n\nلینک فاکتور:\n" . $invoiceUrl .
                            "\n\n" . (string)$smsOrder['company_name'] .
                            ' از اعتماد شما سپاسگزار است.';

                        $smsResult = homa_send_sms($normalizedPhone, $smsText);

                        if (!empty($smsResult['ok'])) {
                            $pdo->prepare(
                                "UPDATE order_invoice_sms
                                 SET status = 'sent', provider_message_id = ?, error = NULL
                                 WHERE order_id = ? AND company_id = ?"
                            )->execute([
                                isset($smsResult['id']) ? (string)$smsResult['id'] : null,
                                (int)$order_id,
                                (int)$user['cid']
                            ]);
                        } else {
                            $knownFailure = !empty($smsResult['code']);
                            $pdo->prepare(
                                "UPDATE order_invoice_sms
                                 SET status = ?, error = ?
                                 WHERE order_id = ? AND company_id = ?"
                            )->execute([
                                $knownFailure ? 'failed' : 'unknown',
                                mb_substr((string)($smsResult['error'] ?? 'نتیجه ارسال نامشخص است'), 0, 1000),
                                (int)$order_id,
                                (int)$user['cid']
                            ]);
                        }
                    }
                }
            } catch (Throwable $smsException) {
                // Never let SMS failure change the already-committed order result.
                if ($smsClaimed) {
                    try {
                        $pdo->prepare(
                            "UPDATE order_invoice_sms
                             SET status = 'unknown', error = ?
                             WHERE order_id = ? AND company_id = ?
                               AND status = 'processing'"
                        )->execute([
                            'خطا هنگام پردازش پیامک؛ ارسال مجدد خودکار ممنوع است',
                            (int)$order_id,
                            (int)$user['cid']
                        ]);
                    } catch (Throwable $ignored) {
                        // A remaining processing row is treated as non-retryable.
                    }
                }
                error_log('Order invoice SMS processing failed; order_id=' . (int)$order_id);
            }
        }


        // order-marketing-sms-v1: independent, tenant-scoped and non-retryable.
        if (($user['role'] ?? '') === 'visitor') {
            $marketingSmsClaimed = false;
            $marketingUserId = null;
            $marketingPhone = '';

            try {
                // Claim before any lookup or provider call; unique(order_id, company_id).
                $marketingClaim = $pdo->prepare(
                    "INSERT INTO order_marketing_sms
                        (order_id, company_id, user_id, phone, status)
                     VALUES (?, ?, NULL, '', 'processing')"
                );
                $marketingClaim->execute([(int)$order_id, (int)$user['cid']]);
                $marketingSmsClaimed = true;

                $skipReason = null;

                if (($orderSmsSettings['marketing_order_sms_enabled'] ?? '1') !== '1') {
                    $skipReason = 'ارسال پیامک سرپرست فروش غیرفعال است';
                }

                if ($skipReason === null) {
                    $marketingOrderQuery = $pdo->prepare(
                        "SELECT o.order_no, o.final_amount, o.payment_type,
                                o.payment_due_date, u.full_name
                         FROM orders o
                         INNER JOIN users u
                           ON u.id = o.user_id AND u.company_id = o.company_id
                         WHERE o.id = ? AND o.company_id = ?
                         LIMIT 1"
                    );
                    $marketingOrderQuery->execute([
                        (int)$order_id,
                        (int)$user['cid']
                    ]);
                    $marketingOrder = $marketingOrderQuery->fetch(PDO::FETCH_ASSOC);

                    if (!$marketingOrder) {
                        throw new RuntimeException('اطلاعات سفارش یا ویزیتور پیدا نشد');
                    }

                    // تمام ردیف‌های مناطق باید متعلق به دقیقاً یک سرپرست باشند.
                    $regionQuery = $pdo->prepare(
                        "SELECT assigned_by
                         FROM user_regions
                         WHERE user_id = ? AND company_id = ?"
                    );
                    $regionQuery->execute([
                        (int)$user['uid'],
                        (int)$user['cid']
                    ]);
                    $regionOwners = $regionQuery->fetchAll(PDO::FETCH_COLUMN);

                    if (!$regionOwners) {
                        $skipReason = 'برای ویزیتور منطقه‌ای ثبت نشده است';
                    } elseif (in_array(null, $regionOwners, true)) {
                        $skipReason = 'حداقل یک منطقه فاقد سرپرست منتسب است';
                    } else {
                        $distinctOwners = array_values(
                            array_unique(array_map('intval', $regionOwners))
                        );

                        if (count($distinctOwners) !== 1 || $distinctOwners[0] < 1) {
                            $skipReason = 'مناطق ویزیتور دقیقاً یک سرپرست مشترک ندارند';
                        } else {
                            $marketingUserId = $distinctOwners[0];

                            $marketingUserQuery = $pdo->prepare(
                                "SELECT id, phone
                                 FROM users
                                 WHERE id = ?
                                   AND company_id = ?
                                   AND role = 'marketing'
                                   AND status = 'active'
                                 LIMIT 1"
                            );
                            $marketingUserQuery->execute([
                                $marketingUserId,
                                (int)$user['cid']
                            ]);
                            $marketingUser = $marketingUserQuery->fetch(PDO::FETCH_ASSOC);

                            if (!$marketingUser) {
                                $skipReason = 'سرپرست منتسب فعال با نقش سرپرست فروش در این شرکت پیدا نشد';
                            } else {
                                require_once __DIR__ . '/../homa_sms.php';
                                $marketingPhone = homa_normalize_mobile(
                                    trim((string)($marketingUser['phone'] ?? ''))
                                );

                                if (!preg_match('/^09\d{9}$/', $marketingPhone)) {
                                    $skipReason = 'شماره موبایل سرپرست فروش معتبر نیست';
                                }
                            }
                        }
                    }
                }

                if ($skipReason === null) {
                    $homaSettings = get_settings(['homa_enabled', 'homa_token']);
                    $homaEnabled = ($homaSettings['homa_enabled'] ?? '') === '1';
                    $homaTokenSet = trim((string)($homaSettings['homa_token'] ?? '')) !== '';

                    if (!$homaEnabled || !$homaTokenSet) {
                        $skipReason = 'سرویس هما فعال نیست یا توکن تنظیم نشده است';
                    }
                }

                if ($skipReason !== null) {
                    $pdo->prepare(
                        "UPDATE order_marketing_sms
                         SET user_id = ?, phone = ?, status = 'skipped', error = ?
                         WHERE order_id = ? AND company_id = ? AND status = 'processing'"
                    )->execute([
                        $marketingUserId,
                        $marketingPhone,
                        $skipReason,
                        (int)$order_id,
                        (int)$user['cid']
                    ]);
                } else {
                    $paymentLabels = [
                        'cash' => 'نقدی',
                        'credit' => 'اعتباری',
                        'check' => 'چکی',
                        'consignment' => 'امانی',
                        'online' => 'آنلاین'
                    ];
                    $paymentLabel = $paymentLabels[$marketingOrder['payment_type']] ?? 'نامشخص';
                    $visitorName = trim((string)$marketingOrder['full_name']);

                    $marketingSmsText =
                        'یک سفارش بصورت تسویه ' . $paymentLabel . "\n" .
                        'توسط ویزیتور ' . $visitorName . "\n" .
                        'به شماره فاکتور ' . (string)$marketingOrder['order_no'] . "\n" .
                        'به مبلغ ' . number_format((int)$marketingOrder['final_amount']) . ' تومان';

                    // فقط payment_due_date؛ هرگز از check_date استفاده نمی‌شود.
                    $dueDate = trim((string)($marketingOrder['payment_due_date'] ?? ''));
                    if ($dueDate !== '') {
                        $formattedDueDate = jd_format($dueDate);
                        if ($formattedDueDate !== '') {
                            $marketingSmsText .= "\nبا تاریخ تسویه " . $formattedDueDate;
                        }
                    }
                    $marketingSmsText .= "\nثبت گردید.";

                    $marketingSmsResult = homa_send_sms(
                        $marketingPhone,
                        $marketingSmsText
                    );

                    if (!empty($marketingSmsResult['ok'])) {
                        $pdo->prepare(
                            "UPDATE order_marketing_sms
                             SET user_id = ?, phone = ?, status = 'sent',
                                 provider_message_id = ?, error = NULL
                             WHERE order_id = ? AND company_id = ?"
                        )->execute([
                            $marketingUserId,
                            $marketingPhone,
                            isset($marketingSmsResult['id'])
                                ? (string)$marketingSmsResult['id'] : null,
                            (int)$order_id,
                            (int)$user['cid']
                        ]);
                    } else {
                        $knownFailure = !empty($marketingSmsResult['code']);
                        $pdo->prepare(
                            "UPDATE order_marketing_sms
                             SET user_id = ?, phone = ?, status = ?, error = ?
                             WHERE order_id = ? AND company_id = ?"
                        )->execute([
                            $marketingUserId,
                            $marketingPhone,
                            $knownFailure ? 'failed' : 'unknown',
                            mb_substr(
                                (string)($marketingSmsResult['error'] ?? 'نتیجه ارسال نامشخص است'),
                                0,
                                1000
                            ),
                            (int)$order_id,
                            (int)$user['cid']
                        ]);
                    }
                }
            } catch (Throwable $marketingSmsException) {
                // شکست یا تکراری بودن Claim نباید ثبت سفارش را مختل کند.
                if ($marketingSmsClaimed) {
                    try {
                        $pdo->prepare(
                            "UPDATE order_marketing_sms
                             SET status = 'unknown', error = ?
                             WHERE order_id = ? AND company_id = ?
                               AND status = 'processing'"
                        )->execute([
                            'خطا هنگام پردازش پیامک سرپرست؛ ارسال مجدد خودکار ممنوع است',
                            (int)$order_id,
                            (int)$user['cid']
                        ]);
                    } catch (Throwable $ignored) {
                        // ردیف processing نیز غیرقابل ارسال مجدد تلقی می‌شود.
                    }
                }
                error_log(
                    'Order marketing SMS processing failed; order_id=' . (int)$order_id
                );
            }
        }

        json_success([
            'id'          => $order_id,
            'order_no'    => $order_no,
            'total'       => $total,
            'discount'    => $discount,
            'final'       => $final_amount,
            'commission'  => (int)$commission,
            'items_count' => count($items),
            // invoice-link-v1 — لینک امضاشدهٔ فاکتور، بدون توکن هویتی.
            // مرورگر دیگر لینک نمی‌سازد تا توکن ویزیتور نشت نکند.
            'invoice_url' => $invoiceUrl,
        ], 'سفارش با موفقیت ثبت شد');

    } catch (Exception $e) {
        $pdo->rollBack();

        // ═══ order-idempotency-v1 ═══
        // اگر دو تلاش همزمان از یک گوشی برسند، یکی به ایندکس یکتا می‌خورد.
        // به‌جای خطا، همان سفارشی که ثبت شده برگردانده می‌شود.
        if ($clientRef !== '' && (int)$e->getCode() === 23000) {
            $q = db()->prepare("SELECT id, order_no, total_amount, discount, final_amount
                                FROM orders WHERE company_id = ? AND client_ref = ? LIMIT 1");
            $q->execute([$user['cid'], $clientRef]);
            if ($prev = $q->fetch()) {
                $ic = db()->prepare("SELECT COUNT(*) FROM order_items WHERE order_id = ?");
                $ic->execute([(int)$prev['id']]);
                json_success([
                    'id'          => (int)$prev['id'],
                    'order_no'    => $prev['order_no'],
                    'total'       => (int)$prev['total_amount'],
                    'discount'    => (int)$prev['discount'],
                    'final'       => (int)$prev['final_amount'],
                    'commission'  => 0,
                    'items_count' => (int)$ic->fetchColumn(),
                    'duplicate'   => true,
                    'invoice_url' => function_exists('inv_public_url')
                                   ? inv_public_url((int)$prev['id']) : null,
                ], 'این سفارش قبلاً ثبت شده بود');
            }
        }

        json_error('خطا در ثبت سفارش: ' . $e->getMessage(), 500);
    }
}


// Tenant-scoped cancellation gate shared by reject and DELETE.
$orderCancelSafely = static function (int $orderId, array $actor): void {
    $pdo = db();
    if ($pdo->inTransaction()) {
        throw new RuntimeException('Order cancellation route must own its transaction.');
    }

    $pdo->beginTransaction();

    try {
        if (($actor['role'] ?? '') === 'superadmin') {
            $q = $pdo->prepare("SELECT id, company_id, store_id FROM orders WHERE id = ? FOR UPDATE");
            $q->execute([$orderId]);
        } else {
            $q = $pdo->prepare(
                "SELECT id, company_id, store_id FROM orders
                 WHERE id = ? AND company_id = ? FOR UPDATE"
            );
            $q->execute([$orderId, (int)($actor['cid'] ?? 0)]);
        }

        $order = $q->fetch();
        if (!$order) {
            throw new DomainException('order_not_found_or_not_owned');
        }

        $store = $pdo->prepare(
            "SELECT id FROM stores WHERE id = ? AND company_id = ? FOR UPDATE"
        );
        $store->execute([(int)$order['store_id'], (int)$order['company_id']]);

        if (!$store->fetchColumn()) {
            throw new DomainException('order_store_missing');
        }

        $table = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'order_payment_transactions'"
        );
        $table->execute();

        if ((int)$table->fetchColumn() > 0) {
            $payments = $pdo->prepare(
                "SELECT 1 FROM order_payment_transactions
                 WHERE company_id = ? AND order_id = ?
                   AND (reservation_state = 'active' OR status = 'succeeded')
                 LIMIT 1"
            );
            $payments->execute([(int)$order['company_id'], $orderId]);

            if ($payments->fetchColumn()) {
                throw new DomainException('order_has_active_or_succeeded_payping_payment');
            }
        }

        $update = $pdo->prepare(
            "UPDATE orders SET status = 'cancelled'
             WHERE id = ? AND company_id = ?"
        );
        $update->execute([$orderId, (int)$order['company_id']]);

        if ($update->rowCount() !== 1) {
            throw new RuntimeException('order_cancel_update_lost');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof DomainException) {
            if ($e->getMessage() === 'order_not_found_or_not_owned') {
                json_error('سفارش یافت نشد', 404);
            }
            if ($e->getMessage() === 'order_store_missing') {
                json_error('فروشگاه سفارش یافت نشد', 409);
            }
            if ($e->getMessage() === 'order_has_active_or_succeeded_payping_payment') {
                json_error('سفارش دارای پرداخت آنلاین فعال یا موفق است و لغو آن نیازمند بررسی مالی است', 409);
            }
        }

        error_log('ORDER[cancel] ' . get_class($e));
        json_error('لغو سفارش انجام نشد', 500);
    }
};

// PUT /api/orders/{id} - update workflow status
if ($method === 'PUT' && $id) {
    $user = require_role('manager','supervisor','superadmin','marketing','warehouse','dispatcher');
    $body = get_body();
    $action = $body['action'] ?? '';
    $role = $user['role'];

    // تغییر روش ارسال (ترجیح ثبت‌شده توسط ویزیتور — قابل اصلاح توسط سرپرست فروش و پخش)
    if ($action === 'set_shipping') {
        if (!in_array($role, ['manager','superadmin','marketing','dispatcher'])) {
            json_error('شما اجازه این اقدام را ندارید', 403);
        }
        $o = db()->prepare("SELECT company_id FROM orders WHERE id=? LIMIT 1");
        $o->execute([$id]);
        $ocid = $o->fetchColumn();
        if (!$ocid) json_error('سفارش یافت نشد', 404);
        if ($role !== 'superadmin' && (int)$ocid !== (int)$user['cid']) json_error('دسترسی غیرمجاز', 403);
        $mid = (int)($body['shipping_method_id'] ?? 0);
        if ($mid) {
            $sm = db()->prepare("SELECT id FROM shipping_methods WHERE id=? AND company_id=? AND active=1 LIMIT 1");
            $sm->execute([$mid, $ocid]);
            if (!$sm->fetch()) json_error('روش ارسال نامعتبر است', 404);

            // ═══ dispatch-routing-v1 ═══
            // ست کردن روش ارسال روی سفارشی که هنوز بسته‌بندی نشده،
            // وضعیت ناسازگار می‌سازد: سفارش روش ارسال دارد ولی چون در
            // ready نیست، در صفحهٔ مسیربندی دیده نمی‌شود و بی‌صدا گم
            // می‌شود. رسیدن به «آماده ارسال» باید از تابلوی پخش باشد
            // که وضعیت را هم درست جلو می‌برد.
            $ds = db()->prepare("SELECT delivery_status FROM orders WHERE id=? LIMIT 1");
            $ds->execute([$id]);
            $cur = (string)$ds->fetchColumn();
            if (in_array($cur, ['pending', 'voucher_sent', 'received'], true)) {
                json_error('برای تعیین روش ارسال، سفارش باید ابتدا بسته‌بندی و «آماده ارسال» شود. این کار از تابلوی سرپرست پخش انجام می‌شود.', 409);
            }
        }
        db()->prepare("UPDATE orders SET shipping_method_id = ? WHERE id = ? AND company_id = ?")
            ->execute([$mid ?: null, $id, (int)$ocid]);
        json_success([], 'روش ارسال به‌روزرسانی شد');
    }

    if ($action === 'reject') {
        if (!in_array($role, ['manager', 'superadmin', 'marketing'], true)) {
            json_error('شما اجازه این اقدام را ندارید', 403);
        }
        $orderCancelSafely((int)$id, $user);
        json_success(['action' => 'reject'], 'سفارش لغو شد');
    }

    $map = [
        'confirm'   => [['manager','superadmin','marketing'], 'confirmed', 'pending',    'سفارش تایید و به انبار ارسال شد'],
        'pack'     => [['manager','superadmin','warehouse'], null,        'packed',     'سفارش بسته بندی شد'],
        'dispatch' => [['manager','superadmin','dispatcher'],null,        'dispatched', 'سفارش ارسال شد'],
        'deliver'  => [['manager','superadmin','dispatcher'],'delivered', 'delivered',  'سفارش تحویل شد'],
    ];
    if (!isset($map[$action])) json_error('اقدام نامعتبر است');
    list($roles, $setStatus, $setDelivery, $msg) = $map[$action];
    if (!in_array($role, $roles)) json_error('شما اجازه این اقدام را ندارید', 403);
    $sets = []; $params = [];
    if ($setStatus !== null)   { $sets[] = 'status = ?';          $params[] = $setStatus; }
    if ($setDelivery !== null) { $sets[] = 'delivery_status = ?'; $params[] = $setDelivery; }
    if (isset($body['note']))  { $sets[] = 'note = ?';            $params[] = $body['note']; }
    if (!$sets) json_error('تغییری اعمال نشد');
    // ═══ accounting-auto-v1 ═══
    // پیش‌تر UPDATE فقط WHERE id = ? داشت: با شناسهٔ دلخواه می‌شد
    // وضعیت سفارش مستاجر دیگر را عوض کرد. حالا مالکیت صریح خوانده
    // و بررسی می‌شود. ($ocid فقط داخل بلوک set_shipping تعریف شده
    // بود و در این مسیر وجود نداشت.)
    $__o = db()->prepare("SELECT company_id FROM orders WHERE id = ? LIMIT 1");
    $__o->execute([$id]);
    $ordCid = (int)$__o->fetchColumn();
    if (!$ordCid) json_error('سفارش یافت نشد', 404);
    if ($role !== 'superadmin' && $ordCid !== (int)($user['cid'] ?? 0))
        json_error('دسترسی غیرمجاز', 403);

    $params[] = $id;
    $params[] = $ordCid;
    db()->prepare("UPDATE orders SET ".implode(', ', $sets)." WHERE id = ? AND company_id = ?")->execute($params);

    // با تأیید سرپرست فروش، سیستم خودکار حواله می‌سازد و به انبار می‌فرستد
    if ($action === 'confirm') {
        $ex = db()->prepare("SELECT id FROM warehouse_vouchers WHERE order_id=? LIMIT 1");
        $ex->execute([$id]);
        if (!$ex->fetch()) {
            $ocid = db()->query("SELECT company_id FROM orders WHERE id=".(int)$id)->fetchColumn();
            $vno  = 'HV-' . $id;
            db()->prepare("INSERT INTO warehouse_vouchers (company_id, order_id, voucher_no, status, created_by) VALUES (?,?,?, 'sent', ?)")
                ->execute([$ocid, $id, $vno, $user['uid'] ?? null]);
            db()->prepare("UPDATE orders SET voucher_no=?, voucher_sent_at=NOW(), delivery_status='voucher_sent' WHERE id=?")
                ->execute([$vno, $id]);
        }
    }

    // ═══ accounting-auto-v1 ═══
    // با تحویل، درآمد تحقق می‌یابد: دریافتنی بدهکار / فروش بستانکار،
    // و بهای تمام‌شده از موجودی خارج می‌شود.
    // عمداً پس از پاسخ‌دهی منطق اصلی و خطاناپذیر: اگر سند صادر نشود
    // تحویل سفارش نباید برگردد.
    if ($action === 'deliver') {
        $__f = __DIR__ . '/../acc_auto.php';
        if (is_file($__f)) {
            require_once $__f;
            if (function_exists('acc_auto_order_delivered'))
                acc_auto_order_delivered($ordCid, (int)$id, (int)($user['uid'] ?? 0));
        }
    }

    json_success(['action'=>$action], $msg);
}

// DELETE /api/orders/{id}
if ($method === 'DELETE' && $id) {
    $user = require_role('manager', 'superadmin','marketing');
    $orderCancelSafely((int)$id, $user);
    json_success([], 'سفارش لغو شد');
}

json_error('مسیر یافت نشد', 404);
