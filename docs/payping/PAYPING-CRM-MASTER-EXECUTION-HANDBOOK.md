# سند جامع راهبری، نقشه اجرا و تحویل — اتصال PayPing به Karasani CRM
**نسخه:** 1.0  
**تاریخ وضعیت:** 2026-12-17  
**مرجع اجرایی:** شاخه `assistant/row-4-secure-secrets`  
**وضعیت کلی:** ردیف‌های ۱ تا ۳ نهایی؛ ردیف ۴ پیاده‌سازی رمزنگاری/Vault دارد اما به‌علت KMS واقعی، ACL، concurrency و leak tests باز است؛ ردیف ۵ شامل Create/Callback/Verify و آزمون‌های آفلاین سبز است اما HTTP/PDO/Sandbox E2E باز است؛ ردیف‌های ۶ تا ۹ باز  
**محدوده انتشار:** توسعه و آزمون ایزوله؛ بدون ادغام در main، بدون استقرار و بدون فعال‌سازی Worker

> این سند مرجع واحد ادامه پروژه است. اسناد تأییدشده Scope Lock، Business Rules و Role Permissions همچنان مرجع سیاست کسب‌وکار هستند؛ این سند وضعیت اجرا، روابط واحدها، شواهد، تصمیم‌ها و روش ادامه کار را یکجا جمع می‌کند. در صورت تعارض، Scope Lock مصوب مقدم است و تغییر دامنه نیازمند تأیید صریح کارفرماست.

---

## 1. هدف و اصول غیرقابل تغییر

هدف، افزودن امکان دریافت وجه از طریق PayPing به سفارش‌ها و فاکتورهای موجود CRM است؛ نه ساخت فروشگاه اینترنتی، نوع فروش جدید یا موتور مالی موازی.

1. **CRM مرجع نهایی** سفارش، فاکتور، مشتری، مانده، تسویه و حسابداری است.
2. **PayPing فقط کانال دریافت وجه و سرویس Verify** است؛ callback یا redirect به‌تنهایی سند پرداخت نیست.
3. نوع تسویه سفارش همان انواع موجود CRM (نقدی، اعتباری، امانی، چک و ...) می‌ماند. کانال پرداخت PayPing مستقل از نوع تسویه است.
4. برای سفارش جدید، `payment_type=online` استفاده نشود. مقدار تاریخی در دیتابیس صرفاً برای سازگاری سوابق باقی می‌ماند تا وابستگی‌های تاریخی تعیین تکلیف شوند.
5. مبالغ بر اساس واحد واقعی CRM و در این پروژه تومان‌اند؛ تبدیل ریال/تومان یا ضرب در ۱۰ بدون مدرک قطعی ممنوع است.
6. هر تراکنش به یک `company_id` و یک سفارش/فاکتور مشخص متصل است. تخصیص یک تراکنش بین چند فاکتور جزو محدوده نیست.
7. پرداخت جزئی فقط مانده همان فاکتور را کم می‌کند. پرداخت موفق، replay یا callback تکراری نباید سند مالی دوم بسازد.
8. اضافه‌وصولی باید قبل از ثبت نهایی رد یا برای بررسی علامت‌گذاری شود؛ نباید مانده منفی خودکار ایجاد شود.
9. اطلاعات کارت بانکی ذخیره نمی‌شود. کلید خام PayPing نباید در Git، سورس، پاسخ API، UI، log، image یا backup غیرمجاز قرار گیرد.
10. هر Tenant کلید مستقل دارد و کنترل دسترسی باید در سمت سرور و بر اساس شرکت احراز‌شده انجام شود.
11. جدول پلتفرمی `payments`، کیف پول پلتفرم یا دفترکل موازی برای پرداخت سفارش استفاده نشود.
12. Worker غیرفعال می‌ماند تا تست‌ها کامل و فعال‌سازی صریحاً مجاز شود.
13. Production، دیتابیس واقعی و تنظیمات زنده بدون مجوز صریح تغییر نمی‌کنند.

## 2. روابط واحدها و مسئولیت‌ها

### 2.1 مالکیت داده و جریان اطلاعات

