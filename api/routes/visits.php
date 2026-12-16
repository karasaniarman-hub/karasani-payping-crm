<?php
// GET /api/visits/route — مسیر ویزیت (route-plan-v3: کل منطقه + فلگ معوق + حالت‌ها)
if ($method === 'GET' && $id === 'route') {
    $user = require_role('visitor','marketing','supervisor','manager','superadmin');

    // ظرفیت روزانه و تعداد روز کاری (بدون هاردکد)
    $cap = 10; $days = 6;
    try {
        $st = db()->prepare("SELECT skey,svalue FROM system_settings WHERE skey IN ('route_daily_cap','route_days')");
        $st->execute();
        foreach ($st->fetchAll() as $row) {
            if ($row['skey']==='route_daily_cap' && (int)$row['svalue']>0) $cap=(int)$row['svalue'];
            if ($row['skey']==='route_days'      && (int)$row['svalue']>0) $days=(int)$row['svalue'];
        }
    } catch (\Throwable $e) {}
    if ($days<1) $days=6; if ($days>14) $days=14;

    // ویزیتور هدف
    $targetId = (int)$user['uid'];
    if (!empty($_GET['visitor_id']) && in_array($user['role'], ['supervisor','manager','marketing','superadmin'])) {
        $targetId = (int)$_GET['visitor_id'];
    }
    $uq = db()->prepare("SELECT id,role,company_id,COALESCE(route_mode,'smart') AS route_mode FROM users WHERE id=?");
    $uq->execute([$targetId]);
    $tu = $uq->fetch();
    if (!$tu) json_error('ویزیتور یافت نشد',404);
    if ($user['role']!=='superadmin' && (int)$tu['company_id'] !== (int)$user['cid']) json_error('دسترسی مجاز نیست',403);
    $tuser = ['uid'=>(int)$tu['id'],'role'=>$tu['role'],'cid'=>(int)$tu['company_id']];
    $mode = $tu['route_mode']; // free | manual | smart | auto

    // کل فروشگاه‌های فعالِ منطقهٔ ویزیتور + پوشش (سطح فروشگاه)
    $where=[]; $params=[];
    if ($user['role']!=='superadmin') { $where[]='s.company_id=?'; $params[]=$user['cid']; }
    $where[]="s.status='active'";
    $rf = region_filter($tuser,'s');
    $w = 'WHERE '.implode(' AND ',$where);
    if (!empty($rf['sql'])) { $w .= $rf['sql']; $params=array_merge($params,$rf['params']); }
    $monthStart = date('Y-m-01 00:00:00');
    $sql = "SELECT s.id,s.name,s.owner_name,s.address,s.area,s.lat,s.lng,
                   COALESCE(s.visit_freq,2) AS visit_freq,
                   MAX(CASE WHEN v.status='completed' THEN v.created_at END) AS last_visit,
                   SUM(CASE WHEN v.status='completed' AND v.created_at>=? THEN 1 ELSE 0 END) AS visits_month
            FROM stores s
            LEFT JOIN visits v ON v.store_id=s.id
            $w
            GROUP BY s.id";
    $stmt = db()->prepare($sql);
    $stmt->execute(array_merge([$monthStart], $params));
    $rows = $stmt->fetchAll();

    // ساخت آرایهٔ فروشگاه‌ها + محاسبهٔ معوق‌بودن
    $now = time();
    $all = []; $overdueCount = 0;
    foreach ($rows as $r) {
        if ($r['lat']===null || $r['lng']===null) continue;
        $freq = max((int)$r['visit_freq'],1);
        $interval = (int)round(30/$freq);
        $vm = (int)$r['visits_month'];
        $overdue = false; $priority = -1;
        if ($vm < $freq) {
            if (!empty($r['last_visit'])) {
                $daysSince = (int)floor(($now - strtotime($r['last_visit']))/86400);
                if ($daysSince >= $interval) { $overdue = true; $priority = $daysSince - $interval; }
            } else {
                $overdue = true; $priority = 100000;
            }
        }
        if ($overdue) $overdueCount++;
        $all[] = [
            'id'=>(int)$r['id'], 'name'=>$r['name'], 'owner_name'=>$r['owner_name'],
            'address'=>$r['address'], 'area'=>$r['area'],
            'lat'=>(float)$r['lat'], 'lng'=>(float)$r['lng'],
            'visit_freq'=>$freq, 'visits_month'=>$vm, 'last_visit'=>$r['last_visit'],
            'overdue'=>$overdue, 'priority'=>$priority,
        ];
    }

    // route-gps-v1 — موقعیت زندهٔ ویزیتور و فلگ نزدیکی (شعاع قابل تنظیم)
    $nearRadius = 1.0;
    try {
        $rs = db()->prepare("SELECT svalue FROM system_settings WHERE skey='route_near_km'");
        $rs->execute(); $rv = $rs->fetchColumn();
        if ($rv !== false && (float)$rv > 0) $nearRadius = (float)$rv;
    } catch (\Throwable $e) {}
    $curLat = null; $curLng = null;
    try {
        $ls = db()->prepare("SELECT last_lat, last_lng FROM visitor_sessions
                             WHERE user_id=? AND company_id=? AND ended_at IS NULL
                               AND last_lat IS NOT NULL
                             ORDER BY id DESC LIMIT 1");
        $ls->execute([$tuser['uid'], $tuser['cid']]);
        if ($lrow = $ls->fetch()) { $curLat = (float)$lrow['last_lat']; $curLng = (float)$lrow['last_lng']; }
    } catch (\Throwable $e) {}
    $nearbyCount = 0;
    if ($curLat !== null) {
        $me = ['lat'=>$curLat,'lng'=>$curLng];
        foreach ($all as &$s0) {
            $R=6371.0; $la1=deg2rad($me['lat']); $lo1=deg2rad($me['lng']);
            $la2=deg2rad($s0['lat']); $lo2=deg2rad($s0['lng']);
            $x = sin(($la2-$la1)/2)**2 + cos($la1)*cos($la2)*sin(($lo2-$lo1)/2)**2;
            $dkm = 2*$R*asin(min(1.0, sqrt($x)));
            $s0['distance_km'] = round($dkm,2);
            $s0['nearby'] = ($dkm <= $nearRadius);
            if ($s0['nearby'] && $s0['overdue']) $nearbyCount++;
        }
        unset($s0);
    } else {
        foreach ($all as &$s0) { $s0['distance_km'] = null; $s0['nearby'] = false; } unset($s0);
    }

    // کدام فروشگاه‌ها وارد مسیر می‌شوند بر اساس حالت
    // auto  → فقط معوق‌ها | smart/manual → همه | free → همه، بدون مسیربندی
    $pool = $all;
    if ($mode === 'auto') { $pool = array_values(array_filter($all, function($s){return $s['overdue'];})); }

    // haversine
    $hav = function($a,$b){
        $R=6371.0; $la1=deg2rad($a['lat']); $lo1=deg2rad($a['lng']); $la2=deg2rad($b['lat']); $lo2=deg2rad($b['lng']);
        $x = sin(($la2-$la1)/2)**2 + cos($la1)*cos($la2)*sin(($lo2-$lo1)/2)**2;
        return 2*$R*asin(min(1.0, sqrt($x)));
    };

    // حالت آزاد: لیست تخت، بدون مسیر/روز
    if ($mode === 'free') {
        // معوق‌ها بالا، بقیه بر اساس نام
        usort($all, function($a,$b){
            if ($a['overdue'] !== $b['overdue']) return $a['overdue'] ? -1 : 1;
            return $b['priority'] <=> $a['priority'];
        });
        foreach ($all as $i=>&$s) { $s['seq']=$i+1; } unset($s);
        json_success([
            'mode'=>'free', 'days'=>[],
            'free_list'=>$all,
            'summary'=>['region_stores'=>count($all),'overdue'=>$overdueCount,'planned'=>count($all),'daily_cap'=>$cap],
        ]);
    }

    // بذر معوق‌ترین + پرکردن نزدیک‌ترین با آستانهٔ فاصله (بدون پرش شرق‑غرب)
    $maxLeg = 4.0;
    try {
        $ms = db()->prepare("SELECT svalue FROM system_settings WHERE skey='route_max_leg_km'");
        $ms->execute(); $mv = $ms->fetchColumn();
        if ($mv !== false && (float)$mv > 0) $maxLeg = (float)$mv;
    } catch (\Throwable $e) {}
    // معوقِ نزدیک (داخل شعاع) بالاترین اولویت را می‌گیرد
    usort($pool, function($a,$b){
        $an = (!empty($a['nearby']) && $a['overdue']) ? 1 : 0;
        $bn = (!empty($b['nearby']) && $b['overdue']) ? 1 : 0;
        if ($an !== $bn) return $bn <=> $an;
        return $b['priority'] <=> $a['priority'];
    });
    $remaining = $pool; $buckets = [];
    while (count($remaining) > 0 && count($buckets) < $days) {
        $seed = array_shift($remaining);
        $cluster = [$seed]; $last = $seed;
        while (count($cluster) < $cap && count($remaining) > 0) {
            $bestI=0; $bestD=INF;
            foreach ($remaining as $i=>$cand) { $d=$hav($last,$cand); if($d<$bestD){$bestD=$d;$bestI=$i;} }
            if ($bestD > $maxLeg) break; // پرش → روز همین‌جا بسته می‌شود
            $last = $remaining[$bestI]; array_splice($remaining,$bestI,1); $cluster[] = $last;
        }
        $buckets[] = $cluster;
    }

    // نگاشت به روزهای کاری (رد جمعه و تعطیلات) — همان منطق route-holidays
    $dowFa = ['شنبه','یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه'];
    $mapW = [0=>1,1=>2,2=>3,3=>4,4=>5,5=>6,6=>0];
    $g2j = function($gy,$gm,$gd){
        $gdm=[0,31,59,90,120,151,181,212,243,273,304,334];
        if($gy<=1600){$jy=0;$gy-=621;}else{$jy=979;$gy-=1600;}
        $gy2=($gm>2)?($gy+1):$gy;
        $d=(365*$gy)+intdiv($gy2+3,4)-intdiv($gy2+99,100)+intdiv($gy2+399,400)-80+$gd+$gdm[$gm-1];
        $jy+=33*intdiv($d,12053); $d%=12053;
        $jy+=4*intdiv($d,1461); $d%=1461;
        $jy+=intdiv($d-1,365); if($d>365)$d=($d-1)%365;
        $jm=($d<186)?(1+intdiv($d,31)):(7+intdiv($d-186,30));
        $jd=1+(($d<186)?($d%31):(($d-186)%30));
        return [$jy,$jm,$jd];
    };
    $hol = [];
    try {
        $hs = db()->prepare("SELECT jmonth,jday FROM holidays WHERE company_id IS NULL OR company_id=?");
        $hs->execute([$tuser['cid']]);
        foreach ($hs->fetchAll() as $h) { $hol[((int)$h['jmonth']).'-'.((int)$h['jday'])] = true; }
    } catch (\Throwable $e) {}
    $offW = ['5'];
    try {
        $os = db()->prepare("SELECT svalue FROM system_settings WHERE skey='off_weekdays'");
        $os->execute(); $ov = $os->fetchColumn();
        if ($ov !== false && $ov !== '') $offW = array_map('trim', explode(',', $ov));
    } catch (\Throwable $e) {}

    $daysOut = []; $bi = 0; $walk = 0;
    while (count($daysOut) < $days && $walk < 40) {
        $ts = strtotime("+$walk day"); $walk++;
        $wd = (string)((int)date('w',$ts));
        if (in_array($wd, $offW, true)) continue;
        $jj = $g2j((int)date('Y',$ts),(int)date('n',$ts),(int)date('j',$ts));
        if (isset($hol[$jj[1].'-'.$jj[2]])) continue;
        $faIdx = $mapW[(int)date('w',$ts)];
        $stores = [];
        if (isset($buckets[$bi])) {
            foreach ($buckets[$bi] as $seq=>$s) { $s['seq']=$seq+1; $stores[]=$s; }
        }
        $bi++;
        $daysOut[] = [
            'offset'=>($walk-1), 'date'=>date('Y-m-d',$ts), 'dow'=>$dowFa[$faIdx],
            'is_today'=>(($walk-1)===0), 'count'=>count($stores), 'stores'=>$stores,
        ];
    }

    json_success([
        'mode'=>$mode,
        'days'=>$daysOut,
        'summary'=>[
            'region_stores'=>count($all),
            'overdue'=>$overdueCount,
            'planned'=>array_sum(array_map(function($d){return $d['count'];},$daysOut)),
            'daily_cap'=>$cap,
            'nearby_overdue'=>$nearbyCount,
            'has_location'=>($curLat!==null),
            'near_radius_km'=>$nearRadius,
        ],
    ]);
}

// GET /api/visits
if ($method === 'GET' && !$id) {
    $user = require_role('superadmin', 'manager', 'supervisor', 'visitor','marketing');
    
    $where  = [];
    $params = [];

    if ($user['role'] === 'visitor') {
        $where[]  = 'v.user_id = ?';
        $params[] = $user['uid'];
    } elseif ($user['role'] !== 'superadmin') {
        $where[]  = 'v.company_id = ?';
        $params[] = $user['cid'];
    }

    // Filters
    if (!empty($_GET['date'])) {
        $where[]  = 'DATE(v.created_at) = ?';
        $params[] = $_GET['date'];
    }
    if (!empty($_GET['user_id'])) {
        $where[]  = 'v.user_id = ?';
        $params[] = $_GET['user_id'];
    }
    if (!empty($_GET['store_id'])) {
        $where[]  = 'v.store_id = ?';
        $params[] = $_GET['store_id'];
    }

    $rf = region_filter($user, 's');
    $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    if ($rf['sql']) { $whereSQL = ($whereSQL ?: 'WHERE 1=1') . $rf['sql']; $params = array_merge($params, $rf['params']); }

    $stmt = db()->prepare("
        SELECT v.*, 
               u.full_name as visitor_name,
               s.name as store_name, s.area as store_area,
               s.city as store_city, s.county as store_county,
               s.district as store_district,
               s.lat as store_lat, s.lng as store_lng
        FROM visits v
        LEFT JOIN users u ON u.id = v.user_id
        LEFT JOIN stores s ON s.id = v.store_id
        $whereSQL
        ORDER BY v.created_at DESC
        LIMIT 100
    ");
    $stmt->execute($params);
    json_success(['visits' => $stmt->fetchAll()]);
}

// GET /api/visits/{id}
if ($method === 'GET' && $id) {
    $user  = require_role('superadmin', 'manager', 'supervisor', 'visitor','marketing');
    $stmt  = db()->prepare("
        SELECT v.*, u.full_name as visitor_name,
               s.name as store_name, s.area, s.phone as store_phone,
               s.city as store_city, s.county as store_county,
               s.district as store_district,
               s.lat as store_lat, s.lng as store_lng
        FROM visits v
        LEFT JOIN users u ON u.id = v.user_id
        LEFT JOIN stores s ON s.id = v.store_id
        WHERE v.id = ?
    ");
    $stmt->execute([$id]);
    $visit = $stmt->fetch();
    if (!$visit) json_error('بازدید یافت نشد', 404);
    json_success(['visit' => $visit]);
}

// POST /api/visits - create visit
if ($method === 'POST' && !$id) {
    $user = require_role('visitor', 'supervisor', 'manager','marketing');
    $body = get_body();

    if (empty($body['store_id'])) json_error('شناسه فروشگاه الزامی است');

    // Verify store belongs to company
    $stmt = db()->prepare("SELECT id FROM stores WHERE id = ? AND company_id = ?");
    $stmt->execute([$body['store_id'], $user['cid']]);
    if (!$stmt->fetch()) json_error('فروشگاه یافت نشد');

    // GPS verification
    $gps_verified = 0;
    if (!empty($body['lat']) && !empty($body['lng'])) {
        tenant_require('stores', $body['store_id'] ?? 0, 'فروشگاه یافت نشد');   // tenant-guard-v1
    $stmt = db()->prepare("SELECT lat, lng FROM stores WHERE id = ?");
        $stmt->execute([$body['store_id']]);
        $store = $stmt->fetch();
        if ($store && $store['lat'] && $store['lng']) {
            $dist = haversine($body['lat'], $body['lng'], $store['lat'], $store['lng']);
            $gps_verified = $dist <= 200 ? 1 : 0;
        } else {
            $gps_verified = 1;
        }
    }

    db()->prepare("INSERT INTO visits (company_id, user_id, store_id, visit_type, lat, lng, gps_verified, check_in, note, status) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, 'pending')")
        ->execute([
            $user['cid'],
            $user['uid'],
            $body['store_id'],
            $body['visit_type'] ?? 'sale',
            $body['lat'] ?? null,
            $body['lng'] ?? null,
            $gps_verified,
            $body['note'] ?? null,
        ]);

    $visit_id = db()->lastInsertId();
    json_success(['id' => $visit_id, 'gps_verified' => $gps_verified], 'بازدید ثبت شد');
}

// PUT /api/visits/{id} - update/checkout
if ($method === 'PUT' && $id) {
    $user = require_role('visitor', 'supervisor', 'manager','marketing');
    $body = get_body();

    $updates = [];
    $params  = [];

    if (!empty($body['note']))       { $updates[] = 'note = ?';       $params[] = $body['note']; }
    if (!empty($body['status']))     { $updates[] = 'status = ?';     $params[] = $body['status']; }
    if (!empty($body['visit_type'])) { $updates[] = 'visit_type = ?'; $params[] = $body['visit_type']; }
    if (isset($body['checkout']) && $body['checkout']) {
        $updates[] = 'check_out = NOW()';
        $updates[] = "status = 'completed'";
    }

    if (empty($updates)) json_error('داده‌ای برای بروزرسانی وجود ندارد');

    $params[] = $id;
    // ═══ tenant-gap-v1 ═══
    // قید شرکت اضافه شد. پیش‌تر با شناسهٔ دلخواه می‌شد بازدید
    // مستاجر دیگر را ویرایش کرد.
    // این مسیر superadmin را نمی‌پذیرد (visitor, supervisor, manager,
    // marketing)، پس همه باید هم‌شرکت باشند — بی‌استثنا.
    $__vc = db()->prepare("SELECT company_id FROM visits WHERE id = ? LIMIT 1");
    $__vc->execute([$id]);
    $__vcid = (int)$__vc->fetchColumn();
    if (!$__vcid) json_error('بازدید یافت نشد', 404);
    if ($__vcid !== (int)($user['cid'] ?? 0)) json_error('بازدید یافت نشد', 404);

    $params[] = $__vcid;
    db()->prepare("UPDATE visits SET " . implode(', ', $updates) . " WHERE id = ? AND company_id = ?")->execute($params);
    json_success([], 'بازدید بروزرسانی شد');
}

// DELETE /api/visits/{id}
if ($method === 'DELETE' && $id) {
    $user = require_role('manager', 'superadmin','marketing');

    // ═══ tenant-gap-v1 ═══
    // بدون این، مدیرکل یک شرکت می‌توانست بازدید شرکت دیگر را لغو کند.
    $__vc = db()->prepare("SELECT company_id FROM visits WHERE id = ? LIMIT 1");
    $__vc->execute([$id]);
    $__vcid = (int)$__vc->fetchColumn();
    if (!$__vcid) json_error('بازدید یافت نشد', 404);
    if ($user['role'] !== 'superadmin' && $__vcid !== (int)($user['cid'] ?? 0))
        json_error('بازدید یافت نشد', 404);

    db()->prepare("UPDATE visits SET status = 'cancelled' WHERE id = ? AND company_id = ?")
        ->execute([$id, $__vcid]);
    json_success([], 'بازدید لغو شد');
}

// Helper: distance in meters
function haversine($lat1, $lng1, $lat2, $lng2) {
    $R    = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a    = sin($dLat/2) * sin($dLat/2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng/2) * sin($dLng/2);
    return $R * 2 * atan2(sqrt($a), sqrt(1-$a));
}

json_error('مسیر یافت نشد', 404);
