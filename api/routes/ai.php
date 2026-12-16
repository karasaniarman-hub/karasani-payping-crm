<?php
$user = require_role('superadmin', 'manager', 'supervisor', 'visitor');

// POST /api/ai/chat - AI assistant
if ($method === 'POST' && $id === 'chat') {
    $body = get_body();
    if (empty($body['message'])) json_error('پیام الزامی است');

    $api_key = AI_API_KEY;
    if (!$api_key) {
        // Get from company settings if superadmin set it
        $stmt = db()->prepare("SELECT meta_value FROM company_meta WHERE company_id = ? AND meta_key = 'ai_key' LIMIT 1");
        if ($user['cid']) {
            $stmt->execute([$user['cid']]);
            $row = $stmt->fetch();
            $api_key = $row['meta_value'] ?? '';
        }
    }
    if (!$api_key) json_error('کلید AI تنظیم نشده است', 503);

    $history  = $body['history'] ?? [];
    $messages = [];
    foreach ($history as $h) {
        if (!empty($h['role']) && !empty($h['content'])) {
            $messages[] = ['role' => $h['role'], 'content' => $h['content']];
        }
    }
    $messages[] = ['role' => 'user', 'content' => $body['message']];

    $system = "تو دستیار فروش هوشمند سیستم CRM کاراسانی هستی. به ویزیتورهای فروش کمک می‌کنی تا بهتر مذاکره کنند و فروش بیشتری داشته باشند. استراتژی اصلی: مدل پیشنهاد ارزش + اعتمادسازی. پاسخ‌هایت کوتاه، عملی، فارسی روان، و با جملات آماده برای استفاده در مذاکره باشد.";

    $response = call_anthropic($api_key, $system, $messages);
    json_success(['reply' => $response]);
}

// POST /api/ai/analyze-report - analyze daily report
if ($method === 'POST' && $id === 'analyze-report') {
    $body    = get_body();
    $api_key = AI_API_KEY;
    if (!$api_key) json_error('کلید AI تنظیم نشده', 503);

    $report = $body['report'] ?? [];
    $prompt = "گزارش روزانه این ویزیتور را تحلیل کن و پیشنهادات عملی بده:\n" .
              "بازدید: {$report['visits']}\n" .
              "سفارش: {$report['orders']}\n" .
              "فروش: {$report['revenue']} تومان\n" .
              "یادداشت: {$report['note']}\n\n" .
              "لطفاً در ۳-۵ جمله: نقاط قوت، نقاط ضعف، و پیشنهاد فردا را بگو.";

    $response = call_anthropic($api_key,
        "تو سرپرست فروش هوشمند هستی. گزارش‌های تیم را تحلیل می‌کنی و پیشنهادات عملی می‌دهی.",
        [['role' => 'user', 'content' => $prompt]]
    );
    json_success(['analysis' => $response]);
}

// POST /api/ai/suggest-strategy
if ($method === 'POST' && $id === 'suggest-strategy') {
    $body    = get_body();
    $api_key = AI_API_KEY;
    if (!$api_key) json_error('کلید AI تنظیم نشده', 503);

    $store_name    = $body['store_name'] ?? 'فروشگاه';
    $last_order    = $body['last_order_days'] ?? 0;
    $avg_order     = $body['avg_order'] ?? 0;
    $visit_history = $body['visit_count'] ?? 0;

    $prompt = "برای بازدید از فروشگاه «{$store_name}» یک استراتژی فروش بده:\n" .
              "- آخرین سفارش: {$last_order} روز پیش\n" .
              "- میانگین سفارش: " . number_format($avg_order) . " تومان\n" .
              "- تعداد بازدید قبلی: {$visit_history}\n\n" .
              "پیشنهاد: بهترین رویکرد، محصول پیشنهادی، و جمله شروع مذاکره را بگو.";

    $response = call_anthropic($api_key,
        "تو مشاور فروش باتجربه‌ای هستی که در بازار ایران تخصص داری.",
        [['role' => 'user', 'content' => $prompt]]
    );
    json_success(['strategy' => $response]);
}

// POST /api/ai/predict-sales
if ($method === 'POST' && $id === 'predict-sales') {
    $user    = require_role('manager', 'superadmin');
    $body    = get_body();
    $api_key = AI_API_KEY;
    if (!$api_key) json_error('کلید AI تنظیم نشده', 503);

    $monthly_data = $body['monthly_data'] ?? [];
    $data_str     = implode(', ', array_map(fn($d) => "{$d['month']}: " . number_format($d['revenue']) . " تومان", $monthly_data));

    $prompt = "بر اساس داده‌های فروش ماهانه زیر، پیش‌بینی ماه آینده را ارائه بده:\n{$data_str}\n\nپیش‌بینی را با دلیل در ۳ جمله بگو.";

    $response = call_anthropic($api_key,
        "تو تحلیلگر داده فروش هستی.",
        [['role' => 'user', 'content' => $prompt]]
    );
    json_success(['prediction' => $response]);
}

function call_anthropic($api_key, $system, $messages) {
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-api-key: ' . $api_key,
            'anthropic-version: 2023-06-01',
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'model'      => 'claude-sonnet-4-20250514',
            'max_tokens' => 1000,
            'system'     => $system,
            'messages'   => $messages,
        ]),
        CURLOPT_TIMEOUT => 60,
    ]);
    $response = curl_exec($ch);
    $err      = curl_error($ch);
    curl_close($ch);

    if ($err) return 'خطا در اتصال به سرویس AI';

    $data = json_decode($response, true);
    return $data['content'][0]['text'] ?? 'خطا در دریافت پاسخ';
}

json_error('مسیر یافت نشد', 404);
