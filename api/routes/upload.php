<?php
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    $user = auth_user();
    if (!isset($_FILES['file'])) json_error('فایلی ارسال نشده');
    $file = $_FILES['file'];
    $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'];
    if (!in_array($file['type'], $allowed)) json_error('فرمت فایل مجاز نیست');
    if ($file['size'] > 2 * 1024 * 1024) json_error('حجم فایل نباید بیشتر از ۲ مگابایت باشد');
    $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
    $filename = uniqid('logo_') . '.' . $ext;
    $dest = __DIR__ . '/../../public/uploads/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) json_error('خطا در آپلود فایل');
    json_success(['url' => '/uploads/' . $filename]);
}
json_error('مسیر یافت نشد', 404);
