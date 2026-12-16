<?php
// ═══════════════════════════════════════════════════════════
//  ردیابی مسیر ویزیتور — Karasani CRM
//
//  جلسه با ورود باز و با خروج بسته می‌شود.
//  خط سیر فقط داخل یک جلسه پیوسته است.
// ═══════════════════════════════════════════════════════════

/** فاصلهٔ دو نقطه بر حسب متر — Haversine */
function vt_distance(float $lat1, float $lng1, float $lat2, float $lng2): int {
    $R = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat/2) ** 2 +
         cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng/2) ** 2;
    return (int) round($R * 2 * atan2(sqrt($a), sqrt(1 - $a)));
}


/** ساعت کاری کاربر — از خودش یا پیش‌فرض شرکت */
function vt_work_hours(int $uid): array {
    $q = db()->prepare("SELECT work_start, work_end FROM users WHERE id = ?");
    $q->execute([$uid]);
    $r = $q->fetch() ?: [];

    return [
        'start' => $r['work_start'] ?: get_setting('work_start_default', '08:00'),
        'end'   => $r['work_end']   ?: get_setting('work_end_default',   '18:00'),
    ];
}


/** آیا الان در ساعت کاری است */
function vt_in_shift(int $uid): bool {
    $h = vt_work_hours($uid);
    $now = date('H:i:s');
    $s = strlen($h['start']) === 5 ? $h['start'] . ':00' : $h['start'];
    $e = strlen($h['end'])   === 5 ? $h['end']   . ':00' : $h['end'];

    // شیفت شبانه — پایان کمتر از شروع
    if ($e < $s) return $now >= $s || $now <= $e;
    return $now >= $s && $now <= $e;
}


