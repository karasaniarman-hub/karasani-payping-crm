<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Idempotency-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

$uri    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri    = str_replace('/api', '', $uri);
$method = $_SERVER['REQUEST_METHOD'];
$parts  = explode('/', trim($uri, '/'));
$route  = $parts[0] ?? '';
$id     = $parts[1] ?? null;

switch ($route) {
    case 'woo':   require __DIR__ . '/woo_routes.php';  break;  // woo-connect-v2
    case 'woo-admin': require __DIR__ . '/woo_panel.php'; break;  // woo-connect-v3
    case 'track': require __DIR__ . '/visitor_track_routes.php'; break;  // visitor-track-v1
    case 'supervise': require __DIR__ . '/supervise.php'; break;  // supervise-v1
    case 'auth':      require __DIR__ . '/routes/auth.php';      break;
    case 'tickets':   require __DIR__ . '/routes/tickets.php';   break;   // tickets-v1
    case 'users':     require __DIR__ . '/routes/users.php';     break;
    case 'companies':
        require __DIR__ . '/routes/companies.php';
        break;
    case 'admin':
        require __DIR__ . '/routes/admin.php';
        break;
    case 'stores':    require __DIR__ . '/routes/stores.php';    break;
    case 'categories': require __DIR__ . '/routes/categories.php'; break;
    case 'products':
        // Handle special sub-routes before loading products.php
        if ($id === 'limit')    { require __DIR__ . '/routes/products.php'; break; }
        if ($id === 'buy-pack') { require __DIR__ . '/routes/products.php'; break; }
        require __DIR__ . '/routes/products.php';
        break;
    case 'visits':    require __DIR__ . '/routes/visits.php';    break;
    case 'orders':    require __DIR__ . '/routes/orders.php';    break;
    case 'invoices':  require __DIR__ . '/routes/invoices.php';  break;
    case 'delivery':  require __DIR__ . '/routes/delivery.php';  break;
    case 'dispatch':  require __DIR__ . '/routes/dispatch.php';  break;
    case 'driver':    require __DIR__ . '/routes/driver.php';    break;
    case 'warehouses':   require __DIR__ . '/routes/warehouses.php';   break;
    case 'warehouse':    require __DIR__ . '/routes/warehouse.php';    break;
    case 'shipping-methods': require __DIR__ . '/routes/shipping.php'; break;
    // finance-panel-v1 — دفتر وصولی فروشگاه‌ها
    case 'settlements': require __DIR__ . '/routes/settlements.php'; break;
    // accounting-core-v1 — کدینگ حساب و دفتر روزنامه
    case 'accounting': require __DIR__ . '/routes/accounting.php'; break;
    case 'commissions': require __DIR__ . '/routes/commissions.php'; break;
    case 'reports':   require __DIR__ . '/routes/reports.php';   break;
    case 'analytics': require __DIR__ . '/routes/analytics.php'; break;
    case 'regions':   require __DIR__ . '/routes/regions.php';   break;
    case 'ai':        require __DIR__ . '/routes/ai.php';        break;
    case 'brand':     require __DIR__ . '/routes/brand.php';     break;
    case 'routing':   require __DIR__ . '/routes/routing.php';   break;
    case 'leaderboard': require __DIR__ . '/routes/leaderboard.php'; break;
    case 'features':  require __DIR__ . '/routes/features.php';  break;
    case 'coupons':   require __DIR__ . '/routes/coupons.php';   break;
    // case 'plans': حذف شد — no-plans-v1
    case 'billing':   require __DIR__ . '/routes/billing.php';   break;
    case 'bundles':   require __DIR__ . '/routes/bundles.php';   break;
    case 'capacity':  require __DIR__ . '/routes/capacity.php';  break;
    case 'wallet':    require __DIR__ . '/routes/wallet.php';    break;
    case 'payment':   require __DIR__ . '/routes/payment.php';   break;
    case 'payping':   require __DIR__ . '/routes/payping.php';   break;
    case 'pricing':     require __DIR__ . '/routes/pricing.php';     break;
    case 'signup':      require __DIR__ . '/routes/signup.php';      break;
    case 'ping':      json_success(['version' => '1.0.0', 'time' => date('Y-m-d H:i:s')]); break;
    default:          json_error('مسیر یافت نشد', 404);
}
