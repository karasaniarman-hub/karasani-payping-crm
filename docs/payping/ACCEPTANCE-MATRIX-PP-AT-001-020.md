# ماتریس پذیرش PayPing CRM — PP-AT-001 تا PP-AT-020

**قاعده گزارش:** PASS فقط با آزمون اجراشده و evidence؛ NOT RUN یعنی هنوز اجرا نشده؛ BLOCKED یعنی پیش‌نیاز بیرونی/مجوزی لازم است. CI مصنوعی معادل Sandbox واقعی نیست.

| شناسه | سناریو | معیار پذیرش | وضعیت فعلی | Evidence / مانع |
|---|---|---|---|---|
| PP-AT-001 | ثبت credential رمز‌شده | plaintext در DB وجود نداشته باشد و default disabled باشد | PASS | CI run 49919926150 |
| PP-AT-002 | خواندن تنظیمات | فقط metadata؛ بدون token/ciphertext/DEK | PASS | CI run 49919926150 |
| PP-AT-003 | جداسازی Tenant | Tenant دیگر نتواند secretRef را resolve کند | PASS | CI run 49919926150 |
| PP-AT-004 | چرخش کلید | version جدید ساخته شود و تا validation غیرفعال بماند | PASS | CI run 49919926150 |
| PP-AT-005 | دستکاری ciphertext | GCM authentication شکست بخورد | PASS | CI run 49919926150 |
| PP-AT-006 | نبود KMS | fail-closed؛ هیچ fallback محلی/ENV | PASS | CI run 49919926150 |
| PP-AT-007 | تخصیص نسخه هم‌زمان | دو اتصال هم‌زمان version تکراری نگیرند | NOT RUN | نیازمند آزمون چند اتصال مستقل |
| PP-AT-008 | نقش مجاز تنظیمات | manager Tenant مجاز؛ نقش‌های دیگر رد | NOT RUN | route/API ACL test لازم |
| PP-AT-009 | دسترسی cross-tenant API | JWT Tenant A نتواند Tenant B را بخواند/تغییر دهد | NOT RUN | route/API ACL test لازم |
| PP-AT-010 | عدم نشت secret | response/log/error و trace فاقد token و key material باشند | NOT RUN | بررسی HTTP و log لازم |
| PP-AT-011 | Create موفق | یک attempt رزرو و یک لینک معتبر برگردد | PASS محدود (آفلاین سرویس) | CI run 49978320884؛ Fake Transport + repository حافظه‌ای؛ HTTP/DB/Provider واقعی نیست |
| PP-AT-012 | Create idempotency | همان key همان attempt را برگرداند و Create دوم انجام نشود | PASS محدود (آفلاین سرویس) | CI run 49978320884؛ replay بدون تماس دوم Create |
| PP-AT-013 | Create timeout مبهم | reservation فعال بماند؛ Create تکرار نشود | PASS محدود (آفلاین سرویس) | CI run 49978320884؛ timeout مبهم به manual_review و بدون retry |
| PP-AT-014 | callback معتبر | callback فقط صف Verify را بسازد؛ سند مالی نسازد | PASS محدود (آفلاین سرویس) | CI run 49980735135؛ Fake Repository/Parser؛ route و PDO واقعی نیست |
| PP-AT-015 | callback تکراری | duplicate بدون side-effect تکراری acknowledge شود | PASS محدود (آفلاین سرویس) | CI run 49980735135؛ duplicate بدون queue دوم؛ route و PDO واقعی نیست |
| PP-AT-016 | Verify ناموفق/مبهم | پرداخت نهایی نشود و برای retry/review بماند | PASS محدود (آفلاین سرویس) | CI run 49980735135؛ retry transport/502/exception، secret failure، amount mismatch و 409 بدون callback معتبر |
| PP-AT-017 | Verify موفق | allocation، settlement و journal اتمیک و یک‌بار ثبت شوند | NOT RUN | تست یکپارچه با DB و fake provider لازم |
| PP-AT-018 | سقف مانده/وصول مجدد | پرداخت بیش از مانده و دریافت دوباره مسدود شود | NOT RUN | تست مشترک manual settlement/Create لازم |
| PP-AT-019 | کنترل Worker | پیش‌فرض خاموش؛ تنها مجوز صریح آن را فعال کند | NOT RUN | بررسی runtime/cron در محیط هدف لازم |
| PP-AT-020 | بازیابی و rollback | DB + KMS قابل بازیابی و rollback بدون حذف سند مالی | BLOCKED | KMS واقعی و محیط بازیابی هنوز provision نشده |

