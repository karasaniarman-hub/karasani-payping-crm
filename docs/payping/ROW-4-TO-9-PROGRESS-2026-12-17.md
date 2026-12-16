# گزارش پیشرفت فنی — 2026-12-17

## محدوده و ایمنی
- شاخه کاری: `assistant/row-4-secure-secrets`
- مبنای کار: خروجی نهایی ردیف ۳؛ هیچ تغییری در `main`، Production یا Sandbox زنده انجام نشده است.
- Worker همچنان غیرفعال است؛ هیچ Create/Verify واقعی یا پرداخت زنده اجرا نشده است.
- هیچ dump، اطلاعات مشتری، کلید یا credential به GitHub اضافه نشده است.

## ردیف ۴ — محرمانگی و جداسازی Tenant

### تغییرات ثبت‌شده
- پیاده‌سازی envelope encryption با AES-256-GCM و AAD متصل به company/provider/secretRef/version.
- مرز KMS/HSM از طریق `KmsKeyEncryptionService` و `KmsRuntime`؛ در نبود adapter، سرویس fail-closed است و fallback محلی/محیطی ندارد.
- مخزن PDO برای ذخیره ciphertext و wrapped DEK؛ وضعیت تنظیمات فقط metadata برمی‌گرداند.
- Credential manager کلید را هنگام ثبت/تعویض ذخیره می‌کند و سرویس را تا اعتبارسنجی جداگانه غیرفعال نگه می‌دارد.
- Bootstrap ماژول برای بارگذاری کلاس‌های امنیتی و مخزن/سرویس‌های جدید به‌روزرسانی شد.
- API تنظیمات Tenant در `api/routes/payping.php` اضافه شد: GET فقط metadata، PUT ذخیره رمز‌شده و غیرفعال تا اعتبارسنجی، DELETE غیرفعال‌سازی. دسترسی با `require_role('manager')` (نقش مدیرکل همان Tenant در مدل فعلی CRM؛ نه `superadmin` پلتفرم) و company_id از JWT معتبر سمت سرور گرفته می‌شود؛ company_id ورودی نادیده گرفته می‌شود. کلاس‌های سرویس در ابتدای route بارگذاری می‌شوند. در نبود KMS، عملیات ثبت fail-closed است.
- قفل تخصیص نسخه اصلاح شد: ردیف Tenant در جدول companies داخل تراکنش قفل می‌شود و سپس MAX نسخه خوانده می‌شود؛ از aggregate `FOR UPDATE` به‌عنوان mutex استفاده نمی‌شود.
- آزمون، بررسی صوری KMS را حذف و fail-closed بودن نبود adapter را به‌صورت assertion واقعی بررسی می‌کند؛ بررسی عدم ذخیره plaintext نیز روی ciphertext باینری انجام می‌شود.
- Workflow ایزوله PHP 8.3/MySQL 8 برای lint و آزمون MySQL اضافه شد.

### سازگاری Schema
DDL موجود در snapshot پاک Sandbox بررسی شد:
- `companies.id` از نوع `INT` است و با FK مهاجرت سازگار است.
- جدول `tenant_payment_provider_settings` از قبل وجود دارد و ستون‌های موردنیاز شامل `enabled`, `secret_ref`, `secret_version`, `credential_fingerprint`, `created_by`, `updated_by`, `last_validated_at` و کلید یکتای `(company_id, provider)` را دارد.
- مهاجرت 004 فقط جدول Vault را می‌سازد و عمداً جدول تنظیمات موجود را دوباره ایجاد نمی‌کند.
- این بررسی فقط روی فایل snapshot انجام شده؛ migration روی Sandbox واقعی اجرا نشده است.

### وضعیت تأیید
**ردیف ۴ هنوز نهایی نیست.** موارد زیر باز هستند:
1. انتخاب و provision کردن KMS/HSM واقعی با workload identity و دسترسی tenant-scoped.
2. اتصال adapter واقعی؛ هیچ کلید جایگزین محلی/ENV ساخته نشده است.
3. تست HTTP مثبت/منفی endpoint با نقش manager در Tenant، رد نقش‌های دیگر و رد دسترسی cross-tenant؛ role mapping فعلی CRM نشان می‌دهد `manager` مدیر شرکت و `superadmin` مدیر پلتفرم است. 
4. آزمون MySQL ایزوله و PHP Syntax در اجرای `49919926150` با وضعیت Success تمام شد. خروجی آزمون: disabled-by-default، metadata-only، same-tenant resolve، plaintext absence، cross-tenant denial، rotation، previous-version recovery، tamper rejection و KMS fail-closed همگی PASS. این نتیجه جایگزین KMS واقعی یا آزمون HTTP/ACL نیست.
5. تکمیل تست HTTP/ACL مثبت و منفی، تست concurrency چند اتصال، و بررسی عدم نشت secret در response/log/error. این پوشش‌ها هنوز اجرا نشده‌اند.

