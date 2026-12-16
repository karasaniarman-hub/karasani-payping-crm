<?php
$user = require_role('superadmin', 'manager', 'supervisor', 'marketing');

// ───────── GET /api/analytics/sales-dashboard ─────────  داشبورد سرپرست فروش
if ($method === 'GET' && $id === 'sales-dashboard') {
    $cid = $user['cid'] ?? null;
    if (!$cid) json_error('شرکت یافت نشد', 404);
    $today = date('Y-m-d');
    $ym    = $_GET['month'] ?? date('Y-m');
    $bf    = branch_filter($user, 's');
    $bs    = $bf['sql']; $bp = $bf['params'];

    $q = function ($sql, $params) {
        $st = db()->prepare($sql); $st->execute($params); return $st;
    };
    $one = function ($sql, $params) use ($q) { return $q($sql, $params)->fetchColumn(); };

    // ۱) کارهای امروز
    $pending = (int)$one("SELECT COUNT(*) FROM orders o JOIN stores s ON s.id=o.store_id
                          WHERE o.company_id=? AND o.status='draft' $bs", array_merge([$cid], $bp));
    $returned = (int)$one("SELECT COUNT(*) FROM orders o JOIN stores s ON s.id=o.store_id
                           WHERE o.company_id=? AND o.delivery_status='returned' $bs", array_merge([$cid], $bp));

    // تیم ویزیتورهای این سرپرست
    $bfu = branch_filter($user, 'ur');
    if ($bfu['sql'] === '') {
        $team = $q("SELECT DISTINCT u.id, u.full_name FROM users u
                    WHERE u.company_id=? AND u.role='visitor' AND u.status='active'", [$cid])->fetchAll();
    } else {
        $team = $q("SELECT DISTINCT u.id, u.full_name FROM users u
                    LEFT JOIN user_regions ur ON ur.user_id=u.id
                    WHERE u.company_id=? AND u.role='visitor' AND u.status='active'
                      AND (ur.assigned_by=? OR (1=1" . $bfu['sql'] . "))",
                   array_merge([$cid, $user['uid']], $bfu['params']))->fetchAll();
    }
    $teamIds = array_map('intval', array_column($team, 'id'));
    $idle = 0;
    if ($teamIds) {
        $ph = implode(',', array_fill(0, count($teamIds), '?'));
        $active = (int)$one("SELECT COUNT(DISTINCT user_id) FROM visits
                             WHERE company_id=? AND DATE(created_at)=? AND user_id IN ($ph)",
                            array_merge([$cid, $today], $teamIds));
        $idle = max(0, count($teamIds) - $active);
    }

    // ۲) عملکرد در برابر هدف
    $paid = "o.status IN ('confirmed','delivered')";
    $monthSales = (int)$one("SELECT COALESCE(SUM(o.final_amount),0) FROM orders o JOIN stores s ON s.id=o.store_id
                             WHERE o.company_id=? AND $paid AND DATE_FORMAT(o.created_at,'%Y-%m')=? $bs",
                            array_merge([$cid, $ym], $bp));
    $todaySales = (int)$one("SELECT COALESCE(SUM(o.final_amount),0) FROM orders o JOIN stores s ON s.id=o.store_id
                             WHERE o.company_id=? AND $paid AND DATE(o.created_at)=? $bs",
                            array_merge([$cid, $today], $bp));
    $todayVisits = (int)$one("SELECT COUNT(*) FROM visits v JOIN stores s ON s.id=v.store_id
                              WHERE v.company_id=? AND DATE(v.created_at)=? $bs",
                             array_merge([$cid, $today], $bp));
    $mVisits = (int)$one("SELECT COUNT(*) FROM visits v JOIN stores s ON s.id=v.store_id
                          WHERE v.company_id=? AND DATE_FORMAT(v.created_at,'%Y-%m')=? $bs",
                         array_merge([$cid, $ym], $bp));
    $mOrders = (int)$one("SELECT COUNT(*) FROM orders o JOIN stores s ON s.id=o.store_id
                          WHERE o.company_id=? AND DATE_FORMAT(o.created_at,'%Y-%m')=? $bs",
                         array_merge([$cid, $ym], $bp));
    $storesTotal = (int)$one("SELECT COUNT(*) FROM stores s WHERE s.company_id=? $bs", array_merge([$cid], $bp));
    $storesSeen  = (int)$one("SELECT COUNT(DISTINCT v.store_id) FROM visits v JOIN stores s ON s.id=v.store_id
                              WHERE v.company_id=? AND DATE_FORMAT(v.created_at,'%Y-%m')=? $bs",
                             array_merge([$cid, $ym], $bp));
    $target = (int)($one("SELECT amount FROM sales_targets WHERE user_id=? AND ym=? LIMIT 1", [$user['uid'], $ym]) ?: 0);
    $daysInMonth = (int)date('t');
    $daysLeft = max(0, $daysInMonth - (int)date('j'));

    // ۳) روند — هفته (۷ روز اخیر و ۷ روز قبل‌تر)، ماه (۶ ماه اخیر)، سال (۱۲ ماه)
    $dayRow = function ($from, $to) use ($q, $cid, $bs, $bp, $paid) {
        return $q("SELECT DATE(o.created_at) d, COALESCE(SUM(o.final_amount),0) v
                   FROM orders o JOIN stores s ON s.id=o.store_id
                   WHERE o.company_id=? AND $paid AND DATE(o.created_at) BETWEEN ? AND ? $bs
                   GROUP BY DATE(o.created_at)", array_merge([$cid, $from, $to], $bp))->fetchAll();
    };
    $mapDays = function ($rows, $start, $n) {
        $m = []; foreach ($rows as $r) $m[$r['d']] = (int)$r['v'];
        $out = [];
        for ($i = 0; $i < $n; $i++) { $d = date('Y-m-d', strtotime("$start +$i day")); $out[] = $m[$d] ?? 0; }
        return $out;
    };
    $wStart = date('Y-m-d', strtotime('-6 days'));
    $pStart = date('Y-m-d', strtotime('-13 days'));
    $weekCur  = $mapDays($dayRow($wStart, $today), $wStart, 7);
    $weekPrev = $mapDays($dayRow($pStart, date('Y-m-d', strtotime('-7 days'))), $pStart, 7);
    $wLabels = [];
    for ($i = 0; $i < 7; $i++) $wLabels[] = date('m-d', strtotime("$wStart +$i day"));

    $monthRows = $q("SELECT DATE_FORMAT(o.created_at,'%Y-%m') m, COALESCE(SUM(o.final_amount),0) v
                     FROM orders o JOIN stores s ON s.id=o.store_id
                     WHERE o.company_id=? AND $paid AND o.created_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) $bs
                     GROUP BY m ORDER BY m", array_merge([$cid], $bp))->fetchAll();
    $mMap = []; foreach ($monthRows as $r) $mMap[$r['m']] = (int)$r['v'];
    $mLabels = []; $mVals = [];
    for ($i = 11; $i >= 0; $i--) { $k = date('Y-m', strtotime("-$i month")); $mLabels[] = $k; $mVals[] = $mMap[$k] ?? 0; }

    // ۴) سهم و رتبه‌بندی ویزیتورها (این ماه)
    $rank = $q("SELECT u.id, u.full_name, COUNT(o.id) orders, COALESCE(SUM(o.final_amount),0) amount
                FROM orders o JOIN stores s ON s.id=o.store_id JOIN users u ON u.id=o.user_id
                WHERE o.company_id=? AND $paid AND DATE_FORMAT(o.created_at,'%Y-%m')=? $bs
                GROUP BY u.id, u.full_name ORDER BY amount DESC LIMIT 10",
               array_merge([$cid, $ym], $bp))->fetchAll();

    json_success([
        'actions' => ['pending_approval' => $pending, 'visitors_idle' => $idle,
                      'team_size' => count($teamIds), 'returned' => $returned],
        'target'  => ['amount' => $target, 'achieved' => $monthSales, 'days_left' => $daysLeft],
        'today'   => ['sales' => $todaySales, 'visits' => $todayVisits,
                      'conversion' => $mVisits > 0 ? round($mOrders * 100 / $mVisits) : 0,
                      'coverage' => $storesTotal > 0 ? round($storesSeen * 100 / $storesTotal) : 0,
                      'stores_seen' => $storesSeen, 'stores_total' => $storesTotal],
        'trend'   => ['week' => ['labels' => $wLabels, 'current' => $weekCur, 'previous' => $weekPrev],
                      'months' => ['labels' => $mLabels, 'values' => $mVals]],
        'ranking' => $rank,
    ]);
}

// POST /api/analytics/sales-target  { ym, amount }
if ($method === 'POST' && $id === 'sales-target') {
    $body = get_body();
    $ym = trim($body['ym'] ?? date('Y-m'));
    $amount = max(0, (int)($body['amount'] ?? 0));
    $uid = (int)($body['user_id'] ?? $user['uid']);
    db()->prepare("INSERT INTO sales_targets (company_id, user_id, ym, amount, created_by)
                   VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE amount = VALUES(amount)")
        ->execute([$user['cid'], $uid, $ym, $amount, $user['uid']]);
    json_success([], 'هدف فروش ذخیره شد');
}

if ($method === 'GET' && $id === 'dashboard') {
    $cid   = $user['role'] === 'superadmin' ? ($_GET['company_id'] ?? null) : $user['cid'];
    $date  = $_GET['date']  ?? date('Y-m-d');
    $month = $_GET['month'] ?? date('Y-m');
    $p     = $cid ? [$cid] : [];
    $wV    = $cid ? 'AND company_id = ?' : '';
    $wO    = $cid ? 'AND company_id = ?' : '';
    $wU    = $cid ? 'AND u.company_id = ?' : '';
    $wS    = $cid ? 'AND s.company_id = ?' : '';
    $wVC   = $cid ? 'AND v.company_id = ?' : '';

    $s = db()->prepare("SELECT COUNT(*) as total, SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) as completed FROM visits WHERE DATE(created_at)=? $wV");
    $s->execute(array_merge([$date], $p)); $vt = $s->fetch();

    $s = db()->prepare("SELECT COUNT(*) as total, COALESCE(SUM(final_amount),0) as revenue FROM orders WHERE DATE(created_at)=? AND status!='cancelled' $wO");
    $s->execute(array_merge([$date], $p)); $ot = $s->fetch();

    $s = db()->prepare("SELECT COUNT(*) as total, COALESCE(SUM(final_amount),0) as revenue FROM orders WHERE DATE_FORMAT(created_at,'%Y-%m')=? AND status!='cancelled' $wO");
    $s->execute(array_merge([$month], $p)); $om = $s->fetch();

    $s = db()->prepare("SELECT COUNT(DISTINCT v.id) as visits, COUNT(DISTINCT o.id) as orders FROM visits v LEFT JOIN orders o ON o.visit_id=v.id WHERE DATE_FORMAT(v.created_at,'%Y-%m')=? $wVC");
    $s->execute(array_merge([$month], $p)); $cv = $s->fetch();
    $conv_rate = $cv['visits'] > 0 ? round($cv['orders'] / $cv['visits'] * 100) : 0;

    $weekly = [];
    for ($i = 6; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $s = db()->prepare("SELECT COALESCE(SUM(final_amount),0) as revenue, COUNT(*) as orders FROM orders WHERE DATE(created_at)=? AND status!='cancelled' $wO");
        $s->execute(array_merge([$d], $p)); $r = $s->fetch();
        $weekly[] = ['date'=>$d,'day'=>date('D',strtotime($d)),'revenue'=>(int)$r['revenue'],'orders'=>(int)$r['orders']];
    }

    // هفته قبل (روزهای 13 تا 7 پیش) برای خط دوم نمودار
    $weekly_prev = [];
    for ($i = 13; $i >= 7; $i--) {
        $d = date('Y-m-d', strtotime("-$i days"));
        $s = db()->prepare("SELECT COALESCE(SUM(final_amount),0) as revenue FROM orders WHERE DATE(created_at)=? AND status!='cancelled' $wO");
        $s->execute(array_merge([$d], $p)); $r = $s->fetch();
        $weekly_prev[] = (int)$r['revenue'];
    }

    // فروش تجمیعی بر اساس استان (ماه جاری)
    $s = db()->prepare("SELECT COALESCE(NULLIF(s.province,''),'نامشخص') as province,
        COALESCE(SUM(o.final_amount),0) as revenue, COUNT(DISTINCT o.id) as orders
        FROM stores s
        LEFT JOIN orders o ON o.store_id=s.id AND DATE_FORMAT(o.created_at,'%Y-%m')=? AND o.status!='cancelled'
        WHERE 1=1 $wS
        GROUP BY s.province HAVING revenue > 0 ORDER BY revenue DESC LIMIT 8");
    $s->execute(array_merge([$month], $p)); $by_province = $s->fetchAll();

    $s = db()->prepare("SELECT u.id, u.full_name,
        COUNT(DISTINCT v.id) as visits, COUNT(DISTINCT o.id) as orders,
        COALESCE(SUM(o.final_amount),0) as revenue,
        CASE WHEN COUNT(DISTINCT v.id)>0 THEN ROUND(COUNT(DISTINCT o.id)/COUNT(DISTINCT v.id)*100) ELSE 0 END as conv_rate
        FROM users u
        LEFT JOIN visits v ON v.user_id=u.id AND DATE(v.created_at)=?
        LEFT JOIN orders o ON o.user_id=u.id AND DATE(o.created_at)=? AND o.status!='cancelled'
        WHERE u.role IN ('visitor','supervisor') $wU
        GROUP BY u.id ORDER BY revenue DESC LIMIT 10");
    $s->execute(array_merge([$date, $date], $p)); $top_visitors = $s->fetchAll();

    $s = db()->prepare("SELECT s.id, s.name, s.area,
        COUNT(DISTINCT o.id) as orders, COALESCE(SUM(o.final_amount),0) as revenue
        FROM stores s
        LEFT JOIN orders o ON o.store_id=s.id AND DATE_FORMAT(o.created_at,'%Y-%m')=? AND o.status!='cancelled'
        WHERE 1=1 $wS
        GROUP BY s.id ORDER BY revenue DESC LIMIT 5");
    $s->execute(array_merge([$month], $p)); $top_stores = $s->fetchAll();

    json_success([
        'today'        => ['visits'=>(int)$vt['total'],'done'=>(int)$vt['completed'],'orders'=>(int)$ot['total'],'revenue'=>(int)$ot['revenue']],
        'month'        => ['orders'=>(int)$om['total'],'revenue'=>(int)$om['revenue'],'conv_rate'=>$conv_rate],
        'weekly'       => $weekly,
        'weekly_prev'  => $weekly_prev,
        'by_province'  => $by_province,
        'top_visitors' => $top_visitors,
        'top_stores'   => $top_stores,
    ]);
}

if ($method === 'GET' && $id === 'compare') {
    $user  = require_role('manager', 'superadmin', 'marketing', 'supervisor');
    $month = $_GET['month'] ?? date('Y-m');
    $cid   = $user['cid'];
    $s = db()->prepare("SELECT u.id, u.full_name, u.role,
        COUNT(DISTINCT v.id) as visits, COUNT(DISTINCT o.id) as orders,
        COALESCE(SUM(o.final_amount),0) as revenue,
        CASE WHEN COUNT(DISTINCT v.id)>0 THEN ROUND(COUNT(DISTINCT o.id)/COUNT(DISTINCT v.id)*100) ELSE 0 END as conv_rate
        FROM users u
        LEFT JOIN visits v ON v.user_id=u.id AND DATE_FORMAT(v.created_at,'%Y-%m')=?
        LEFT JOIN orders o ON o.user_id=u.id AND DATE_FORMAT(o.created_at,'%Y-%m')=? AND o.status!='cancelled'
        WHERE u.company_id=? AND u.role IN ('visitor','supervisor') AND u.status='active'
        GROUP BY u.id ORDER BY revenue DESC");
    $s->execute([$month, $month, $cid]);
    json_success(['comparison' => $s->fetchAll()]);
}

if ($method === 'GET' && $id === 'visitor') {
    $visitor_id = $parts[2] ?? $user['uid'];
    $month      = $_GET['month'] ?? date('Y-m');
    $cid        = $user['cid'];

    $s = db()->prepare("SELECT COUNT(*) as visits, SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) as completed FROM visits WHERE user_id=? AND DATE_FORMAT(created_at,'%Y-%m')=?");
    $s->execute([$visitor_id, $month]); $visits = $s->fetch();

    $s = db()->prepare("SELECT COUNT(*) as orders, COALESCE(SUM(final_amount),0) as revenue FROM orders WHERE user_id=? AND DATE_FORMAT(created_at,'%Y-%m')=? AND status!='cancelled'");
    $s->execute([$visitor_id, $month]); $orders = $s->fetch();

    $daily = [];
    $days  = cal_days_in_month(CAL_GREGORIAN, date('m', strtotime($month.'-01')), date('Y', strtotime($month.'-01')));
    for ($d = 1; $d <= $days; $d++) {
        $dt = $month.'-'.str_pad($d,2,'0',STR_PAD_LEFT);
        $s  = db()->prepare("SELECT COUNT(*) FROM visits WHERE user_id=? AND DATE(created_at)=?");
        $s->execute([$visitor_id,$dt]);
        $s2 = db()->prepare("SELECT COALESCE(SUM(final_amount),0) FROM orders WHERE user_id=? AND DATE(created_at)=? AND status!='cancelled'");
        $s2->execute([$visitor_id,$dt]);
        $daily[] = ['date'=>$dt,'visits'=>(int)$s->fetchColumn(),'revenue'=>(int)$s2->fetchColumn()];
    }

    $s = db()->prepare("SELECT * FROM commission_rules WHERE company_id=? AND (user_id=? OR user_id IS NULL) ORDER BY user_id DESC LIMIT 1");
    $s->execute([$cid, $visitor_id]); $rule = $s->fetch();
    $commission = 0;
    if ($rule && $orders['revenue']) {
        $commission = $rule['type']==='percent' ? ($orders['revenue']*$rule['value']/100) : $rule['value'];
    }

    $s = db()->prepare("SELECT HOUR(check_in) as hour, COUNT(*) as cnt FROM visits WHERE user_id=? AND DATE_FORMAT(created_at,'%Y-%m')=? AND check_in IS NOT NULL GROUP BY hour ORDER BY cnt DESC LIMIT 3");
    $s->execute([$visitor_id, $month]); $best_hours = $s->fetchAll();

    json_success([
        'summary'    => ['visits'=>(int)$visits['visits'],'completed'=>(int)$visits['completed'],'orders'=>(int)$orders['orders'],'revenue'=>(int)$orders['revenue'],'commission'=>(int)$commission,'conv_rate'=>$visits['visits']>0?round($orders['orders']/$visits['visits']*100):0],
        'daily'      => $daily,
        'best_hours' => $best_hours,
    ]);
}

if ($method === 'GET' && $id === 'manager') {
    $user = require_role('manager','superadmin');
    $cid  = $user['role']==='superadmin' ? ($_GET['company_id'] ?? null) : $user['cid'];
    $p    = $cid ? [$cid] : [];
    $wO   = $cid ? 'AND o.company_id = ?' : '';
    $wOO  = $cid ? 'AND company_id = ?' : '';
    $wS   = $cid ? 'AND s.company_id = ?' : '';
    $wV   = $cid ? 'AND company_id = ?' : '';

    // فیلتر منطقه (از فروشگاه‌ها)
    $prov = trim($_GET['province'] ?? '');
    $cnty = trim($_GET['county'] ?? '');
    $dist = trim($_GET['district'] ?? '');
    $regJoin = ''; $regWhere = ''; $regP = [];
    if ($prov !== '') {
        $regJoin  = 'JOIN stores s ON s.id = o.store_id';
        $regWhere = 'AND s.province = ?'; $regP[] = $prov;
        if ($cnty !== '') { $regWhere .= ' AND s.county = ?'; $regP[] = $cnty; }
        if ($dist !== '') { $regWhere .= ' AND s.district = ?'; $regP[] = $dist; }
    }

    $today = date('Y-m-d'); $month = date('Y-m');

    // KPIs
    $q=db()->prepare("SELECT COUNT(*) t, COALESCE(SUM(o.final_amount),0) r FROM orders o $regJoin WHERE DATE(o.created_at)=? AND o.status!='cancelled' $wO $regWhere");
    $q->execute(array_merge([$today],$p,$regP)); $td=$q->fetch();
    $q=db()->prepare("SELECT COUNT(*) t, COALESCE(SUM(o.final_amount),0) r FROM orders o $regJoin WHERE DATE_FORMAT(o.created_at,'%Y-%m')=? AND o.status!='cancelled' $wO $regWhere");
    $q->execute(array_merge([$month],$p,$regP)); $mo=$q->fetch();
    $q=db()->prepare("SELECT COUNT(*) c FROM visits WHERE DATE(created_at)=? $wV");
    $q->execute(array_merge([$today],$p)); $tv=$q->fetch();
    $q=db()->prepare("SELECT COUNT(DISTINCT v.id) vis, COUNT(DISTINCT o.id) ord FROM visits v LEFT JOIN orders o ON o.visit_id=v.id WHERE DATE_FORMAT(v.created_at,'%Y-%m')=? ".($cid?'AND v.company_id=?':''));
    $q->execute(array_merge([$month],$p)); $cv=$q->fetch();
    $conv = $cv['vis']>0 ? round($cv['ord']/$cv['vis']*100) : 0;

    // تابع کمکی: مجموع فروش در بازه
    $sumRange=function($from,$to) use($regJoin,$wO,$regWhere,$p,$regP){
        $q=db()->prepare("SELECT COALESCE(SUM(o.final_amount),0) r FROM orders o $regJoin WHERE DATE(o.created_at) BETWEEN ? AND ? AND o.status!='cancelled' $wO $regWhere");
        $q->execute(array_merge([$from,$to],$p,$regP)); return (int)$q->fetchColumn();
    };
    $dayVal=function($d) use($regJoin,$wO,$regWhere,$p,$regP){
        $q=db()->prepare("SELECT COALESCE(SUM(o.final_amount),0) r FROM orders o $regJoin WHERE DATE(o.created_at)=? AND o.status!='cancelled' $wO $regWhere");
        $q->execute(array_merge([$d],$p,$regP)); return (int)$q->fetchColumn();
    };

    // روند هفته (۷ روز جاری + ۷ روز قبل)
    $wkCur=[]; $wkPrev=[];
    for($i=6;$i>=0;$i--) $wkCur[]=$dayVal(date('Y-m-d',strtotime("-$i days")));
    for($i=13;$i>=7;$i--) $wkPrev[]=$dayVal(date('Y-m-d',strtotime("-$i days")));

    // روند ماه (۴ هفته جاری + ۴ هفته قبل)
    $moCur=[]; $moPrev=[];
    for($w=3;$w>=0;$w--){ $f=date('Y-m-d',strtotime("-".(($w*7)+6)." days")); $t=date('Y-m-d',strtotime("-".($w*7)." days")); $moCur[]=$sumRange($f,$t); }
    for($w=7;$w>=4;$w--){ $f=date('Y-m-d',strtotime("-".(($w*7)+6)." days")); $t=date('Y-m-d',strtotime("-".($w*7)." days")); $moPrev[]=$sumRange($f,$t); }

    // روند سال (۱۲ ماه جاری + ۱۲ ماه قبل)
    $yrCur=[]; $yrPrev=[];
    for($m=11;$m>=0;$m--){ $ms=date('Y-m',strtotime("-$m months")); $f=$ms.'-01'; $t=date('Y-m-t',strtotime($f)); $yrCur[]=$sumRange($f,$t); }
    for($m=23;$m>=12;$m--){ $ms=date('Y-m',strtotime("-$m months")); $f=$ms.'-01'; $t=date('Y-m-t',strtotime($f)); $yrPrev[]=$sumRange($f,$t); }

    // سهم هفتگی (۴ هفته ماه جاری)
    $share=[]; $shareLabels=[];
    for($w=0;$w<4;$w++){ $f=date('Y-m-d',strtotime("-".(((3-$w)*7)+6)." days")); $t=date('Y-m-d',strtotime("-".((3-$w)*7)." days")); $share[]=$sumRange($f,$t); $shareLabels[]='هفته '.($w+1); }
    $shareTot=array_sum($share) ?: 1;
    $sharePct=array_map(function($v) use($shareTot){ return round($v/$shareTot*100); }, $share);

    // فروش بر اساس استان (یا شهرستان اگر استان انتخاب شده)
    if($prov===''){
        $q=db()->prepare("SELECT COALESCE(NULLIF(s.province,''),'نامشخص') name, COALESCE(SUM(o.final_amount),0) value
            FROM stores s LEFT JOIN orders o ON o.store_id=s.id AND DATE_FORMAT(o.created_at,'%Y-%m')=? AND o.status!='cancelled'
            WHERE 1=1 $wS GROUP BY s.province HAVING value>0 ORDER BY value DESC LIMIT 10");
        $q->execute(array_merge([$month],$p));
    } else {
        $q=db()->prepare("SELECT COALESCE(NULLIF(s.county,''),'نامشخص') name, COALESCE(SUM(o.final_amount),0) value
            FROM stores s LEFT JOIN orders o ON o.store_id=s.id AND DATE_FORMAT(o.created_at,'%Y-%m')=? AND o.status!='cancelled'
            WHERE s.province=? $wS GROUP BY s.county HAVING value>0 ORDER BY value DESC LIMIT 10");
        $q->execute(array_merge([$month,$prov],$p));
    }
    $provinces=$q->fetchAll();

    // ۴ هفته مجزای ماه جاری (هر هفته ۷ روز شنبه-جمعه) برای نمایش روی‌هم
    $weeks4=[];
    // شروع ماه شمسی نداریم؛ بر مبنای ۴ بازه ۷ روزه آخر (هفته۱=قدیمی‌ترین)
    for($w=0;$w<4;$w++){
        $days=[];
        for($d=6;$d>=0;$d--){
            $offset = (((3-$w)*7) + $d);
            $days[] = $dayVal(date('Y-m-d',strtotime("-$offset days")));
        }
        $weeks4[] = $days;
    }
    // ۵ سال گذشته (مجموع فروش هر سال میلادی)
    $years5=[]; $years5Labels=[];
    $curY=(int)date('Y');
    for($y=4;$y>=0;$y--){
        $yr=$curY-$y;
        $q=db()->prepare("SELECT COALESCE(SUM(o.final_amount),0) r FROM orders o $regJoin WHERE YEAR(o.created_at)=? AND o.status!='cancelled' $wO $regWhere");
        $q->execute(array_merge([$yr],$p,$regP));
        $years5[]=(int)$q->fetchColumn();
        $years5Labels[]=(string)($yr-621); // تبدیل تقریبی به شمسی
    }
    json_success([
        'kpis'=>['month_sales'=>(int)$mo['r'],'conv_rate'=>$conv,'today_orders'=>(int)$td['t'],'today_sales'=>(int)$td['r'],'today_visits'=>(int)$tv['c']],
        'trend'=>[
            'week'=>['current'=>$wkCur,'previous'=>$wkPrev],
            'month'=>['current'=>$moCur,'previous'=>$moPrev],
            'year'=>['current'=>$yrCur,'previous'=>$yrPrev],
            'weeks4'=>$weeks4,
            'years5'=>['labels'=>$years5Labels,'data'=>$years5],
        ],
        'weekly_share'=>['labels'=>$shareLabels,'data'=>$sharePct],
        'provinces'=>$provinces,
    ]);
}


if ($method === 'GET' && $id === 'pipeline') {
    $cid = $user['role'] === 'superadmin' ? ($_GET['company_id'] ?? null) : $user['cid'];
    $wO  = $cid ? 'AND company_id = ?' : '';
    $p   = $cid ? [$cid] : [];

    // سفارش‌های در جریان بر اساس وضعیت
    $s = db()->prepare("SELECT status, COUNT(*) as cnt, COALESCE(SUM(final_amount),0) as amount
        FROM orders WHERE status IN ('draft','confirmed') $wO GROUP BY status");
    $s->execute($p);
    $rows = $s->fetchAll();

    $byStatus = ['draft'=>['cnt'=>0,'amount'=>0],'confirmed'=>['cnt'=>0,'amount'=>0]];
    foreach ($rows as $r) {
        $byStatus[$r['status']] = ['cnt'=>(int)$r['cnt'],'amount'=>(int)$r['amount']];
    }

    // سفارش‌های تأییدشده که هنوز بسته‌بندی/ارسال نشده‌اند (گلوگاه پخش)
    $s = db()->prepare("SELECT COUNT(*) as cnt, COALESCE(SUM(final_amount),0) as amount
        FROM orders WHERE status='confirmed' AND delivery_status='pending' $wO");
    $s->execute($p);
    $stuck = $s->fetch();

    $total_cnt = $byStatus['draft']['cnt'] + $byStatus['confirmed']['cnt'];
    $total_amount = $byStatus['draft']['amount'] + $byStatus['confirmed']['amount'];

    json_success([
        'draft'        => $byStatus['draft'],
        'confirmed'    => $byStatus['confirmed'],
        'stuck'        => ['cnt'=>(int)$stuck['cnt'],'amount'=>(int)$stuck['amount']],
        'total_cnt'    => $total_cnt,
        'total_amount' => $total_amount,
    ]);
}


if ($method === 'GET' && $id === 'regions') {
    $cid   = $user['role'] === 'superadmin' ? ($_GET['company_id'] ?? null) : $user['cid'];
    $month = $_GET['month'] ?? date('Y-m');
    $wS    = $cid ? 'AND s.company_id = ?' : '';
    $p     = $cid ? [$month, $cid] : [$month];

    // تفکیک استانی: فروش، سفارش، بازدید، نرخ تبدیل هر استان
    $s = db()->prepare("SELECT
            COALESCE(NULLIF(s.province,''),'نامشخص') as province,
            COUNT(DISTINCT s.id) as stores,
            COUNT(DISTINCT o.id) as orders,
            COALESCE(SUM(o.final_amount),0) as revenue
        FROM stores s
        LEFT JOIN orders o ON o.store_id=s.id AND DATE_FORMAT(o.created_at,'%Y-%m')=? AND o.status!='cancelled'
        WHERE 1=1 $wS
        GROUP BY s.province
        HAVING revenue > 0
        ORDER BY revenue DESC");
    $s->execute($p);
    $rows = $s->fetchAll();

    // بازدید هر استان (جدا، چون بازدید به فروشگاه وصل است)
    $wV = $cid ? 'AND st.company_id = ?' : '';
    $pv = $cid ? [$month, $cid] : [$month];
    $vs = db()->prepare("SELECT
            COALESCE(NULLIF(st.province,''),'نامشخص') as province,
            COUNT(DISTINCT v.id) as visits
        FROM visits v JOIN stores st ON st.id=v.store_id
        WHERE DATE_FORMAT(v.created_at,'%Y-%m')=? $wV
        GROUP BY st.province");
    $vs->execute($pv);
    $visitMap = [];
    foreach ($vs->fetchAll() as $r) { $visitMap[$r['province']] = (int)$r['visits']; }

    $regions = [];
    foreach ($rows as $r) {
        $visits = $visitMap[$r['province']] ?? 0;
        $orders = (int)$r['orders'];
        $conv = $visits > 0 ? round($orders / $visits * 100) : 0;
        $regions[] = [
            'province' => $r['province'],
            'stores'   => (int)$r['stores'],
            'visits'   => $visits,
            'orders'   => $orders,
            'revenue'  => (int)$r['revenue'],
            'conv_rate'=> $conv,
        ];
    }

    json_success(['regions' => $regions]);
}

if ($method === 'GET' && $id === 'alerts') {
    $cid = $user['role'] === 'superadmin' ? ($_GET['company_id'] ?? null) : $user['cid'];
    $today = date('Y-m-d');
    $alerts = [];

    // ۱) ویزیتورهای فعال که امروز هیچ بازدیدی ثبت نکرده‌اند
    $s = db()->prepare("
        SELECT u.id, u.full_name
        FROM users u
        WHERE u.company_id = ? AND u.role = 'visitor' AND u.status = 'active'
          AND NOT EXISTS (
            SELECT 1 FROM visits v
            WHERE v.user_id = u.id AND DATE(v.created_at) = ?
          )
        ORDER BY u.full_name");
    $s->execute([$cid, $today]);
    $no_visit = $s->fetchAll();

    // ۲) فروشگاه‌های فعال که بیش از ۷ روز بازدید نشده‌اند
    $s = db()->prepare("
        SELECT s.id, s.name,
               DATEDIFF(CURDATE(), COALESCE(MAX(v.created_at), s.created_at)) AS days_idle
        FROM stores s
        LEFT JOIN visits v ON v.store_id = s.id
        WHERE s.company_id = ? AND s.status = 'active'
        GROUP BY s.id
        HAVING days_idle >= 7
        ORDER BY days_idle DESC
        LIMIT 20");
    $s->execute([$cid]);
    $idle_stores = $s->fetchAll();

    // ۳) سفارش‌های در انتظار تأیید (draft)
    $s = db()->prepare("
        SELECT COUNT(*) AS cnt
        FROM orders
        WHERE company_id = ? AND status = 'draft'");
    $s->execute([$cid]);
    $pending_orders = (int)$s->fetchColumn();

    json_success([
        'no_visit_today' => array_map(fn($v) => ['id'=>(int)$v['id'],'name'=>$v['full_name']], $no_visit),
        'idle_stores'    => array_map(fn($s) => ['id'=>(int)$s['id'],'name'=>$s['name'],'days'=>(int)$s['days_idle']], $idle_stores),
        'pending_orders' => $pending_orders,
    ]);
}

json_error('مسیر یافت نشد', 404);