| واحد/نقش | داده یا اقدام تحت مالکیت | تعامل با PayPing | محدودیت |
|---|---|---|---|
| CRM / سفارش و فاکتور | سفارش، مبلغ نهایی، شرکت، فروشگاه، وضعیت تحویل، نوع تسویه | مرجع مبلغ و فاکتور برای Create و Verify | PayPing اجازه تغییر نوع تسویه یا مبلغ فاکتور را ندارد |
| مالی و حسابداری | وصولی‌ها، مانده، اسناد روزنامه، حساب‌های دریافتنی و پیش‌دریافت | ثبت settlement و سند متوازن پس از Verify موفق | موتور حسابداری موازی ایجاد نمی‌شود |
| مدیرکل شرکت / Tenant Superadmin | تنظیمات مجاز همان شرکت و روشن/خاموش‌کردن لینک سفارش ویزیتور | ثبت/تعویض کلید PayPing و فعال‌سازی سرویس پس از پیاده‌سازی امن | کلید خام فقط هنگام ثبت/تعویض نمایش داده شود؛ در خواندن مجدد بازگردانده نشود |
| ویزیتور | ثبت سفارش طبق گردش فعلی | در سفارش نقدی، لینک در پیامک موجود و فقط در صورت فعال بودن گزینه مربوط | انتساب ویزیتور، سرپرست و مناطق تغییر نکند |
| راننده | تحویل، ثبت دریافت کارتخوان، انتخاب مقصد لینک | مشاهده پرداخت قبلی؛ انتخاب کارتخوان یا لینک برای نقدی پرداخت‌نشده | شماره مقصد جدید نباید شماره اصلی مشتری را بازنویسی کند |
| سرپرست حسابداری | مشاهده تاریخچه، مانده، تراکنش، دریافت‌ها و پیامک‌ها | مشاهده نتیجه و منشأ تراکنش PayPing | مشاهده سوابق به معنی مشاهده کلید خام نیست |
| سرپرست فروش | گردش فروش و سفارش موجود | بدون کنترل تنظیمات کلید یا لینک PayPing | کلید کنترل لینک در پنل مدیرکل است |
| سرویس PayPing در Backend | Create، callback ingestion، Verify، retry و finalization | ارتباط server-to-server با Provider | callback فقط trigger است؛ منطق مالی فقط بعد از Verify |
| Worker | پردازش صف Verify و یادآوری‌ها در آینده | Verify، retry، SMS و زمان‌بندی | تا مجوز جداگانه غیرفعال |

### 2.2 گردش داده پرداخت

```text
CRM Order / Invoice
       |
       | company_id + order_id + final_amount + settlement_type
       v
PayPing Initiator ---- Tenant Secret Provider ---- PayPing Create
       |                                            |
       | durable reservation                       | redirect URL
       v                                            v
order_payment_transactions                     Customer / Driver
       ^
       | callback (untrusted trigger only)
       |
PayPing Callback Endpoint
       |
       v
Callback Inbox / Notification
       |
       v
Verify Worker ---> PayPing Verify (server-to-server)
       |
       | validated amount + ref + clientRef + tenant + order
       v
VerifiedPaymentProof
       |
       v
Payment Finalizer (atomic + idempotent)
       |
       +--> settlements (method=payping, source=payping)
       +--> order_payment_allocations (same order only)
       +--> journal_entries + journal_lines
       +--> transaction status = succeeded / consumed
       |
       v
CRM balance / accounting / reports / driver status
```

**ترتیب مهم:** رزرو مبلغ قبل از Create؛ callback فقط ثبت/صف؛ Verify مستقل؛ نهایی‌سازی اتمیک؛ به‌روزرسانی وضعیت و حسابداری در همان تراکنش.

### 2.3 روابط مالی و حسابداری

- PayPing clearing: بدهکار؛ نشان‌دهنده وجوه در مسیر تسویه نزد درگاه.
- حساب بستانکار:
  - اگر سند فروش فاکتور قبلاً ثبت شده: حساب دریافتنی مشتری (`ar`).
  - اگر فروش هنوز در حسابداری شناسایی نشده: پیش‌دریافت مشتری (`customer_advances`).
- حساب‌ها از طریق `accounts.system_key` و `company_id` شناسایی می‌شوند؛ وجود دقیقاً یک حساب فعال و سازگار الزامی است.
- کدهای بررسی‌شده در Sandbox: 1103 دریافتنی، 1107 وجوه نزد PayPing، 2106 پیش‌دریافت مشتریان. پیش از هر migration عملیاتی، کدینگ واقعی همان Tenant دوباره کنترل شود.
- هنگام تحویل سفارش، `order_payment_allocations` برای تطبیق پیش‌دریافت PayPing با همان سفارش مصرف می‌شود. این جدول موتور تخصیص چندفاکتوری نیست و نباید حذف شود.
- ثبت سیستمی PayPing: `created_by=NULL`, `created_actor_type='system'`, `source='payping'`, و `source_ref=order_payment_txn:<id>`.
- ثبت دستی: actor کاربر و `source='manual'` حفظ می‌شود.
- ثبت وصولی دستی و سند آن باید در یک تراکنش باشند؛ خطای سند باید ثبت وصولی را نیز Rollback کند.
- چک برگشتی در جمع وصولی معتبر منظور نمی‌شود؛ وضعیت چک و سند متناظر باید هماهنگ و تغییر وضعیت نهایی غیرقابل برگشت بدون سند اصلاحی باشد.
- credit note مبلغ منفی، متصل به فاکتور تحویل‌شده و محدود به مانده قابل تعدیل است.

