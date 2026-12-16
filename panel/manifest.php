<?php
// ═══════════════════════════════════════════════════════════
//  manifest پویا برای پنل — Karasani CRM
//
//  نام اپ بر اساس شرکت و نقش ساخته می‌شود:
//     «مدیرکل ادوینه» ، «سرپرست فروش گامینو»
//
//  فراخوانی: /panel/manifest.php?c={slug}&r={role}
//  نیازی به احراز هویت ندارد — فقط نام عمومی شرکت را برمی‌گرداند.
// ═══════════════════════════════════════════════════════════

require_once __DIR__ . '/../api/config.php';

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=300');

$ROLES = [
    'manager'    => 'مدیرکل',
    'marketing'  => 'سرپرست فروش',
    'supervisor' => 'سرپرست تبلیغات',
    'warehouse'  => 'سرپرست انبار',
    'dispatcher' => 'سرپرست پخش',
    'accountant' => 'حسابداری',
];

$slug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string)($_GET['c'] ?? '')));
$role = (string)($_GET['r'] ?? '');
$roleLabel = $ROLES[$role] ?? 'پنل';

// نام شرکت از دیتابیس
$company = '';
if ($slug !== '') {
    try {
        $st = db()->prepare("SELECT name FROM companies WHERE slug = ? AND status = 'active' LIMIT 1");
        $st->execute([$slug]);
        $company = (string) ($st->fetchColumn() ?: '');
    } catch (Exception $e) { /* بی‌صدا — manifest نباید بشکند */ }
}

$full  = $company !== '' ? ($roleLabel . ' ' . $company) : ('کاراسانی — ' . $roleLabel);
$short = $slug !== '' ? $slug : 'کاراسانی';   // نام لاتین — همان آدرس اختصاصی

// start_url شامل نقش تا میان‌بُرهای مختلف از هم تفکیک شوند
$start = '/panel/' . ($role === 'manager' ? 'dash-manager.html'
        : ($role === 'marketing' ? 'salesmanager.html' : 'dash-manager.html'))
       . '?src=pwa';

echo json_encode([
    'name'             => $full,
    'short_name'       => $short,
    'description'      => 'پنل مدیریت ' . ($company !== '' ? $company : 'کاراسانی'),
    'id'               => '/panel/' . ($slug !== '' ? $slug : 'x') . '/' . $role,
    'start_url'        => $start,
    'scope'            => '/panel/',
    'display'          => 'standalone',
    'display_override' => ['standalone', 'minimal-ui'],
    'background_color' => '#070709',
    'theme_color'      => '#070709',
    'orientation'      => 'portrait-primary',
    'lang'             => 'fa',
    'dir'              => 'rtl',
    'categories'       => ['business', 'productivity'],
    'prefer_related_applications' => false,
    'icons' => [
        ['src' => '/panel/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => '/panel/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => '/panel/icon-maskable-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
        ['src' => '/panel/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
