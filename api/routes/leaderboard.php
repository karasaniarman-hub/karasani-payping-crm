<?php
// API لیدربورد ویزیتورهای برتر ماه (بر اساس مجموع فروش ماه جاری، هم‌شرکتی)
// GET /api/leaderboard  → top 3 + رتبه خود کاربر

// GET /api/leaderboard/ranking — رتبه‌بندی ترکیبی (score-rank-v1)
if ($method === 'GET' && $id === 'ranking') {
    $user = require_role('superadmin','manager','marketing','supervisor','visitor');
    $cid = (int)$user['cid'];

    // وزن‌ها از تنظیمات شرکت (۱..۱۰) — پیش‌فرض اگر ثبت نشده
    $W = ['sales'=>8,'orders'=>5,'visits'=>4,'distance'=>3,'penalty'=>6];
    try {
        $ws = db()->prepare("SELECT skey,svalue FROM company_settings WHERE company_id=? AND skey LIKE 'score_w_%'");
        $ws->execute([$cid]);
        foreach ($ws->fetchAll() as $r) {
            $k = str_replace('score_w_','',$r['skey']);
            if (isset($W[$k]) && (int)$r['svalue'] > 0) $W[$k] = min(10, max(1, (int)$r['svalue']));
        }
    } catch (\Throwable $e) {}

    $monthStart = date('Y-m-01 00:00:00');
    $weekStart  = date('Y-m-d', strtotime('last saturday'));

    // آمار خام هر ویزیتور در ماه جاری
    $q = db()->prepare("
        SELECT u.id, u.full_name,
          COALESCE((SELECT SUM(o.final_amount) FROM orders o
                    WHERE o.user_id=u.id AND o.company_id=u.company_id
                      AND o.status<>'cancelled' AND o.created_at>=?),0) AS sales,
          COALESCE((SELECT COUNT(*) FROM orders o
                    WHERE o.user_id=u.id AND o.company_id=u.company_id
                      AND o.status<>'cancelled' AND o.created_at>=?),0) AS orders_cnt,
          COALESCE((SELECT COUNT(*) FROM visits v
                    WHERE v.user_id=u.id AND v.company_id=u.company_id
                      AND v.status='completed' AND v.created_at>=?),0) AS visits_cnt,
          COALESCE((SELECT SUM(vs.distance_m) FROM visitor_sessions vs
                    WHERE vs.user_id=u.id AND vs.company_id=u.company_id
                      AND vs.started_at>=?),0) AS distance_m,
          COALESCE((SELECT vsc.penalty_points FROM visitor_scores vsc
                    WHERE vsc.user_id=u.id AND vsc.company_id=u.company_id
                      AND vsc.week_start=? LIMIT 1),0) AS penalty,
          COALESCE((SELECT vsc.overdue_left FROM visitor_scores vsc
                    WHERE vsc.user_id=u.id AND vsc.company_id=u.company_id
                      AND vsc.week_start=? LIMIT 1),0) AS overdue_left
        FROM users u
        WHERE u.role='visitor' AND u.company_id=?
    ");
    $q->execute([$monthStart,$monthStart,$monthStart,$monthStart,$weekStart,$weekStart,$cid]);
    $rows = $q->fetchAll();

    // بیشینهٔ هر فاکتور برای نرمال‌سازی
    $mx = ['sales'=>0,'orders'=>0,'visits'=>0,'distance'=>0];
    foreach ($rows as $r) {
        $mx['sales']    = max($mx['sales'],    (float)$r['sales']);
        $mx['orders']   = max($mx['orders'],   (float)$r['orders_cnt']);
        $mx['visits']   = max($mx['visits'],   (float)$r['visits_cnt']);
        $mx['distance'] = max($mx['distance'], (float)$r['distance_m']);
    }
    $Wsum = $W['sales'] + $W['orders'] + $W['visits'] + $W['distance'];
    if ($Wsum <= 0) $Wsum = 1;

    $out = [];
    foreach ($rows as $r) {
        $n = function($v,$m){ return ($m > 0) ? ((float)$v / $m) : 0.0; };
        $raw = $W['sales']    * $n($r['sales'],    $mx['sales'])
             + $W['orders']   * $n($r['orders_cnt'],$mx['orders'])
             + $W['visits']   * $n($r['visits_cnt'],$mx['visits'])
             + $W['distance'] * $n($r['distance_m'],$mx['distance']);
        $base = round($raw / $Wsum * 100, 1);
        $pen  = round((int)$r['penalty'] * ($W['penalty'] / 10), 1);
        $final = max(0, round($base - $pen, 1));
        $out[] = [
            'user_id'=>(int)$r['id'], 'full_name'=>$r['full_name'],
            'sales'=>(float)$r['sales'], 'orders'=>(int)$r['orders_cnt'],
            'visits'=>(int)$r['visits_cnt'],
            'distance_km'=>round((float)$r['distance_m']/1000, 1),
            'overdue_left'=>(int)$r['overdue_left'],
            'penalty_points'=>(int)$r['penalty'],
            'base_score'=>$base, 'penalty_score'=>$pen, 'final_score'=>$final,
        ];
    }
    usort($out, function($a,$b){ return $b['final_score'] <=> $a['final_score']; });
    foreach ($out as $i=>&$o) { $o['rank'] = $i+1; } unset($o);

    json_success(['weights'=>$W, 'week_start'=>$weekStart, 'ranking'=>$out]);
}
// ═══ score-admin-v1 — تنظیمات امتیازدهی + حالت مسیر + معوق‌های ویزیتور ═══

// GET /api/leaderboard/weights — خواندن وزن‌ها
if ($method === 'GET' && $id === 'weights') {
    $user = require_role('superadmin','manager','marketing','supervisor');
    $cid = (int)$user['cid'];
    $W = ['sales'=>8,'orders'=>5,'visits'=>4,'distance'=>3,'penalty'=>6];
    try {
        $q = db()->prepare("SELECT skey,svalue FROM company_settings WHERE company_id=? AND skey LIKE 'score_w_%'");
        $q->execute([$cid]);
        foreach ($q->fetchAll() as $r) {
            $k = str_replace('score_w_','',$r['skey']);
            if (isset($W[$k]) && (int)$r['svalue']>0) $W[$k] = min(10,max(1,(int)$r['svalue']));
        }
    } catch (\Throwable $e) {}
    json_success(['weights'=>$W]);
}

// POST /api/leaderboard/weights — ذخیرهٔ وزن‌ها (۱..۱۰)
if ($method === 'POST' && $id === 'weights') {
    $user = require_role('superadmin','manager','marketing');
    $cid = (int)$user['cid'];
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $allow = ['sales','orders','visits','distance','penalty'];
    $saved = [];
    foreach ($allow as $k) {
        if (!isset($body[$k])) continue;
        $v = min(10, max(1, (int)$body[$k]));
        db()->prepare("INSERT INTO company_settings (company_id,skey,svalue) VALUES (?,?,?)
                       ON DUPLICATE KEY UPDATE svalue=VALUES(svalue)")
            ->execute([$cid, 'score_w_'.$k, (string)$v]);
        $saved[$k] = $v;
    }
    json_success(['saved'=>$saved]);
}

// POST /api/leaderboard/route-mode — تغییر حالت مسیر ویزیتور
if ($method === 'POST' && $id === 'route-mode') {
    $user = require_role('superadmin','manager','marketing','supervisor');
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $uid  = (int)($body['user_id'] ?? 0);
    $mode = $body['mode'] ?? '';
    if (!in_array($mode, ['free','manual','smart','auto'], true)) json_error('حالت نامعتبر است', 400);
    $q = db()->prepare("SELECT id,company_id,role FROM users WHERE id=?");
    $q->execute([$uid]);
    $t = $q->fetch();
    if (!$t || $t['role']!=='visitor') json_error('ویزیتور یافت نشد', 404);
    if ($user['role']!=='superadmin' && (int)$t['company_id'] !== (int)$user['cid']) json_error('دسترسی مجاز نیست', 403);
    db()->prepare("UPDATE users SET route_mode=? WHERE id=?")->execute([$mode, $uid]);
    json_success(['user_id'=>$uid, 'mode'=>$mode]);
}

// GET /api/leaderboard/overdue?visitor_id=N — لیست فروشگاه‌های معوق یک ویزیتور
if ($method === 'GET' && $id === 'overdue') {
    $user = require_role('superadmin','manager','marketing','supervisor','visitor');
    $uid = (int)($_GET['visitor_id'] ?? $user['uid']);
    $q = db()->prepare("SELECT id,company_id,role,full_name FROM users WHERE id=?");
    $q->execute([$uid]);
    $t = $q->fetch();
    if (!$t) json_error('ویزیتور یافت نشد', 404);
    if ($user['role']!=='superadmin' && (int)$t['company_id'] !== (int)$user['cid']) json_error('دسترسی مجاز نیست', 403);
    $tuser = ['uid'=>(int)$t['id'],'role'=>'visitor','cid'=>(int)$t['company_id']];

    $rf = region_filter($tuser,'s');
    $w = "WHERE s.company_id=? AND s.status='active'";
    $params = [(int)$t['company_id']];
    if (!empty($rf['sql'])) { $w .= $rf['sql']; $params = array_merge($params, $rf['params']); }
    $monthStart = date('Y-m-01 00:00:00');
    $st = db()->prepare("SELECT s.id,s.name,s.area,s.address,COALESCE(s.visit_freq,2) AS visit_freq,
               MAX(CASE WHEN v.status='completed' THEN v.created_at END) AS last_visit,
               SUM(CASE WHEN v.status='completed' AND v.created_at>=? THEN 1 ELSE 0 END) AS visits_month
        FROM stores s LEFT JOIN visits v ON v.store_id=s.id
        $w GROUP BY s.id");
    $st->execute(array_merge([$monthStart], $params));
    $now = time(); $out = [];
    foreach ($st->fetchAll() as $r) {
        $freq = max((int)$r['visit_freq'],1);
        $interval = (int)round(30/$freq);
        if ((int)$r['visits_month'] >= $freq) continue;
        $days = null;
        if (!empty($r['last_visit'])) {
            $days = (int)floor(($now - strtotime($r['last_visit']))/86400);
            if ($days < $interval) continue;
        }
        $out[] = ['id'=>(int)$r['id'],'name'=>$r['name'],'area'=>$r['area'],
                  'last_visit'=>$r['last_visit'],'days_since'=>$days,
                  'visit_freq'=>$freq,'visits_month'=>(int)$r['visits_month']];
    }
    usort($out, function($a,$b){ return ($b['days_since'] ?? 99999) <=> ($a['days_since'] ?? 99999); });
    json_success(['visitor'=>$t['full_name'],'count'=>count($out),'stores'=>$out]);
}
if ($method === 'GET' && !$id) {
    $user = require_role('superadmin','manager','marketing','supervisor','visitor');
    $cid = $user['cid'];
    $uid = $user['uid'];

    // اول روز ماه جاری (میلادی) — کافی برای بازه ماهانه
    $monthStart = date('Y-m-01 00:00:00');

    $sql = "SELECT u.id, u.full_name AS name, u.gender,
                   COALESCE(SUM(o.final_amount),0) AS total_sales
            FROM users u
            LEFT JOIN orders o
                   ON o.user_id = u.id
                  AND o.status != 'cancelled'
                  AND o.created_at >= ?
            WHERE u.company_id = ?
              AND u.role = 'visitor'
              AND u.status = 'active'
            GROUP BY u.id, u.full_name, u.gender
            ORDER BY total_sales DESC, u.full_name ASC";

    $stmt = db()->prepare($sql);
    $stmt->execute([$monthStart, $cid]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // رتبه‌گذاری
    $rank = 0;
    $top = [];
    $me = null;
    foreach ($rows as $i => $r) {
        $rank = $i + 1;
        $entry = [
            'rank'        => $rank,
            'name'        => $r['name'],
            'gender'      => $r['gender'],
            'total_sales' => (int)$r['total_sales'],
            'is_me'       => ($r['id'] == $uid),
        ];
        if ($rank <= 3) $top[] = $entry;
        if ($r['id'] == $uid) $me = $entry;
    }

    json_success(['top' => $top, 'me' => $me, 'total' => count($rows)]);
}

json_error('متد پشتیبانی نمی‌شود', 405);
