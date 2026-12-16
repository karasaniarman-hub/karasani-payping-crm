<?php
// ═══════════════════════════════════════════════════════════
//  accounting.php — کدینگ حساب و دفتر روزنامه  (accounting-core-v1)
//
//  مسیرها
//    GET    /api/accounting/accounts          درخت حساب
//    POST   /api/accounting/accounts          افزودن حساب
//    PUT    /api/accounting/accounts/{id}     ویرایش
//    DELETE /api/accounting/accounts/{id}     حذف یا غیرفعال
//    GET    /api/accounting/entries           فهرست اسناد
//    GET    /api/accounting/entries/{id}      یک سند با سطرها
//    POST   /api/accounting/entries           ثبت سند
//    POST   /api/accounting/entries/{id}/void ابطال با سند معکوس
//    GET    /api/accounting/trial             تراز آزمایشی
//    GET    /api/accounting/ledger            دفتر معین یک حساب
//
//  دسترسی: حسابدار، مدیرکل و سوپرادمین.
//  چندمستاجری: company_id از توکن، هر کوئری مقید.
// ═══════════════════════════════════════════════════════════

require_once __DIR__ . '/../acc_core.php';

// ═══ accounting-report-v1 ═══
// محافظ تعریف دوباره: روت‌ها با require بارگذاری می‌شوند و در
// بعضی مسیرها بیش از یک بار. همان الگوی acx_user در همین فایل.
if (!function_exists('acr_balances')) {
/**
 * مانده هر حساب جنبیده، به‌علاوهٔ نگاشت «شناسهٔ حساب → کد نیای سطح ۲».
 *
 * چرا نیا و نه پیشوند کد: حساب تفصیلی (سطح ۴) والدش سطح ۳ است، پس
 * دو رقم اول کد لزوماً گروه درست را نمی‌دهد. ضمناً کد حساب دستی
 * ممکن است الگوی کدینگ پایه را دنبال نکند.
 *
 * قید شرکت روی هر سه جدول صریح آمده — accounts، journal_lines و
 * journal_entries — نه با تکیه بر کلید خارجی.
 *
 * @param array $types خالی یعنی همهٔ انواع
 * @return array{0: array, 1: array<int,string>}
 */
function acr_balances(int $cid, array $types, string $from, string $to): array {
    // درخت حساب برای پیمایش تا سطح ۲
    $t = db()->prepare("SELECT id, code, parent_id, level
                        FROM accounts WHERE company_id = ?");
    $t->execute([$cid]);
    $tree = [];
    foreach ($t->fetchAll() as $a) $tree[(int)$a['id']] = $a;

    $anc = [];
    foreach ($tree as $aid => $a) {
        $cur = $a;
        $hops = 0;
        while ($cur && (int)$cur['level'] > 2 && $hops < 10) {
            $pid = (int)($cur['parent_id'] ?? 0);
            if (!$pid || !isset($tree[$pid])) { $cur = null; break; }
            $cur = $tree[$pid];
            $hops++;
        }
        $anc[$aid] = ($cur && (int)$cur['level'] === 2) ? (string)$cur['code'] : '';
    }

    $sql = "SELECT a.id, a.code, a.name, a.type, a.nature,
                   COALESCE(SUM(l.debit), 0)  AS debit,
                   COALESCE(SUM(l.credit), 0) AS credit
            FROM accounts a
            JOIN journal_lines l
                 ON l.account_id = a.id AND l.company_id = a.company_id
            JOIN journal_entries e
                 ON e.id = l.entry_id
                AND e.company_id = a.company_id
                AND e.status = 'posted'
            WHERE a.company_id = ?";
    $params = [$cid];

    if ($types) {
        $ph = implode(',', array_fill(0, count($types), '?'));
        $sql .= " AND a.type IN ($ph)";
        foreach ($types as $ty) $params[] = $ty;
    }
    if ($from !== '') { $sql .= " AND e.entry_date >= ?"; $params[] = $from; }
    if ($to   !== '') { $sql .= " AND e.entry_date <= ?"; $params[] = $to; }

    $sql .= " GROUP BY a.id, a.code, a.name, a.type, a.nature
              HAVING debit > 0 OR credit > 0
              ORDER BY a.code";

    $q = db()->prepare($sql);
    $q->execute($params);
    return [$q->fetchAll(), $anc];
}
}

if (!function_exists('acx_user')) {
    function acx_user() { return require_role('accountant', 'manager', 'superadmin'); }
    function acx_cid($u) {
        $cid = (int)($u['cid'] ?? 0);
        if (!$cid) json_error('شرکت یافت نشد', 404);
        return $cid;
    }
}


// ───────── GET /api/accounting/accounts ─────────
if ($method === 'GET' && $id === 'accounts') {
    $u   = acx_user();
    $cid = acx_cid($u);
    acc_ensure_tree($cid);          // ساخت تنبل برای شرکت‌های موجود

    $onlyLeaf = !empty($_GET['leaf']);   // فقط حساب‌های قابل استفاده در سند

    $sql = "SELECT a.id, a.code, a.name, a.parent_id, a.level, a.type,
                   a.nature, a.system_key, a.is_active, a.note,
                   (SELECT COUNT(*) FROM accounts c
                     WHERE c.parent_id = a.id AND c.company_id = a.company_id) AS children,
                   (SELECT COUNT(*) FROM journal_lines l
                     WHERE l.account_id = a.id AND l.company_id = a.company_id) AS line_count
            FROM accounts a
            WHERE a.company_id = ?";
    $params = [$cid];
    if ($onlyLeaf) $sql .= " AND a.is_active = 1 AND a.level >= 3";
    $sql .= " ORDER BY a.code";

    $q = db()->prepare($sql);
    $q->execute($params);
    json_success(['accounts' => $q->fetchAll()]);
}


// ───────── POST /api/accounting/accounts ─────────
if ($method === 'POST' && $id === 'accounts') {
    $u   = acx_user();
    $cid = acx_cid($u);
    $b   = get_body();
    acc_ensure_tree($cid);

    $code = trim((string)($b['code'] ?? ''));
    $name = trim((string)($b['name'] ?? ''));
    $pid  = (int)($b['parent_id'] ?? 0);

    if ($code === '') json_error('کد حساب الزامی است');
    if (!preg_match('/^\d{1,20}$/', $code)) json_error('کد حساب فقط رقم می‌پذیرد');
    if ($name === '') json_error('نام حساب الزامی است');
    if (!$pid) json_error('حساب والد را انتخاب کنید');

    // والد باید مال همین شرکت باشد
    $p = db()->prepare("SELECT id, code, level, type, nature FROM accounts
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $p->execute([$pid, $cid]);
    $par = $p->fetch();
    if (!$par) json_error('حساب والد یافت نشد', 404);
    if ((int)$par['level'] >= 4) json_error('زیر حساب تفصیلی نمی‌توان حساب تازه ساخت');

    // کد فرزند باید با کد والد شروع شود — وگرنه درخت بی‌معنا می‌شود
    if (strpos($code, (string)$par['code']) !== 0)
        json_error('کد حساب باید با کد والد («' . $par['code'] . '») شروع شود');

    $dup = db()->prepare("SELECT id FROM accounts WHERE company_id = ? AND code = ? LIMIT 1");
    $dup->execute([$cid, $code]);
    if ($dup->fetch()) json_error('حسابی با این کد از قبل هست');

    // نوع و ماهیت از والد ارث می‌رسد تا درخت یکدست بماند
    db()->prepare("INSERT INTO accounts (company_id, code, name, parent_id, level, type, nature, note)
                   VALUES (?,?,?,?,?,?,?,?)")
        ->execute([$cid, $code, $name, $pid, (int)$par['level'] + 1,
                   $par['type'], $par['nature'],
                   trim((string)($b['note'] ?? '')) ?: null]);

    json_success(['id' => (int)db()->lastInsertId()], 'حساب اضافه شد');
}


// ───────── PUT /api/accounting/accounts/{id} ─────────
if ($method === 'PUT' && $id === 'accounts' && !empty($parts[2])) {
    $u   = acx_user();
    $cid = acx_cid($u);
    $b   = get_body();
    $aid = (int)$parts[2];

    $q = db()->prepare("SELECT id, system_key FROM accounts
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $q->execute([$aid, $cid]);
    $acc = $q->fetch();
    if (!$acc) json_error('حساب یافت نشد', 404);

    $up = []; $pr = [];
    if (isset($b['name'])) {
        $n = trim((string)$b['name']);
        if ($n === '') json_error('نام حساب نمی‌تواند خالی باشد');
        $up[] = 'name = ?'; $pr[] = $n;
    }
    if (isset($b['note'])) { $up[] = 'note = ?'; $pr[] = trim((string)$b['note']) ?: null; }
    if (isset($b['is_active'])) {
        // حساب سیستمی نباید غیرفعال شود؛ سند خودکار جایی برای نشستن ندارد
        if (!$b['is_active'] && $acc['system_key'])
            json_error('این حساب را سامانه برای سند خودکار لازم دارد و غیرفعال نمی‌شود');
        $up[] = 'is_active = ?'; $pr[] = !empty($b['is_active']) ? 1 : 0;
    }
    if (!$up) json_error('چیزی برای تغییر نیست');

    $pr[] = $aid; $pr[] = $cid;
    db()->prepare("UPDATE accounts SET " . implode(', ', $up) . " WHERE id = ? AND company_id = ?")
        ->execute($pr);
    json_success(['id' => $aid], 'حساب به‌روزرسانی شد');
}


// ───────── DELETE /api/accounting/accounts/{id} ─────────
if ($method === 'DELETE' && $id === 'accounts' && !empty($parts[2])) {
    $u   = acx_user();
    $cid = acx_cid($u);
    $aid = (int)$parts[2];

    $q = db()->prepare("SELECT id, name, system_key FROM accounts
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $q->execute([$aid, $cid]);
    $acc = $q->fetch();
    if (!$acc) json_error('حساب یافت نشد', 404);

    if ($acc['system_key'])
        json_error('این حساب را سامانه برای سند خودکار لازم دارد و حذف نمی‌شود');

    $c = db()->prepare("SELECT COUNT(*) FROM accounts WHERE company_id = ? AND parent_id = ?");
    $c->execute([$cid, $aid]);
    if ((int)$c->fetchColumn() > 0)
        json_error('این حساب زیرمجموعه دارد؛ ابتدا آن‌ها را حذف کنید');

    // حساب سنددار حذف نمی‌شود — دفتر می‌شکند و گزارش‌ها بی‌معنا می‌شوند.
    // به‌جایش غیرفعال می‌شود تا از فهرست انتخاب برود ولی تاریخچه بماند.
    $l = db()->prepare("SELECT COUNT(*) FROM journal_lines WHERE company_id = ? AND account_id = ?");
    $l->execute([$cid, $aid]);
    $n = (int)$l->fetchColumn();

    if ($n > 0) {
        db()->prepare("UPDATE accounts SET is_active = 0 WHERE id = ? AND company_id = ?")
            ->execute([$aid, $cid]);
        json_success(['id' => $aid, 'deactivated' => true, 'lines' => $n],
            'این حساب ' . $n . ' سطر سند دارد، پس حذف نشد و فقط غیرفعال شد تا تاریخچه بماند');
    }

    db()->prepare("DELETE FROM accounts WHERE id = ? AND company_id = ?")->execute([$aid, $cid]);
    json_success(['id' => $aid, 'deleted' => true], 'حساب حذف شد');
}


// ───────── GET /api/accounting/entries ─────────
if ($method === 'GET' && $id === 'entries' && empty($parts[2])) {
    $u   = acx_user();
    $cid = acx_cid($u);
    $from = trim((string)($_GET['from'] ?? ''));
    $to   = trim((string)($_GET['to'] ?? ''));
    $kind = trim((string)($_GET['kind'] ?? ''));

    $sql = "SELECT e.id, e.entry_no, e.entry_date, e.kind, e.description, e.status,
                   e.total_debit, e.total_credit, e.ref_type, e.ref_id,
                   e.reversed_by, e.created_at, e.created_actor_type,
                   u.full_name AS created_by_name,
                   (SELECT COUNT(*) FROM journal_lines l WHERE l.entry_id = e.id) AS line_count
            FROM journal_entries e
            LEFT JOIN users u ON u.id = e.created_by
            WHERE e.company_id = ?";
    $params = [$cid];
    if ($from !== '') { $sql .= " AND e.entry_date >= ?"; $params[] = $from; }
    if ($to   !== '') { $sql .= " AND e.entry_date <= ?"; $params[] = $to; }
    if (in_array($kind, ['opening','normal','closing','auto'], true)) {
        $sql .= " AND e.kind = ?"; $params[] = $kind;
    }
    $sql .= " ORDER BY e.entry_date DESC, e.id DESC LIMIT 300";

    $q = db()->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll();

    $sum = 0;
    foreach ($rows as $r) if ($r['status'] === 'posted') $sum += (int)$r['total_debit'];
    json_success(['entries' => $rows, 'count' => count($rows), 'total' => $sum]);
}


// ───────── GET /api/accounting/entries/{id} ─────────
if ($method === 'GET' && $id === 'entries' && !empty($parts[2])) {
    $u   = acx_user();
    $cid = acx_cid($u);
    $eid = (int)$parts[2];

    $q = db()->prepare("SELECT e.*, u.full_name AS created_by_name
                        FROM journal_entries e
                        LEFT JOIN users u ON u.id = e.created_by
                        WHERE e.id = ? AND e.company_id = ? LIMIT 1");
    $q->execute([$eid, $cid]);
    $e = $q->fetch();
    if (!$e) json_error('سند یافت نشد', 404);

    $l = db()->prepare("SELECT l.*, a.code, a.name AS account_name, a.nature,
                               s.name AS store_name, us.full_name AS user_name, o.order_no
                        FROM journal_lines l
                        JOIN accounts a ON a.id = l.account_id
                        LEFT JOIN stores s  ON s.id  = l.store_id
                        LEFT JOIN users us  ON us.id = l.user_id
                        LEFT JOIN orders o  ON o.id  = l.order_id
                        WHERE l.entry_id = ? AND l.company_id = ?
                        ORDER BY l.sort_order, l.id");
    $l->execute([$eid, $cid]);
    $e['lines'] = $l->fetchAll();

    json_success(['entry' => $e]);
}


// ───────── POST /api/accounting/entries ─────────
if ($method === 'POST' && $id === 'entries' && empty($parts[2])) {
    $u   = acx_user();
    $cid = acx_cid($u);
    $b   = get_body();
    acc_ensure_tree($cid);

    $date = trim((string)($b['entry_date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) json_error('تاریخ سند نامعتبر است');

    $kind = trim((string)($b['kind'] ?? 'normal'));
    if (!in_array($kind, ['opening', 'normal', 'closing'], true))
        json_error('نوع سند نامعتبر است');   // 'auto' فقط سامانه می‌زند

    $lines = $b['lines'] ?? [];
    if (!is_array($lines)) json_error('سطرهای سند ارسال نشده است');

    // سند افتتاحیه فقط یک بار
    if ($kind === 'opening') {
        $o = db()->prepare("SELECT id FROM journal_entries
                            WHERE company_id = ? AND kind = 'opening' AND status <> 'void' LIMIT 1");
        $o->execute([$cid]);
        if ($o->fetch()) json_error('سند افتتاحیه از قبل ثبت شده است', 409);
    }

    $eid = acc_post_entry($cid, (int)($u['uid'] ?? 0), $date, $lines, $kind,
                          trim((string)($b['description'] ?? '')) ?: null);

    json_success(['id' => $eid], 'سند ثبت شد');
}


// ───────── POST /api/accounting/entries/{id}/void ─────────
if ($method === 'POST' && $id === 'entries' && !empty($parts[2]) && ($parts[3] ?? '') === 'void') {
    $u   = acx_user();
    $cid = acx_cid($u);
    $eid = (int)$parts[2];

    $q = db()->prepare("SELECT * FROM journal_entries
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $q->execute([$eid, $cid]);
    $e = $q->fetch();
    if (!$e) json_error('سند یافت نشد', 404);
    if ($e['status'] === 'void') json_error('این سند قبلاً باطل شده است', 409);
    if ($e['reversed_by']) json_error('این سند قبلاً معکوس شده است', 409);

    $l = db()->prepare("SELECT account_id, debit, credit, description, store_id, user_id, order_id
                        FROM journal_lines WHERE entry_id = ? AND company_id = ? ORDER BY sort_order");
    $l->execute([$eid, $cid]);
    $lines = $l->fetchAll();
    if (!$lines) json_error('سند سطری ندارد');

    // اصلاح سند ثبت‌شده با ویرایش انجام نمی‌شود؛ سند معکوس صادر
    // می‌شود تا ردّ حسابرسی دست‌نخورده بماند.
    $rev = [];
    foreach ($lines as $x)
        $rev[] = ['account_id' => (int)$x['account_id'],
                  'debit'  => (int)$x['credit'],
                  'credit' => (int)$x['debit'],
                  'description' => $x['description'],
                  'store_id' => $x['store_id'], 'user_id' => $x['user_id'],
                  'order_id' => $x['order_id']];

    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $nid = acc_post_entry($cid, (int)($u['uid'] ?? 0), date('Y-m-d'), $rev, 'normal',
                              'ابطال سند ' . $e['entry_no']
                              . (trim((string)(get_body()['note'] ?? '')) !== ''
                                 ? ' — ' . trim((string)get_body()['note']) : ''));
        $pdo->prepare("UPDATE journal_entries SET status = 'void', reversed_by = ?
                       WHERE id = ? AND company_id = ?")->execute([$nid, $eid, $cid]);
        if ($own) $pdo->commit();
    } catch (Exception $ex) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }

    json_success(['id' => $eid, 'reversal_id' => $nid], 'سند با صدور سند معکوس باطل شد');
}


// ───────── GET /api/accounting/trial ─────────
if ($method === 'GET' && $id === 'trial') {
    $u   = acx_user();
    $cid = acx_cid($u);
    acc_ensure_tree($cid);
    $from = trim((string)($_GET['from'] ?? ''));
    $to   = trim((string)($_GET['to'] ?? ''));

    $sql = "SELECT a.id, a.code, a.name, a.type, a.nature, a.level,
                   COALESCE(SUM(l.debit), 0)  AS debit,
                   COALESCE(SUM(l.credit), 0) AS credit
            FROM accounts a
            LEFT JOIN journal_lines l ON l.account_id = a.id AND l.company_id = a.company_id
            LEFT JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'";
    $params = [];
    $cond = " AND e.id IS NOT NULL";
    if ($from !== '') { $cond .= " AND e.entry_date >= ?"; $params[] = $from; }
    if ($to   !== '') { $cond .= " AND e.entry_date <= ?"; $params[] = $to; }
    $sql = str_replace("AND e.status = 'posted'", "AND e.status = 'posted'" . $cond, $sql);
    $sql .= " WHERE a.company_id = ? AND a.level >= 3";
    $params[] = $cid;
    $sql .= " GROUP BY a.id HAVING debit > 0 OR credit > 0 ORDER BY a.code";

    $q = db()->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll();

    $td = 0; $tc = 0;
    foreach ($rows as &$r) {
        $td += (int)$r['debit']; $tc += (int)$r['credit'];
        $bal = (int)$r['debit'] - (int)$r['credit'];
        // مانده بر پایهٔ ماهیت حساب نمایش داده می‌شود
        $r['balance'] = $r['nature'] === 'credit' ? -$bal : $bal;
    }
    unset($r);

    json_success(['rows' => $rows, 'total_debit' => $td, 'total_credit' => $tc,
                  'balanced' => $td === $tc]);
}


// ───────── GET /api/accounting/ledger?account_id= ─────────
if ($method === 'GET' && $id === 'ledger') {
    $u   = acx_user();
    $cid = acx_cid($u);
    $aid = (int)($_GET['account_id'] ?? 0);
    if (!$aid) json_error('حساب انتخاب نشده است');

    $a = db()->prepare("SELECT id, code, name, nature FROM accounts
                        WHERE id = ? AND company_id = ? LIMIT 1");
    $a->execute([$aid, $cid]);
    $acc = $a->fetch();
    if (!$acc) json_error('حساب یافت نشد', 404);

    $sql = "SELECT l.id, l.debit, l.credit, l.description,
                   e.entry_no, e.entry_date, e.kind, e.description AS entry_desc,
                   s.name AS store_name, us.full_name AS user_name, o.order_no
            FROM journal_lines l
            JOIN journal_entries e ON e.id = l.entry_id AND e.status = 'posted'
            LEFT JOIN stores s ON s.id = l.store_id
            LEFT JOIN users us ON us.id = l.user_id
            LEFT JOIN orders o ON o.id = l.order_id
            WHERE l.company_id = ? AND l.account_id = ?";
    $params = [$cid, $aid];
    $from = trim((string)($_GET['from'] ?? ''));
    $to   = trim((string)($_GET['to'] ?? ''));
    if ($from !== '') { $sql .= " AND e.entry_date >= ?"; $params[] = $from; }
    if ($to   !== '') { $sql .= " AND e.entry_date <= ?"; $params[] = $to; }
    $sql .= " ORDER BY e.entry_date, e.id, l.sort_order LIMIT 1000";

    $q = db()->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll();

    // مانده تجمعی، بر پایهٔ ماهیت حساب
    $run = 0;
    foreach ($rows as &$r) {
        $run += $acc['nature'] === 'credit'
              ? (int)$r['credit'] - (int)$r['debit']
              : (int)$r['debit']  - (int)$r['credit'];
        $r['balance'] = $run;
    }
    unset($r);

    json_success(['account' => $acc, 'rows' => $rows, 'balance' => $run]);
}


// ───────── GET /api/accounting/pnl?from=&to= ─────────
// ═══ accounting-report-v1 ═══
// صورت سود و زیان.
//
// علامت مبالغ: سهم هر حساب در صورت خودش برگردانده می‌شود، نه
// مانده بر پایهٔ ماهیت. برای حساب درآمد یعنی credit-debit و برای
// بها و هزینه یعنی debit-credit. نتیجه اینکه حساب‌های کاهنده
// (برگشت از فروش، تخفیفات) منفی درمی‌آیند و جمع بخش خودبه‌خود
// خالص می‌شود؛ لازم نیست جایی دستی کم شود.
if ($method === 'GET' && $id === 'pnl') {
    $u   = acx_user();
    $cid = acx_cid($u);
    acc_ensure_tree($cid);

    $from = trim((string)($_GET['from'] ?? ''));
    $to   = trim((string)($_GET['to'] ?? ''));

    [$rows, $anc] = acr_balances($cid, ['income', 'cogs', 'expense'], $from, $to);

    $sec = ['41' => [], '42' => [], '51' => [], '61' => [], '62' => [], '63' => []];
    $unclassified = [];
    $sumIncome = 0; $sumCogs = 0; $sumExpense = 0;

    foreach ($rows as $r) {
        $d = (int)$r['debit'];
        $c = (int)$r['credit'];
        $amount = $r['type'] === 'income' ? $c - $d : $d - $c;

        if ($r['type'] === 'income')   $sumIncome  += $c - $d;
        elseif ($r['type'] === 'cogs') $sumCogs    += $d - $c;
        else                           $sumExpense += $d - $c;

        $item = ['code' => $r['code'], 'name' => $r['name'],
                 'type' => $r['type'], 'amount' => $amount];

        $g = $anc[(int)$r['id']] ?? '';
        if (isset($sec[$g])) $sec[$g][] = $item;
        else { $item['group'] = $g; $unclassified[] = $item; }
    }

    $sum = function (array $items): int {
        $s = 0;
        foreach ($items as $i) $s += (int)$i['amount'];
        return $s;
    };

    $netSales    = $sum($sec['41']);
    $otherIncome = $sum($sec['42']);
    $cogs        = $sum($sec['51']);
    $selling     = $sum($sec['61']);
    $admin       = $sum($sec['62']);
    $otherExp    = $sum($sec['63']);

    $grossProfit  = $netSales - $cogs;
    $operProfit   = $grossProfit - $selling - $admin;
    $netProfit    = $operProfit + $otherIncome - $otherExp;

    // همان عدد از راه دیگر: اگر نخواند یعنی حسابی بیرون از
    // گروه‌های شناخته‌شده جنبیده است
    $check = $sumIncome - $sumCogs - $sumExpense;

    json_success([
        'from' => $from ?: null,
        'to'   => $to   ?: null,
        'sections' => [
            'sales'        => ['title' => 'فروش',                  'rows' => $sec['41'], 'total' => $netSales],
            'cogs'         => ['title' => 'بهای تمام‌شده',          'rows' => $sec['51'], 'total' => $cogs],
            'selling'      => ['title' => 'هزینه‌های فروش و توزیع', 'rows' => $sec['61'], 'total' => $selling],
            'admin'        => ['title' => 'هزینه‌های اداری و عمومی','rows' => $sec['62'], 'total' => $admin],
            'other_income' => ['title' => 'درآمد غیرعملیاتی',       'rows' => $sec['42'], 'total' => $otherIncome],
            'other_exp'    => ['title' => 'هزینه‌های غیرعملیاتی',   'rows' => $sec['63'], 'total' => $otherExp],
        ],
        'totals' => [
            'net_sales'        => $netSales,
            'cogs'             => $cogs,
            'gross_profit'     => $grossProfit,
            'operating_expense'=> $selling + $admin,
            'operating_profit' => $operProfit,
            'net_profit'       => $netProfit,
        ],
        'unclassified' => $unclassified,
        'reconciled'   => $netProfit === $check,
        'check_value'  => $check,
    ]);
}


// ───────── GET /api/accounting/balance?as_of= ─────────
// ═══ accounting-report-v1 ═══
// ترازنامه.
//
// سود دورهٔ جاری از همین کوئری درمی‌آید و به حقوق صاحبان سرمایه
// افزوده می‌شود، چون تا پیش از سند اختتامیه هنوز به حساب ۳۱۰۲
// منتقل نشده. پس از ثبت سند اختتامیه، حساب‌های درآمد و هزینه
// صفر می‌شوند و همین عدد خودبه‌خود صفر می‌شود — دوباره‌شماری
// پیش نمی‌آید.
if ($method === 'GET' && $id === 'balance') {
    $u   = acx_user();
    $cid = acx_cid($u);
    acc_ensure_tree($cid);

    $asOf = trim((string)($_GET['as_of'] ?? ''));

    [$rows, $anc] = acr_balances($cid, [], '', $asOf);

    $sec = ['11' => [], '12' => [], '21' => [], '22' => [], '31' => []];
    $unclassified = [];
    $assets = 0; $liab = 0; $equity = 0;
    $inc = 0; $cog = 0; $exp = 0;

    foreach ($rows as $r) {
        $d = (int)$r['debit'];
        $c = (int)$r['credit'];
        $t = $r['type'];

        if ($t === 'income')       { $inc += $c - $d; continue; }
        if ($t === 'cogs')         { $cog += $d - $c; continue; }
        if ($t === 'expense')      { $exp += $d - $c; continue; }

        // دارایی بدهکار است، بدهی و سرمایه بستانکار. حساب کاهنده
        // مثل استهلاک انباشته خودبه‌خود منفی می‌شود و کم می‌کند.
        $amount = $t === 'asset' ? $d - $c : $c - $d;

        if ($t === 'asset')          $assets += $amount;
        elseif ($t === 'liability')  $liab   += $amount;
        else                         $equity += $amount;

        $item = ['code' => $r['code'], 'name' => $r['name'],
                 'type' => $t, 'amount' => $amount];

        $g = $anc[(int)$r['id']] ?? '';
        if (isset($sec[$g])) $sec[$g][] = $item;
        else { $item['group'] = $g; $unclassified[] = $item; }
    }

    $sum = function (array $items): int {
        $s = 0;
        foreach ($items as $i) $s += (int)$i['amount'];
        return $s;
    };

    $periodProfit = $inc - $cog - $exp;
    $totalEquity  = $equity + $periodProfit;

    json_success([
        'as_of' => $asOf ?: null,
        'sections' => [
            'current_assets'     => ['title' => 'دارایی جاری',            'rows' => $sec['11'], 'total' => $sum($sec['11'])],
            'non_current_assets' => ['title' => 'دارایی غیرجاری',         'rows' => $sec['12'], 'total' => $sum($sec['12'])],
            'current_liab'       => ['title' => 'بدهی جاری',              'rows' => $sec['21'], 'total' => $sum($sec['21'])],
            'non_current_liab'   => ['title' => 'بدهی غیرجاری',           'rows' => $sec['22'], 'total' => $sum($sec['22'])],
            'equity'             => ['title' => 'حقوق صاحبان سرمایه',     'rows' => $sec['31'], 'total' => $sum($sec['31'])],
        ],
        'totals' => [
            'assets'         => $assets,
            'liabilities'    => $liab,
            'equity_booked'  => $equity,
            'period_profit'  => $periodProfit,
            'equity_total'   => $totalEquity,
            'liab_and_equity'=> $liab + $totalEquity,
        ],
        'unclassified' => $unclassified,
        'balanced'     => $assets === ($liab + $totalEquity),
    ]);
}


json_error('\u0645\u0633\u06cc\u0631 \u06cc\u0627\u0641\u062a \u0646\u0634\u062f', 404);