## 3. سیاست‌های پرداخت و عملیات

### 3.1 سفارش نقدی
- لینک پرداخت ویزیتور همراه همان SMS سفارش ارسال می‌شود، مشروط به روشن بودن گزینه مستقل مدیرکل.
- خاموش‌کردن لینک نباید SMS اصلی سفارش را متوقف کند.
- راننده برای سفارش نقدی پرداخت‌نشده حق انتخاب کارتخوان یا لینک دارد.
- اگر مشتری شماره دیگری اعلام کرد، فقط مقصد لینک تغییر می‌کند؛ شماره اصلی CRM بدون مجوز تغییر نمی‌کند.
- اگر پرداخت قبلاً با Verify موفق ثبت شده باشد، پیام «این سفارش قبلاً پرداخت شده است» نمایش داده و دریافت مجدد ممنوع می‌شود.

### 3.2 سفارش اعتباری
- تاریخ سررسید از ساختار موجود CRM خوانده می‌شود.
- از روز سررسید، هر روز ساعت ۱۰ صبح بر اساس منطقه زمانی Tenant یادآوری ارسال می‌شود.
- پس از تسویه کامل، یادآوری متوقف می‌شود.

### 3.3 سفارش امانی
- امکان پرداخت جزئی از مانده همان فاکتور.
- یادآوری هر ۷ روز تا تسویه کامل.
- هر فاکتور مستقل محاسبه و پیگیری می‌شود؛ پرداخت یک فاکتور روی مانده فاکتور دیگر اثر ندارد.
- پشتیبانی مبلغ دلخواه در PayPing باید در Sandbox واقعی اثبات شود.

### 3.4 چک و سایر انواع
- مسیر فعلی CRM حفظ می‌شود؛ سفارش چکی، اعتباری یا امانی به مسیر نقدی لینک/کارتخوان تبدیل نمی‌شود.
- PayPing کانال وصول است، نه نوع تسویه جدید.

## 4. وضعیت نقشه راه از ابتدا تا اکنون

| ردیف | موضوع | وضعیت | خروجی/دروازه |
|---|---|---|---|
| 1 | تثبیت مخزن، Bootstrap، تست retry و آماده‌سازی | **نهایی** | تست‌های retry چهار سناریو PASS |
| 2 | تست تراکنش MySQL و جداسازی Tenant | **نهایی** | commit/replay/rollback/partial/overpayment/tenant isolation PASS |
| 3 | صحت حسابداری و هم‌زمانی تسویه دستی و PayPing | **نهایی** | تست واقعی route + finalizer، دو ترتیب interleaving، rollback و audit attribution PASS |
| 4 | Secret Provider، رمزنگاری کلید Tenant و تنظیمات امن | **نیمه‌تمام؛ CI سبز** | AES-GCM Vault، API تنظیمات و ۱۰ assertion MySQL موفق؛ KMS واقعی، ACL HTTP، عدم نشت HTTP و concurrency/recovery باز |
| 5 | Create، callback عمومی و Verify | **Create route و تست آفلاین سرویس؛ E2E باز** | CI head فعلی سبز؛ ۵ سناریوی Initiation با Fake Transport و repository حافظه‌ای PASS؛ route HTTP/PDO، callback/Verify و Sandbox واقعی باز |
| 6 | اپ راننده و پنل حسابداری | **باز** | جلوگیری از دریافت مجدد، کارتخوان/لینک، شماره مقصد، تاریخچه و ACL |
| 7 | پیامک و یادآوری‌ها | **باز** | پیامک سفارش ویزیتور، یادآوری اعتباری/امانی و گزارش وضعیت |
| 8 | پذیرش PP-AT-001 تا PP-AT-020 | **باز** | اجرای هر ۲۰ سناریو با evidence |
| 9 | نصب، مهاجرت، rollback و تحویل | **باز** | بسته نصب، preflight، backup/restore، runbook و مجوز انتشار |

### 4.1 شواهد ردیف‌های نهایی و پیشرفت جاری

