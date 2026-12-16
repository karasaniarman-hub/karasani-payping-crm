<?php
// GET /api/delivery/orders — orders ready for delivery
if ($method === 'GET' && $id === 'orders') {
    $user = require_role('driver','warehouse','dispatcher','manager','superadmin');
    $date = !empty($_GET['date']) ? $_GET['date'] : date('Y-m-d');

    $stmt = db()->prepare("
        SELECT o.*,
               s.name as store_name,
               s.owner_name, s.buyer_name, s.buyer_phone,
               s.address as store_address,
               s.postal_code, s.area as store_area,
               s.city as store_city, s.county as store_county,
               s.district as store_district,
               s.lat as store_lat, s.lng as store_lng,
               s.store_image,
               u.full_name as visitor_name, u.phone as visitor_phone,
               c.name as company_name
        FROM orders o
        LEFT JOIN stores s ON s.id = o.store_id
        LEFT JOIN users u ON u.id = o.user_id
        LEFT JOIN companies c ON c.id = o.company_id
        WHERE o.company_id = ?
          AND DATE(o.created_at) = ?
          AND o.status IN ('confirmed','draft')
        ORDER BY s.city ASC, s.area ASC, o.created_at ASC
    ");
    $stmt->execute([$user['cid'], $date]);
    $orders = $stmt->fetchAll();

    // Get items for each order
    foreach ($orders as &$order) {
        $stmt2 = db()->prepare("
            SELECT oi.*, p.name as product_name, p.sku, p.unit,
                   p.image_url as product_image
            FROM order_items oi
            LEFT JOIN products p ON p.id = oi.product_id
            WHERE oi.order_id = ?
        ");
        $stmt2->execute([$order['id']]);
        $order['items'] = $stmt2->fetchAll();
        // Build location string
        $locParts = array_filter([
            $order['store_city'],
            $order['store_county'],
            $order['store_district'] ?: $order['store_area']
        ]);
        $order['location_str'] = implode(' · ', $locParts);
        $order['has_location'] = !empty($order['store_lat']) && !empty($order['store_lng']);
    }

    json_success(['orders' => $orders, 'date' => $date, 'count' => count($orders)]);
}

// GET /api/delivery/orders/{id} — single order detail for driver
if ($method === 'GET' && $id && !isset($parts[2])) {
    $user = require_role('driver','warehouse','dispatcher','manager','superadmin');

    $stmt = db()->prepare("
        SELECT o.*,
               s.name as store_name, s.owner_name, s.buyer_name,
               s.buyer_phone, s.phone as store_phone,
               s.address as store_address, s.postal_code,
               s.area as store_area, s.city as store_city,
               s.county as store_county, s.district as store_district,
               s.lat as store_lat, s.lng as store_lng,
               s.store_image,
               u.full_name as visitor_name, u.phone as visitor_phone,
               c.name as company_name, c.phone as company_phone,
               c.bank_name, c.bank_card, c.bank_sheba, c.bank_owner
        FROM orders o
        LEFT JOIN stores s ON s.id = o.store_id
        LEFT JOIN users u ON u.id = o.user_id
        LEFT JOIN companies c ON c.id = o.company_id
        WHERE o.id = ?
    ");
    $stmt->execute([$id]);
    $order = $stmt->fetch();
    if (!$order) json_error('سفارش یافت نشد', 404);

    $stmt2 = db()->prepare("
        SELECT oi.*, p.name as product_name, p.sku, p.unit, p.image_url
        FROM order_items oi
        LEFT JOIN products p ON p.id = oi.product_id
        WHERE oi.order_id = ?
    ");
    $stmt2->execute([$id]);
    $order['items'] = $stmt2->fetchAll();

    json_success(['order' => $order]);
}

// PUT /api/delivery/orders/{id}/status — update delivery status
if ($method === 'PUT' && $id && isset($parts[2]) && $parts[2] === 'status') {
    $user = require_role('driver','warehouse','dispatcher','manager','superadmin');
    $body = get_body();
    $status = $body['status'] ?? null;
    if (!$status) json_error('وضعیت الزامی است');

    $updates = ['delivery_status = ?'];
    $params  = [$status];

    if ($status === 'delivered') {
        $updates[] = 'status = ?';
        $params[]  = 'delivered';
        if (!empty($body['signature'])) {
            $updates[] = 'signature_image = ?';
            $params[]  = $body['signature'];
        }
    }
    if ($status === 'packed') {
        $updates[] = 'status = ?';
        $params[]  = 'confirmed';
    }

    $params[] = $id;
    db()->prepare("UPDATE orders SET " . implode(',', $updates) . " WHERE id = ?")->execute($params);
    json_success([], 'وضعیت بروزرسانی شد');
}

// POST /api/delivery/orders/{id}/deliver — complete delivery with signature
if ($method === 'POST' && $id && isset($parts[2]) && $parts[2] === 'deliver') {
    $user = require_role('driver','manager','superadmin');
    $body = get_body();

    $updates = [
        'delivery_status = ?',
        'status = ?',
    ];
    $params = ['delivered', 'delivered'];

    if (!empty($body['signature'])) {
        // Save signature image
        $sigData = $body['signature'];
        if (strpos($sigData, 'base64,') !== false)
            $sigData = substr($sigData, strpos($sigData, 'base64,') + 7);
        $decoded = base64_decode($sigData);
        $dir = '/var/www/karasanicrm/public/uploads/signatures/';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $filename = 'sig_' . $id . '_' . time() . '.png';
        file_put_contents($dir . $filename, $decoded);
        $updates[] = 'signature_image = ?';
        $params[]  = '/uploads/signatures/' . $filename;
    }

    if (!empty($body['photo'])) {
        $photoData = $body['photo'];
        if (strpos($photoData, 'base64,') !== false)
            $photoData = substr($photoData, strpos($photoData, 'base64,') + 7);
        $decoded = base64_decode($photoData);
        $dir = '/var/www/karasanicrm/public/uploads/deliveries/';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $filename = 'del_' . $id . '_' . time() . '.jpg';
        file_put_contents($dir . $filename, $decoded);
        $updates[] = 'delivery_photo = ?';
        $params[]  = '/uploads/deliveries/' . $filename;
    }

    if (!empty($body['notes'])) {
        $updates[] = 'delivery_notes = ?';
        $params[]  = $body['notes'];
    }

    $params[] = $id;
    db()->prepare("UPDATE orders SET " . implode(',', $updates) . " WHERE id = ?")->execute($params);

    json_success(['message' => 'تحویل با موفقیت ثبت شد']);
}

json_error('مسیر یافت نشد', 404);
