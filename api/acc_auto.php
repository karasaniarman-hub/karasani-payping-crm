<?php
// ═══════════════════════════════════════════════════════════
//  acc_auto.php — اسناد خودکار حسابداری   (accounting-auto-v1)
//
//  چهار رویداد سند می‌سازند:
//
//    تحویل سفارش    حساب‌های دریافتنی  بدهکار
//                   فروش کالا          بستانکار
//                   بهای تمام‌شده      بدهکار     (اگر بها ثبت شده باشد)
//                   موجودی کالا        بستانکار
//
//    وصولی          صندوق / اسناد دریافتنی  بدهکار
//                   حساب‌های دریافتنی        بستانکار
//
//    پرداخت پورسانت پورسانت ویزیتور   بدهکار
//                   صندوق             بستانکار
//
//  چرا سند در «تحویل» و نه «تأیید»
//    تا کالا تحویل نشده، درآمد تحقق نیافته است. ثبت زودهنگام
//    درآمد، سود دوره را باد می‌کند و اگر سفارش لغو شود باید
//    برگردانده شود.
//
//  چرا سند پورسانت در «پرداخت» و نه «محاسبه»
//    محاسبه ممکن است چند بار تکرار یا بازنگری شود. پرداخت
//    یک‌بار است و برگشت‌ناپذیر.
//
//  همهٔ توابع خطاناپذیرند: اگر ساخت سند شکست بخورد، عملیات
//  اصلی (تحویل، وصولی، پرداخت) نباید برگردد. خطا در لاگ
//  می‌نشیند و حسابدار می‌تواند سند را دستی بزند.
// ═══════════════════════════════════════════════════════════

require_once __DIR__ . '/acc_core.php';

