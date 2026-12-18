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

## آخرین CI و تست Create
- `49933871927` و `49933885881` — Success روی head قبلی PR: PHP Syntax و MySQL Vault integration؛ شامل lint فایل route اصلی.
- پس از آن، تست آفلاین جدید `tests/payping/verify-payment-initiation-test.php` اضافه شد. پنج سناریو را پوشش می‌دهد: Create موفق، replay یکتا بدون Create دوم، timeout مبهم بدون retry، خطای Secret بدون تماس شبکه، سفارش تسویه‌شده بدون Create، و پاسخ با مبلغ مغایر که باید به بررسی دستی برود.
- Workflow برای اجرای تست جدید به‌روزرسانی شد. Run `49978226562` روی head `c5641e62ad1e4ed7428dd83270994a37ac0dfdab` هنگام آخرین بررسی در حال اجرا بود؛ نتیجه تست جدید هنوز PASS اعلام نمی‌شود.
- این تست Fake Transport و repository حافظه‌ای دارد؛ تست MySQL، HTTP/ACL، KMS واقعی یا Sandbox نیست.

## Commits این دور
- `f0c6019` — قفل تخصیص نسخه برای هر Tenant
- `47acc88` — اصلاح assertionهای آزمون Vault
- `98ed3b7` — اتصال سرویس‌های Vault به bootstrap
- `b752672` — اصلاح نگاشت auth_tag
- `8733cf4` — افزودن workflow تست ایزوله

## تصمیم اجرایی
تا زمان تأمین KMS و آزمون‌های واقعی، credential manager و مسیر Create نباید در محیط عملیاتی فعال شوند. کار مستقل روی مستندات، ماتریس پذیرش، UI/APIهای بدون secret و راهنمای نصب/بازیابی می‌تواند ادامه یابد؛ هیچ مانع فنی با جعل موفقیت یا دور زدن کنترل امنیتی رفع نمی‌شود.


## بازبینی اولیه ردیف ۶
- سورس فعلی راننده اطلاعات `payment_type` و `final_amount` را نمایش می‌دهد و در ثبت تحویل، `collected_amount` و `payment_method` را می‌پذیرد.
- در مسیرهای بررسی‌شده، اتصال PayPing برای نمایش وضعیت قبلاً پرداخت‌شده، ساخت لینک پرداخت یا کنترل عدم وصول مجدد به راننده اثبات نشد.
- پنل وصولی/حسابداری فعلی تاریخچه و وصولی‌ها را نشان می‌دهد، اما نمایش اختصاصی تراکنش‌های PayPing و مانده پرداخت در پنل به‌صورت یکپارچه تأیید نشده است.
- بنابراین ردیف ۶ همچنان باز است؛ این بازبینی فقط وضعیت سورس موجود را ثبت می‌کند و تغییری در رفتار راننده/حسابداری اعمال نکرده است.


## آخرین تأیید CI — 2026-12-17
- PR head: `f75c134a48c4b7cf1dafef77a96a7974d3548233`.
- Push run `49978315546`: Success.
- Pull Request run `49978320884`: Success.
- Job واحد `php-and-mysql`: PHP syntax validation، Payment initiation offline integration test و Tenant secret vault integration test همگی Success.
- شواهد لاگ PR run: `VERIFY_PAYMENT_INITIATION_TESTS=PASS (5 scenarios)` و `VERIFY_TENANT_PAYPING_SECRETS_MYSQL=PASS` با ده assertion PASS.
- این تأیید فقط روی GitHub Actions و MySQL container مستقل است؛ نه روی Sandbox CRM و نه PayPing Sandbox.


---

## اصلاحیه وضعیت معتبر — 2026-12-17، commit `c4540d8f5187e85b58734e65a22cf2f80067efb9`

این بخش بر توضیحات قدیمی‌تر همین فایل مقدم است. وضعیت branch و CI دوباره از GitHub بررسی شده است.

### شاخه و PR
- Branch: `assistant/row-4-secure-secrets`
- آخرین HEAD هنگام این اصلاحیه: `c4540d8f5187e85b58734e65a22cf2f80067efb9`
- PR #2: [Draft review](https://github.com/karasaniarman-hub/karasani-payping-crm/pull/2)، باز و ادغام‌نشده.
- CI تأییدشده روی commit `c4540d8f5187e85b58734e65a22cf2f80067efb9`: [Push run 49980832397](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49980832397) و [PR run 49980840094](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49980840094)، هر دو Success. این دو run قبل از اصلاح صرفاً شمارنده assertion در خروجی تست، روی کد اجرایی یکسان بودند. اجرای مخصوص HEAD جدید `c4540d8` هنگام ثبت این اصلاحیه در حال اجرا بود؛ نتیجه آن را جداگانه باید بررسی کرد.

### ردیف ۴ — نتیجه فنی فعلی
- AES-256-GCM envelope encryption، AAD وابسته به Tenant/Provider/secret/version، ذخیره ciphertext و wrapped DEK، rotation و fail-closed نبود KMS در کد موجود است.
- CI MySQL با Fake KMS ده assertion را PASS کرده است؛ این فقط صحت مسیر رمزنگاری/ذخیره‌سازی در تست ایزوله را اثبات می‌کند.
- **ردیف ۴ بسته نیست.** KMS/HSM واقعی و adapter سازمانی provision نشده؛ آزمون چند اتصال/چند process برای تخصیص version، HTTP/ACL و cross-tenant API، بررسی نشت در response/log/error و بازیابی با KMS واقعی اجرا نشده‌اند.
- نکته تطبیق مجوز: سند مصوب `ROLE-PERMISSIONS.md` اختیار تنظیمات را برای «مدیرکل» تعریف می‌کند، اما route فعلی `require_role('manager')` را می‌طلبد. تا وقتی نگاشت واقعی نقش CRM به مدیرکل و تست منفی ACL اثبات نشده، انطباق مجوز نهایی تلقی نمی‌شود.

### ردیف ۵ — نتیجه فنی فعلی
- Create route احراز هویت‌شده، reservation قبل از تماس، idempotency، کنترل مانده و عدم retry خودکار در timeout مبهم در کد موجود است.
- Callback عمومی با token opaque، محدودیت content-type/body، ثبت داده allow-list و صف Verify پیاده شده؛ callback خودش سند پرداخت نیست.
- Verify Worker، proof validation، retry خطاهای موقت و اتصال به Finalizer در کد موجود است.
- تست‌های آفلاین CI: Initiation پنج سناریو؛ Callback/Verify ده assertion؛ Verify retry چهار حالت؛ CORS preflight؛ به‌علاوه MySQL Vault ده assertion. Callback/Verify tests از Fake Transport و repository حافظه‌ای استفاده می‌کنند.
- **ردیف ۵ از نظر پیاده‌سازی آفلاین پیشرفت عمده دارد اما نهایی نیست.** تست HTTP route/auth، PDO/MySQL برای Initiation و Callback/Verify، تست اتمیک Finalizer با DB، تطبیق قرارداد با پاسخ واقعی Provider و E2E Sandbox اجرا نشده‌اند. Sandbox فقط با مجوز جداگانه قابل انجام است.

### تغییرات جدید این دور
- `tests/payping/verify-callback-worker-flow-test.php`: Callback معتبر/تکراری/نامعتبر، Verify HTTP 200، mismatch و مسیر 409/code 110 با و بدون callback معتبر.
- Workflow `.github/workflows/row4-secure-secrets.yml` اکنون این تست و `verify-worker-retry-test.php` را اجرا می‌کند.
- اجرای موفق `49980840094` در log هر دو تست جدید و retry را PASS نشان می‌دهد. در اجرای تأییدشده HEAD `c4540d8f5187e85b58734e65a22cf2f80067efb9`، پیام پایانی `VERIFY_CALLBACK_AND_WORKER_FLOW_TESTS=PASS (10 assertions)` ثبت شد.

### وضعیت ماتریس پذیرش پس از این دور
- PASS کامل: PP-AT-001 تا 006 (۶ مورد؛ آزمون Vault/MySQL ایزوله).
- PASS محدود آفلاین: PP-AT-011 تا 016 (۶ مورد؛ Initiation، Callback و Verify service tests).
- NOT RUN: PP-AT-007 تا 010 و PP-AT-017 تا 019 (۷ مورد).
- BLOCKED: PP-AT-020 (۱ مورد؛ KMS/recovery واقعی).
- PASS محدود به معنی تکمیل HTTP/DB/Sandbox نیست.

### ایمنی و مرز اجرا
- هیچ KMS واقعی، Sandbox زنده، Production، Worker یا پرداخت زنده فعال/تغییر داده نشده است.
- main دست‌نخورده؛ PR #2 همچنان Draft و باز؛ هیچ merge یا deployment انجام نشده است.
- این گزارش باید پس از هر تغییر کد/تست با HEAD و run جدید به‌روزرسانی شود؛ نتیجه CI قدیمی به HEAD جدید تعمیم داده نمی‌شود.


## اصلاحیه دوم — نتیجه نهایی آزمون‌های MySQL ردیف ۵، 2026-12-17

- HEAD کد/Workflow: `35fa44c7d6bde68d5755e69562c0cb2bc46505b0`.
- [Push run 49981175742](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49981175742) و [PR run 49981184036](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49981184036) هر دو Success.
- Workflow اکنون علاوه بر lint، CORS، Initiation، Callback/Verify، Verify retry و Vault، دو آزمون DB را هم اجرا می‌کند:
  - `verify-finalizer-mysql.php`: ۱۵ assertion PASS درباره ثبت اتمیک Settlement/Allocation/Journal، replay، پرداخت جزئی، اضافه‌وصول، tenant isolation و rollback شکست Journal.
  - `verify-manual-route-finalizer-mysql.php`: ۱۳ assertion PASS درباره مسیر واقعی وصول دستی در subprocess، retry تکراری، ترتیب manual-first و PayPing-first، جلوگیری از over-collection و rollback حسابداری.