/** جلسهٔ باز فعلی، یا null */
function vt_open_session(int $cid, int $uid): ?array {
    $q = db()->prepare("SELECT * FROM visitor_sessions
                        WHERE company_id = ? AND user_id = ? AND ended_at IS NULL
                        ORDER BY id DESC LIMIT 1");
    $q->execute([$cid, $uid]);
    return $q->fetch() ?: null;
}


/** شروع جلسه — هنگام ورود به اپ */
function vt_start_session(int $cid, int $uid): ?int {
    // جلسات رهاشده بسته شوند
    vt_close_stale($cid, $uid);

    $open = vt_open_session($cid, $uid);
    if ($open) return (int)$open['id'];

    db()->prepare("INSERT INTO visitor_sessions
                   (company_id, user_id, started_at, last_ping)
                   VALUES (?,?,NOW(),NOW())")
        ->execute([$cid, $uid]);

    return (int) db()->lastInsertId();
}


/** پایان جلسه — هنگام خروج */
function vt_end_session(int $cid, int $uid, string $reason = 'logout'): bool {
    $s = vt_open_session($cid, $uid);
    if (!$s) return false;

    db()->prepare("UPDATE visitor_sessions
                   SET ended_at = NOW(), end_reason = ?
                   WHERE id = ?")
        ->execute([$reason, (int)$s['id']]);

    vt_refresh_day($cid, $uid, substr((string)$s['started_at'], 0, 10));
    return true;
}


/** بستن جلسات رهاشده — بدون ping طولانی */
function vt_close_stale(int $cid, ?int $uid = null): int {
    $min = max(5, (int) get_setting('track_stale_min', 15));

    $sql = "SELECT id, user_id, started_at FROM visitor_sessions
            WHERE company_id = ? AND ended_at IS NULL
              AND (last_ping IS NULL OR last_ping < DATE_SUB(NOW(), INTERVAL ? MINUTE))";
    $p = [$cid, $min];
    if ($uid) { $sql .= " AND user_id = ?"; $p[] = $uid; }

    $q = db()->prepare($sql);
    $q->execute($p);
    $rows = $q->fetchAll();

    foreach ($rows as $r) {
        db()->prepare("UPDATE visitor_sessions
                       SET ended_at = COALESCE(last_ping, started_at), end_reason = 'timeout'
                       WHERE id = ?")
            ->execute([(int)$r['id']]);
        vt_refresh_day($cid, (int)$r['user_id'], substr((string)$r['started_at'], 0, 10));
    }
    return count($rows);
}


/**
 * ثبت یک نقطه.
 * @return array ['ok'=>bool, 'saved'=>bool, 'reason'=>?string, 'distance'=>int]
 */
function vt_add_point(int $cid, int $uid, array $p): array {
    // خارج از ساعت کاری ثبت نشود
    if (!vt_in_shift($uid)) {
        return ['ok' => true, 'saved' => false, 'reason' => 'out_of_shift'];
    }

    $lat = (float)($p['lat'] ?? 0);
    $lng = (float)($p['lng'] ?? 0);
    if (abs($lat) < 0.0001 || abs($lng) < 0.0001) {
        return ['ok' => false, 'saved' => false, 'reason' => 'bad_coords'];
    }
    // محدودهٔ منطقی ایران — جلوگیری از دادهٔ خراب
    if ($lat < 24 || $lat > 40 || $lng < 43 || $lng > 64) {
        return ['ok' => false, 'saved' => false, 'reason' => 'out_of_range'];
    }

    $sid = vt_start_session($cid, $uid);
    if (!$sid) return ['ok' => false, 'saved' => false, 'reason' => 'no_session'];

    $s = db()->prepare("SELECT last_lat, last_lng, distance_m FROM visitor_sessions WHERE id = ?");
    $s->execute([$sid]);
    $sess = $s->fetch();

    $minMove = max(5, (int) get_setting('track_min_move_m', 30));
    $dist = 0;

    if ($sess && $sess['last_lat'] !== null) {
        $dist = vt_distance((float)$sess['last_lat'], (float)$sess['last_lng'], $lat, $lng);

        // جابه‌جایی ناچیز — فقط ping به‌روز شود
        if ($dist < $minMove) {
            db()->prepare("UPDATE visitor_sessions SET last_ping = NOW() WHERE id = ?")
                ->execute([$sid]);
            return ['ok' => true, 'saved' => false, 'reason' => 'no_move', 'distance' => 0];
        }

        // پرش غیرممکن — بیش از ۵ کیلومتر در یک بازه
        if ($dist > 5000) $dist = 0;
    }

    db()->prepare("INSERT INTO visitor_locations
                   (session_id, company_id, user_id, lat, lng, accuracy, speed, battery, recorded_at)
                   VALUES (?,?,?,?,?,?,?,?,NOW())")
        ->execute([
            $sid, $cid, $uid, $lat, $lng,
            isset($p['accuracy']) ? min(9999, (int)$p['accuracy']) : null,
            isset($p['speed'])    ? min(999,  (int)$p['speed'])    : null,
            isset($p['battery'])  ? min(100,  (int)$p['battery'])  : null,
        ]);

    db()->prepare("UPDATE visitor_sessions
                   SET points = points + 1, distance_m = distance_m + ?,
                       last_lat = ?, last_lng = ?, last_ping = NOW()
                   WHERE id = ?")
        ->execute([$dist, $lat, $lng, $sid]);

    return ['ok' => true, 'saved' => true, 'distance' => $dist, 'session' => $sid];
}


/** به‌روزرسانی خلاصهٔ روزانه */
function vt_refresh_day(int $cid, int $uid, string $date): void {
    $q = db()->prepare(
        "SELECT COUNT(*) AS sessions,
                COALESCE(SUM(distance_m),0) AS dist,
                COALESCE(SUM(points),0) AS pts,
                MIN(started_at) AS first_seen,
                MAX(COALESCE(ended_at, last_ping)) AS last_seen,
                COALESCE(SUM(TIMESTAMPDIFF(MINUTE, started_at,
                         COALESCE(ended_at, last_ping, started_at))),0) AS mins
         FROM visitor_sessions
         WHERE company_id = ? AND user_id = ? AND DATE(started_at) = ?");
    $q->execute([$cid, $uid, $date]);
    $r = $q->fetch();
    if (!$r) return;

    db()->prepare(
        "INSERT INTO visitor_day_stats
         (company_id, user_id, stat_date, distance_m, points, sessions,
          active_min, first_seen, last_seen)
         VALUES (?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
           distance_m = VALUES(distance_m), points = VALUES(points),
           sessions = VALUES(sessions), active_min = VALUES(active_min),
           first_seen = VALUES(first_seen), last_seen = VALUES(last_seen)")
        ->execute([
            $cid, $uid, $date,
            (int)$r['dist'], (int)$r['pts'], (int)$r['sessions'],
            (int)$r['mins'], $r['first_seen'], $r['last_seen'],
        ]);
}


/** مسیر یک روز — به تفکیک جلسه تا خط سیر قطع نشود */
function vt_day_route(int $cid, int $uid, string $date): array {
    $q = db()->prepare(
        "SELECT id, started_at, ended_at, distance_m, points
         FROM visitor_sessions
         WHERE company_id = ? AND user_id = ? AND DATE(started_at) = ?
         ORDER BY started_at");
    $q->execute([$cid, $uid, $date]);

    $out = [];
    $total = 0;
    foreach ($q->fetchAll() as $s) {
        $pt = db()->prepare(
            "SELECT lat, lng, recorded_at, speed
             FROM visitor_locations WHERE session_id = ?
             ORDER BY recorded_at");
        $pt->execute([(int)$s['id']]);

        $pts = [];
        foreach ($pt->fetchAll() as $p) {
            $pts[] = [
                'lat'  => (float)$p['lat'],
                'lng'  => (float)$p['lng'],
                'time' => substr((string)$p['recorded_at'], 11, 5),
                'spd'  => $p['speed'] !== null ? (int)$p['speed'] : null,
            ];
        }
        if (!$pts) continue;

        $total += (int)$s['distance_m'];
        $out[] = [
            'id'       => (int)$s['id'],
            'start'    => substr((string)$s['started_at'], 11, 5),
            'end'      => $s['ended_at'] ? substr((string)$s['ended_at'], 11, 5) : null,
            'distance' => (int)$s['distance_m'],
            'points'   => $pts,
        ];
    }

    return ['sessions' => $out, 'total_distance' => $total];
}


/** پاک‌سازی نقاط قدیمی — از کرون صدا زده شود */
function vt_cleanup(): int {
    $days = max(7, (int) get_setting('track_retain_days', 90));
    $q = db()->prepare("DELETE FROM visitor_locations
                        WHERE recorded_at < DATE_SUB(NOW(), INTERVAL ? DAY)");
    $q->execute([$days]);
    return $q->rowCount();
}