if (!function_exists('acc_auto_enabled')) {

/**
 * آیا سند خودکار برای این شرکت فعال است.
 * اگر درخت حساب ساخته نشده باشد، سند خودکار هم صادر نمی‌شود —
 * چون حساب‌های لازم وجود ندارند.
 */
function acc_auto_enabled(int $cid): bool {
    try {
        $q = db()->prepare("SELECT COUNT(*) FROM accounts WHERE company_id = ?");
        $q->execute([$cid]);
        return (int)$q->fetchColumn() > 0;
    } catch (Exception $e) { return false; }
}

/** چند حساب سیستمی را یکجا می‌گیرد؛ اگر یکی نبود null برمی‌گرداند */
function acc_keys(int $cid, array $keys): ?array {
    $out = [];
    foreach ($keys as $k) {
        $id = acc_by_key($cid, $k);
        if (!$id) {
            error_log('ACC[missing_key] cid=' . $cid . ' key=' . $k);
            return null;
        }
        $out[$k] = $id;
    }
    return $out;
}


// ───────── سند تحویل سفارش ─────────
/**
 * دو بخش دارد: شناسایی درآمد، و انتقال بهای تمام‌شده.
 * بهای تمام‌شده فقط وقتی ثبت می‌شود که اقلام cost_at_sale داشته
 * باشند. سفارش‌های پیش از بستهٔ cost-basis این ستون را ندارند و
 * بخش بها برایشان صادر نمی‌شود — سند درآمد ولی صادر می‌شود.
 */
function acc_auto_order_delivered(int $cid, int $oid, int $uid): void {
    $pdo = db();
    $own = !$pdo->inTransaction();
    try {
        // Serialize delivery recognition with PayPing finalization on the same order.
        if ($own) $pdo->beginTransaction();

        $o = $pdo->prepare("SELECT id, order_no, final_amount, store_id, user_id, created_at
                            FROM orders
                            WHERE id = ? AND company_id = ?
                            FOR UPDATE");
        $o->execute([$oid, $cid]);
        $ord = $o->fetch();
        if (!$ord) throw new RuntimeException('Order missing during delivery accounting.');

        if (!acc_auto_enabled($cid)) {
            if ($own) $pdo->commit();
            return;
        }
        if (acc_has_ref($cid, 'order', $oid)) {
            if ($own) $pdo->commit();
            return;
        }

        $amount = (int)$ord['final_amount'];
        if ($amount <= 0) {
            if ($own) $pdo->commit();
            return;
        }

        // The posted order journal, not delivery_status alone, is the accounting
        // recognition boundary. A PayPing finalizer racing after the delivery-state
        // UPDATE but before this journal commits must still book to customer advances.
        $paypingPrepaid = 0;
        $hasAllocationTable = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_payment_allocations'"
        )->fetchColumn();
        if ((int)$hasAllocationTable > 0) {
            $p = $pdo->prepare(
                "SELECT COALESCE(SUM(a.amount), 0)
                 FROM order_payment_allocations a
                 JOIN order_payment_transactions t
                   ON t.id = a.transaction_id AND t.company_id = a.company_id
                 WHERE a.company_id = ? AND a.order_id = ?
                   AND t.provider = 'payping' AND t.status = 'succeeded'"
            );
            $p->execute([$cid, $oid]);
            $paypingPrepaid = (int)$p->fetchColumn();
        }
        if ($paypingPrepaid < 0 || $paypingPrepaid > $amount) {
            throw new RuntimeException('PayPing prepayment exceeds the delivered invoice; accounting review required.');
        }

        $a = acc_keys($cid, ['ar', 'sales']);
        if (!$a) throw new RuntimeException('Required AR/Sales accounts are missing.');

        $lines = [];
        if ($paypingPrepaid > 0) {
            $adv = acc_by_key($cid, 'customer_advances');
            if (!$adv) throw new RuntimeException('customer_advances system account is missing.');
            $lines[] = ['account_id' => $adv, 'debit' => $paypingPrepaid, 'credit' => 0,
                        'description' => 'اعمال پیش‌دریافت پی‌پینگ هنگام تحویل',
                        'store_id' => (int)$ord['store_id'], 'user_id' => (int)$ord['user_id'], 'order_id' => $oid];
        }
        $remainingReceivable = $amount - $paypingPrepaid;
        if ($remainingReceivable > 0) {
            $lines[] = ['account_id' => $a['ar'], 'debit' => $remainingReceivable, 'credit' => 0,
                        'description' => 'فاکتور ' . $ord['order_no'],
                        'store_id' => (int)$ord['store_id'], 'user_id' => (int)$ord['user_id'], 'order_id' => $oid];
        }
        $lines[] = ['account_id' => $a['sales'], 'debit' => 0, 'credit' => $amount,
                    'description' => 'فروش کالا', 'order_id' => $oid];

        // بهای تمام‌شده، اگر اقلام بها دارند.
        $c = $pdo->prepare("SELECT COALESCE(SUM(oi.cost_at_sale * oi.qty), 0)
                            FROM order_items oi
                            JOIN orders o ON o.id = oi.order_id
                            WHERE oi.order_id = ? AND o.company_id = ?
                              AND oi.cost_at_sale IS NOT NULL");
        $c->execute([$oid, $cid]);
        $cost = (int)$c->fetchColumn();

        if ($cost > 0) {
            $b = acc_keys($cid, ['cogs', 'inventory']);
            if ($b) {
                $lines[] = ['account_id' => $b['cogs'], 'debit' => $cost, 'credit' => 0,
                            'description' => 'بهای تمام‌شدهٔ ' . $ord['order_no'], 'order_id' => $oid];
                $lines[] = ['account_id' => $b['inventory'], 'debit' => 0, 'credit' => $cost,
                            'description' => 'خروج موجودی کالا', 'order_id' => $oid];
            }
        }

        // acc_post_entry participates in the outer transaction (own=false), so
        // order recognition and the PayPing finalizer serialize on the order lock.
        acc_post_entry($cid, $uid, gmdate('Y-m-d'), $lines, 'auto',
                       'تحویل سفارش ' . $ord['order_no'], 'order', $oid);

        if ($own) $pdo->commit();
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        error_log('ACC[auto_order] cid=' . $cid . ' oid=' . $oid . ' ' . $e->getMessage());
    }
}


// ───────── سند وصولی ─────────
/**
 * چک به «اسناد دریافتنی» می‌رود نه صندوق، چون هنوز نقد نشده.
 * مرجوعی (credit_note) جهت معکوس دارد: بدهی فروشگاه کم می‌شود
 * ولی پولی دریافت نشده، پس به «برگشت از فروش» می‌رود.
 */
function acc_auto_settlement(int $cid, int $sid, int $uid, bool $throwOnError = false): void {
    try {
        if (!acc_auto_enabled($cid)) return;
        if (acc_has_ref($cid, 'settlement', $sid)) return;

        $s = db()->prepare("SELECT st.*, o.order_no
                            FROM settlements st
                            LEFT JOIN orders o ON o.id = st.order_id
                            WHERE st.id = ? AND st.company_id = ? LIMIT 1");
        $s->execute([$sid, $cid]);
        $set = $s->fetch();
        if (!$set) {
            if ($throwOnError) throw new RuntimeException('Settlement not found for accounting entry.');
            return;
        }

        $amount = (int)$set['amount'];
        if ($amount === 0) {
            if ($throwOnError) throw new RuntimeException('Settlement amount cannot be zero for accounting entry.');
            return;
        }

        $method = (string)$set['method'];

        // PayPing receipts are journaled atomically by PayPingPaymentFinalizer
        // (payping_clearing -> AR/customer_advances). Sending one through this
        // generic receipt writer would incorrectly debit cash/bank and compete
        // for the same settlement journal reference. Keep one accounting owner.
        if ($method === 'payping') {
            error_log('ACC[payping_generic_settlement_blocked] cid=' . $cid . ' sid=' . $sid);
            if ($throwOnError) {
                throw new RuntimeException('PayPing settlements must be accounted by the PayPing finalizer.');
            }
            return;
        }

        $ar = acc_by_key($cid, 'ar');
        if (!$ar) {
            if ($throwOnError) throw new RuntimeException('Accounts receivable mapping is missing.');
            return;
        }

        // مرجوعی: برگشت از فروش بدهکار / دریافتنی بستانکار
        if ($method === 'credit_note') {
            $ret = acc_by_key($cid, 'sales_return');
            if (!$ret) {
                if ($throwOnError) throw new RuntimeException('Sales return account mapping is missing.');
                return;
            }
            $abs = abs($amount);
            $lines = [
                ['account_id' => $ret, 'debit' => $abs, 'credit' => 0,
                 'description' => 'برگشت از فروش', 'store_id' => (int)$set['store_id'],
                 'order_id' => $set['order_id'] ? (int)$set['order_id'] : null],
                ['account_id' => $ar, 'debit' => 0, 'credit' => $abs,
                 'description' => 'کاهش بدهی فروشگاه', 'store_id' => (int)$set['store_id']],
            ];
        } else {
            // چک تا وصول نشده نقد نیست
            $target = $method === 'check'
                    ? acc_by_key($cid, 'notes_receivable')
                    : ($method === 'transfer' ? acc_by_key($cid, 'bank') : acc_by_key($cid, 'cash'));
            if (!$target) {
                if ($throwOnError) throw new RuntimeException('Settlement target account mapping is missing.');
                return;
            }

            $label = ['cash' => 'دریافت نقدی', 'card' => 'دریافت با کارتخوان',
                      'transfer' => 'دریافت حواله', 'check' => 'دریافت چک'][$method] ?? 'وصولی';

            $lines = [
                ['account_id' => $target, 'debit' => $amount, 'credit' => 0,
                 'description' => $label . ($set['check_number'] ? ' ' . $set['check_number'] : ''),
                 'store_id' => (int)$set['store_id'],
                 'order_id' => $set['order_id'] ? (int)$set['order_id'] : null],
                ['account_id' => $ar, 'debit' => 0, 'credit' => $amount,
                 'description' => 'تسویهٔ ' . ($set['order_no'] ?: 'حساب فروشگاه'),
                 'store_id' => (int)$set['store_id']],
            ];
        }

        acc_post_entry($cid, $uid, (string)$set['paid_at'], $lines, 'auto',
                       'وصولی فروشگاه', 'settlement', $sid, 'posted', $throwOnError);
    } catch (Throwable $e) {
        error_log('ACC[auto_settlement] cid=' . $cid . ' sid=' . $sid . ' ' . get_class($e));
        if ($throwOnError) throw $e;
    }
}


// ───────── سند وصول یا برگشت چک ─────────
/**
 * چک وصول شد: صندوق بدهکار / اسناد دریافتنی بستانکار
 * چک برگشت خورد: دریافتنی بدهکار / اسناد دریافتنی بستانکار
 *                 (بدهی فروشگاه دوباره برمی‌گردد)
 */
function acc_auto_check_status(int $cid, int $sid, int $uid, string $status, bool $throwOnError = false): void {
    try {
        if (!acc_auto_enabled($cid)) return;
        if (!in_array($status, ['cleared', 'bounced'], true)) return;
        $ref = 'check_' . $status;
        if (acc_has_ref($cid, $ref, $sid)) return;

        $s = db()->prepare("SELECT * FROM settlements
                            WHERE id = ? AND company_id = ? AND method = 'check' LIMIT 1");
        $s->execute([$sid, $cid]);
        $set = $s->fetch();
        if (!$set) {
            if ($throwOnError) throw new RuntimeException('Check settlement not found for accounting entry.');
            return;
        }
        $amount = abs((int)$set['amount']);
        if ($amount === 0) {
            if ($throwOnError) throw new RuntimeException('Check settlement amount cannot be zero.');
            return;
        }

        $nr = acc_by_key($cid, 'notes_receivable');
        if (!$nr) {
            if ($throwOnError) throw new RuntimeException('Notes receivable account mapping is missing.');
            return;
        }

        if ($status === 'cleared') {
            $cash = acc_by_key($cid, 'cash');
            if (!$cash) {
                if ($throwOnError) throw new RuntimeException('Cash account mapping is missing for cleared check.');
                return;
            }
            $lines = [
                ['account_id' => $cash, 'debit' => $amount, 'credit' => 0,
                 'description' => 'وصول چک ' . ($set['check_number'] ?: ''),
                 'store_id' => (int)$set['store_id']],
                ['account_id' => $nr, 'debit' => 0, 'credit' => $amount,
                 'description' => 'خروج از اسناد دریافتنی'],
            ];
            $desc = 'وصول چک';
        } else {
            $ar = acc_by_key($cid, 'ar');
            if (!$ar) {
                if ($throwOnError) throw new RuntimeException('Accounts receivable account mapping is missing for bounced check.');
                return;
            }
            $lines = [
                ['account_id' => $ar, 'debit' => $amount, 'credit' => 0,
                 'description' => 'برگشت چک ' . ($set['check_number'] ?: '') . ' — بدهی بازگشت',
                 'store_id' => (int)$set['store_id']],
                ['account_id' => $nr, 'debit' => 0, 'credit' => $amount,
                 'description' => 'خروج از اسناد دریافتنی'],
            ];
            $desc = 'برگشت چک';
        }

        acc_post_entry($cid, $uid, date('Y-m-d'), $lines, 'auto', $desc, $ref, $sid, 'posted', $throwOnError);
    } catch (Throwable $e) {
        error_log('ACC[auto_check] cid=' . $cid . ' sid=' . $sid . ' ' . get_class($e));
        if ($throwOnError) throw $e;
    }
}


// ───────── سند پرداخت پورسانت ─────────
/**
 * سند در لحظهٔ پرداخت خورده می‌شود، نه محاسبه.
 * هر ویزیتور سند جدا با نام خودش می‌گیرد تا در دفتر تفصیلی
 * قابل پیگیری باشد.
 */
function acc_auto_commission_paid(int $cid, int $cmid, int $uid): void {
    try {
        if (!acc_auto_enabled($cid)) return;
        if (acc_has_ref($cid, 'commission', $cmid)) return;

        $c = db()->prepare("SELECT vc.id, vc.user_id, vc.total_amount,
                                   vc.period_start, vc.period_end,
                                   u.full_name AS visitor_name,
                                   cp.payment_type
                            FROM visitor_commissions vc
                            LEFT JOIN users u ON u.id = vc.user_id
                            LEFT JOIN commission_payments cp
                                   ON cp.commission_id = vc.id AND cp.company_id = vc.company_id
                            WHERE vc.id = ? AND vc.company_id = ? LIMIT 1");
        $c->execute([$cmid, $cid]);
        $cm = $c->fetch();
        if (!$cm) return;

        $amount = (int)$cm['total_amount'];
        if ($amount <= 0) return;

        $exp = acc_by_key($cid, 'commission_expense');
        if (!$exp) return;

        // منبع پرداخت بر پایهٔ نوع
        $src = ($cm['payment_type'] ?? '') === 'transfer'
             ? acc_by_key($cid, 'bank') : acc_by_key($cid, 'cash');
        if (!$src) return;

        $who = $cm['visitor_name'] ?: ('ویزیتور #' . $cm['user_id']);
        $per = $cm['period_start'] . ' تا ' . $cm['period_end'];

        acc_post_entry($cid, $uid, date('Y-m-d'), [
            ['account_id' => $exp, 'debit' => $amount, 'credit' => 0,
             'description' => 'پورسانت ' . $who . ' — ' . $per,
             'user_id' => (int)$cm['user_id']],
            ['account_id' => $src, 'debit' => 0, 'credit' => $amount,
             'description' => 'پرداخت پورسانت'],
        ], 'auto', 'پرداخت پورسانت ' . $who, 'commission', $cmid);
    } catch (Exception $e) {
        error_log('ACC[auto_commission] cid=' . $cid . ' id=' . $cmid . ' ' . $e->getMessage());
    }
}

}
