<?php
// ═══════════════════════════════════════════════════════════
//  settlements.php — دفتر وصولی فروشگاه‌ها   (finance-panel-v1)
//
//  مسیرها
//    GET  /api/settlements                 فهرست وصولی‌ها
//    GET  /api/settlements/debts           بدهی فروشگاه‌ها
//    GET  /api/settlements/due             تسویه‌های سررسیدشده و نزدیک
//    GET  /api/settlements/checks          چک‌های در جریان
//    GET  /api/settlements/store/{id}      کارت حساب یک فروشگاه
//    POST /api/settlements                 ثبت وصولی
//    PUT  /api/settlements/{id}/check      تغییر وضعیت چک
//
//  چندمستاجری: company_id از توکن می‌آید نه از بدنه، و هر کوئری
//  به آن مقید است. فروشگاه و سفارش پیش از ثبت، مالکیتشان بررسی
//  می‌شود تا وصولی به حساب مستاجر دیگر ننشیند.
//
//  چک برگشتی هیچ‌جا وصولی حساب نمی‌شود. این شرط در همهٔ جمع‌ها
//  تکرار شده چون حذفش بدهی را کمتر از واقع نشان می‌دهد.
// ═══════════════════════════════════════════════════════════

/** نقش‌هایی که به دفتر وصولی دسترسی دارند */
if (!function_exists('stl_user')) {
    function stl_user() {
        return require_role('accountant', 'manager', 'superadmin');
    }

    function stl_cid($u) {
        $cid = (int)($u['cid'] ?? 0);
        if (!$cid) json_error('شرکت یافت نشد', 404);
        return $cid;
    }
}

/** شرطی که چک برگشتی را از جمع وصولی کنار می‌گذارد */
if (!defined('STL_VALID')) define('STL_VALID', " AND NOT (st.method = 'check' AND st.check_status = 'bounced') ");

/** روش‌های پرداختی که بدهی می‌سازند (نقدی و آنلاین فوراً تسویه‌اند) */
if (!defined('STL_DEBT_TYPES')) define('STL_DEBT_TYPES', "('credit','check','consignment')");