- ردیف ۱: تست‌های worker retry چهار حالت شکست را پوشش دادند؛ marker برابر `VERIFY_WORKER_RETRY_TESTS=PASS`.
- ردیف ۲: MySQL واقعی در CI برای settlement موفق، replay، rollback تزریقی، partial payment، overpayment review و tenant isolation استفاده شد.
- ردیف ۳: اجرای CI شماره `49916451455` با نتیجه success؛ شامل PHP syntax، retry، accounting policy/route، migration MySQL، دو ترتیب قفل تسویه، rollback سند، finalizer regression و اجرای واقعی مسیر POST وصولی دستی در کنار finalizer.
- commit تست انتهابه‌انتها ردیف ۳: `f92ac1365cfd1cf9395c9e9b4761a1c97cba3a2c`.
- commit مستند نهایی ردیف ۳: `90edaa67ebb9c9c8493d0b5135edbd2b1e59fd61`.
- لینک اجرای موفق: https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49916451455
- لینک شاخه: https://github.com/karasaniarman-hub/karasani-payping-crm/tree/assistant/row-3-accounting-integrity
- ردیف ۴: [CI run 49919926150](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49919926150) با PHP lint و MySQL Vault integration موفق؛ PASS برای ذخیره رمز‌شده، metadata-only، جداسازی Tenant، rotation، tamper rejection و KMS fail-closed.
- ماتریس پذیرش ۲۰ سناریو: `docs/payping/ACCEPTANCE-MATRIX-PP-AT-001-020.md`.

**مرز شواهد:** تست‌های CI روی MySQL ایزوله و fixture مصنوعی انجام شدند. Migration روی دیتابیس زنده Sandbox اجرا نشده، پرداخت زنده PayPing انجام نشده و Production تغییر نکرده است. قبولی CI معادل اثبات عملیات Provider واقعی یا انتشار نیست.

## 5. وضعیت فنی فعلی و مسیرهای کلیدی

### 5.1 اجزای PayPing موجود
- `api/payping/PayPingTransport.php`: انتقال HTTP با TLS verification، timeout و بدون redirect.
- `api/payping/PayPingClient.php`: کلاینت Provider.
- `api/payping/PayPingCallbackParser.php` و `CallbackToken.php`: اعتبارسنجی/توکن callback.
- `api/payping/PaymentCapacity.php` و `PaymentStateMachine.php`: ظرفیت و وضعیت تراکنش.
- `api/payping/Service/PayPingPaymentInitiator.php`: رزرو و Create با idempotency؛ Create مبهم دوباره ارسال نمی‌شود.
- `api/payping/Service/PayPingCallbackReceiver.php`: ثبت callback بدون اعتماد مالی.
- `api/payping/Service/PayPingVerifyProofFactory.php` و `VerifiedPaymentProof.php`: ساخت proof پس از Verify.
- `api/payping/Service/PayPingPaymentFinalizer.php`: نهایی‌سازی مالی اتمیک.
- `api/payping/Persistence/PdoPaymentInitiationRepository.php`, `PdoPaymentCallbackRepository.php`, `PdoPaymentFinalizationRepository.php`, `PdoVerifyWorkerRepository.php`.
- `api/payping/Service/TenantPayPingSecretProvider.php`: interface به‌همراه پیاده‌سازی PDO/KMS در `PdoTenantPayPingSecretProvider.php`؛ adapter واقعی KMS هنوز provision نشده است.
- `api/routes/payping.php`: endpointهای تنظیم امن Tenant، `POST /api/payping/create` احراز‌شده و callback عمومی؛ callback فقط صف Verify را می‌سازد و finalization باید توسط Verify Worker باشد.
- `api/routes/settlements.php`: مسیر وصولی دستی با lock و strict accounting در شاخه کاری.
- `api/acc_auto.php` و `api/acc_core.php`: منطق حسابداری موجود CRM؛ strict mode اختیاری برای جلوگیری از commit ناقص.

### 5.2 دیتابیس و مهاجرت
- schema پایه CRM باید از DDL معتبر Sandbox استخراج شود؛ فایل قدیمی `api/schema.sql` ناقص است و نباید wholesale اجرا شود.
- SQLهای dump یا seed واقعی و دارای اطلاعات محرمانه وارد Git نشوند.
- migrationهای PayPing باید نسخه‌دار، محدود، idempotent، قابل بررسی و دارای rollback plan باشند.
- جداول پلتفرمی `payments` برای این گردش استفاده نمی‌شوند.
- `order_payment_transactions`, `order_payment_notifications`, `order_payment_allocations`, `settlements`, `accounts`, `journal_entries`, `journal_lines` از اجزای کلیدی مسیر فعلی‌اند.
- هر تراکنش PayPing فقط به یک سفارش/فاکتور و یک شرکت متصل می‌شود.

