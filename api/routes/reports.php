<?php
// GET /api/reports
if ($method === 'GET' && !$id) {
    $user   = require_role('superadmin', 'manager', 'supervisor', 'visitor');
    $where  = [];
    $params = [];

    if ($user['role'] === 'visitor') {
        $where[]  = 'r.user_id = ?';
        $params[] = $user['uid'];
    } elseif ($user['role'] !== 'superadmin') {
        $where[]  = 'r.company_id = ?';
        $params[] = $user['cid'];
    }

    if (!empty($_GET['user_id'])) { $where[] = 'r.user_id = ?';       $params[] = $_GET['user_id']; }
    if (!empty($_GET['date']))    { $where[] = 'r.report_date = ?';    $params[] = $_GET['date']; }
    if (!empty($_GET['month']))   { $where[] = "DATE_FORMAT(r.report_date,'%Y-%m') = ?"; $params[] = $_GET['month']; }

    $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $stmt = db()->prepare("
        SELECT r.*, u.full_name as visitor_name
        FROM daily_reports r
        LEFT JOIN users u ON u.id = r.user_id
        $whereSQL
        ORDER BY r.report_date DESC, r.created_at DESC
        LIMIT 100
    ");
    $stmt->execute($params);
    json_success(['reports' => $stmt->fetchAll()]);
}

// GET /api/reports/{id}
if ($method === 'GET' && $id) {
    $user = require_role('superadmin', 'manager', 'supervisor', 'visitor');
    $stmt = db()->prepare("
        SELECT r.*, u.full_name as visitor_name
        FROM daily_reports r
        LEFT JOIN users u ON u.id = r.user_id
        WHERE r.id = ?
    ");
    $stmt->execute([$id]);
    $report = $stmt->fetch();
    if (!$report) json_error('گزارش یافت نشد', 404);
    json_success(['report' => $report]);
}

// POST /api/reports
if ($method === 'POST' && !$id) {
    $user = require_role('visitor', 'supervisor', 'manager');
    $body = get_body();

    $report_date = $body['date'] ?? date('Y-m-d');

    // Check if report exists for today
    $stmt = db()->prepare("SELECT id FROM daily_reports WHERE user_id = ? AND report_date = ?");
    $stmt->execute([$user['uid'], $report_date]);
    $existing = $stmt->fetch();

    // Get today's stats automatically
    $stmt2 = db()->prepare("SELECT COUNT(*) as visits FROM visits WHERE user_id = ? AND DATE(created_at) = ?");
    $stmt2->execute([$user['uid'], $report_date]);
    $visits_count = $stmt2->fetchColumn();

    $stmt3 = db()->prepare("SELECT COUNT(*) as orders, COALESCE(SUM(final_amount),0) as revenue FROM orders WHERE user_id = ? AND DATE(created_at) = ? AND status != 'cancelled'");
    $stmt3->execute([$user['uid'], $report_date]);
    $order_stats = $stmt3->fetch();

    if ($existing) {
        // Update existing
        db()->prepare("UPDATE daily_reports SET visits_count = ?, orders_count = ?, total_sales = ?, note = ?, ai_analysis = COALESCE(?, ai_analysis) WHERE id = ?")
            ->execute([
                $visits_count,
                $order_stats['orders'],
                $order_stats['revenue'],
                $body['note'] ?? null,
                $body['ai_analysis'] ?? null,
                $existing['id'],
            ]);
        $report_id = $existing['id'];
        $message   = 'گزارش بروزرسانی شد';
    } else {
        db()->prepare("INSERT INTO daily_reports (company_id, user_id, report_date, visits_count, orders_count, total_sales, note, ai_analysis) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $user['cid'],
                $user['uid'],
                $report_date,
                $visits_count,
                $order_stats['orders'],
                $order_stats['revenue'],
                $body['note']        ?? null,
                $body['ai_analysis'] ?? null,
            ]);
        $report_id = db()->lastInsertId();
        $message   = 'گزارش با موفقیت ثبت شد';
    }

    json_success([
        'id'           => $report_id,
        'visits_count' => $visits_count,
        'orders_count' => (int)$order_stats['orders'],
        'total_sales'  => (int)$order_stats['revenue'],
    ], $message);
}

// PUT /api/reports/{id} - update AI analysis
if ($method === 'PUT' && $id) {
    $user = require_role('superadmin', 'manager', 'supervisor', 'visitor');
    $body = get_body();

    $updates = [];
    $params  = [];

    if (isset($body['note']))        { $updates[] = 'note = ?';        $params[] = $body['note']; }
    if (isset($body['ai_analysis'])) { $updates[] = 'ai_analysis = ?'; $params[] = $body['ai_analysis']; }

    if (empty($updates)) json_error('داده‌ای برای بروزرسانی وجود ندارد');

    $params[] = $id;
    db()->prepare("UPDATE daily_reports SET " . implode(', ', $updates) . " WHERE id = ?")->execute($params);
    json_success([], 'گزارش بروزرسانی شد');
}

// DELETE /api/reports/{id}
if ($method === 'DELETE' && $id) {
    $user = require_role('manager', 'superadmin');
    db()->prepare("DELETE FROM daily_reports WHERE id = ?")->execute([$id]);
    json_success([], 'گزارش حذف شد');
}

json_error('مسیر یافت نشد', 404);