// ───────── GET /api/settlements/debts ─────────
// بدهی هر فروشگاه: فاکتورهای تحویل‌شده منهای وصولی‌ها.
// عمداً ستون «موجودی حساب» نداریم؛ عدد همیشه از تراکنش‌ها بازمحاسبه
// می‌شود تا ناسازگاری پیش نیاید.
if ($method === 'GET' && $id === 'debts') {
    $u   = stl_user();
    $cid = stl_cid($u);
    $only = trim((string)($_GET['only'] ?? ''));   // 'debtors' = فقط بدهکارها

    $sql = "SELECT s.id, s.name, s.owner_name, s.phone, s.city, s.province,
                   COALESCE(inv.cnt, 0)   AS invoice_count,
                   COALESCE(inv.total, 0) AS invoiced,
                   COALESCE(pay.cash_total, 0) AS collected,
                   COALESCE(pay.credit_total, 0) AS credits_applied,
                   COALESCE(pre.total, 0) AS undelivered_order_receipts,
                   COALESCE(unalloc.total, 0) AS unallocated_receipts,
                   COALESCE(unalloc.receipt_count, 0) AS unallocated_receipt_count,
                   COALESCE(inv.total, 0) - COALESCE(pay.cash_total, 0) - COALESCE(pay.credit_total, 0) AS debt,
                   inv.oldest_due
            FROM stores s
            LEFT JOIN (
                SELECT o.store_id,
                       COUNT(*) AS cnt,
                       SUM(o.final_amount) AS total,
                       MIN(CASE WHEN o.payment_type IN " . STL_DEBT_TYPES . "
                                 THEN o.payment_due_date END) AS oldest_due
                FROM orders o
                WHERE o.company_id = ? AND o.delivery_status = 'delivered'
                GROUP BY o.store_id
            ) inv ON inv.store_id = s.id
            LEFT JOIN (
                SELECT st.store_id,
                       SUM(CASE WHEN st.method <> 'credit_note' THEN st.amount ELSE 0 END) AS cash_total,
                       SUM(CASE WHEN st.method = 'credit_note' THEN ABS(st.amount) ELSE 0 END) AS credit_total
                FROM settlements st
                JOIN orders paid_order
                  ON paid_order.id = st.order_id AND paid_order.company_id = st.company_id
                 AND paid_order.delivery_status = 'delivered'
                WHERE st.company_id = ? " . STL_VALID . "
                GROUP BY st.store_id
            ) pay ON pay.store_id = s.id
            LEFT JOIN (
                SELECT st.store_id, SUM(st.amount) AS total
                FROM settlements st
                JOIN orders advance_order
                  ON advance_order.id = st.order_id AND advance_order.company_id = st.company_id
                 AND advance_order.delivery_status <> 'delivered'
                WHERE st.company_id = ? " . STL_VALID . "
                  AND st.method <> 'credit_note'
                GROUP BY st.store_id
            ) pre ON pre.store_id = s.id
            LEFT JOIN (
                SELECT st.store_id, COUNT(*) AS receipt_count, SUM(st.amount) AS total
                FROM settlements st
                WHERE st.company_id = ? AND st.order_id IS NULL
                  AND st.method <> 'credit_note' " . STL_VALID . "
                GROUP BY st.store_id
            ) unalloc ON unalloc.store_id = s.id
            WHERE s.company_id = ?";

    $params = [$cid, $cid, $cid, $cid, $cid];

    // دامنهٔ منطقه‌ای، مثل بقیهٔ گزارش‌ها
    $bf = branch_filter($u, 's');
    if (!empty($bf['sql'])) { $sql .= ' ' . $bf['sql']; $params = array_merge($params, $bf['params']); }

    if ($only === 'debtors') $sql .= " HAVING debt > 0";
    $sql .= " ORDER BY debt DESC, s.name";

    $q = db()->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll();

    $sum = 0;
    foreach ($rows as $r) if ((int)$r['debt'] > 0) $sum += (int)$r['debt'];

    json_success(['stores' => $rows, 'count' => count($rows), 'total_debt' => $sum]);
}


// ───────── GET /api/settlements/due ─────────
// تسویه‌هایی که سررسیدشان رسیده یا نزدیک است.
// حسابدار با باز کردن پنل باید ببیند فردا سراغ چه کسانی برود.
if ($method === 'GET' && $id === 'due') {
    $u    = stl_user();
    $cid  = stl_cid($u);
    $days = (int)($_GET['days'] ?? 1);            // پیش‌فرض: تا فردا
    if ($days < 0)   $days = 0;
    if ($days > 365) $days = 365;

    $sql = "SELECT o.id, o.order_no, o.final_amount, o.payment_type,
                   o.payment_due_date, o.dispatched_at,
                   o.check_number, o.check_date, o.check_bank,
                   s.id AS store_id, s.name AS store_name,
                   s.owner_name, s.phone, s.address, s.city,
                   u.full_name AS visitor_name,
                   COALESCE(p.paid, 0) AS paid,
                   o.final_amount - COALESCE(p.paid, 0) AS remaining,
                   DATEDIFF(o.payment_due_date, CURDATE()) AS days_left
            FROM orders o
            JOIN stores s ON s.id = o.store_id AND s.company_id = o.company_id
            LEFT JOIN users u ON u.id = o.user_id
            LEFT JOIN (
                SELECT st.order_id, SUM(CASE WHEN st.method = 'credit_note' THEN ABS(st.amount) ELSE st.amount END) AS paid
                FROM settlements st
                WHERE st.company_id = ? " . STL_VALID . "
                GROUP BY st.order_id
            ) p ON p.order_id = o.id
            WHERE o.company_id = ?
              AND o.delivery_status = 'delivered'
              AND o.payment_type IN " . STL_DEBT_TYPES . "
              AND o.payment_due_date IS NOT NULL
              AND o.payment_due_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)";

    $params = [$cid, $cid, $days];

    $bf = branch_filter($u, 's');
    if (!empty($bf['sql'])) { $sql .= ' ' . $bf['sql']; $params = array_merge($params, $bf['params']); }

    // فقط آن‌هایی که هنوز کامل تسویه نشده‌اند
    $sql .= " HAVING remaining > 0 ORDER BY o.payment_due_date, s.name";

    $q = db()->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll();

    $overdue = 0; $today = 0; $soon = 0; $sum = 0;
    foreach ($rows as $r) {
        $d = (int)$r['days_left'];
        $sum += (int)$r['remaining'];
        if ($d < 0)      $overdue++;
        elseif ($d === 0) $today++;
        else              $soon++;
    }

    json_success([
        'items'   => $rows,
        'count'   => count($rows),
        'overdue' => $overdue,      // سررسید گذشته
        'today'   => $today,        // امروز
        'soon'    => $soon,         // تا $days روز آینده
        'total'   => $sum,
        'days'    => $days,
    ]);
}


