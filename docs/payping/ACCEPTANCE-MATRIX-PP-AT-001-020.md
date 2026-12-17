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
| PP-AT-011 | Create موفق | یک attempt رزرو و یک لینک معتبر برگردد | NOT RUN | نیازمند fake transport integration |
| PP-AT-012 | Create idempotency | همان key همان attempt را برگرداند و Create دوم انجام نشود | NOT RUN | نیازمند fake transport integration |
| PP-AT-013 | Create timeout مبهم | reservation فعال بماند؛ Create تکرار نشود | NOT RUN | نیازمند fake transport integration |
| PP-AT-014 | callback معتبر | callback فقط صف Verify را بسازد؛ سند مالی نسازد | NOT RUN | callback integration test لازم |
| PP-AT-015 | callback تکراری | duplicate بدون side-effect تکراری acknowledge شود | NOT RUN | callback integration test لازم |
| PP-AT-016 | Verify ناموفق/مبهم | پرداخت نهایی نشود و برای retry/review بماند | NOT RUN | fake Verify transport لازم |
| PP-AT-017 | Verify موفق | allocation، settlement و journal اتمیک و یک‌بار ثبت شوند | NOT RUN | تست یکپارچه با DB و fake provider لازم |
| PP-AT-018 | سقف مانده/وصول مجدد | پرداخت بیش از مانده و دریافت دوباره مسدود شود | NOT RUN | تست مشترک manual settlement/Create لازم |
| PP-AT-019 | کنترل Worker | پیش‌فرض خاموش؛ تنها مجوز صریح آن را فعال کند | NOT RUN | بررسی runtime/cron در محیط هدف لازم |
| PP-AT-020 | بازیابی و rollback | DB + KMS قابل بازیابی و rollback بدون حذف سند مالی | BLOCKED | KMS واقعی و محیط بازیابی هنوز provision نشده |

## شواهد قطعی فعلی
- [CI run 49919926150](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49919926150) — PHP lint و MySQL Vault tests موفق.
- این CI از Fake KMS و MySQL container استفاده می‌کند؛ هیچ اتصال زنده PayPing، Sandbox یا Production در آن وجود ندارد.

## تست‌های آفلاین افزوده‌شده پس از نسخه اولیه ماتریس
- تست `tests/payping/verify-payment-initiation-test.php` برای مسیر Initiation با Fake Transport و repository حافظه‌ای افزوده شده است.
- این تست پنج سناریو را اجرا می‌کند: Create موفق و replay، timeout مبهم بدون retry، شکست Secret پیش از تماس شبکه، جلوگیری از Create برای سفارش تسویه‌شده، و پاسخ با مبلغ مغایر.
- در زمان ثبت این یادداشت، CI run `49978226562` هنوز در حال اجرا بود؛ تا دریافت نتیجه، هیچ‌یک از این سناریوها به‌عنوان PASS در شمارش ۲۰ آزمون رسمی منظور نشده‌اند.

## دروازه‌های باز
1. تست HTTP/ACL و عدم نشت.
2. تست concurrency با چند PDO connection و دو process.
3. fake transport integration برای Create/Callback/Verify.
4. KMS/HSM واقعی و recovery.
5. Sandbox واقعی فقط پس از مجوز صریح و با credential اختصاصی Sandbox.