- PP-AT-017 و PP-AT-018 اکنون **PASS محدود (MySQL integration)** هستند، نه PASS کامل: finalizer با proof معتبر ساخته‌شده در تست DB اجرا شده، اما مسیر کامل Verify Worker تا Finalizer به‌صورت یک تست E2E واحد با PDO متصل نشده؛ آزمون ترتیب‌ها نیز interleaving ترتیبی است نه رقابت هم‌زمان چند process.
- مجموع ماتریس: ۶ PASS کامل، ۸ PASS محدود، ۵ NOT RUN و ۱ BLOCKED.
- ردیف ۵ هنوز نهایی نیست: HTTP route/auth و PDO integration برای Create/Callback/Verify و E2E واقعی PayPing Sandbox باز هستند.
- ردیف ۴ همچنان به KMS واقعی، ACL/role mapping، concurrency و leak tests وابسته است.
- هیچ Sandbox زنده، Production، Worker یا پرداخت واقعی فعال/تغییر داده نشده است.


## اصلاحیه سوم — بررسی commit و CI ردیف ۴، 2026-12-17

- HEAD فعلی PR #2 هنگام این بررسی: `c53e6829aac90ad4ff182ef5083a31d16501f997`؛ PR باز و Draft است.
- CI همین HEAD: Push run [49987347597](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49987347597) و PR run [49987354844](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49987354844)، هر دو Success.
- آزمون جدید `verify-tenant-secret-route-contract.php` یک guard ایستا روی متن route و repository است. این آزمون وجود `require_role('manager')`، استخراج cid از JWT، عدم دریافت company_id از ورودی، metadata-only بودن GET و پیام خطای ثابت را بررسی می‌کند.
- این آزمون **آزمون HTTP/ACL واقعی نیست**؛ چون `require_role()` را با JWTهای واقعی و نقش‌های مثبت/منفی اجرا نمی‌کند و رفتار endpoint را از طریق HTTP/PDO نمی‌سنجد. بنابراین PP-AT-007 تا 010 و شرط ACL ردیف ۴ همچنان باز هستند.
- کد `require_role(...)` در `api/helpers.php` فقط تطبیق دقیق مقدار role در JWT با آرگومان‌های route را انجام می‌دهد. از این مشاهده به‌تنهایی نمی‌توان ثابت کرد مقدار `manager` در تمام مسیرهای ایجاد/مدیریت کاربر همان عنوان کسب‌وکاری «مدیرکل» است؛ باید محل صدور JWT و CRUD نقش کاربران نیز بررسی شود.
- هیچ KMS واقعی، APP Host، دیتابیس Sandbox زنده، Worker یا PayPing Sandbox در این دور لمس نشده است. هیچ ادعای تکمیل ردیف ۴ یا ۵ اضافه نمی‌شود.


## اصلاحیه چهارم — تکمیل آزمون واقعی هم‌زمانی Vault، 2026-12-17

- HEAD: `2dea24f3a094be8e4d1496841e77aa9c6510e8be`.
- آزمون `tests/payping/verify-tenant-secrets-mysql.php` گسترش یافت: پس از rotationهای اولیه، دو process مستقل PHP با دو PDO/MySQL connection هم‌زمان credential جدید ثبت می‌کنند؛ انتظار نسخه‌های یکتای ۳ و ۴ و ثبت دقیق دو ردیف Vault بررسی می‌شود.
- Workflow برای PHP CLI extension `pcntl` به‌روزرسانی شد. PDOهای والد پیش از fork بسته می‌شوند تا childها session مشترک MySQL را به ارث نبرند؛ پس از join اتصال والد دوباره برقرار می‌شود.
- اجرای اول آزمون هم‌زمانی به‌علت به‌ارث‌رسیدن PDO socket در fork شکست خورد؛ این مشکل با بستن اتصال‌های والد پیش از fork رفع شد و اجرای بعدی موفق شد.
- [Push run 49988903704](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49988903704) و [PR run 49988915385](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49988915385) هر دو Success؛ لاگ دو assertion هم‌زمانی را PASS و پایان تست را `VERIFY_TENANT_PAYPING_SECRETS_MYSQL=PASS` ثبت کرد.
- PP-AT-007 اکنون PASS است. PP-AT-008 تا 010، PP-AT-019 و PP-AT-020 همچنان باز/وابسته به محیط واقعی هستند. این تغییر هیچ تغییری در Worker یا محیط واقعی ایجاد نکرد.


## اصلاحیه پنجم — آزمون واقعی helper احراز هویت ردیف ۴، 2026-12-17

- تست `tests/payping/verify-tenant-secret-auth-helper.php` اضافه شد و در workflow قرار گرفت. این تست تابع production `require_role()` را با JWTهای امضاشده و processهای مستقل اجرا می‌کند؛ manager پذیرفته و superadmin، supervisor، accountant، visitor و driver رد می‌شوند.
- [Push run 49989164835](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49989164835) و [PR run 49989171777](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49989171777)، هر دو Success. لاگ: `VERIFY_TENANT_SECRET_AUTH_HELPER=PASS (6 roles)`.
- نگاشت واقعی کد نیز بررسی شد: helperهای CRM، نقش `manager` را در دامنه شرکت، مدیرکل می‌شناسند؛ `superadmin` مدیر پلتفرم است. آزمون helper به معنی آزمون کامل endpoint HTTP نیست.
- PP-AT-008 اکنون PASS محدود در سطح auth helper است؛ آزمون endpoint HTTP، tenant scope و cross-tenant هنوز باز هستند.


## اصلاحیه ششم — API فقط‌خواندنی وضعیت پرداخت برای ردیف ۶، 2026-12-17

- مسیر `GET /api/payping/order/{order_id}/status` در `api/routes/payping.php` اضافه شد. دسترسی با نقش‌های CRM عملیاتی، company_id از JWT و مالکیت سفارش محدود شده است؛ driver باید سفارش را در delivery route خودش داشته باشد و visitor باید مالک سفارش باشد.
- پاسخ، final_amount، paid_amount، remaining_amount، reserved_amount، already_paid و ۱۰ attempt اخیر PayPing را برمی‌گرداند. redirect URL و secret material عمداً در این endpoint خوانده/برگردانده نمی‌شود.
- آزمون قراردادی route به ۱۲ assertion گسترش یافت؛ پنج assertion جدید نقش‌های مجاز، کنترل مالکیت driver/visitor، tenant scope و عدم query کردن secret/redirect URL را بررسی می‌کنند.
- [Push run 49989796784](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49989796784) و [PR run 49989804448](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49989804448) هر دو Success؛ PHP lint و تمام تست‌های workflow نیز موفق شدند.
- این تغییر بخش API خواندن وضعیت را آماده می‌کند، اما ردیف ۶ بسته نیست: UI راننده/حسابداری، انتخاب terminal/link، ساخت لینک با نقش driver، شماره مقصد مستقل و جلوگیری end-to-end از وصول دوباره در UI باقی است.


## اصلاحیه هفتم — اتصال اولیه شیت تحویل راننده به وضعیت PayPing، 2026-12-17
- در `public/driver/app.js`، هنگام بازشدن شیت تحویل، endpoint `GET /api/payping/order/{order_id}/status` فراخوانی می‌شود. مانده قابل پرداخت نمایش داده می‌شود.
- اگر سفارش قبلاً تسویه شده، رزرو فعال PayPing داشته باشد یا endpoint در دسترس نباشد، کنترل وصول دستی در UI قفل می‌شود؛ تحویل کالا همچنان قابل ثبت است.
- پیش از ارسال فرم تحویل، وضعیت دوباره بررسی می‌شود و در حالت نامطمئن یا تسویه/رزرو فعال، مقدار وصول دستی صفر می‌شود. این یک محافظ UI است، نه جایگزین کنترل اتمیک server-side؛ race condition و ثبت وصولی هم‌زمان هنوز باید در API/DB بسته شود.
- `public/driver/index.html` یک ناحیه وضعیت پرداخت به شیت اضافه کرد.
- Workflow اکنون `node --check public/driver/app.js` را هم اجرا می‌کند تا syntax پنل راننده قبل از تست‌های PHP اعتبارسنجی شود.
- این تغییر روی branch و PR Draft قرار گرفت؛ نتیجه CI اختصاصی این HEAD باید پس از اتمام run بررسی شود. هیچ Sandbox/Production/Worker فعال نشده است.


## اصلاحیه هشتم — تنظیم مستقل opt-in برای لینک PayPing در پیامک سفارش، 2026-12-17

- در تنظیمات شرکت، کلید مستقل `visitor_order_payping_link_sms_enabled` اضافه شد؛ فقط مدیرکل از مسیر تنظیمات پیامک سفارش به آن دسترسی دارد.
- مقدار پیش‌فرض این گزینه خاموش است. API تنظیمات در GET مقدار را برمی‌گرداند و در PUT فقط در صورت ارسال کلید جدید آن را ذخیره می‌کند؛ بنابراین کلاینت‌های قدیمی که فقط دو کلید قبلی را ارسال می‌کنند همچنان سازگار می‌مانند.
- UI تنظیمات گزینه «ارسال لینک پرداخت پی‌پینگ پس از تأیید سفارش» را نشان می‌دهد و مقدار آن را بارگذاری/ذخیره می‌کند. متن UI صریحاً می‌گوید تا تکمیل اتصال ارسال، لینکی ارسال نخواهد شد.
- تست قراردادی `tests/payping/verify-order-payping-sms-setting-contract.php` با ۸ assertion به workflow افزوده شد؛ اجرای CI مربوط به HEAD جدید هنوز باید بررسی شود.
- این تغییر فقط تنظیم tenant و UI آن را آماده می‌کند؛ هنوز ارسال لینک در رویداد تأیید سفارش متصل نشده است. ارسال پیامک عادی هنگام ثبت سفارش دست‌نخورده باقی مانده و هیچ PayPing Create، پیامک اضافی، Worker یا Sandbox زنده اجرا نشده است.
- نقطه اتصال بعدی، پس از UPDATE موفق وضعیت سفارش به `confirmed` و فقط برای سفارش نقدی/نقدی‌کارتخوان، با claim یکتای مستقل و رفتار fail-safe است. قبل از آن باید روش‌های پرداخت نقدی واقعی در schema و قرارداد Create بررسی و تست شوند.