// ───────── GET /api/settlements/checks ─────────
// چک‌های در جریان، برای پیگیری وصول
if ($method === 'GET' && $id === 'checks') {
    $u   = stl_user();
    $cid = stl_cid($u);
    $st  = trim((string)($_GET['status'] ?? 'pending'));
    if (!in_array($st, ['pending', 'cleared', 'bounced', 'all'], true)) $st = 'pending';

    $sql = "SELECT st.id, st.amount, st.paid_at, st.check_number, st.check_date,
                   st.check_bank, st.check_status, st.note,
                   s.id AS store_id, s.name AS store_name, s.phone,
                   o.order_no,
                   DATEDIFF(st.check_date, CURDATE()) AS days_left
            FROM settlements st
            JOIN stores s ON s.id = st.store_id AND s.company_id = st.company_id
            LEFT JOIN orders o ON o.id = st.order_id
            WHERE st.company_id = ? AND st.method = 'check'";
    $params = [$cid];

    if ($st !== 'all') { $sql .= " AND st.check_status = ?"; $params[] = $st; }

    $bf = branch_filter($u, 's');
    if (!empty($bf['sql'])) { $sql .= ' ' . $bf['sql']; $params = array_merge($params, $bf['params']); }

    $sql .= " ORDER BY st.check_date, st.id";

    $q = db()->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll();

    $sum = 0;
    foreach ($rows as $r) $sum += (int)$r['amount'];
    json_success(['checks' => $rows, 'count' => count($rows), 'total' => $sum]);
}