## 6. ردیف ۴ — طراحی و دستورالعمل اجرایی امنیت Secret

### 6.1 وضعیت واقعی
قرارداد `TenantPayPingSecretProvider`، رمزنگاری AES-256-GCM، مخزن PDO برای Vault، Credential Manager، مرز KMS/HSM و Fake KMS تستی ایجاد شده‌اند. migration شماره 004 جدول Vault را می‌سازد و Bootstrap ماژول نیز این کلاس‌ها را بارگذاری می‌کند. تخصیص نسخه با قفل ردیف Tenant در جدول companies سریال شده است. API تنظیمات امن فقط برای نقش `manager` (مدیر همان Tenant در مدل فعلی CRM) است؛ `superadmin` نقش پلتفرمی است. API Create نیز از order/store tenant-scoped داده payer را استخراج می‌کند.

CI run `49919926150` با PHP lint و MySQL Vault integration موفق شد. موارد باز: KMS سازمانی provision نشده، تست HTTP/ACL و concurrency تکمیل نشده، UI مدیریت کلید متصل نشده و Create/Callback/Verify هنوز با fake transport به‌صورت E2E اثبات نشده‌اند. جزئیات و commitهای واقعی در `docs/payping/ROW-4-TO-9-PROGRESS-2026-12-17.md` و ماتریس پذیرش ثبت شده‌اند.

### 6.2 معماری لازم
- استفاده از **Envelope Encryption** با AEAD؛ ترجیح AES-256-GCM با nonce تصادفی ۹۶ بیتی، tag کامل و AAD متصل به `company_id`, `provider`, `secret_version` و شناسه رکورد.
- برای هر credential یک DEK تصادفی مستقل تولید شود؛ ciphertext با DEK رمز شود؛ DEK فقط به‌وسیله KMS/HSM سازمانی wrap شود.
- KEK فقط در KMS/HSM یا Secret Manager خارج از Git، دیتابیس، Docker image، فایل پروژه و web root باشد. نه در DB کنار ciphertext و نه در فایل `.env` اپلیکیشن.
- Backend فقط مجوز Encrypt/Decrypt محدود به key alias و workload identity خود داشته باشد؛ کاربران و مدیرکل کلید خام ذخیره‌شده را نمی‌خوانند.
- در DB فقط `secret_ref`, `secret_version`, `wrapped_dek`, `ciphertext`, `nonce`, `auth_tag`, `key_id`, fingerprint غیرقابل برگشت، وضعیت و زمان‌ها ذخیره شود.
- هیچ API مقدار credential را در GET برنگرداند. GET فقط `configured`, `enabled`, `fingerprint_suffix`, `updated_at` و metadata امن بدهد.
- PUT ثبت/تعویض credential فقط برای Tenant Superadmin احراز‌شده همان `company_id`؛ تغییر `company_id` از body پذیرفته نشود.
- کلید جدید ابتدا اعتبارسنجی شود، سپس encrypt و ذخیره اتمیک؛ در صورت شکست، credential قبلی فعال باقی بماند.
- rotation با نسخه جدید و امکان rollback کنترل‌شده؛ حذف نسخه قبلی فقط پس از اثبات عدم استفاده و تأیید سیاست نگهداری.
- secret در exception، trace، debug، SQL log، analytics، HTML، browser storage، response و تست snapshot ظاهر نشود.
- fingerprint برای تشخیص تغییر/تطبیق است و نباید از secret قابل بازیابی باشد؛ از HMAC با کلید جداگانه یا SHA-256 keyed مناسب استفاده شود، نه hash خام در معرض حمله آفلاین.

### 6.3 وابستگی لازم پیش از فعال‌سازی رمزنگاری
باید Provider سازمانی KMS/HSM/Secret Manager و روش احراز workload آن مشخص باشد. در این مخزن یا فایل handoff هیچ credential یا کلید KEK وجود ندارد. بنابراین:
- ساخت abstraction و fake provider برای تست مجاز است.
- پیاده‌سازی adapter فقط بر اساس سرویس انتخاب‌شده و مستند رسمی آن انجام شود.
- تا فراهم‌شدن KMS واقعی، قابلیت ذخیره/فعال‌سازی کلید در محیط عملیاتی fail-closed بماند.
- قرار دادن KEK در کد، GitHub Secret و انتقال آن به container به‌عنوان راه‌حل دائمی پذیرفته نیست.