## اصلاحیه نهم — آزمون رگرسیون ممنوعیت Create برای سفارش draft، 2026-12-17

- مسیر واقعی تأیید سفارش در `api/routes/orders.php` با action برابر `confirm` وضعیت سفارش را به `confirmed` تغییر می‌دهد؛ ثبت اولیه سفارش همچنان `draft` است.
- سرویس `PayPingPaymentInitiator` فقط `confirmed` و `delivered` را برای ایجاد تلاش پرداخت می‌پذیرد و `draft` را با `order_not_invoice_eligible` رد می‌کند.
- تست آفلاین `tests/payping/verify-payment-initiation-test.php` توسعه یافت تا سفارش draft را صریحاً آزمایش کند و assert کند نه attempt رزرو شود و نه تماس Create به provider انجام شود.
- این regression test روی commit `f090de65f9f52092ff6c366d22470ab6606571ec` ثبت شد؛ اجرای CI این HEAD باید پیش از اعلام PASS بررسی شود.
- ارسال پیامک لینک پس از تأیید هنوز پیاده نشده است. برای جلوگیری از ارسال تکراری، باید قبل از اتصال Homa یک claim یکتای مستقل برای هر order و سیاست وضعیت‌های sent/failed/unknown/manual_review تعریف و تست شود. نباید از replay idempotency در PayPing به‌تنهایی نتیجه گرفت که ارسال SMS نیز idempotent است.


## اصلاحیه دهم — اتصال پیامک لینک به تأیید سفارش نقدی، 2026-12-17

- helper مستقل `api/payping/order_confirmation_sms.php` اضافه شد و پس از تغییر وضعیت سفارش به `confirmed` و پس از ایجاد/بررسی حواله انبار فراخوانی می‌شود. پیامک عادی ثبت سفارش تغییر نکرده است.
- فقط وقتی تنظیم tenant برابر ۱ باشد و نوع پرداخت سفارش `cash` باشد، جریان اجرا می‌شود؛ چک، اعتباری و امانی کنار گذاشته می‌شوند.
- migration جدید `database/005-order-payping-sms.sql` جدول `order_payping_sms` را با unique key روی `(company_id, order_id)` می‌سازد. claim قبل از PayPing Create و Homa درج می‌شود؛ درخواست confirm تکراری به دلیل unique claim side effect را تکرار نمی‌کند.
- PayPing idempotency key پایدار `order-confirm-{orderId}` است. در صورت Create مبهم/manual_review، پیامک ارسال نمی‌شود. نتیجه مبهم Homa نیز به unknown می‌رود و replay خودکار ندارد.
- مبلغ پیامک از رکورد واقعی تلاش PayPing خوانده می‌شود تا در صورت مانده بدهی، مبلغ لینک با مبلغ فاکتور اشتباه نشود.
- تست قراردادی `tests/payping/verify-order-payping-sms-flow-contract.php` به CI افزوده شد. این تست ساختار و ترتیب حفاظتی را بررسی می‌کند؛ آزمون HTTP/DB end-to-end و اجرای provider واقعی نیست.
- **مهم:** migration 005 باید جداگانه در هر محیط نصب شود. تا پیش از نصب و تست Sandbox، گزینه tenant خاموش بماند. ارسال در همان درخواست confirm بعد از side effectهای اصلی انجام می‌شود و خطا را rollback نمی‌کند، ولی می‌تواند پاسخ را تا timeout سرویس خارجی به تأخیر بیندازد.


## اصلاحیه یازدهم — ممیزی جریان پیامک پس از تأیید و راستی‌آزمایی CI، 2026-12-17

- بازبینی مجدد helper و محل فراخوانی در route تأیید سفارش انجام شد. helper پس از UPDATE وضعیت سفارش به confirmed و پس از ایجاد/بررسی حواله انبار اجرا می‌شود؛ پیش از پاسخ HTTP، PayPing Create و سپس Homa SMS را به‌صورت synchronous فراخوانی می‌کند.
- بنابراین عبارت «non-blocking» برای این پیاده‌سازی دقیق نیست: شکست provider یا SMS نباید سفارش را rollback کند، اما درخواست confirm تا پایان تماس شبکه/timeout منتظر می‌ماند. این محدودیت باید تا زمان انتقال به outbox/worker حفظ و در مستندات صریح گفته شود.
- Claim یکتا قبل از side effect خارجی ایجاد می‌شود؛ در نتیجه crash یا timeout می‌تواند رکورد processing/unknown باقی بگذارد. این رفتار عمداً مانع ارسال خودکار مجدد است، اما نیازمند ابزار عملیاتی برای بررسی دستی و تعیین تکلیف claimهای معلق است؛ فعلاً چنین ابزار مدیریتی end-to-end اثبات نشده است.
- تست flow فعلی عمدتاً static contract است و تست Migration فقط یکتایی کلید (company_id, order_id) را در MySQL بررسی می‌کند. هیچ‌یک به‌تنهایی صحت کامل HTTP/DB/Homa/PayPing E2E را ثابت نمی‌کنند.
- CI روی HEAD 9f99d00e2c43247609cf2f70874225fff0d2e2d3 دوباره از GitHub Actions خوانده شد: Push run 49994065662 و PR run 49994074251 هر دو completed/success هستند.
- PR شمارهٔ ۲ همچنان Draft و باز است؛ این بررسی هیچ Migration، Sandbox، Worker یا Production را اجرا نکرده است.
- اقدام بعدی توسعه‌ای: تبدیل helper synchronous به outbox با claim/lease، worker قابل خاموش‌ماندن، retry فقط برای خطاهای قطعیِ پیش از ارسال، و مسیر manual review برای نتایج مبهم. تا قبل از پیاده‌سازی و آزمون این موارد، گزینهٔ tenant باید خاموش بماند.


## اصلاحیه دوازدهم — جداسازی صف پیامک از درخواست تأیید، 2026-12-17

- تابع post-confirmation از ارسال synchronous به enqueue صرف تغییر کرد و نام آن به `payping_enqueue_order_confirmation_link_sms` تغییر یافت. اکنون فقط تنظیم opt-in، مالکیت tenant، وضعیت confirmed و نوع پرداخت cash را بررسی می‌کند و یک ردیف یکتا با وضعیت `queued` درج می‌کند؛ هیچ تماس PayPing یا Homa در درخواست تأیید انجام نمی‌شود.
- Migration جدید `database/006-order-payping-sms-outbox.sql` پس از Migration 005، وضعیت `queued` و فیلدهای actor، زمان آماده‌سازی، شمارنده تلاش، lease token/expiry و processed_at را اضافه می‌کند.
- تست MySQL اکنون هر دو Migration را به ترتیب اعمال و یکتایی tenant/order و وجود ستون‌های outbox را بررسی می‌کند. تست قرارداد نیز نبود تماس شبکه در enqueue را assert می‌کند.
- محدودیت فعلی: Worker مصرف‌کنندهٔ صف هنوز پیاده‌سازی نشده است. بنابراین تا زمان افزودن و آزمون Worker، لینک پرداختی ارسال نخواهد شد؛ گزینهٔ tenant باید خاموش بماند. این تغییر عمداً fail-closed است و تأیید سفارش را از timeout سرویس‌های خارجی جدا می‌کند.


## اصلاحیه سیزدهم — Worker صف پیامک با حالت خاموش پیش‌فرض، 2026-12-17

- کلاس `OrderPayPingSmsOutboxWorker` اضافه شد. هر اجرا حداکثر یک رکورد `queued` را با تراکنش و `FOR UPDATE SKIP LOCKED` می‌گیرد و برای آن Lease یکتا ثبت می‌کند.
- Worker فقط سفارش tenant-scoped با وضعیت confirmed و پرداخت cash را می‌پذیرد. قبل از PayPing، فعال‌بودن Homa و اعتبار شماره را بررسی می‌کند. پس از ساخت لینک، شناسه تراکنش را قبل از فراخوانی Homa در صف ثبت می‌کند.
- نتیجه‌های مبهم Create/SMS خودکار تکرار نمی‌شوند. Lease منقضی‌شده در وضعیت processing یا payment_pending به manual_review می‌رود؛ این مسیر عمداً از ارسال تکراری جلوگیری می‌کند.
- Runner یک‌مرحله‌ای CLI در `cron/payping-order-sms-worker.php` اضافه شد؛ در صورت نبود `PAYPING_ORDER_SMS_WORKER_ENABLED=1` بدون پردازش خارج می‌شود. هیچ cron job نصب یا فعال نشده است.
- Worker به bootstrap و lint CI اضافه و تست قرارداد برای claim، lease-expiry و feature gate گسترش یافت. تا مشاهدهٔ نتیجهٔ CI، این تست‌ها PASS اعلام نمی‌شوند.
- محدودیت عملیاتی: این مرحله هنوز E2E Sandbox، تست هم‌زمانی واقعی دو Worker، UI بررسی دستی و بازیابی پرداخت‌های معلق را اثبات نکرده است. Worker در تمام محیط‌ها خاموش بماند.


## اصلاحیه چهاردهم — آزمون هم‌زمانی Claim صف، 2026-12-17

- تست مستقل MySQL برای دو اتصال هم‌زمان اضافه شد: اتصال اول ردیف اول را قفل می‌کند و اتصال دوم با `FOR UPDATE SKIP LOCKED` باید ردیف دوم را claim کند؛ سپس انقضای lease در هر دو وضعیت processing و payment_pending باید به manual_review منتقل شود.
- این تست در CI قرار گرفت. این آزمون رفتار قفل/SQL و سیاست انقضای Lease را در MySQL 8 اعتبارسنجی می‌کند، اما جایگزین تست end-to-end خود Worker با PayPing Sandbox و Homa نیست.
- زمان آماده‌سازی صف اکنون با `UTC_TIMESTAMP()` نوشته می‌شود تا با زمان claim و lease یکسان باشد.