## شواهد قطعی فعلی
- [CI run 49919926150](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49919926150) — PHP lint و MySQL Vault tests موفق؛ شواهد اولیه PP-AT-001 تا 006.
- [CI run 49978320884](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49978320884) — روی head `f75c134a48c4b7cf1dafef77a96a7974d3548233` موفق؛ PHP lint، ۵ سناریوی آفلاین Initiation و MySQL Vault integration.
- تست MySQL این CI ده assertion را PASS کرد: disabled-by-default، metadata-only، same-tenant resolve، عدم plaintext، cross-tenant denial، rotation، resolve نسخه جدید، نگهداری نسخه قبلی، tamper rejection و KMS fail-closed.
- تست Initiation پنج سناریو را PASS کرد: Create موفق، replay بدون Create دوم، timeout مبهم بدون retry، شکست Secret قبل از شبکه، سفارش کاملاً وصول‌شده بدون Create، و پاسخ با مبلغ مغایر (در مجموع پنج دسته سناریو؛ موردهای مرتبط در یک سناریو ترکیب شده‌اند).
- اجرای Push نیز [CI run 49978315546](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49978315546) با موفقیت پایان یافت.
- این CIها از Fake Transport، repository حافظه‌ای و Fake KMS/MySQL container استفاده می‌کنند؛ هیچ اتصال زنده PayPing، Sandbox یا Production در آن‌ها وجود ندارد.


## دروازه‌های باز
1. تست HTTP/ACL و عدم نشت.
2. تست concurrency با چند PDO connection و دو process.
3. تست MySQL/PDO واقعی برای Initiation و endpoint route؛ تست فعلی Initiation در حافظه است.
4. تست Callback/Verify و Finalizer با Fake Transport و DB.
5. KMS/HSM واقعی و recovery.
6. Sandbox واقعی فقط پس از مجوز صریح و با credential اختصاصی Sandbox.


## به‌روزرسانی شواهد — commit `e83a4df66fd986f7e8246f9fce83166dd811f303`
- [Push run 49980726951](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49980726951) و [PR run 49980735135](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49980735135) هر دو Success.
- Job شامل PHP lint، CORS preflight، Payment Initiation (۵ سناریو)، Callback/Verify flow (۱۰ assertion رفتاری)، Verify retry (۴ حالت) و Tenant Secret Vault (۱۰ assertion MySQL) بود.
- اجرای commit `c4540d8f5187e85b58734e65a22cf2f80067efb9` برای اصلاح متن شمارنده تست، هنگام ثبت این نسخه در حال اجرا بود؛ نتیجه فقط پس از تکمیل run همان commit قابل تأیید است.
- PASS محدود PP-AT-014 تا 016 فقط آزمون سرویس با Fake Transport/Repository است؛ به معنی تست HTTP route، PDO integration یا Sandbox نیست.

## دروازه‌های باز (همچنان الزامی)
1. PP-AT-007: تخصیص version هم‌زمان با چند اتصال/فرآیند مستقل.
2. PP-AT-008/009: تست واقعی HTTP/ACL و جداسازی Tenant؛ تطبیق نقش `manager` با «مدیرکل» مصوب.
3. PP-AT-010: تست عدم نشت secret در response/log/error/trace.
4. PP-AT-017/018: MySQL/PDO یکپارچه برای Finalizer اتمیک، مانده، وصول دستی و جلوگیری از دوباره‌وصول.
5. PP-AT-019: اثبات وضعیت خاموش Worker در runtime/cron محیط هدف.
6. PP-AT-020: KMS/HSM واقعی، backup/restore و recovery.
7. E2E واقعی PayPing Sandbox فقط پس از مجوز صریح و credential اختصاصی Sandbox.
