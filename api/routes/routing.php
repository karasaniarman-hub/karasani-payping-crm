<?php
// API مسیریابی — پراکسی سمت سرور به نشان (IP سرور در نشان مجاز است)
// POST /api/routing  body: { origin:[lat,lng], destination:[lat,lng], waypoints:[[lat,lng],...] }

if ($method === 'POST' && !$id) {
    $user = require_role('superadmin','manager','marketing','supervisor','visitor','dispatcher','driver');
    $body = get_body();

    $origin = $body['origin'] ?? null;
    $destination = $body['destination'] ?? null;
    $waypoints = $body['waypoints'] ?? [];

    if (!is_array($origin) || count($origin) !== 2) json_error('مبدا نامعتبر است');
    if (!is_array($destination) || count($destination) !== 2) json_error('مقصد نامعتبر است');

    // کلید service از تنظیمات
    $stmt = db()->prepare("SELECT svalue FROM system_settings WHERE skey = 'neshan_service_key'");
    $stmt->execute();
    $key = $stmt->fetchColumn();
    if (!$key) json_error('کلید مسیریابی تنظیم نشده است');

    // نشان: origin/destination به صورت lat,lng
    $originStr = floatval($origin[0]) . ',' . floatval($origin[1]);
    $destStr = floatval($destination[0]) . ',' . floatval($destination[1]);

    $url = "https://api.neshan.org/v4/direction?type=car&origin={$originStr}&destination={$destStr}";

    // waypoints (نقاط میانی): lat,lng با | جدا
    if (is_array($waypoints) && count($waypoints) > 0) {
        $wp = [];
        foreach ($waypoints as $w) {
            if (is_array($w) && count($w) === 2) {
                $wp[] = floatval($w[0]) . ',' . floatval($w[1]);
            }
        }
        if (count($wp) > 0) {
            $url .= '&waypoints=' . implode('|', $wp);
        }
    }

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Api-Key: ' . $key]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($resp === false) json_error('خطا در اتصال به سرویس نشان: ' . $err);

    $data = json_decode($resp, true);
    if (!$data || ($data['status'] ?? '') === 'ERROR') {
        $msg = $data['message'] ?? 'مسیریابی ناموفق بود';
        json_error('نشان: ' . $msg);
    }

    if (empty($data['routes'][0])) json_error('مسیری یافت نشد');

    $route = $data['routes'][0];
    $totalDist = 0; $totalDur = 0;
    foreach ($route['legs'] as $leg) {
        $totalDist += $leg['distance']['value'] ?? 0;
        $totalDur += $leg['duration']['value'] ?? 0;
    }

    json_success([
        'polyline' => $route['overview_polyline']['points'] ?? '',
        'distance_km' => round($totalDist / 1000, 1),
        'duration_min' => round($totalDur / 60),
        'legs' => count($route['legs'])
    ]);
}

json_error('متد پشتیبانی نمی‌شود', 405);