- Migration 006 additionally moves pre-outbox `processing` rows with no lease metadata to `manual_review`; the MySQL migration test now seeds and verifies this legacy-claim path so old ambiguous records cannot be mistaken for new queue work.


## اصلاحیه پانزدهم — تکمیل صف پیامک و CI نهایی، 2026-12-17

- HEAD تأییدشده: `c3b598b259c192dace1ad8e3f263356c77dba480`.
- CI run [49996439927](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49996439927) با نتیجه SUCCESS پایان یافت؛ هر ۱۹ مرحله اصلی workflow موفق شدند.
- صف پیامک پس از تأیید سفارش فقط DB enqueue انجام می‌دهد؛ ارسال PayPing/Homa در درخواست confirm اجرا نمی‌شود.
- Worker یک رکورد را در هر اجرا با `FOR UPDATE SKIP LOCKED` claim می‌کند؛ تست MySQL دو اتصال مستقل، claim هم‌زمان دو ردیف متفاوت را تأیید کرد.
- Migration 006 رکوردهای قدیمی processing فاقد Lease را به `manual_review` منتقل می‌کند؛ تست MySQL این مسیر را نیز بررسی می‌کند.
- تنظیم opt-in پیامک برای Tenant پیش‌فرض OFF است. Runner همچنان فقط با `PAYPING_ORDER_SMS_WORKER_ENABLED=1` فعال می‌شود؛ هیچ Cron نصب یا فعال نشده است.
- **مرز Homa:** فایل `api/homa_sms.php`، تنظیمات `homa_enabled`، `homa_token`، `homa_sender_id` و `homa_server_type` را از جدول سراسری `system_settings` می‌خواند. بنابراین در وضعیت فعلی، opt-in هر Tenant مستقل است اما اعتبارنامه و تنظیمات سرویس Homa سراسری‌اند. این یک تصمیم معماری باز برای محیط چندشرکتی است؛ تا تعیین مالکیت/اشتراک این سرویس، opt-in و Worker باید خاموش بمانند.
- این CI فقط تست خودکار در GitHub است؛ هیچ PayPing Sandbox، Homa واقعی، KMS/HSM واقعی، APP Host، دیتابیس زنده یا Production تغییر نکرده است.
- ماتریس PP-AT-001..020 به‌روزرسانی شد: PP-AT-007 با تست دو process/دو PDO در PASS کامل قرار دارد؛ PP-AT-008 همچنان PASS محدود (auth helper) است؛ PP-AT-009/010/019 اجرا نشده‌اند و PP-AT-020 وابسته به KMS/recovery واقعی و BLOCKED است.


## اصلاحیه شانزدهم — راستی‌آزمایی HEAD مستندات و CI، 2026-12-17

- HEAD فعلی PR #2: `780b486baf1f86dcdac5cdacd4846849c574e709`؛ این HEAD شامل به‌روزرسانی‌های مستندات و ماتریس پذیرش است و مبنای وضعیت فعلی PR محسوب می‌شود.
- اجرای Push برای همین HEAD: [49998168161](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49998168161) — completed/success.
- اجرای Pull Request برای همین HEAD: [49998172992](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49998172992) — completed/success.
- این دو اجرا موفقیت workflow را روی HEAD مستندات تأیید می‌کنند؛ شواهد تست‌های MySQL و outbox روی HEAD کد `c3b598b259c192dace1ad8e3f263356c77dba480` همچنان در run `49996439927` ثبت شده‌اند. هیچ‌یک معادل Sandbox E2E یا Production acceptance نیستند.
- بازبینی سطح سرویس Initiator نشان می‌دهد این سرویس وضعیت‌های `confirmed` و `delivered` را می‌پذیرد و در خود Initiator شرط صریح `payment_type=cash` ندارد؛ Worker پیامک پیش از فراخوانی، cash بودن را بررسی می‌کند. باید تمام call siteهای Initiator و قرارداد هر جریان مشخص شود تا روشن شود این تفاوت عمدی و امن است یا لازم است محدودیت cash در لایه مناسب enforce شود. فعلاً بدون تغییر رفتار سرویس، این مورد به‌عنوان بررسی باز ثبت می‌شود.
- PR #2 همچنان OPEN / DRAFT / NOT MERGED است. هیچ Merge، deploy، Migration زنده، Worker/Cron activation یا تماس واقعی PayPing/Homa انجام نشده است.


## اصلاحیه هفدهم — بازبینی call siteهای Initiator و شکاف گردش راننده، 2026-12-17

- تمام call siteهای قابل مشاهده در شاخه فعلی بررسی شدند: `api/routes/payping.php` و `OrderPayPingSmsOutboxWorker`.
- مسیر API ساخت لینک در حال حاضر نقش‌های `manager`، `supervisor` و `visitor` را می‌پذیرد؛ نقش `driver` در ACL این مسیر وجود ندارد. Visitor به سفارش خودش و همه درخواست‌ها به company_id توکن محدود شده‌اند.
- Worker قبل از فراخوانی Initiator، سفارش را با شرط `status=confirmed` و `payment_type=cash` می‌خواند. Initiator عمومی‌تر است و `confirmed` یا `delivered` را می‌پذیرد؛ این عمومیت به‌تنهایی defect نیست، چون Scope Lock برای یادآوری‌های اعتباری/امانی نیز لینک پرداخت می‌خواهد. محدودیت هر جریان باید در caller مناسب enforce شود.
- شکاف مشخص Row 6: طبق Scope Lock، راننده باید برای سفارش نقدی پرداخت‌نشده امکان انتخاب کارت‌خوان یا لینک را داشته باشد؛ اما مسیر فعلی Create نقش driver را مجاز نمی‌کند و در پنل راننده نیز هنوز جریان ساخت/نمایش لینک و مقصد شماره مستقل اثبات نشده است. این مورد به‌عنوان کار باقی‌مانده Row 6 ثبت می‌شود؛ پیش از تغییر ACL باید قرارداد انتساب delivery route، actor و مقصد شماره در API بررسی و با تست tenant/assignment محافظت شود.
- API Create در حال حاضر payment_type را در query اولیه نمی‌خواند؛ بنابراین eligibility باید بر اساس نوع جریان (نقدی راننده، یادآوری اعتباری/امانی، یا درخواست دیگر) به‌صورت صریح در controller/service boundary تعریف و آزموده شود، نه با افزودن یک شرط cash سراسری به Initiator که می‌تواند یادآوری‌های مجاز را بشکند.
- هیچ کد اجرایی یا ACL در این اصلاحیه تغییر نکرده است؛ این تغییر صرفاً مستندات و PR description را دقیق‌تر می‌کند.


## اصلاحیه هجدهم — ممیزی تطبیق وصولی راننده با مانده PayPing، 2026-12-17

- بازبینی endpoint واقعی `POST /api/driver/stop/{item_id}/deliver` نشان داد که `collected_amount` و `payment_method` را در `delivery_items` ذخیره می‌کند؛ در همین مسیر درج `settlements` یا فراخوانی writer حسابداری مشاهده نشد.
- endpoint وضعیت پرداخت `GET /api/payping/order/{order_id}/status`، مجموع پرداخت‌شده را از جدول `settlements` محاسبه می‌کند. همچنین `PdoPaymentInitiationRepository::sumSettlementsForOrder()` فقط `settlements` را جمع می‌زند و از `delivery_items.collected_amount` استفاده نمی‌کند.
- نتیجه: تا زمانی که قرارداد موجود دیگری برای تبدیل وصولی راننده به settlement وجود نداشته باشد، ثبت کارت/نقدی در شیت راننده به‌تنهایی در مانده PayPing منعکس نمی‌شود. این می‌تواند باعث نمایش مانده اشتباه یا ایجاد لینک برای مبلغی شود که راننده قبلاً دریافت کرده است. این یک مانع جدی پذیرش Row 6 است.
- پیش از اصلاح باید سیاست قطعی ثبت وصولی راننده روشن شود: آیا endpoint تحویل باید همان لحظه settlement و journal بسازد، یا وصولی راننده ابتدا در صندوق/تسویه راننده نگهداری و سپس توسط حسابداری به settlement تبدیل می‌شود؟ تغییر خودکار مسیر مالی بدون تعیین این قرارداد ممنوع است.
- اصلاح بعدی باید با قفل‌گذاری هم‌ردیف Initiator و settlement route، کنترل مانده و reservation، idempotency ثبت وصولی، attribution راننده و تست MySQL رقابت هم‌زمان همراه باشد. صرف افزودن `delivery_items` به SUMهای PayPing راه‌حل امنی نیست، چون خطر دوباره‌شماری پس از ثبت settlement را دارد.


## اصلاحیه نوزدهم — نتیجه اجرای واقعی route test و اصلاح fixture، 2026-12-17

- اجرای CI روی HEAD `87dc9fe094dd146207cb4f861d6708491de3e7ef` با Run `49998810650` شکست خورد؛ شکست فقط در تست جدید Tenant Secret Route بود و ۱۲ مرحله قبل از آن موفق شدند.
- سه assertion اول route واقعی GET موفق شدند: دریافت metadata، بی‌اثر بودن company_id دست‌کاری‌شده و عدم افشای secret/vault data. تست منع نقش supervisor نیز موفق شد.
- DELETE به‌علت ناقص‌بودن fixture دیتابیس تست (نبود ستون‌های audit یعنی created_by/updated_by/created_at) پاسخ موفق نگرفت؛ کد repository برای disable از updated_by استفاده می‌کند. fixture اصلاح شد تا audit columns را مطابق schema داشته باشد. این یک نقص تست بود، نه شواهدی از نقص در endpoint.
- اصلاح fixture در Commit بعدی ثبت شد؛ نتیجه نهایی فقط پس از CI جدید اعلام می‌شود.


## اصلاحیه بیستم — route-level Tenant ACL در MySQL CI، 2026-12-17

