<?php
// ═══════════════════════════════════════════════════════════
//  مسیرهای ردیابی ویزیتور
// ═══════════════════════════════════════════════════════════

// ───────── POST /api/track/ping ─────────  ثبت نقطه از اپ ویزیتور
if ($method === 'POST' && $id === 'ping') {
    $u   = require_role('visitor');
    $cid = (int)($u['cid'] ?? 0);
    $uid = (int)($u['uid'] ?? 0);
    if (!$cid || !$uid) json_error('کاربر یافت نشد', 404);

    $r = vt_add_point($cid, $uid, get_body());

    json_success([
        'saved'    => $r['saved'] ?? false,
        'reason'   => $r['reason'] ?? null,
        'interval' => (int) get_setting('track_interval_sec', 120),
    ]);
}


// ───────── POST /api/track/start ─────────  شروع جلسه با ورود
if ($method === 'POST' && $id === 'start') {
    $u   = require_role('visitor');
    $cid = (int)($u['cid'] ?? 0);
    $uid = (int)($u['uid'] ?? 0);
    if (!$cid || !$uid) json_error('کاربر یافت نشد', 404);

    $sid = vt_start_session($cid, $uid);
    $h   = vt_work_hours($uid);

    json_success([
        'session'    => $sid,
        'in_shift'   => vt_in_shift($uid),
        'work_start' => substr((string)$h['start'], 0, 5),
        'work_end'   => substr((string)$h['end'], 0, 5),
        'interval'   => (int) get_setting('track_interval_sec', 120),
    ]);
}


// ───────── POST /api/track/end ─────────  پایان جلسه با خروج
if ($method === 'POST' && $id === 'end') {
    $u   = require_role('visitor');
    $cid = (int)($u['cid'] ?? 0);
    $uid = (int)($u['uid'] ?? 0);
    if (!$cid || !$uid) json_success(['ended' => false]);

    json_success(['ended' => vt_end_session($cid, $uid, 'logout')]);
}


// ───────── GET /api/track/route ─────────  مسیر یک ویزیتور در یک روز
if ($method === 'GET' && $id === 'route') {
    $u   = require_role('manager', 'superadmin', 'marketing', 'supervisor');
    $cid = (int)($u['cid'] ?? 0);
    $uid = (int)($_GET['user_id'] ?? 0);
    $date = $_GET['date'] ?? date('Y-m-d');

    if (!$cid || !$uid) json_error('پارامتر ناقص است');

    // ویزیتور باید متعلق به همین شرکت باشد
    $c = db()->prepare("SELECT full_name FROM users WHERE id = ? AND company_id = ?");
    $c->execute([$uid, $cid]);
    $name = $c->fetchColumn();
    if ($name === false) json_error('ویزیتور یافت نشد', 404);

    vt_close_stale($cid, $uid);
    $r = vt_day_route($cid, $uid, $date);
    $r['visitor'] = $name;
    $r['date']    = $date;

    json_success($r);
}


// ───────── GET /api/track/summary ─────────  خلاصه برای مدیرکل
if ($method === 'GET' && $id === 'summary') {
    $u   = require_role('manager', 'superadmin', 'marketing');
    $cid = (int)($u['cid'] ?? 0);
    if (!$cid) json_success(['distance' => 0, 'visits' => 0, 'orders' => 0]);

    // بازهٔ ماه جاری
    $from = $_GET['from'] ?? date('Y-m-01');
    $to   = $_GET['to']   ?? date('Y-m-d');

    // مسافت همهٔ ویزیتورها
    $d = db()->prepare(
        "SELECT COALESCE(SUM(s.distance_m),0) AS dist,
                COUNT(DISTINCT s.user_id) AS actives
         FROM visitor_day_stats s
         JOIN users us ON us.id = s.user_id AND us.role = 'visitor'
         WHERE s.company_id = ? AND s.stat_date BETWEEN ? AND ?");
    $d->execute([$cid, $from, $to]);
    $dist = $d->fetch();

    // بازدید
    $v = db()->prepare(
        "SELECT COUNT(*) FROM visits v
         JOIN users us ON us.id = v.user_id AND us.role = 'visitor'
         WHERE v.company_id = ? AND DATE(v.created_at) BETWEEN ? AND ?");
    $v->execute([$cid, $from, $to]);

    // سفارش
    $o = db()->prepare(
        "SELECT COUNT(*) AS n, COALESCE(SUM(final_amount),0) AS amt
         FROM orders o
         JOIN users us ON us.id = o.user_id AND us.role = 'visitor'
         WHERE o.company_id = ? AND o.status <> 'cancelled'
           AND DATE(o.created_at) BETWEEN ? AND ?");
    $o->execute([$cid, $from, $to]);
    $ord = $o->fetch();

    json_success([
        'distance_m'  => (int)$dist['dist'],
        'distance_km' => round((int)$dist['dist'] / 1000, 1),
        'actives'     => (int)$dist['actives'],
        'visits'      => (int)$v->fetchColumn(),
        'orders'      => (int)$ord['n'],
        'sales'       => (int)$ord['amt'],
        'from'        => $from,
        'to'          => $to,
    ]);
}


// ───────── GET /api/track/stats ─────────  آمار یک ویزیتور برای اپ خودش
if ($method === 'GET' && $id === 'stats') {
    $u   = require_role('visitor', 'manager', 'superadmin', 'marketing');
    $cid = (int)($u['cid'] ?? 0);
    $uid = (int)($_GET['user_id'] ?? $u['uid'] ?? 0);

    // ویزیتور فقط آمار خودش را می‌بیند
    if (($u['role'] ?? '') === 'visitor') $uid = (int)$u['uid'];

    if (!$cid || !$uid) json_success([]);

    $from = $_GET['from'] ?? date('Y-m-01');
    $to   = $_GET['to']   ?? date('Y-m-d');

    $d = db()->prepare(
        "SELECT COALESCE(SUM(distance_m),0) AS dist,
                COUNT(*) AS days,
                COALESCE(SUM(active_min),0) AS mins
         FROM visitor_day_stats
         WHERE company_id = ? AND user_id = ? AND stat_date BETWEEN ? AND ?");
    $d->execute([$cid, $uid, $from, $to]);
    $r = $d->fetch();

    // هدف بازدید
    $t = db()->prepare("SELECT visit_target FROM users WHERE id = ?");
    $t->execute([$uid]);
    $target = $t->fetchColumn();
    if (!$target) $target = (int) get_setting('visit_target_default', 20);

    json_success([
        'distance_m'  => (int)$r['dist'],
        'distance_km' => round((int)$r['dist'] / 1000, 1),
        'active_days' => (int)$r['days'],
        'active_min'  => (int)$r['mins'],
        'visit_target'=> (int)$target,
    ]);
}