### 6.4 مجوزها و UI
- مسیر تنظیمات در بخش تنظیمات شرکت و فقط برای Tenant Superadmin همان شرکت.
- نقش `manager` یا حسابدار نباید به‌طور ضمنی مجاز شود؛ ACL موجود باید از `require_role` و auth واقعی استخراج و تست شود.
- کلید خام در input از نوع password فقط هنگام ورود/تعویض؛ پس از ذخیره پاک شود.
- در UI فقط «تنظیم شده/تنظیم نشده»، وضعیت فعال، زمان تغییر و fingerprint محدود نمایش داده شود.
- امکان فعال/غیرفعال مستقل از وجود credential؛ فعال‌سازی فقط پس از اعتبارسنجی موفق credential و KMS.
- هیچ کلید مرکزی مشترک برای Tenantها مجاز نیست.

### 6.5 تست‌های اجباری ردیف ۴
1. ذخیره credential شرکت A و resolve موفق فقط برای A.
2. تلاش شرکت B برای resolve کردن `secret_ref` شرکت A رد شود.
3. Tenant Superadmin A نتواند رکورد شرکت B را تغییر دهد حتی با دستکاری path/body.
4. manager، حسابدار، ویزیتور و راننده نتوانند credential را ثبت، خواندن یا resolve کنند.
5. GET هرگز ciphertext، wrapped DEK، plaintext یا token را برنگرداند.
6. log و خطا و exception شامل secret، token، request body یا Authorization نباشد.
7. ciphertext با تغییر nonce/tag/AAD یا company_id قابل decrypt نباشد.
8. کلید خام در DB plaintext، Git، artifact، log، response و frontend bundle وجود نداشته باشد.
9. rotation credential جدید را فعال و نسخه قدیمی را تا پایان grace period قابل مدیریت نگه دارد.
10. KMS unavailable، permission denied و decrypt failure همگی fail-closed باشند؛ پرداخت Create نشود و هیچ fallback ناامن رخ ندهد.
11. backup/restore و key recovery با KMS سازمانی آزمایش شود.
12. Fake KMS فقط در CI؛ کلید واقعی فقط در secret manager محیط مجاز.

## 7. مراحل بعد از ردیف ۴

### ردیف ۵ — Create / Callback / Verify
- تطبیق قرارداد جاری API PayPing و endpointها؛ مبالغ و شناسه‌ها با نمونه واقعی Sandbox.
- Create فقط پس از رزرو پایدار و کنترل مانده؛ timeout مبهم هرگز باعث Create تکراری نشود.
- callback عمومی فقط روی HTTPS و با token تصادفی/hash ذخیره‌شده؛ body size/content-type محدود.
- callback هیچ‌گاه payment success اعلام نمی‌کند؛ فقط Verify را trigger می‌کند.
- Verify server-to-server با secret Tenant مربوطه؛ تطبیق amount، paymentRef، clientRef، company و order.
- retry خطای موقت با همان attempt و سقف/backoff؛ failure قطعی و ambiguous جدا شود.
- finalizer موجود استفاده شود؛ مسیر مالی دوم ساخته نشود.
- تست واقعی PayPing Sandbox با کلید غیرتولیدی و پرداخت آزمایشی، بدون دسترسی به داده مشتری واقعی.

### ردیف ۶ — راننده و حسابداری
- وضعیت پرداخت قبلی و منع دریافت مجدد.
- انتخاب کارتخوان یا لینک فقط برای سفارش نقدی پرداخت‌نشده.
- ثبت شماره مقصد جدید بدون overwrite شماره اصلی CRM.
- نمایش سوابق لینک، مقصد، پیامک، Verify، پرداخت جزئی، مانده و دریافت کارتخوان.
- ACL Tenant و role با تست منفی.
- کارتخوان فقط کانال دستی ثبت وصولی CRM است؛ با PayPing transaction اشتباه نشود.

### ردیف ۷ — SMS و یادآوری
- لینک سفارش ویزیتور همراه SMS موجود و با toggle مستقل.
- اعتباری: روزانه ساعت ۱۰ از سررسید.
- امانی: هر ۷ روز.
- زمان‌ها بر اساس timezone واقعی Tenant؛ در صورت نامشخص بودن، پیش از پیاده‌سازی از مالک محصول سؤال شود.
- dedupe و idempotency پیامک، وضعیت queued/sent/failed، retry محدود و عدم ارسال پس از تسویه کامل.
- Worker فقط بعد از تست و مجوز صریح روشن شود.

### ردیف ۸ — آزمون پذیرش
- اجرای PP-AT-001 تا PP-AT-020 در `docs/payping/ACCEPTANCE-TESTS.md`.
- هر نتیجه با محیط، commit، زمان، ورودی مصنوعی، نتیجه و evidence ثبت شود.
- تست آفلاین، تست MySQL، تست Provider Sandbox و تست UI/Driver جدا گزارش شوند؛ هیچ‌کدام جای دیگری را نمی‌گیرد.