- تست اجرایی `tests/payping/verify-tenant-secret-route-mysql.php` روی HEAD `1c7593d1bc3c5f577805a93bf6305af63085ea26` با Push CI run `49999240553` موفق شد؛ هر ۲۰ مرحله اصلی workflow موفق شدند.
- شش assertion route-level موفق: GET metadata، نادیده‌گرفتن company_id جعلی، عدم افشای secret/vault material در GET، رد supervisor و DELETE محدود به Tenant احراز‌شده.
- ماتریس PP-AT به‌روز شد: PP-AT-008 و PP-AT-009 اکنون PASS محدود route-level دارند؛ PP-AT-010 نیز فقط برای پاسخ GET به PASS محدود ارتقا یافت. تست HTTP واقعی از طریق وب‌سرور، log/error/trace جامع و E2E با JWT middleware همچنان انجام نشده‌اند.
- PR-triggered CI run `49999248501` در زمان ثبت هنوز در حال اجرا بود؛ نتیجه آن جداگانه بررسی می‌شود.


## اصلاحیه بیست‌ویکم — اصلاح شمارش ماتریس پذیرش، 2026-12-17

- بازبینی مستقیم ۲۰ ردیف PP-AT-001 تا PP-AT-020 نشان داد شمارش قبلیِ «۷ PASS کامل + ۱۲ PASS محدود + ۱ NOT RUN + ۱ BLOCKED» اشتباه و جمع آن ۲۱ بود.
- جدول اصلی و جمع‌بندی ماتریس اصلاح شد: ۷ PASS کامل، ۱۱ PASS محدود، ۱ NOT RUN (PP-AT-019)، ۱ BLOCKED (PP-AT-020)؛ جمع دقیق ۲۰.
- PP-AT-009 و PP-AT-010 در جدول اصلی نیز مطابق شواهد run 49999240553 به PASS محدود ارتقا یافتند. محدودیت‌های scope هر تست در خود ردیف توضیح داده شده است.
- روی HEAD پیش از این اصلاح سند، Push run 49999415959 و PR run 49999419112 در حال اجرا بودند؛ commit اصلاح ماتریس اجرای جدید CI را آغاز می‌کند.


## Amendment #22 — tenant-secret route test cleanup and CI result (2026-12-17)
- The isolated MySQL tenant-secret route test now registers shutdown cleanup for its temporary schema; this covers early assertion failures as well as normal completion.
- The test performs six route assertions, and the terminal marker/docs/PR wording now consistently report six.
- Commit: `f971fc73a9dd4a175afda29c2a5e997ca32e2c2b`.
- Push workflow run `49999743189` completed successfully. PR workflow run `49999751144` was still in progress at the time of this note.
- Scope limitation remains: the route test stubs `require_role()` and supplies already-verified claims. Signed-token ACL helper tests run separately. No end-to-end HTTP request through `api/index.php` with production JWT middleware has yet been demonstrated; this remains a Row 4 follow-up and must not be described as completed.


## اصلاحیه بیست‌وسوم — افزودن تست HTTP واقعی برای JWT و Tenant ACL، 2026-12-17

- تست جدید `tests/payping/verify-tenant-secret-http-mysql.php` اضافه شد و به Workflow ردیف ۴ متصل شد.
- این تست به‌جای stub کردن `require_role()`، وب‌سرور داخلی PHP را با router واقعی `api/index.php` اجرا می‌کند؛ JWT با همان الگوریتم/encoding تابع تولید توکن برنامه امضا می‌شود و مسیر واقعی `auth_user()`، `verify_token()`، `company_access_state()` و `require_role()` طی می‌شود.
- Fixture از دیتابیس MySQL موقت و فایل `.env` موقت با کلید غیرعملیاتی استفاده می‌کند. در `finally` وب‌سرور متوقف، فایل محیطی حذف و دیتابیس تست حذف می‌شود؛ وجود `.env` از قبل باعث توقف امن تست می‌شود.
- هفت assertion هدف‌گذاری شده‌اند: درخواست بدون توکن 401، امضای نامعتبر 401، مدیر معتبر 200، نادیده‌گرفتن company_id جعلی، پاسخ metadata-only، رد supervisor با 403 و DELETE محدود به Tenant توکن.
- Commit تست و Workflow: `2a4616f2fc4f1286408bfddd0b1ec9c672bc3756`. اجرای Push CI مربوط به این HEAD هنوز در حال انتظار/بررسی است؛ تا دریافت نتیجه، هیچ PASS جدیدی ثبت نمی‌شود.
- این تست، شواهد HTTP/JWT middleware در محیط CI است؛ جایگزین تست روی میزبان Sandbox/Production یا بررسی جامع log/error/trace نیست.


## اصلاحیه بیست‌وچهارم — اصلاح URL تست HTTP بر اساس dispatch واقعی API، 2026-12-17

- نخستین اجرای تست HTTP در Run `50000361184` شکست خورد؛ لاگ نشان داد درخواست بدون توکن به‌جای 401 پاسخ مورد انتظار را نگرفت.
- علت مشخص شد: تست مسیر `/api/payping/secrets/settings` را هدف گرفته بود، درحالی‌که dispatcher واقعی `api/index.php` با دو segment پس از حذف prefix، مسیر `/api/payping/secrets` را به route می‌سپارد.
- URL تست به مسیر واقعی `/api/payping/secrets` اصلاح شد. هیچ تغییر production code یا ACL لازم نبود.
- اصلاح در Commit `0943b573fc9b58bb911cd4812d752ffb5f8b0aac` ثبت شد؛ Push CI و PR CI برای این HEAD هنوز در حال اجرا هستند. نتیجه PASS تا پایان هر دو اجرا ثبت نخواهد شد.


## اصلاحیه بیست‌وپنجم — موفقیت تست HTTP/JWT و اجرای کامل CI، 2026-12-17

- پس از اصلاح مسیر به `/api/payping/secrets`، Push CI run `50000470741` روی Commit `0943b573fc9b58bb911cd4812d752ffb5f8b0aac` با نتیجه SUCCESS پایان یافت.
- PR CI run `50000478607` نیز برای همان Commit با نتیجه SUCCESS پایان یافت.
- مرحله جدید HTTP/JWT middleware integration موفق شد؛ همچنین تمام مراحل دیگر workflow شامل PHP lint، تست‌های پرداخت، Finalizer/MySQL، route isolation، SMS outbox/concurrency، JWT helper و Tenant Vault همگی موفق شدند.
- تست HTTP در CI هفت assertion را اجرا می‌کند: no-token 401، invalid-signature 401، manager 200، tenant selector tampering، metadata-only response، supervisor 403 و DELETE tenant-scoped.
- آخرین Commit مستندات در زمان این اصلاحیه `321bfde404900f6b6ca1e58397de4b594c4efb82` است؛ اجرای CI متناظر با HEAD مستندات جداگانه بررسی می‌شود. نتیجه موفق روی Commit کد `0943b573` ثبت شده و نباید با Sandbox/Production E2E اشتباه گرفته شود.


## اصلاحیه بیست‌وششم — گسترش تست HTTP برای مسیر خطای محرمانه، 2026-12-17

- تست HTTP/JWT به ۱۰ assertion گسترش یافت. علاوه بر ACL و tenant isolation، اکنون PUT با KMS provision‌نشده را نیز از طریق HTTP واقعی آزمایش می‌کند.
- تست انتظار دارد عملیات جایگزینی credential با پاسخ عمومی 503 fail-closed متوقف شود و token ارسالی نه در پاسخ HTTP و نه در stderr/error log وب‌سرور ظاهر شود.
- برای این بررسی، stderr وب‌سرور در فایل موقت سیستم ثبت و پس از تست حذف می‌شود؛ فایل `.env` و دیتابیس موقت نیز مانند قبل در cleanup حذف می‌شوند.
- Commit تست: `dfaf0cd73efc55cb17e338cbcf13e23a5c94fe8a`. CI این گسترش هنوز اجرا/تأیید نشده است؛ نتیجه ۱۰ assertion تا پایان CI اعلام نمی‌شود.


## اصلاحیه بیست‌وهفتم — موفقیت CI برای تست ۱۰ assertion امنیت HTTP، 2026-12-17

- Push CI run `50000719876` و PR CI run `50000725622` روی Commit تست `dfaf0cd73efc55cb17e338cbcf13e23a5c94fe8a` هر دو SUCCESS شدند.
- Push CI run `50000742759` و PR CI run `50000748005` روی HEAD شامل مستندات `aaa89f6aa3b56f6b29181318f4f2038b42c30613` نیز هر دو SUCCESS شدند.
- در هر چهار اجرا، تمام job steps موفق بودند؛ تست HTTP/JWT ده assertion را شامل می‌شود: no-token 401، bad-signature 401، manager 200، tenant scope، metadata-only، supervisor 403، KMS-unavailable PUT 503، عدم انعکاس credential در پاسخ، عدم درج credential در error log و DELETE tenant-scoped.
- شواهد فقط CI با MySQL موقت و KMS عمداً provision‌نشده است. KMS/HSM واقعی، بازیابی کلید، PayPing Sandbox و میزبان Production هنوز آزموده نشده‌اند.