// ───────── GET /api/settlements/store/{id} ─────────
// کارت حساب یک فروشگاه: فاکتورها و وصولی‌ها کنار هم
if ($method === 'GET' && $id === 'store' && !empty($parts[2])) {
    $u   = stl_user();
    $cid = stl_cid($u);
    $sid = (int)$parts[2];

    // مالکیت فروشگاه — بدون این، شناسهٔ دلخواه به دادهٔ مستاجر دیگر می‌رسید
    $s = db()->prepare("SELECT id, name, owner_name, phone, address, city, province
                        FROM stores WHERE id = ? AND company_id = ? LIMIT 1");
    $s->execute([$sid, $cid]);
    $store = $s->fetch();
    if (!$store) json_error('فروشگاه یافت نشد', 404);

    $o = db()->prepare("SELECT o.id, o.order_no, o.final_amount, o.payment_type,
                               o.payment_due_date, o.dispatched_at, o.delivery_status,
                               COALESCE(p.paid, 0) AS paid,
                               o.final_amount - COALESCE(p.paid, 0) AS remaining
                        FROM orders o
                        LEFT JOIN (
                            SELECT st.order_id, SUM(CASE WHEN st.method = 'credit_note' THEN ABS(st.amount) ELSE st.amount END) AS paid
                            FROM settlements st
                            WHERE st.company_id = ? " . STL_VALID . "
                            GROUP BY st.order_id
                        ) p ON p.order_id = o.id
                        WHERE o.company_id = ? AND o.store_id = ?
                          AND o.delivery_status = 'delivered'
                        ORDER BY o.id DESC LIMIT 200");
    $o->execute([$cid, $cid, $sid]);
    $orders = $o->fetchAll();

    $p = db()->prepare("SELECT st.id, st.amount, st.method, st.paid_at, st.reference,
                               st.check_number, st.check_date, st.check_bank, st.check_status,
                               st.note, st.created_at, st.created_actor_type, st.source, st.source_ref, st.created_actor_type, st.source, st.source_ref, o.order_no, o.delivery_status AS order_delivery_status,
                               u.full_name AS created_by_name
                        FROM settlements st
                        LEFT JOIN orders o ON o.id = st.order_id AND o.company_id = st.company_id
                        LEFT JOIN users u ON u.id = st.created_by
                        WHERE st.company_id = ? AND st.store_id = ?
                        ORDER BY st.paid_at DESC, st.id DESC LIMIT 200");
    $p->execute([$cid, $sid]);
    $pays = $p->fetchAll();

    $inv = 0; foreach ($orders as $r) $inv += (int)$r['final_amount'];
    $col = 0;
    $undeliveredReceipts = 0;
    $creditsApplied = 0;
    $unallocated = 0;
    foreach ($pays as $r) {
        if ($r['method'] === 'check' && $r['check_status'] === 'bounced') continue;
        if ($r['order_no'] === null) {
            if ($r['method'] !== 'credit_note') $unallocated += (int)$r['amount'];
            continue;
        }
        if ($r['order_delivery_status'] === 'delivered') {
            if ($r['method'] === 'credit_note') $creditsApplied += abs((int)$r['amount']);
            else $col += (int)$r['amount'];
        } elseif ($r['method'] !== 'credit_note') {
            $undeliveredReceipts += (int)$r['amount'];
        }
    }

    json_success([
        'store'       => $store,
        'orders'      => $orders,
        'settlements' => $pays,
        'invoiced'    => $inv,
        'collected'   => $col,
        'credits_applied' => $creditsApplied,
        'undelivered_order_receipts' => $undeliveredReceipts,
        'unallocated_receipts' => $unallocated,
        'debt'        => $inv - $col - $creditsApplied,
    ]);
}


// ───────── GET /api/settlements ─────────
if ($method === 'GET' && !$id) {
    $u   = stl_user();
    $cid = stl_cid($u);
    $from = trim((string)($_GET['from'] ?? ''));
    $to   = trim((string)($_GET['to'] ?? ''));
    $mth  = trim((string)($_GET['method'] ?? ''));

    $sql = "SELECT st.id, st.amount, st.method, st.paid_at, st.reference,
                   st.check_number, st.check_date, st.check_bank, st.check_status,
                   st.note, st.created_at,
                   s.id AS store_id, s.name AS store_name,
                   o.order_no,
                   u.full_name AS created_by_name
            FROM settlements st
            JOIN stores s ON s.id = st.store_id AND s.company_id = st.company_id
            LEFT JOIN orders o ON o.id = st.order_id
            LEFT JOIN users u ON u.id = st.created_by
            WHERE st.company_id = ?";
    $params = [$cid];

    if ($from !== '') { $sql .= " AND st.paid_at >= ?"; $params[] = $from; }
    if ($to   !== '') { $sql .= " AND st.paid_at <= ?"; $params[] = $to; }
    if ($mth  !== '' && in_array($mth, ['cash','card','transfer','check','credit_note','payping'], true)) {
        $sql .= " AND st.method = ?"; $params[] = $mth;
    }

    $bf = branch_filter($u, 's');
    if (!empty($bf['sql'])) { $sql .= ' ' . $bf['sql']; $params = array_merge($params, $bf['params']); }

    $sql .= " ORDER BY st.paid_at DESC, st.id DESC LIMIT 500";

    $q = db()->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll();

    $sum = 0;
    foreach ($rows as $r) {
        if ($r['method'] === 'check' && $r['check_status'] === 'bounced') continue;
        $sum += (int)$r['amount'];
    }
    json_success(['items' => $rows, 'count' => count($rows), 'total' => $sum]);
}


// ───────── POST /api/settlements ─────────  ثبت وصولی
if ($method === 'POST' && !$id) {
    $u   = stl_user();
    $cid = stl_cid($u);
    $b   = get_body();

    $sid    = (int)($b['store_id'] ?? 0);
    $oid    = (int)($b['order_id'] ?? 0);
    $amount = (int)round((float)($b['amount'] ?? 0));
    $mth    = trim((string)($b['method'] ?? 'cash'));
    $paidAt = trim((string)($b['paid_at'] ?? ''));
    $reference = trim((string)($b['reference'] ?? ''));

    if (!$sid) json_error('فروشگاه انتخاب نشده است');
    if ($amount === 0) json_error('مبلغ نمی‌تواند صفر باشد');
    if (!in_array($mth, ['cash','card','transfer','check','credit_note'], true))
        json_error('روش پرداخت نامعتبر است');
    if ($amount < 0 && $mth !== 'credit_note')
        json_error('مبلغ منفی فقط برای مرجوعی مجاز است');
    if ($mth === 'credit_note' && ($amount >= 0 || !$oid))
        json_error('مرجوعی باید با مبلغ منفی و به فاکتور مشخص متصل باشد');
    if ($paidAt === '') $paidAt = date('Y-m-d');
    if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $paidAt)) json_error('تاریخ نامعتبر است');

    $cNum = $cDate = $cBank = $cStat = null;
    if ($mth === 'check') {
        $cNum  = trim((string)($b['check_number'] ?? ''));
        $cDate = trim((string)($b['check_date'] ?? ''));
        $cBank = trim((string)($b['check_bank'] ?? ''));
        if ($cNum === '') json_error('شمارهٔ چک الزامی است');
        if ($cDate === '' || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $cDate))
            json_error('تاریخ سررسید چک الزامی است');
        $cStat = 'pending';
        $cBank = $cBank !== '' ? $cBank : null;
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Lock order first, then store: same lock order as PayPing finalization.
        // This serializes manual receipts against active PayPing reservations.
        if ($oid) {
            $o = $pdo->prepare(
                "SELECT id, final_amount, delivery_status FROM orders
                 WHERE id = ? AND company_id = ? AND store_id = ?
                 FOR UPDATE"
            );
            $o->execute([$oid, $cid, $sid]);
            $order = $o->fetch();
            if (!$order) {
                $pdo->rollBack();
                json_error('سفارش یافت نشد یا مربوط به این فروشگاه نیست', 404);
            }
        }

        $s = $pdo->prepare("SELECT id FROM stores WHERE id = ? AND company_id = ? FOR UPDATE");
        $s->execute([$sid, $cid]);
        if (!$s->fetch()) {
            $pdo->rollBack();
            json_error('فروشگاه یافت نشد', 404);
        }
        // Deduplicate only by a real receipt identity. A time/amount heuristic
        // can suppress two legitimate same-value receipts made close together.
        $dup = null;
        if ($reference !== '') {
            $dup = $pdo->prepare(
                "SELECT id FROM settlements
                 WHERE company_id = ? AND store_id = ? AND method = ?
                   AND reference = ? AND amount = ? AND paid_at = ? AND (order_id <=> ?)
                 LIMIT 1"
            );
            $dup->execute([$cid, $sid, $mth, $reference, $amount, $paidAt, $oid ?: null]);
        } elseif ($mth === 'check' && $cNum !== '') {
            $dup = $pdo->prepare(
                "SELECT id FROM settlements
                 WHERE company_id = ? AND store_id = ? AND method = 'check'
                   AND check_number = ? AND check_date = ? AND (check_bank <=> ?) AND amount = ? AND paid_at = ?
                   AND (order_id <=> ?)
                 LIMIT 1"
            );
            $dup->execute([$cid, $sid, $cNum, $cDate, $cBank, $amount, $paidAt, $oid ?: null]);
        }
        if ($dup && ($prev = $dup->fetch())) {
            $pdo->commit();
            json_success(['id' => (int)$prev['id'], 'duplicate' => true],
                         'این رسید قبلاً ثبت شده بود');
        }

        // A receipt tied to an invoice may not exceed its remaining balance,
        // including PayPing attempts that have already reserved part of it.
        if ($oid && $amount > 0 && $mth !== 'credit_note') {
            $paid = $pdo->prepare(
                "SELECT COALESCE(SUM(CASE WHEN method = 'credit_note' THEN ABS(amount) ELSE amount END), 0)
                 FROM settlements
                 WHERE company_id = ? AND order_id = ?
                   AND NOT (method = 'check' AND check_status = 'bounced')"
            );
            $paid->execute([$cid, $oid]);
            $collected = (int)$paid->fetchColumn();

            $reserved = 0;
            $hasPaymentTransactions = $pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'order_payment_transactions'"
            )->fetchColumn();
            if ((int)$hasPaymentTransactions > 0) {
                $r = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0)
                     FROM order_payment_transactions
                     WHERE company_id = ? AND order_id = ?
                       AND reservation_state = 'active'"
                );
                $r->execute([$cid, $oid]);
                $reserved = (int)$r->fetchColumn();
            }

            $available = max(0, (int)$order['final_amount'] - $collected - $reserved);
            if ($amount > $available) {
                $pdo->rollBack();
                json_error('مبلغ وصولی از مانده قابل دریافت فاکتور بیشتر است', 409);
            }
        }

        // A credit note reduces only the balance of its explicitly linked, delivered invoice.
        if ($oid && $mth === 'credit_note') {
            if (($order['delivery_status'] ?? '') !== 'delivered') {
                $pdo->rollBack();
                json_error('مرجوعی فقط برای فاکتور تحویل‌شده ثبت می‌شود', 409);
            }
            $paid = $pdo->prepare(
                "SELECT COALESCE(SUM(CASE WHEN method = 'credit_note' THEN ABS(amount) ELSE amount END), 0)
                 FROM settlements
                 WHERE company_id = ? AND order_id = ?
                   AND NOT (method = 'check' AND check_status = 'bounced')"
            );
            $paid->execute([$cid, $oid]);
            $collected = (int)$paid->fetchColumn();
            $reserved = 0;
            $hasPaymentTransactions = $pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'order_payment_transactions'"
            )->fetchColumn();
            if ((int)$hasPaymentTransactions > 0) {
                $r = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0)
                     FROM order_payment_transactions
                     WHERE company_id = ? AND order_id = ?
                       AND reservation_state = 'active'"
                );
                $r->execute([$cid, $oid]);
                $reserved = (int)$r->fetchColumn();
            }
            $availableForCredit = max(0, (int)$order['final_amount'] - $collected - $reserved);
            if (abs($amount) > $availableForCredit) {
                $pdo->rollBack();
                json_error('مبلغ مرجوعی از مانده فاکتور بیشتر است', 409);
            }
        }



        $pdo->prepare(
            "INSERT INTO settlements
                (company_id, store_id, order_id, amount, method, paid_at,
                 check_number, check_date, check_bank, check_status,
                 reference, note, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $cid, $sid, $oid ?: null, $amount, $mth, $paidAt,
            $cNum ?: null, $cDate ?: null, $cBank, $cStat,
            $reference !== '' ? $reference : null,
            trim((string)($b['note'] ?? '')) ?: null,
            (int)($u['uid'] ?? 0),
        ]);

        $nid = (int)$pdo->lastInsertId();

        // The CRM's existing accounting writer participates in this transaction.
        $__f = __DIR__ . '/../acc_auto.php';
        if (is_file($__f)) {
            require_once $__f;
            if (function_exists('acc_auto_settlement'))
                acc_auto_settlement($cid, $nid, (int)($u['uid'] ?? 0), true);
        }

        $d = $pdo->prepare(
            "SELECT
                (SELECT COALESCE(SUM(o.final_amount),0) FROM orders o
                 WHERE o.company_id=? AND o.store_id=? AND o.delivery_status='delivered')
              - (SELECT COALESCE(SUM(CASE WHEN st.method='credit_note' THEN ABS(st.amount) ELSE st.amount END),0)
                 FROM settlements st
                 JOIN orders paid_order ON paid_order.id=st.order_id AND paid_order.company_id=st.company_id
                 WHERE st.company_id=? AND st.store_id=? AND paid_order.delivery_status='delivered'
                   AND NOT (st.method='check' AND st.check_status='bounced')) AS debt"
        );
        $d->execute([$cid, $sid, $cid, $sid]);
        $debt = (int)$d->fetchColumn();

        $pdo->commit();
        json_success(['id' => $nid, 'debt' => $debt], 'وصولی ثبت شد');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('SETTLEMENT[create] cid=' . $cid . ' store=' . $sid . ' order=' . $oid . ' ' . get_class($e));
        json_error('ثبت وصولی ناموفق بود', 500);
    }
}


