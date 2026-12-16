<?php
// GET /api/warehouses
if ($method === 'GET' && !$id) {
    $user = require_role('superadmin','manager','supervisor','warehouse','driver','dispatcher');
    $stmt = db()->prepare("
        SELECT w.*, u.full_name as manager_name
        FROM warehouses w
        LEFT JOIN users u ON u.id = w.manager_id
        WHERE w.company_id = ? AND w.status = 'active'
        ORDER BY w.is_main DESC, w.name ASC
    ");
    $stmt->execute([$user['cid']]);
    json_success(['warehouses' => $stmt->fetchAll()]);
}

// GET /api/warehouses/{id}
if ($method === 'GET' && $id) {
    $user = require_role('superadmin','manager','supervisor','warehouse','driver','dispatcher');
    tenant_require('warehouses', $id, 'انبار یافت نشد');   // tenant-guard-v1
    $stmt = db()->prepare("SELECT w.*, u.full_name as manager_name FROM warehouses w LEFT JOIN users u ON u.id = w.manager_id WHERE w.id = ?");
    $stmt->execute([$id]);
    $w = $stmt->fetch();
    if (!$w) json_error('انبار یافت نشد', 404);
    json_success(['warehouse' => $w]);
}

// POST /api/warehouses
if ($method === 'POST' && !$id) {
    $user = require_role('manager','superadmin');
    $body = get_body();
    if (empty($body['name'])) json_error('نام انبار الزامی است');
    if (empty($body['lat']) || empty($body['lng'])) json_error('موقعیت انبار الزامی است');
    db()->prepare("INSERT INTO warehouses (company_id,name,is_main,city,county,address,lat,lng,phone,manager_id) VALUES (?,?,?,?,?,?,?,?,?,?)")
        ->execute([
            $user['cid'],
            $body['name'],
            $body['is_main']    ?? 0,
            $body['city']       ?? null,
            $body['county']     ?? null,
            $body['address']    ?? null,
            $body['lat'],
            $body['lng'],
            $body['phone']      ?? null,
            $body['manager_id'] ?? null,
        ]);
    json_success(['id' => db()->lastInsertId()], 'انبار اضافه شد');
}

// PUT /api/warehouses/{id}
if ($method === 'PUT' && $id) {
    $user = require_role('manager','superadmin');
    $body = get_body();
    $updates = []; $params = [];
    foreach (['name','city','county','address','lat','lng','phone','manager_id','is_main','status'] as $f) {
        if (isset($body[$f])) { $updates[] = "$f=?"; $params[] = $body[$f]; }
    }
    if (empty($updates)) json_error('داده‌ای برای بروزرسانی وجود ندارد');
    $params[] = $id;
    db()->prepare("UPDATE warehouses SET ".implode(',',$updates)." WHERE id=?")->execute($params);
    json_success([], 'انبار بروزرسانی شد');
}

// DELETE /api/warehouses/{id}
if ($method === 'DELETE' && $id) {
    $user = require_role('manager','superadmin');
    tenant_require('warehouses', $id, 'انبار یافت نشد');   // tenant-guard-v1
    $stmt = db()->prepare("SELECT is_main FROM warehouses WHERE id=?");
    $stmt->execute([$id]);
    $w = $stmt->fetch();
    if ($w['is_main']) json_error('انبار اصلی را نمی‌توان حذف کرد');
    db()->prepare("UPDATE warehouses SET status='inactive' WHERE id=?")->execute([$id]);
    json_success([], 'انبار حذف شد');
}

// POST /api/warehouses/route — calculate optimal route
if ($method === 'POST' && $id === 'route') {
    $user = require_role('manager','superadmin','dispatcher','driver');
    $body = get_body();

    $warehouse_id = $body['warehouse_id'] ?? null;
    $order_ids    = $body['order_ids']    ?? [];
    $driver_id    = $body['driver_id']    ?? null;
    $route_date   = $body['route_date']   ?? date('Y-m-d');

    if (!$warehouse_id) json_error('انبار الزامی است');
    if (empty($order_ids)) json_error('سفارشی انتخاب نشده');

    // Get warehouse location
    tenant_require('warehouses', $warehouse_id, 'انبار یافت نشد');   // tenant-guard-v1
    $stmt = db()->prepare("SELECT * FROM warehouses WHERE id=?");
    $stmt->execute([$warehouse_id]);
    $warehouse = $stmt->fetch();
    if (!$warehouse) json_error('انبار یافت نشد');

    // Get orders with store locations
    $placeholders = implode(',', array_fill(0, count($order_ids), '?'));
    $stmt = db()->prepare("
        SELECT o.id, o.order_no, o.final_amount,
               s.name as store_name, s.address as store_address,
               s.lat as store_lat, s.lng as store_lng,
               s.buyer_phone, s.city, s.area
        FROM orders o
        LEFT JOIN stores s ON s.id = o.store_id
        WHERE o.id IN ($placeholders) AND s.lat IS NOT NULL AND s.lng IS NOT NULL
    ");
    $stmt->execute($order_ids);
    $orders = $stmt->fetchAll();

    if (empty($orders)) json_error('سفارشات موقعیت GPS ندارند');

    // Nearest Neighbor Algorithm
    $start = ['lat' => (float)$warehouse['lat'], 'lng' => (float)$warehouse['lng']];
    $remaining = $orders;
    $route = [];
    $current = $start;
    $totalDistance = 0;

    while (!empty($remaining)) {
        $nearest = null;
        $minDist = PHP_FLOAT_MAX;
        $nearestIdx = 0;

        foreach ($remaining as $idx => $order) {
            $dist = haversine($current['lat'], $current['lng'], (float)$order['store_lat'], (float)$order['store_lng']);
            if ($dist < $minDist) {
                $minDist = $dist;
                $nearest = $order;
                $nearestIdx = $idx;
            }
        }

        $totalDistance += $minDist;
        $nearest['distance_from_prev'] = round($minDist, 2);
        $nearest['estimated_time'] = round($minDist / 40 * 60); // 40km/h average
        $route[] = $nearest;
        $current = ['lat' => (float)$nearest['store_lat'], 'lng' => (float)$nearest['store_lng']];
        array_splice($remaining, $nearestIdx, 1);
    }

    // Return to warehouse distance
    $returnDist = haversine($current['lat'], $current['lng'], $start['lat'], $start['lng']);
    $totalDistance += $returnDist;
    $totalTime = round($totalDistance / 40 * 60) + (count($route) * 15); // 15min per stop

    // Save route
    $routeIds = array_column($route, 'id');
    $stmt2 = db()->prepare("INSERT INTO driver_routes (company_id,warehouse_id,driver_id,route_date,order_ids,total_distance,estimated_time) VALUES (?,?,?,?,?,?,?)");
    $stmt2->execute([$user['cid'], $warehouse_id, $driver_id, $route_date, json_encode($routeIds), round($totalDistance,2), $totalTime]);
    $routeId = db()->lastInsertId();

    // Update orders with warehouse
    foreach ($order_ids as $oid) {
        db()->prepare("UPDATE orders SET warehouse_id=? WHERE id=?")->execute([$warehouse_id, $oid]);
    }

    json_success([
        'route_id'       => $routeId,
        'warehouse'      => $warehouse,
        'stops'          => $route,
        'total_distance' => round($totalDistance, 2),
        'estimated_time' => $totalTime,
        'stop_count'     => count($route),
    ], 'مسیر بهینه محاسبه شد');
}

// GET /api/warehouses/routes — get saved routes
if ($method === 'GET' && $id === 'routes') {
    $user = require_role('manager','superadmin','dispatcher','driver');
    $date = $_GET['date'] ?? date('Y-m-d');
    $stmt = db()->prepare("
        SELECT dr.*, w.name as warehouse_name, u.full_name as driver_name
        FROM driver_routes dr
        LEFT JOIN warehouses w ON w.id = dr.warehouse_id
        LEFT JOIN users u ON u.id = dr.driver_id
        WHERE dr.company_id = ? AND dr.route_date = ?
        ORDER BY dr.created_at DESC
    ");
    $stmt->execute([$user['cid'], $date]);
    json_success(['routes' => $stmt->fetchAll()]);
}

function haversine($lat1, $lng1, $lat2, $lng2) {
    $R = 6371;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat/2)*sin($dLat/2) + cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLng/2)*sin($dLng/2);
    return $R * 2 * atan2(sqrt($a), sqrt(1-$a));
}

json_error('مسیر یافت نشد', 404);