## ردیف ۵ — Create / Callback / Verify

### موجود
- سرویس Create با رزرو پایدار قبل از تماس بیرونی، idempotency key، عدم تکرار خودکار Create در نتیجه مبهم و کنترل مانده سفارش.
- endpoint عمومی callback با token تصادفی opaque، ذخیره allow-list و صف‌کردن Verify؛ callback خودش سند پرداخت نیست.
- Worker Verify و Payment Finalizer با کنترل شواهد، تکرارپذیری و ثبت اتمیک حسابداری در کد موجودند.

### باقیمانده
- route احراز هویت‌شده `POST /api/payping/create` اضافه شد. فقط `order_id` و `Idempotency-Key` از درخواست می‌گیرد؛ payer name/identity از order/store همان Tenant در DB خوانده می‌شود و برای visitor مالکیت سفارش هم کنترل می‌شود. از `PayPingPaymentInitiator`، رزرو قبل از تماس، idempotency و عدم تکرار Create مبهم استفاده می‌کند. هنوز CI روی commit route و fake-transport E2E لازم است.
- KMS واقعی، تنظیمات tenant فعال و اعتبارسنجی کلید در محیط ایزوله هنوز فراهم نیست.
- تست یکپارچه end-to-end با شبیه‌ساز PayPing و سپس Sandbox واقعی نیازمند مجوز/دسترسی جداگانه است.
- هیچ فراخوانی زنده به PayPing انجام نشده است.

## ماتریس پذیرش
- `docs/payping/ACCEPTANCE-MATRIX-PP-AT-001-020.md` ایجاد شد؛ PP-AT-001 تا 006 با CI Vault موفق هستند، 007 تا 019 هنوز اجرا نشده‌اند و 020 به KMS/recovery واقعی وابسته است.

## ردیف‌های ۶ تا ۹ — برنامه موازی

| ردیف | وضعیت فعلی | شرط بسته‌شدن |
|---|---|---|
| ۶. پنل مالی/راننده | نیازمند اتصال UI و API موجود CRM؛ هنوز نهایی نیست | جلوگیری از وصول دوباره، مقصد مستقل شماره، تاریخچه/مانده و کنترل نقش |
| ۷. پیامک و یادآوری | طراحی کسب‌وکار ثبت شده؛ زمان‌بندی و ارسال عملیاتی ساخته/فعال نشده | کلیدهای opt-in، قالب‌ها، ثبت delivery/error، آزمون زمان‌بندی؛ Worker فقط با مجوز |
| ۸. پذیرش ۲۰گانه | ماتریس پذیرش باید تکمیل و اجرا شود | PP-AT-001 تا PP-AT-020 با نتیجه، شواهد و محیط مشخص |
| ۹. نصب/مهاجرت/بازیابی | راهنمای عملیاتی نهایی نشده | پیش‌نیازها، backup، health-check، restore، rollback و handoff قابل تکرار |

## آخرین CI
- `49919926150` — Success: PHP lint + MySQL Vault integration.
- `49933671112` — PHP lint به خطای escape namespace در route Create رسید؛ خطا در `2ca955e` اصلاح شد. اجرای مجدد روی commit اصلاح‌شده هنوز در حال انتظار برای ایجاد/نمایش run جدید است.

## Commits این دور
- `f0c6019` — قفل تخصیص نسخه برای هر Tenant
- `47acc88` — اصلاح assertionهای آزمون Vault
- `98ed3b7` — اتصال سرویس‌های Vault به bootstrap
- `b752672` — اصلاح نگاشت auth_tag
- `8733cf4` — افزودن workflow تست ایزوله

## تصمیم اجرایی
تا زمان تأمین KMS و آزمون‌های واقعی، credential manager و مسیر Create نباید در محیط عملیاتی فعال شوند. کار مستقل روی مستندات، ماتریس پذیرش، UI/APIهای بدون secret و راهنمای نصب/بازیابی می‌تواند ادامه یابد؛ هیچ مانع فنی با جعل موفقیت یا دور زدن کنترل امنیتی رفع نمی‌شود.