// ───────── PUT /api/settlements/{id}/check ─────────  وضعیت چک
if ($method === 'PUT' && $id && ($parts[2] ?? '') === 'check') {
    $u   = stl_user();
    $cid = stl_cid($u);
    $b   = get_body();
    $sid = (int)$id;

    $st = trim((string)($b['check_status'] ?? ''));
    if (!in_array($st, ['pending', 'cleared', 'bounced'], true))
        json_error('وضعیت چک نامعتبر است');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Preserve the payment lock order: invoice first, then store, then settlement.
        $ownerQ = $pdo->prepare("SELECT order_id, store_id FROM settlements
                                WHERE id = ? AND company_id = ? LIMIT 1");
        $ownerQ->execute([$sid, $cid]);
        $owner = $ownerQ->fetch();
        if (!$owner) {
            $pdo->rollBack();
            json_error('وصولی یافت نشد', 404);
        }
        if (!empty($owner['order_id'])) {
            $orderLock = $pdo->prepare("SELECT id FROM orders
                                        WHERE id = ? AND company_id = ? FOR UPDATE");
            $orderLock->execute([(int)$owner['order_id'], $cid]);
            if (!$orderLock->fetch()) {
                $pdo->rollBack();
                json_error('فاکتور مربوط به وصولی یافت نشد', 409);
            }
        }
        $storeLock = $pdo->prepare("SELECT id FROM stores
                                    WHERE id = ? AND company_id = ? FOR UPDATE");
        $storeLock->execute([(int)$owner['store_id'], $cid]);
        if (!$storeLock->fetch()) {
            $pdo->rollBack();
            json_error('فروشگاه مربوط به وصولی یافت نشد', 409);
        }

        // Serialize status transitions and their journal on the same settlement row.
        $q = $pdo->prepare("SELECT id, method, amount, check_status FROM settlements
                            WHERE id = ? AND company_id = ? FOR UPDATE");
        $q->execute([$sid, $cid]);
        $row = $q->fetch();
        if (!$row) {
            $pdo->rollBack();
            json_error('وصولی یافت نشد', 404);
        }
        if ($row['method'] !== 'check') {
            $pdo->rollBack();
            json_error('این وصولی چک نیست');
        }

        $current = (string)($row['check_status'] ?? 'pending');
        // Terminal states cannot be reversed without an explicit reversal journal.
        if ($current !== 'pending' && $current !== $st) {
            $pdo->rollBack();
            json_error('وضعیت نهایی چک قابل تغییر نیست؛ برای اصلاح باید سند معکوس ثبت شود', 409);
        }

        $pdo->prepare("UPDATE settlements
                       SET check_status = ?, note = COALESCE(NULLIF(?, ''), note)
                       WHERE id = ? AND company_id = ?")
            ->execute([$st, trim((string)($b['note'] ?? '')), $sid, $cid]);

        // Status update and its accounting journal must commit or roll back together.
        $__f = __DIR__ . '/../acc_auto.php';
        if (is_file($__f)) {
            require_once $__f;
            if (function_exists('acc_auto_check_status') && in_array($st, ['cleared', 'bounced'], true))
                acc_auto_check_status($cid, $sid, (int)($u['uid'] ?? 0), $st, true);
        }

        $pdo->commit();
        $msg = ['pending' => 'چک در جریان شد',
                'cleared' => 'چک وصول شد',
                'bounced' => 'چک برگشتی ثبت شد — از وصولی کسر می‌شود'][$st];
        json_success(['id' => $sid, 'check_status' => $st], $msg);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('SETTLEMENT[check_status] cid=' . $cid . ' sid=' . $sid . ' ' . get_class($e));
        json_error('تغییر وضعیت چک ناموفق بود', 500);
    }
}


json_error('مسیر یافت نشد', 404);
