<?php
// ═══════════════════════════════════════════════════════════
//  ارسال پیامک از طریق HomaCRM
//  مستندات: https://www.HomaCRM.com/api/v1/external
//  تنظیمات در جدول system_settings ذخیره می‌شوند.
// ═══════════════════════════════════════════════════════════

if (!function_exists('homa_setting')) {
    /** خواندن یک تنظیم از system_settings با کش درون‌درخواستی */
    function homa_setting(string $key, $default = null) {
        static $cache = [];
        if (array_key_exists($key, $cache)) return $cache[$key];
        try {
            $q = db()->prepare("SELECT svalue FROM system_settings WHERE skey = ? LIMIT 1");
            $q->execute([$key]);
            $v = $q->fetchColumn();
            $cache[$key] = ($v === false || $v === null || $v === '') ? $default : $v;
        } catch (Exception $e) {
            $cache[$key] = $default;
        }
        return $cache[$key];
    }
}

if (!function_exists('homa_normalize_mobile')) {
    /** یکسان‌سازی شماره به قالب 09XXXXXXXXX */
    function homa_normalize_mobile(string $m): string {
        $d = preg_replace('/\D+/', '', $m);
        if (strpos($d, '0098') === 0) $d = substr($d, 4);
        elseif (strpos($d, '98') === 0 && strlen($d) === 12) $d = substr($d, 2);
        if (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;
        return $d;
    }
}

if (!function_exists('homa_send_sms')) {
    /**
     * ارسال یک پیامک از طریق هما.
     *
     * @return array ['ok'=>bool, 'id'=>int|null, 'error'=>string|null, 'code'=>string|null]
     */
    function homa_send_sms(string $mobile, string $text): array {
        $token = homa_setting('homa_token');
        if (!$token) {
            return ['ok' => false, 'id' => null, 'code' => null,
                    'error' => 'توکن هما تنظیم نشده است'];
        }

        $to = homa_normalize_mobile($mobile);
        if (!preg_match('/^09\d{9}$/', $to)) {
            return ['ok' => false, 'id' => null, 'code' => 'E4002',
                    'error' => 'شماره موبایل نامعتبر است'];
        }

        $text = mb_substr($text, 0, 600);

        $body = ['recipient' => $to, 'message' => $text];

        $sender = homa_setting('homa_sender_id');
        if ($sender !== null && $sender !== '' && ctype_digit((string)$sender)) {
            $body['senderId'] = (int)$sender;
        }
        $stype = homa_setting('homa_server_type', '1');
        if (ctype_digit((string)$stype)) $body['serverType'] = (int)$stype;

        $ch = curl_init('https://www.HomaCRM.com/api/v1/external/messaging/send');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . $token,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ]);
        $raw  = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            homa_log($to, false, null, 'اتصال ناموفق: ' . $cerr);
            return ['ok' => false, 'id' => null, 'code' => null,
                    'error' => 'ارتباط با سرویس پیامک برقرار نشد'];
        }

        $j = json_decode($raw, true);

        if (is_array($j) && !empty($j['success'])) {
            $id = $j['data']['messageId'] ?? null;
            homa_log($to, true, $id, null);
            return ['ok' => true, 'id' => $id, 'error' => null, 'code' => null];
        }

        // ترجمهٔ کدهای خطای هما به پیام فارسی
        $code = $j['error']['code'] ?? null;
        $map  = [
            'E1001' => 'توکن نامعتبر است',
            'E1003' => 'دسترسی کافی نیست',
            'E1004' => 'محدودیت تعداد درخواست — کمی بعد تلاش کنید',
            'E1005' => 'توکن ارسال نشده است',
            'E2001' => 'قالب درخواست نادرست است',
            'E2002' => 'فیلد الزامی ارسال نشده',
            'E4001' => 'اعتبار پیامک کافی نیست',
            'E4002' => 'شماره گیرنده نامعتبر است',
            'E4003' => 'متن پیامک بیش از حد بلند است',
        ];
        $msg = $map[$code] ?? ($j['error']['message'] ?? ('خطای نامشخص (HTTP ' . $http . ')'));

        homa_log($to, false, null, $code . ' ' . $msg);
        return ['ok' => false, 'id' => null, 'code' => $code, 'error' => $msg];
    }
}

if (!function_exists('homa_log')) {
    /** ثبت نتیجهٔ ارسال — بدون ذخیرهٔ متن پیام یا توکن */
    function homa_log(string $to, bool $ok, $msgId, ?string $err): void {
        $line = sprintf("[%s] %s %s %s%s\n",
            date('Y-m-d H:i:s'),
            $ok ? 'OK ' : 'ERR',
            substr($to, 0, 4) . '***' . substr($to, -3),
            $msgId !== null ? ('#' . $msgId) : '',
            $err ? (' — ' . $err) : ''
        );
        $f = __DIR__ . '/../logs/sms.log';
        $d = dirname($f);
        if (!is_dir($d)) @mkdir($d, 0775, true);
        @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
    }
}

if (!function_exists('homa_check_token')) {
    /** بررسی اعتبار توکن و دریافت دسترسی‌ها */
    function homa_check_token(): array {
        $token = homa_setting('homa_token');
        if (!$token) return ['ok' => false, 'error' => 'توکن تنظیم نشده'];

        $ch = curl_init('https://www.HomaCRM.com/api/v1/external/auth/verify');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . $token, 'Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $j = json_decode($raw, true);
        if (is_array($j) && !empty($j['success'])) {
            return ['ok' => true, 'data' => $j['data'] ?? []];
        }
        return ['ok' => false, 'error' => $j['error']['message'] ?? 'پاسخ نامعتبر'];
    }
}

if (!function_exists('homa_credit')) {
    /** اعتبار باقی‌ماندهٔ پیامک */
    function homa_credit(): array {
        $token = homa_setting('homa_token');
        if (!$token) return ['ok' => false, 'error' => 'توکن تنظیم نشده'];

        $ch = curl_init('https://www.HomaCRM.com/api/v1/external/messaging/credit');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . $token, 'Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $j = json_decode($raw, true);
        if (is_array($j) && !empty($j['success'])) {
            return ['ok' => true, 'data' => $j['data'] ?? []];
        }
        return ['ok' => false, 'error' => $j['error']['message'] ?? 'پاسخ نامعتبر'];
    }
}
