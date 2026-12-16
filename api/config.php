<?php
// بارگذاری .env
function load_env($path) {
    if (!is_readable($path)) {
        http_response_code(500);
        die(json_encode(['error' => 'فایل .env یافت نشد. از .env.example کپی کنید.']));
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#')) continue;
        if (!str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value, " \t\n\r\0\x0B\"'");
        putenv("$key=$value");
        $_ENV[$key] = $value;
    }
}
load_env(__DIR__ . '/../.env');

function env($key, $default = null) {
    $v = getenv($key);
    return $v === false ? $default : $v;
}

define('DB_HOST', env('DB_HOST', 'localhost'));
define('DB_NAME', env('DB_NAME'));
define('DB_USER', env('DB_USER'));
define('DB_PASS', env('DB_PASS'));
define('JWT_SECRET', env('JWT_SECRET'));
define('JWT_EXPIRE', 86400 * 30);
define('APP_URL', env('APP_URL', 'https://karasanicrm.ir'));
define('APP_ENV', env('APP_ENV', 'production'));
define('AI_API_KEY', env('AI_API_KEY', ''));

foreach (['DB_NAME', 'DB_USER', 'DB_PASS', 'JWT_SECRET'] as $required) {
    if (empty(constant($required))) {
        http_response_code(500);
        die(json_encode(['error' => "مقدار $required در .env تنظیم نشده است"]));
    }
}

function db() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4",
                DB_USER, DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
                ]
            );
        } catch (PDOException $e) {
            http_response_code(500);
            die(json_encode(['error' => 'Database connection failed']));
        }
    }
    return $pdo;
}