### ردیف ۹ — نصب و تحویل
- migration/installer نسخه‌دار و idempotent، preflight، dependency check و health check.
- مستند provision/rotation/recovery کلید و KMS.
- backup و restore آزمایش‌شده؛ rollback DB و کد.
- changelog، tag، artifact، checksum و runbook.
- ادغام و انتشار فقط با اجازه صریح؛ Worker و Production دروازه‌های مستقل دارند.

## 8. دستورالعمل عملی ادامه کار

1. همیشه شاخه کاری را بخوان و commit کن؛ هرگز مستقیماً main را تغییر نده.
2. قبل از تغییر، وضعیت branch، HEAD، فایل‌ها و workflow را بررسی کن.
3. هر تغییر مالی یا امنیتی با تست منفی و مثبت همراه باشد.
4. از داده واقعی مشتری/DB dump در GitHub یا fixture استفاده نکن؛ داده‌ها مصنوعی باشند.
5. فایل‌های SQL قدیمی/ناقص یا seed دارای credential را اجرا نکن.
6. migration روی MySQL ایزوله ابتدا؛ Sandbox واقعی فقط با برنامه و مجوز جداگانه.
7. Worker خاموش؛ هیچ job زمان‌بندی‌شده فعال نشود.
8. هر run را تا conclusion نهایی poll کن؛ صرف in_progress یا سبز شدن چند step به معنی موفقیت کل workflow نیست.
9. بعد از هر تغییر مستند وضعیت و commit hash به‌روز شود.
10. مرحله‌ای که تست‌های خروج آن کامل نشده «نهایی» اعلام نشود.
11. از تغییرات خارج از محدوده، بازطراحی عمومی CRM و اصلاح بی‌ربط خودداری شود.
12. در صورت نیاز به انتخاب KMS/ارائه credential سازمانی، کار را روی abstraction و fake test ادامه بده؛ برای فعال‌سازی production-like secret storage، وابستگی را صریح ثبت کن و کلید را در چت درخواست نکن.

## 9. محیط‌ها، شاخه و ممنوعیت‌ها

- Repository: https://github.com/karasaniarman-hub/karasani-payping-crm
- شاخه کاری فعلی: `assistant/row-4-secure-secrets`
- آخرین commit ثبت مستند ردیف ۳: `90edaa67ebb9c9c8493d0b5135edbd2b1e59fd61`
- main: دست‌نخورده بماند.
- Sandbox: آرشیو و DDL برای بررسی موجود است؛ migration روی Sandbox واقعی اجرا نشده است. workflow ردیف ۴ اضافه شده، اما نتیجه اجرای قابل مشاهده‌ای ثبت نشده؛ موفقیت CI به معنی اتصال زنده به Sandbox نیست.
- Production: ممنوع بدون مجوز صریح.
- Worker: غیرفعال.
- PayPing live: هیچ پرداخت زنده‌ای بدون مجوز.
- Secrets: هرگز در مکالمه یا GitHub قرار ندهید.

## 10. اسناد مرجع همراه

- `docs/payping/SCOPE-LOCK.md` — دامنه مصوب و ممنوعیت‌ها.
- `docs/payping/BUSINESS-RULES-v1.0.md` — سیاست‌های پرداخت و یادآوری.
- `docs/payping/ROLE-PERMISSIONS.md` — ماتریس نقش‌ها.
- `docs/payping/ACCEPTANCE-TESTS.md` — ۲۰ آزمون پذیرش.
- `docs/payping/ROW-3-TECHNICAL-REVIEW-2026-12-16.md` — جزئیات فنی و شواهد نهایی ردیف ۳.
- `docs/payping/ROW-4-TO-9-PROGRESS-2026-12-17.md` — بازبینی و پیشرفت واقعی ردیف‌های ۴ تا ۹.
- `README.md` — خلاصه وضعیت مخزن.
- همین سند — مرجع جامع ادامه کار.

---
**قاعده تحویل:** این سند باید پس از هر ردیف با وضعیت واقعی، commit hash، CI run و مرزهای تست به‌روزرسانی شود. سند، جایگزین شواهد اجرایی نیست.


## به‌روزرسانی شواهد — 2026-12-17

