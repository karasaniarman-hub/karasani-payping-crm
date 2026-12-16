<?php
// ═══ کرون قطع تدریجی (dunning) — Karasani CRM ═══
// هر روز وضعیت چرخه اشتراک هر شرکت را از روی انقضای لایسنس + مهلت + فریز محاسبه و
// در companies.sub_status ذخیره می‌کند (برای نمایش در ادمین/پنل).
// نکته: enforcement واقعی «زنده» در auth_user انجام می‌شود؛ این کرون فقط ستون نمایشی را تازه نگه می‌دارد
//        و محل ارسال هشدارهای پیامکی آینده است.
//
// اجرا (روزانه):  0 3 * * *  php /var/www/karasanicrm/cron/dunning.php >> /var/log/karasani-dunning.log 2>&1

require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/helpers.php';

$rows = db()->query("SELECT id, sub_status FROM companies")->fetchAll();
$changed = 0;
$counts  = ['active' => 0, 'grace' => 0, 'frozen' => 0, 'expired' => 0];

foreach ($rows as $c) {
    $info  = subscription_info($c['id']);
    $phase = $info['phase'];
    // enum ستون blocked ندارد؛ blocked (تعلیق/بدون لایسنس) را expired ذخیره می‌کنیم
    $store = ($phase === 'blocked') ? 'expired' : $phase;
    $counts[$store] = ($counts[$store] ?? 0) + 1;

    if ($c['sub_status'] !== $store) {
        db()->prepare("UPDATE companies SET sub_status = ? WHERE id = ?")->execute([$store, $c['id']]);
        $changed++;
        error_log("[dunning] company {$c['id']}: {$c['sub_status']} -> {$store}");
    }

    // TODO (پس از فعال‌شدن اکانت مرکزی پیامک): ارسال هشدار در days_left ∈ {5,2}
    //       و اطلاع‌رسانی ورود به grace / frozen / expired.
}

$summary = date('Y-m-d H:i:s') . " dunning: changed=$changed total=" . count($rows)
         . ' ' . json_encode($counts, JSON_UNESCAPED_UNICODE);
error_log("[dunning] $summary");
echo $summary . "\n";