## اصلاحیه #28 — تأیید CI آخرین HEAD و همگام‌سازی ماتریس HTTP/JWT
- HEAD پیش از این اصلاحیه: `44cf432e33ed2a54ca8b132022a2d9d906416358`.
- Push run [50001129416](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/50001129416) و PR run [50001135338](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/50001135338) هر دو با نتیجه SUCCESS تمام شدند.
- تست `verify-tenant-secret-http-mysql.php` با ۱۰ assertion از HTTP واقعی `api/index.php)، JWT امضاشده و MySQL ایزوله موفق شد.
- ماتریس PP-AT-008/009/010 اصلاح شد: هر سه PASS محدود هستند؛ آزمون HTTP/JWT و tenant scope و عدم بازتاب token در پاسخ PUT و server error log ثبت شد.
- محدودیت‌ها پابرجاست: این تست جایگزین ممیزی کامل log/trace، نقش‌های متعدد از مسیر HTTP، KMS/HSM واقعی، بازیابی، PayPing Sandbox یا Production نیست.


## اصلاحیه #29 — ایمن‌سازی نام دیتابیس تست HTTP
- تست HTTP/JWT پیش از این از نام ثابت `payping_row4_http_ci` و دستور `DROP DATABASE IF EXISTS` استفاده می‌کرد؛ در اجرای دستی، برخورد نام می‌توانست دیتابیس هم‌نام موجود را حذف کند.
- نام schema اکنون برای هر اجرا با suffix تصادفی ساخته می‌شود؛ cleanup فقط همان schema موقت همان اجرا را حذف می‌کند.
- این تغییر صرفاً ایمن‌سازی fixture تست است؛ CI مربوط به این commit هنوز باید اجرا و تأیید شود.
- Commit: `d353607e42f2c76dd8e0251879bc70d8cd425fff`.


## اصلاحیه #30 — تطبیق گزارش با PDF تحویلی، وضعیت Vault سرور و CI نهایی — 2026-12-18

این اصلاحیه وضعیت ثبت‌شده در اصلاحیه‌های قبلی را با شواهد جدید همین نوبت تطبیق می‌دهد و بر وضعیت‌های قدیمی‌تر درباره CI مقدم است.

### وضعیت GitHub و CI
- مخزن: `karasaniarman-hub/karasani-payping-crm`.
- شاخه کاری: `assistant/row-4-secure-secrets`؛ شاخه مبنا: `assistant/row-3-accounting-integrity`.
- PR #2 همچنان OPEN / DRAFT / NOT MERGED است؛ هیچ Merge یا Deploy انجام نشده است.
- HEAD فعلی PR: `8a5785cad53edc46e3d9bbfb07ea5a3a88f724fe`.
- Push CI run [50038130651](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/50038130651) روی HEAD فعلی با نتیجه SUCCESS پایان یافته است. Job `php-and-mysql` و تمام 21 مرحله اصلی آن موفق شدند.
- مراحل تأییدشده شامل بررسی نحو PHP و JavaScript، قرارداد CORS، تست آفلاین شروع پرداخت، جریان Callback/Verify، تلاش مجدد Verify، ثبت اتمیک Finalizer در MySQL، تداخل مسیر تسویه دستی با Finalizer، اجرای route محرمانه Tenant روی MySQL ایزوله، تست HTTP/JWT middleware، قرارداد امنیت route، سازگاری تنظیمات SMS، صف پیامک و همزمانی آن، کنترل نقش JWT و تست Vault مربوط به Tenant است.
- این CI فقط GitHub Actions با محیط و دیتابیس موقت را تأیید می‌کند؛ اجرای واقعی PayPing Sandbox، ارسال واقعی Homa، KMS واقعی، نصب روی CRM Sandbox یا آمادگی Production را اثبات نمی‌کند.

### تطبیق وضعیت سرور Vault با سوابق این گزارش
- Vault روی میزبان `karasani-app-01` با تصویر `hashicorp/vault:2.2.2` و ذخیره‌سازی Raft تک‌گره‌ای راه‌اندازی شده است. این تک‌گره، تحمل خرابی میزبان یا دسترس‌پذیری بالای واقعی ایجاد نمی‌کند.
- Vault با Shamir و 5 سهم/حدنصاب 3 مقداردهی اولیه شده؛ در آخرین خروجی ثبت‌شده `Initialized=true` و `Sealed=false` و حالت active گزارش شده است. سهم‌های بازیابی و توکن‌ها نباید در GitHub یا گفتگو ثبت شوند.
- TLS داخلی، مسیرهای جداگانه داده و گزارش، ثبت Audit روی دیسک میزبان و چرخش فایل بررسی شده‌اند. پس از چرخش نیز ثبت مجدد دو رویداد در فایل جدید با مالکیت UID:GID برابر 100:1000 و مجوز 600 تأیید شده است.
- **Transit هنوز در شواهد این گزارش فعال/تأیید نشده است.** کلیدهای اختصاصی Tenant، policy محدود، هویت سرویس PHP، adapter واقعی `wrap/unwrap` و اتصال PHP به Vault هنوز انجام/تأیید نشده‌اند. نصب Vault و Audit به‌تنهایی به معنی KMS عملیاتی پروژه نیست.
- Vault فعلی روی همان میزبان CRM قرار دارد؛ جداسازی شبکه‌ای و داده‌ای انجام شده، اما این موضوع جای ماشین/سخت‌افزار مستقل KMS را نمی‌گیرد. پشتیبان مستقل و بازیابی عملی نیز هنوز اثبات نشده است.

### وضعیت نهایی 9 ردیف نقشه راه
1. **Repository و پایه تست:** کد و CI در GitHub برقرار است؛ تطبیق نسخه مستقر روی سرور با HEAD شاخه کاری و تأیید محیط Sandbox همچنان باز است.
2. **MySQL و Rollback:** تست‌های MySQL ایزوله CI موفق‌اند؛ اجرای کنترل‌شده migration و سناریوهای کامل روی Clone منطبق با DDL واقعی CRM و شواهد backup/rollback هنوز لازم است.
3. **حسابداری:** Finalizer و تست اتمیک MySQL ایزوله وجود دارد؛ تطبیق نهایی حساب‌ها، سندها، تسویه‌ها و وصولی راننده با قرارداد مالی واقعی CRM هنوز باز است.
4. **اطلاعات محرمانه شرکت‌ها:** رمزنگاری، API، تست‌های HTTP/JWT و جداسازی در CI ایزوله موفق‌اند؛ KMS واقعی، بازیابی، policy و هویت سرویس، ممیزی کامل log/trace و تطبیق نهایی نقش مجاز هنوز باز است.
5. **ایجاد و تأیید پرداخت:** کد Create/Callback/Verify و تست‌های آفلاین موجود است؛ اتصال HTTP/PDO در محیط نصب‌شده و آزمون واقعی Create/Callback/Verify در PayPing Sandbox هنوز انجام نشده است.
6. **راننده و حسابداری:** اتصال نهایی هنوز باز است. وصولی راننده در `delivery_items` و محاسبه مانده PayPing در `settlements` است؛ روش قطعی تبدیل وصولی راننده به تسویه حسابداری باید پیش از تغییر مالی تعیین و با رقابت همزمان آزمایش شود. ساخت لینک با مجوز راننده و شماره مقصد مستقل نیز باز است.
7. **پیامک و یادآوری:** صف، کنترل‌های لازم و تست‌های ایزوله CI موجودند؛ Homa در وضعیت بررسی‌شده تنظیمات سراسری `system_settings` دارد. تصمیم مالکیت تنظیمات در معماری چندشرکتی و تست واقعی پیامک/زمان‌بندی باز است. opt-in پیامک خاموش و Worker غیرفعال بماند.
8. **20 آزمون پذیرش:** طبق آخرین ماتریس ثبت‌شده: 7 PASS، 11 PASS محدود، 1 NOT RUN و 1 BLOCKED. PASS محدود به معنی آزمون کامل محیط واقعی نیست؛ PP-AT-019 اجرای Worker و PP-AT-020 KMS/recovery واقعی همچنان باز/مسدودند.
9. **نصب و تحویل:** مستندات و Runbook پیش‌نویس موجود است؛ installer نهایی، Backup/Restore واقعی، بازیابی KMS، rollback روی Clone و بسته Release هنوز تکمیل/آزمایش نشده‌اند.

### محدودیت‌های ثابت اجرا
- هیچ تغییری در `main`، Production یا Sandbox زنده انجام نشده است.
- هیچ migration روی Production یا Sandbox زنده اجرا نشده است.
- هیچ پرداخت واقعی PayPing و پیامک واقعی Homa ارسال نشده است.
- Worker و Cron فعال نشده‌اند؛ فعال‌سازی فقط پس از تکمیل پذیرش و مجوز صریح مجاز است.
- هیچ secret، token، KEK، سهم بازیابی، dump مشتری یا داده واقعی نباید وارد GitHub شود.

### ترتیب ادامه کار — بدون خروج از Scope Lock
1. ادامه توسعه و ثبت شواهد فقط روی همین شاخه GitHub؛ ابتدا تکمیل معماری KMS سازمانی مطابق تصمیم «زیرساخت خودمان» و سپس adapter، هویت سرویس، policy و آزمون بازیابی.
2. تکمیل و تثبیت قرارداد نقش‌ها و جریان وصولی راننده/حسابداری؛ بدون تغییر مالی تا تعیین روش رسمی ثبت وصولی.
3. تکمیل تطبیق DDL و migration روی Clone ایزوله و سپس آزمون‌های یکپارچه HTTP/PDO و رقابت همزمان.
4. اجرای PayPing Sandbox و Homa فقط پس از آماده بودن KMS، محیط ایزوله، دسترسی‌های آزمایشی و مجوز جداگانه.
5. تکمیل PP-AT-001..020 و نصب/بازیابی/rollback؛ پس از تأیید Sandbox، درخواست مجوز مستقل برای Merge و سپس Deploy. Production و Worker تا آن زمان دست‌نخورده و خاموش می‌مانند.

**وضعیت کلی در 2026-12-18: پیشرفت کدنویسی و CI در GitHub قابل توجه و CI آخرین HEAD موفق است؛ پروژه هنوز برای انتقال نهایی به Sandbox، فعال‌سازی عملیاتی یا انتشار Production تأیید نشده است.**


## اصلاحیه #31 — تأیید زنده Transit و سیاست خودکار ایجاد کلید Tenant — 2026-12-18

این اصلاحیه بر هر عبارت قبلی این گزارش که وضعیت Transit را «تأییدنشده/فعال‌نشده» می‌داند مقدم است.

### شواهد جدید Vault روی APP Host
- دستور احراز‌شده `vault secrets list` وجود mount با مسیر `transit/` و نوع `transit` را تأیید کرد.
- خواندن `sys/mounts/transit` نشان داد موتور داخلی Transit نسخه `v2.2.2+builtin.vault` فعال است؛ تنظیمات mount در خروجی روی مقادیر پیش‌فرض بود.
- فهرست `transit/keys` پاسخ `No value found at transit/keys` داد؛ در زمان بررسی هیچ کلید Transit ساخته نشده بود.
- فهرست Policyها فقط `default`, `default-ceiling`, `root` را نشان داد؛ Policy اختصاصی CRM وجود نداشت.
- فهرست Auth فقط `token/` را نشان داد؛ AppRole یا روش احراز هویت اختصاصی سرویس CRM فعال نبود.
- `vault status`: Initialized=true، Sealed=false، Shamir با 5 سهم/حدنصاب 3، Raft و HA Mode=active.
- `vault operator raft list-peers` فقط یک peer را نشان داد: `karasani-vault-01` در نقش leader و voter. بنابراین این Vault تک‌گرهی است و HA Mode=active به معنی افزونگی چندگرهی یا تحمل خرابی میزبان نیست.
- تمام دستورات این بررسی خواندنی بودند؛ هیچ mount، key، policy، auth method یا تنظیمی تغییر نکرده است. هیچ secret/token در این گزارش ثبت نشده است.

### تصمیم قطعی مالک محصول: provisioning خودکار کلید برای هر Tenant
- هنگام ثبت‌نام و ایجاد هر شرکت جدید در CRM، باید به‌طور خودکار کلید رمزنگاری مستقل همان شرکت در Vault Transit ساخته و برای استفاده آماده شود؛ نیازی به اقدام دستی مدیر یا برنامه‌نویس نباشد.
- شناسه پایدار `company_id` مرجع نام‌گذاری و اتصال کلید است؛ نام شرکت، slug، شماره تماس یا داده قابل تغییر نباید هویت کلید باشد.
- عملیات provisioning باید idempotent و در برابر ثبت‌نام/درخواست هم‌زمان ایمن باشد؛ retry نباید کلید تکراری یا کلید متعلق به شرکت دیگر بسازد.
- چون تراکنش CRM و Vault اتمیک مشترک ندارند، طراحی باید از وضعیت/صف پایدار provisioning و retry/reconciliation استفاده کند. شرکت تا تأیید وجود کلید صحیح، وضعیت کلید را `pending/failed` نگه می‌دارد و قابلیت PayPing آن Tenant فعال نمی‌شود (fail-closed).
- کلید Transit برای رمزنگاری/رمزگشایی داده محرمانه همان Tenant استفاده می‌شود؛ کلید خام هرگز به CRM، PHP، مرورگر، کاربر، مدیر Tenant، log یا GitHub صادر نمی‌شود. برنامه فقط ciphertext و شناسه/نسخه کلید را نگه می‌دارد.
- حذف/تعلیق Tenant نباید به‌صورت خودکار کلید را destroy کند؛ سیاست نگهداری، بازیابی، rotation و حذف باید جداگانه و با audit طراحی شود.
- دسترسی provisioner باید حداقلی و محدود به ساخت/خواندن metadata کلیدهای فضای نام Tenant باشد؛ runtime فقط مجوز encrypt/decrypt لازم را بگیرد. دسترسی destroy/export و دسترسی root برای برنامه ممنوع است.
- نام‌گذاری دقیق کلید، نوع key، ACL pathها، احراز هویت workload، جدول/Outbox وضعیت provisioning و نقطه اتصال در مسیر ثبت شرکت باید پیش از پیاده‌سازی با کد واقعی signup/companies و schema CRM تطبیق داده و در طرح فنی تثبیت شود. هیچ نام‌گذاری یا schema پیشنهادی در این اصلاحیه به‌عنوان کد پیاده‌شده تلقی نمی‌شود.

### وضعیت ردیف ۴ پس از این بررسی
- **تأییدشده روی سرور:** Transit mount فعال؛ هنوز هیچ Transit key وجود ندارد؛ Vault تک‌گرهی؛ فقط token auth؛ Policy اختصاصی CRM و AppRole موجود نیست.
- **موجود در GitHub/CI:** envelope encryption، KMS abstraction و fail-closed، API تنظیمات Tenant و تست‌های ایزوله پیشین؛ این موارد به معنی اتصال واقعی به Transit سرور نیستند.
- **باز:** انتخاب/تأمین KMS سازمانی و معماری resilience/recovery؛ workload identity؛ policyهای تفکیک‌شده provisioner/runtime؛ adapter واقعی Transit؛ provisioning خودکار در جریان ثبت شرکت؛ وضعیت pending/retry/reconciliation؛ rotation و restore واقعی؛ آزمون HTTP/PDO و cross-tenant با Vault واقعی.
- **محدودیت اجرا:** هیچ کلید Tenant ساخته نشده، هیچ AppRole/Policy ایجاد نشده، هیچ PHP/CRM به Vault متصل نشده و هیچ تغییر Sandbox/Production/Worker انجام نشده است.

### ترتیب ادامه
1. روی همین شاخه GitHub، خواندن مسیر واقعی ثبت شرکت و schema/transaction آن؛ تعیین نقطه امن ایجاد درخواست provisioning بدون تغییر کد اجرایی.
2. ثبت طرح قطعی lifecycle خودکار کلید و وضعیت‌های pending/ready/failed، retry و reconciliation.
3. طراحی و بازبینی ACL و workload identity جدا برای provisioner و runtime.
4. پیاده‌سازی و تست adapter Transit و provisioning روی CI/محیط ایزوله؛ سپس آزمون با Vault Sandbox پس از تأیید طرح و مجوز.
5. تکمیل بازیابی/rotation/tenant isolation و پذیرش؛ Merge/Deploy همچنان نیازمند مجوز جداگانه است.


## اصلاحیه #32 — مالکیت مستقل KARASANICRM و تحویل امن Vault/کلیدها — 2026-12-18

این اصلاحیه تصمیم قطعی مالک محصول درباره مرز مالکیت، میزبانی و تحویل نهایی را ثبت می‌کند و بر هر عبارت قبلی درباره «زیرساخت خودمان» یا Vault مشترک/دائمی روی میزبان مقدم است.

### مدل مالکیت و مسئولیت
- **KARASANI APP** ارائه‌دهنده فضای میزبانی/ابر و مالک سرور و بستر میزبانی است؛ این نقش متعلق به ارائه‌دهنده میزبانی است و به‌خودی‌خود مالکیت نرم‌افزار یا داده مشتری را ایجاد نمی‌کند.
- **KARASANICRM** نرم‌افزار/کسب‌وکار مستقل متعلق به آقای X است. ارائه‌دهنده فقط فضای میزبانی آن را اجاره می‌دهد.
- **ASANETNO** نرم‌افزار/کسب‌وکار مستقل متعلق به آقای Y است و نباید با KARASANICRM یا هویت‌های Tenant آن ادغام شود.
- در تحویل نهایی KARASANICRM، آقای X مالک و مسئول مستقل سورس نرم‌افزار، پایگاه داده و داده‌ها، Vault اختصاصی CRM، کلیدهای رمزنگاری و سیاست‌های امنیتی آن خواهد بود.
- پس از تحویل، ارائه‌دهنده میزبانی نباید دسترسی دائمی یا اختیار مدیریتی به نرم‌افزار، داده‌ها، Vault یا کلیدهای KARASANICRM داشته باشد؛ نقش باقی‌مانده صرفاً میزبانی زیرساخت طبق قرارداد است.
- آقای X پس از تحویل مسئول نگهداری، حفاظت، چرخش، بازیابی و تعویض کلیدهای خود خواهد بود و باید بتواند نرم‌افزار و داده‌هایش را مستقل به میزبان دیگری منتقل کند.

### الزام معماری و قابلیت انتقال
- Vault فعلی روی APP Host صرفاً زیرساخت موقت/آزمایشی است و نباید بدون بازبینی به‌عنوان Vault نهایی و دائمی KARASANICRM فرض شود.
- طراحی نهایی باید Vault و کلیدهای KARASANICRM را به‌صورت اختصاصی و قابل انتقال در فضای تحت مالکیت آقای X مستقر کند؛ از Vault مشترک میزبان برای چند کسب‌وکار مستقل یا وابستگی دائمی به حساب مدیریتی ارائه‌دهنده اجتناب شود.
- مرز شبکه، storage، backup، audit، identity و policy باید tenant-dedicated و قابل تحویل باشد. دسترسی موقت راه‌اندازی ارائه‌دهنده باید در زمان handover لغو یا منقضی شود.
- تحویل باید شامل انتقال امن کنترل مدیریتی Vault، روش‌های احراز هویت، سیاست‌ها، backup/restore و آزمون بازیابی باشد؛ تحویل فایل متنی حاوی کلید خام یا قراردادن کلیدها در GitHub/CRM/ENV ممنوع است.
- معماری باید امکان انتقال کنترل‌شده به میزبان دیگر را داشته باشد؛ کلیدهای Transit از Vault خارج نمی‌شوند، بنابراین انتقال‌پذیری باید از طریق انتقال کنترل/بازیابی امن Vault و آزمون restore طراحی شود، نه استخراج متن کلید.
- مسئولیت rotation و حفاظت کلیدها پس از handover بر عهده آقای X است؛ این تصمیم، مسئولیت‌های ارائه‌دهنده میزبانی را به نگهداری دائمی کلیدها تبدیل نمی‌کند.

### تفکیک هویت‌ها
- KARASANI APP (میزبان/ارائه‌دهنده)، KARASANICRM (نرم‌افزار متعلق به آقای X)، ASANETNO (نرم‌افزار متعلق به آقای Y) و شرکت‌های ثبت‌شده داخل CRM چهار سطح/هویت قابل خلط نیستند.
- company_id در CRM همچنان شناسه پایدار شرکت‌های داخل KARASANICRM برای provisioning کلید مستقل هر شرکت است.
- مدل Tenant در System API پلتفرم میزبانی، تا زمان وجود نگاشت صریح و مستند، معادل companies در CRM فرض نمی‌شود و نقطه اتصال provisioning نباید به‌اشتباه به ثبت/تأیید Tenant پلتفرم متصل شود.

### وضعیت اجرا و گام بعد
- این اصلاحیه تصمیم معماری/مالکیت است؛ به معنی ایجاد Vault جدید، انتقال کلید، تغییر شبکه، تغییر دسترسی یا اجرای handover نیست.
- هیچ تغییری در سورس CRM، Vault، Sandbox، Production، Worker یا کلیدها در نتیجه این تصمیم انجام نشده است.
- گام بعدی فقط بررسی read-only مرز شبکه و استقرار فعلی است؛ سپس باید طرح portable Vault و runbook تحویل/بازیابی مستقل از میزبان تدوین و بازبینی شود.
- تا پیش از handover تأییدشده، هیچ دسترسی دائمی جدید یا اشتراک کلید بین KARASANI APP، KARASANICRM و ASANETNO ایجاد نشود.


## اصلاحیه #33 — وضعیت واقعی adapter و تثبیت طرح یک Transit key مشترک — 2026-12-18

این اصلاحیه بر گزارش‌های قدیمی‌تر همین فایل درباره «نبود adapter در کد» یا «نیاز به Transit key جداگانه برای هر شرکت CRM» مقدم است.

- در شاخه `assistant/row-4-secure-secrets` کلاس‌های `VaultTokenProvider`، `VaultTransitClient` و `VaultTransitKmsKeyEncryptionService` وجود دارند؛ بنابراین adapter از صفر شروع نمی‌شود.
- `VaultTokenProvider` فعلاً interface است؛ پیاده‌سازی واقعی workload identity، policy محدود و اتصال موفق به Vault هنوز وجود ندارد/اثبات نشده است. هیچ token ثابت یا credential hardcoded اضافه نمی‌شود.
- تصمیم ساده و جاری: یک Transit key مشترک در Vault اختصاصی KARASANICRM برای wrap/unwrap کردن DEKهای تصادفی هر credential. جداسازی company_id، secret_ref و version در lookup سمت CRM و AAD رمزنگاری AES-GCM برقرار است. برای هر شرکت، Transit key یا Vault identity جداگانه ساخته نمی‌شود مگر نیاز فنی مستند و تأیید شود.
- کد adapter اصلاح شد تا اعتبارسنجی metadata مستقل از اعتبارسنجی DEK باشد؛ دیگر برای unwrap از DEK ساختگی صرفاً جهت عبور از validation استفاده نمی‌شود. توضیح KMS interface نیز روشن می‌کند authorization در سطح workload است و tenant binding در CRM/AAD انجام می‌شود.
- تست قراردادی adapter از ۴ به ۸ assertion گسترش یافت: HTTP اجباری TLS، رد credential در URL، محدودیت نام Transit key، رد key reference ناسازگار و رد company_id/secret_ref/version نامعتبر قبل از هر درخواست شبکه.
- این تغییرات فقط روی GitHub انجام شده‌اند. نتیجه CI آخرین commit پس از پایان workflow باید جداگانه بررسی شود. هیچ Vault key/policy/auth method، شبکه، Sandbox، Production، DB یا Worker تغییر نکرده است.

**گام بعد:** دریافت نتیجه CI آخرین commit؛ سپس بازبینی مستقل مسیر احراز هویت workload و طراحی نصب portable Vault تحت مالکیت آقای X. تا زمانی که مقصد و روش هویت سرویس مجاز نشده‌اند، adapter عمداً بدون provider واقعی باقی می‌ماند.


## اصلاحیه #34 — محدودکردن دامنه Vault و روش تأمین توکن — 2026-12-18

این تصمیم جدید مالک، هر بخش قبلی درباره انتقال مالکیت، handover، portable Vault یا مسئولیت‌های آقای X را از دامنه اجرای فعلی خارج می‌کند. آن موضوعات در این پروژه پیگیری نمی‌شوند و به آقای X واگذار شده‌اند. برای ادامه کار، Vault موجود روی میزبان مبنای تست و اتصال است؛ هیچ طراحی یا تغییر زیرساختی با هدف انتقال مالکیت انجام نمی‌شود.

### دامنه فنی جاری
- هدف فقط محرمانگی API Key هر شرکت PayPing در CRM و اتصال امن برنامه به Vault موجود است.
- یک Transit key مشترک برای wrap/unwrap کردن DEKهای تصادفی credentialها کافی است؛ تفکیک شرکت‌ها با company_id، secret_ref، نسخه و AAD در لایه CRM حفظ می‌شود.
- برای جلوگیری از نگهداری Vault token در کد یا ENV، کلاس `VaultTokenFileProvider` اضافه شد. این کلاس توکن جاری را از فایل sink محدودشده می‌خواند، در هر فراخوانی دوباره فایل را می‌خواند تا تمدید Vault Agent دیده شود، و فایل symlink، world-readable، group/world-writable، خالی یا بیش از حد بزرگ را رد می‌کند.
- تست قراردادی مستقل برای مسیر مطلق، فایل مفقود، خواندن توکن، مشاهده تمدید، مجوز ناامن، توکن خالی/بزرگ و symlink اضافه و به CI متصل شد.
- این Provider فقط مصرف‌کننده فایل sink است؛ خودش Vault Agent، AppRole، policy، token یا تنظیمات سرور ایجاد نمی‌کند. روش صدور/تمدید token و مسیر mount باید بر اساس وضعیت واقعی محیط و با مجوز جداگانه تنظیم شود.
- هنوز KmsRuntime به Provider واقعی متصل نشده و اتصال واقعی PHP به Vault یا Wrap/Unwrap زنده اثبات نشده است. CI جدید باید برای commit جاری PASS شود.

**گام بعد:** بررسی مسیرهای تنظیمات و bootstrap واقعی CRM برای تزریق VaultTransitKmsKeyEncryptionService و VaultTokenFileProvider بدون secret در ENV یا کد؛ تا قبل از مشخص‌شدن مسیر امن فایل sink و مجوز تغییر زیرساخت، فقط توسعه و تست GitHub ادامه می‌یابد. هیچ تغییری روی Vault، شبکه، Sandbox، DB، Worker یا Production انجام نشده است.


## اصلاحیه #35 — تأیید CI و نتیجه بررسی نقطه اتصال KMS در CRM — 2026-12-18

این اصلاحیه وضعیت CI و یافته‌های بررسی bootstrap را ثبت می‌کند و اصلاحیه #34 درباره خارج بودن handover/انتقال مالکیت از دامنه را حفظ می‌کند.

### شواهد CI
- HEAD شاخه `assistant/row-4-secure-secrets` برابر `301047d63cedd5977ab76af3c71b80a97d1ba0ea` است.
- اجرای GitHub Actions شماره 336 با شناسه `50243416448` روی همین HEAD با نتیجه `success` پایان یافت.
- تمام مراحل job شامل PHP syntax، تست‌های پرداخت، JWT/tenant secret، UI contract، Vault token file provider، Vault Transit adapter contract و tenant secret integration test موفق شدند.
- این نتیجه فقط CI ایزوله را تأیید می‌کند؛ اتصال زنده CRM به Vault یا آزمون واقعی Wrap/Unwrap را تأیید نمی‌کند.

### یافته‌های کد CRM
- `api/index.php` ابتدا `api/config.php` و `api/helpers.php` را بارگذاری می‌کند و سپس مسیر `payping` را به `api/routes/payping.php` می‌فرستد.
- `api/config.php` تنظیمات فعلی را از فایل `.env` بارگذاری می‌کند. توکن Vault نباید به این مسیر یا ENV اضافه شود؛ `VaultTokenFileProvider` باید توکن را فقط از فایل sink بخواند.
- `api/routes/payping.php` در مسیرهای PUT secrets و create، `KmsRuntime::service()` را فراخوانی می‌کند.
- `KmsRuntime::service()` فعلاً فقط تابع میزبان `karasani_payping_kms_key_service()` را resolve می‌کند و در نبود تابع یا نوع سرویس صحیح fail-closed است.
- `VaultTokenFileProvider`، `VaultTransitClient` و `VaultTransitKmsKeyEncryptionService` در bootstrap توسعه بارگذاری می‌شوند؛ اما هیچ factory/config injection در bootstrap واقعی CRM یا تعریف تابع میزبان در شاخه فعلی اثبات نشده است.
- جست‌وجوی شاخه/مخزن برای hook و نام‌های پیکربندی Vault نتیجه‌ای نداد؛ این فقط نبود نتیجه در جست‌وجوی مخزن است، نه اثبات نبود تنظیم در میزبان اجرا.

### نتیجه و محدودیت
- مانع بعدی صرفاً نوشتن کد PHP نیست: باید مسیر شبکه از CRM PHP به Vault، فایل CA قابل خواندن، فایل sink توکن با مجوز محدود، و روش امن تزریق آدرس Vault/نام Transit key/مسیر فایل sink به runtime در محیط واقعی مشخص باشد.
- بررسی‌های قبلی محیط میزبان نشان داده‌اند Vault در شبکه داخلی مجزا قرار دارد و CRM PHP در حال حاضر مسیر شبکه مستقیمی به آن ندارد. بنابراین حتی با factory کد، اتصال زنده بدون تغییرات زیرساختیِ مجاز برقرار نخواهد شد.
- هیچ تغییری در Vault، auth method، policy، token، شبکه Docker، mount، CRM runtime، Sandbox، DB، Worker یا Production انجام نشده است.
- PR #2 همچنان OPEN و DRAFT است و Merge نشده است.

### گام بعد
1. پیش از تغییر کد runtime، قرارداد تزریق تنظیمات غیرمحرمانه و روش workload authentication باید با مسیر واقعی استقرار و مجوزهای میزبان تطبیق داده شود.
2. مسیر فایل sink و CA باید فقط از mountهای محدود و قابل خواندن توسط PHP انتخاب شوند؛ توکن در ENV، سورس، DB، log یا UI قرار نگیرد.
3. پس از تأیید مسیر شبکه و هویت سرویس، factory کوچک و fail-closed برای ساخت `VaultTransitClient` و `VaultTransitKmsKeyEncryptionService` اضافه و با تست واحد پوشش داده شود.
4. سپس آزمون زنده Wrap/Unwrap با Vault مجاز و داده آزمایشی غیرواقعی انجام شود؛ تا آن زمان KMS واقعی همچنان BLOCKED تلقی می‌شود.