- PR شماره ۲ روی head `f75c134a48c4b7cf1dafef77a96a7974d3548233` در GitHub Actions موفق شد: [Push run 49978315546](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49978315546) و [PR run 49978320884](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49978320884).
- Job شامل PHP lint، تست Initiation و تست MySQL Vault بود. Initiation پنج سناریو را PASS کرد؛ Vault ده assertion را PASS کرد.
- PP-AT-011، PP-AT-012 و PP-AT-013 در ماتریس با برچسب «PASS محدود (آفلاین سرویس)» ثبت شده‌اند. این‌ها به معنی PASS آزمون کامل HTTP/DB یا PayPing Sandbox نیستند.
- ردیف ۴ به دلیل نبود KMS/HSM واقعی و آزمون‌های HTTP ACL/عدم نشت و concurrency بسته نیست.
- ردیف ۵ به دلیل نبود تست HTTP route، PDO integration، Callback/Verify و PayPing Sandbox بسته نیست.


## اصلاحیه وضعیت اجرا — 2026-12-17، HEAD ثبت‌شده `c4540d8f5187e85b58734e65a22cf2f80067efb9`

این اصلاحیه بر وضعیت‌های قدیمی‌تر در همین سند مقدم است:
- Branch: `assistant/row-4-secure-secrets`؛ PR #2 همچنان Draft و merge نشده است.
- CI روی commit `c4540d8f5187e85b58734e65a22cf2f80067efb9`: Push `49980832397` و PR `49980840094` هر دو Success. این اجرا PHP lint، CORS، Initiation پنج سناریو، Callback/Verify flow، Verify retry و MySQL Vault ده assertion را پوشش داد.
- تست جدید `tests/payping/verify-callback-worker-flow-test.php` رفتارهای callback معتبر/تکراری/نامعتبر، Verify موفق، mismatch و 409/code 110 با و بدون callback معتبر را پوشش می‌دهد؛ Fake Transport/Repository است و آزمون PDO/HTTP route نیست.
- Workflow اکنون `tests/payping/verify-worker-retry-test.php` را نیز اجرا می‌کند؛ transport error، HTTP 502، exception و secret failure در لاگ PASS شدند.
- **ردیف ۴ نهایی نیست:** KMS/HSM واقعی و adapter، HTTP/ACL و cross-tenant API، concurrency چند connection، عدم نشت secret و recovery واقعی باز هستند. علاوه بر آن، Role Permissions مصوب «مدیرکل» را مجاز می‌داند، ولی route فعلی `require_role('manager')` دارد؛ این نگاشت باید با ACL واقعی و آزمون تأیید شود.
- **ردیف ۵ نهایی نیست:** Create/Callback/Verify در سطح کد و تست آفلاین وجود دارد، اما HTTP route/auth، PDO/MySQL integration برای Create/Callback/Verify، atomic Finalizer با DB و PayPing Sandbox E2E هنوز اجرا نشده‌اند.
- ماتریس پذیرش به‌روز شده: PP-AT-001..006 PASS کامل در CI ایزوله؛ PP-AT-011..016 PASS محدود آفلاین؛ PP-AT-007..010 و PP-AT-017..019 NOT RUN؛ PP-AT-020 BLOCKED.
- هیچ Sandbox زنده، Production، KMS واقعی، Worker یا پرداخت زنده تغییر/فعال نشده است. main دست‌نخورده و انتشار ممنوع باقی است.
- جزئیات و لینک‌های شواهد در `docs/payping/ROW-4-TO-9-PROGRESS-2026-12-17.md` و `docs/payping/ACCEPTANCE-MATRIX-PP-AT-001-020.md` نگهداری می‌شوند.


## اصلاحیه دوم وضعیت — 2026-12-17، HEAD `35fa44c7d6bde68d5755e69562c0cb2bc46505b0`
- CI روی این HEAD: [Push 49981175742](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49981175742) و [PR 49981184036](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49981184036)، هر دو Success.
- دو آزمون MySQL به Workflow ردیف ۴ افزوده شد: Finalizer با ۱۵ assertion و actual manual settlement route + PayPing finalizer با ۱۳ assertion؛ هر دو PASS.
- PP-AT-017 و PP-AT-018 به PASS محدود ارتقا یافتند. مجموع ماتریس اکنون ۶ PASS کامل، ۸ PASS محدود، ۵ NOT RUN و ۱ BLOCKED است.
- این تست‌ها atomicity و interleaving مالی را در MySQL ایزوله ثابت می‌کنند؛ مسیر یکپارچه Verify Worker تا PDO Finalizer هنوز E2E نشده است.
- ردیف ۴ و ۵ همچنان به‌ترتیب به KMS/ACL و HTTP/PDO/Sandbox E2E وابسته‌اند و نهایی اعلام نمی‌شوند.
