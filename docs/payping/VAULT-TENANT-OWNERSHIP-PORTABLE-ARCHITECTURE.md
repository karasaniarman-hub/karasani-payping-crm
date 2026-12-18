# طرح معماری پیشنهادی Vault مستقل و قابل انتقال برای KARASANICRM

**وضعیت:** پیش‌نویس برای بازبینی مالک محصول — تصمیم اجرایی/استقرار نیست  
**تاریخ:** 2026-12-18  
**Issue:** #4 — [Design tenant-owned portable Vault](https://github.com/karasaniarman-hub/karasani-payping-crm/issues/4)  
**Issue مادر:** [#3 — Execution control](https://github.com/karasaniarman-hub/karasani-payping-crm/issues/3)  
**شاخه:** `assistant/row-4-secure-secrets`

> این سند یک طرح پیشنهادی بر اساس شواهد ثبت‌شده است. هیچ زیرساخت، شبکه، Vault، کلید، policy، auth method، سورس اجرایی، DB یا محیطی با تهیه این سند تغییر نکرده است. مواردی که نیاز به تصمیم مالک محصول دارند، صریحاً «نیازمند تأیید» هستند.

---

## 1. خلاصه تصمیم پیشنهادی

معماری هدف این است که **Vault اختصاصی KARASANICRM در فضای تحت مالکیت و کنترل آقای X** اجرا شود؛ نه Vault مشترک KARASANI APP Host. شرکت‌های داخل CRM با شناسه پایدار `company_id` هرکدام Transit key مستقل خواهند داشت. CRM فقط ciphertext و شناسه/نسخه کلید را ذخیره می‌کند و مواد کلید در Vault باقی می‌ماند.

پیشنهاد پایه:

1. Vault به‌صورت یک استقرار اختصاصی متعلق به KARASANICRM باشد؛ مرز مالکیت، شبکه، storage، backup، identity و policy مستقل از سایر محصولات و میزبان‌ها تعریف شود.
2. محیط نهایی Vault از ابتدا در حساب/زیرساخت تحت کنترل آقای X ساخته شود. میزبان فعلی صرفاً محیط موقت آزمایش باقی بماند.
3. اگر SLA و بودجه اجازه دهد، برای Production از حداقل سه گره Vault با Raft در failure domainهای مستقل استفاده شود؛ تک‌گره فقط برای توسعه/آزمایش یا با پذیرش کتبی ریسک downtime.
4. Provisioner و Runtime دو هویت مستقل با حداقل دسترسی باشند. برنامه PHP هرگز root token، دسترسی مدیریتی یا مجوز destroy/export نداشته باشد.
5. برای هر CRM company کلید Transit مجزا ساخته شود؛ provisioning با state پایدار، idempotency، retry و reconciliation انجام شود.
6. handover از طریق انتقال مالکیت حساب/زیرساخت و کنترل مدیریتی Vault، تحویل روش بازیابی و آزمون restore انجام شود؛ کلید خام استخراج یا به شکل فایل تحویل نمی‌شود.
7. پس از handover، دسترسی موقت راه‌انداز لغو شود و آقای X مسئول نهایی rotation، backup، recovery و incident response کلیدها باشد.

این پیشنهاد هنوز انتخاب نهایی بین topology، روش احراز هویت و مدل پشتیبان‌گیری نیست؛ این تصمیم‌ها در بخش 11 فهرست شده‌اند.

## 2. مالکیت و مرزهای اعتماد

| قلمرو | مالک/مسئول | مرز و محدودیت |
|---|---|---|
| KARASANI APP | ارائه‌دهنده میزبانی | مالک سخت‌افزار/فضای میزبانی؛ به معنی مالکیت CRM یا حق دسترسی دائمی به Vault نیست |
| KARASANICRM | آقای X | مالک نرم‌افزار، DB، داده‌ها، Vault اختصاصی و سیاست‌های کلید |
| شرکت‌های ثبت‌شده داخل KARASANICRM | شرکت‌های CRM با `company_id` | هر شرکت namespace/key مستقل در Vault دارد؛ مجوزها در سمت سرور و بر اساس شرکت احراز‌شده کنترل می‌شوند |
| ASANETNO | آقای Y | نرم‌افزار و داده مستقل؛ نباید Vault یا کلیدهای KARASANICRM را به اشتراک بگذارد |
| GitHub | مخزن توسعه پروژه | فقط کد و metadata/مستندات غیرمحرمانه؛ بدون secret، unseal share یا کلید خام |
| Vault هدف | تحت مالکیت آقای X | منبع حفاظت از کلیدهای Transit؛ مدیریت و بازیابی تحت کنترل X |

### مرزهای دسترسی

- CRM PHP فقط از مسیر شبکه خصوصی و هویت Runtime به Vault دسترسی دارد.
- Provisioning service فقط عملیات لازم برای ایجاد و خواندن metadata کلیدهای فضای نام شرکت را دارد.
- مدیر شرکت CRM به هیچ endpoint یا داده‌ای برای استخراج کلید خام دسترسی ندارد.
- تیم/ارائه‌دهنده میزبانی در دوره راه‌اندازی ممکن است دسترسی موقت و ثبت‌شده داشته باشد؛ این دسترسی باید در handover لغو شود.
- هیچ دسترسی مشترک بین KARASANICRM و ASANETNO تعریف نمی‌شود.
- مالکیت سرور میزبان، به‌تنهایی مجوز دسترسی به داده یا کلیدهای رمزنگاری متعلق به آقای X ایجاد نمی‌کند.

## 3. گزینه‌های استقرار Vault

### گزینه A — Vault اختصاصی در زیرساخت تحت کنترل آقای X (پیشنهاد اصلی)

- حساب/پروژه ابری یا سرور مستقل تحت مالکیت آقای X.
- شبکه خصوصی، DNS داخلی، TLS، storage و audit اختصاصی.
- credentialهای مدیریتی و recovery از ابتدا تحت کنترل X.
- امکان انتقال CRM و Vault به میزبان دیگر با runbook و آزمون restore.

**مزایا:** مرز مالکیت روشن، عدم وابستگی دائمی به APP Host، handover طبیعی، استقلال داده و کلید.  
**هزینه/پیچیدگی:** مسئولیت عملیاتی Vault، patching، مانیتورینگ، backup و incident response بر عهده X خواهد بود.

### گزینه B — Vault اختصاصی روی APP Host در دوره موقت و انتقال در handover

- فقط به‌عنوان مرحله موقت bootstrap/آزمایش قابل قبول است.
- جداسازی منطقی روی میزبان مشترک، استقلال failure domain ایجاد نمی‌کند.
- برای handover باید انتقال کنترل/بازیابی به محیط مستقل X و سپس revoke کامل دسترسی‌های ارائه‌دهنده انجام شود.

**ریسک:** تا زمان انتقال، مالک زیرساخت میزبان می‌تواند کنترل فیزیکی/مدیریتی بیشتری بر میزبان داشته باشد؛ بنابراین این گزینه نباید معماری دائمی یا نقطه پایان پروژه باشد.

### گزینه C — Vault مدیریت‌شده توسط ارائه‌دهنده یا Vault مشترک میزبان

**پیشنهاد نمی‌شود.** این گزینه مالکیت و کنترل را مبهم می‌کند، امکان دسترسی دائمی ارائه‌دهنده را افزایش می‌دهد و انتقال مستقل CRM را دشوار می‌کند. فقط در صورت تغییر صریح تصمیم مالک محصول و قرارداد مستقل قابل بازنگری است.

## 4. توپولوژی، شبکه و دسترس‌پذیری

### Production

پیشنهاد پایه برای بررسی: سه گره Vault با Integrated Storage (Raft)، در failure domainهای مستقل و با ارتباطات داخلی رمزنگاری‌شده. Load balancer یا service endpoint خصوصی باید فقط مسیرهای لازم را به Vault فعال هدایت کند. دسترسی مستقیم عمومی به پورت Vault مجاز نیست.

- سه گره Raft برای تحمل از دست‌رفتن یک گره، به شرط توزیع واقعی failure domainها و quorum سالم.
- سه container روی یک میزبان، سه failure domain محسوب نمی‌شوند و در خرابی میزبان همگی از دسترس خارج می‌شوند.
- اگر X در حال حاضر فقط یک سرور/یک failure domain در اختیار دارد، باید صریحاً بین افزودن زیرساخت مستقل یا پذیرش downtime تصمیم بگیرد؛ عنوان HA برای یک گره استفاده نشود.
- ظرفیت، SLA، latency، RPO و RTO باید پیش از تثبیت topology تعیین شوند.

### شبکه و TLS

- Vault فقط روی شبکه خصوصی قابل دسترسی باشد؛ مسیر CRM به Vault از شبکه داخلی/خصوصی و نه اینترنت عمومی برقرار شود.
- TLS با CA مورد اعتماد و اعتبارسنجی certificate در client اجباری است؛ خاموش‌کردن TLS verification ممنوع.
- گواهی‌ها و CA با چرخه عمر و rotation مستقل مدیریت شوند.
- firewall فقط مبدأهای workload و مسیرهای مدیریتی مجاز را بپذیرد.
- دسترسی مدیریتی از مسیر کنترل‌شده، MFA و audit باشد.
- شبکه CRM و Vault باید در طرح نهایی به‌صورت صریح متصل شوند؛ در وضعیت ثبت‌شده قبلی، PHP و Vault شبکه مشترک نداشتند. این اتصال هنوز انجام نشده است.

## 5. Storage، Audit و عملیات

- storage پایدار Vault باید اختصاصی، رمزگذاری‌شده در سطح زیرساخت و تحت کنترل X باشد.
- snapshotهای Raft و backupهای لازم باید با سیاست retention، حفاظت دسترسی و آزمون restore مدیریت شوند.
- Audit device باید فعال باشد؛ logها به مقصدی با دسترسی محدود، retention مشخص و مانیتورینگ انتقال یابند.
- Audit log نباید token، کلید خام یا payload محرمانه را افشا کند؛ policy و مسیرهای ثبت باید در تست leak بررسی شوند.
- patching نسخه Vault، بررسی امنیتی، ظرفیت storage، seal status، quorum و audit sink باید در runbook عملیاتی تعریف شود.
- دسترسی اضطراری (break-glass) باید محدود، با MFA، دو نفره در صورت امکان و با ثبت رویداد باشد.

## 6. Backup، Restore و قابلیت انتقال

### اصل مهم درباره Transit

Transit key material نباید به‌صورت plaintext export شود. انتقال‌پذیری باید از طریق انتقال کنترل‌شده محیط Vault و backup/restore سازگار با همان کلیدها طراحی شود؛ نه استخراج متن کلید.

### Backup

- برنامه backup باید شامل snapshot سازگار Vault، metadata نسخه Vault، تنظیمات غیرمحرمانه، CA/certificate rotation plan، روش‌های seal/unseal و policy/auth configuration باشد.
- snapshot به‌تنهایی کافی نیست؛ روش seal، recovery/unseal و هویت‌های دسترسی نیز باید تحت مالکیت X و قابل بازیابی باشند.
- backupها رمزگذاری‌شده، خارج از failure domain اصلی و با دسترسی محدود نگهداری شوند.
- snapshot/backup در GitHub یا کنار سورس عمومی/مشترک قرار نگیرد.
- backup دیتابیس CRM و Vault باید از نظر زمان/نسخه و سازگاری برنامه بازیابی هماهنگ شوند؛ backup DB بدون قابلیت دسترسی به Vault می‌تواند ciphertextهای غیرقابل استفاده ایجاد کند.

### Restore و انتقال میزبان

1. مقصد بازیابی تحت کنترل X آماده شود.
2. نسخه و سازگاری Vault و storage بررسی شود.
3. restore در شبکه جدا و بدون ترافیک برنامه انجام شود.
4. seal/recovery و دسترسی مدیریتی توسط X اعمال شود.
5. health check، audit، دسترسی Runtime و آزمون decrypt یک نمونه داده آزمایشی غیرحساس اجرا شود.
6. tenant isolation و نسخه کلیدها بررسی شود.
7. پس از تأیید، برنامه به مقصد جدید هدایت شود.
8. منبع قبلی فقط پس از اثبات صحت مقصد و تأیید X از سرویس خارج شود.
9. دسترسی موقت راه‌انداز لغو و نتیجه در handover record ثبت شود.

**نکته:** روش restore و رفتار دقیق snapshot، seal و keyring باید با نسخه نهایی Vault و مدل seal انتخابی در محیط آزمایشی اثبات شود. این سند جایگزین آزمون عملی restore نیست.

## 7. هویت‌ها و سیاست‌های دسترسی

### هویت Provisioner

برای ایجاد کلید مستقل شرکت در زمان ثبت شرکت استفاده می‌شود.

حداقل مجوزهای پیشنهادی:
- ایجاد key در prefix/namespace مشخص‌شده برای KARASANICRM.
- خواندن metadata لازم برای تشخیص وجود و وضعیت key.
- در صورت نیاز، مجوز محدود برای rotation طبق workflow مصوب.

ممنوع:
- root policy یا root token.
- export key material، destroy key، تغییر auth method، تغییر policy یا مدیریت کلی Vault.
- دسترسی به namespaceهای محصولات/مشتریان دیگر.

### هویت Runtime

برای عملیات رمزنگاری در درخواست‌های برنامه استفاده می‌شود.

حداقل مجوزهای پیشنهادی:
- encrypt/decrypt یا عملیات معادل لازم برای keyهای مجاز KARASANICRM.
- دسترسی محدود به مسیر keyهای مشخص و عملیات مورد نیاز adapter.

ممنوع:
- ساخت یا حذف کلید.
- تغییر policy/auth.
- مدیریت Vault.
- export/destroy key.

### روش احراز هویت workload

ترتیب انتخاب پیشنهادی، منوط به امکانات محیط نهایی:
1. روش هویت workload بومی پلتفرم (مانند JWT/OIDC یا Kubernetes auth) در صورتی که محیط هدف آن را پشتیبانی کند و claimها قابل اعتبارسنجی باشند.
2. در غیر این صورت AppRole با SecretID کوتاه‌عمر/قابل چرخش، تحویل امن، محدودیت CIDR در صورت امکان و TTL محدود؛ SecretID نباید در image، Git، log یا فایل مشترک باقی بماند.
3. Token بلندمدت ثابت در ENV یا سورس، روش قابل قبول نیست.

روش نهایی پس از مشخص‌شدن پلتفرم استقرار CRM و امکانات هویت workload انتخاب می‌شود. در حال حاضر هیچ auth method مخصوص CRM ثبت نشده است.

## 8. اتصال Transit به KMS abstraction و مدل کلید شرکت

### جریان پیشنهادی

1. مسیر ثبت شرکت CRM در transaction خود شرکت را ایجاد می‌کند و `company_id` پایدار می‌گیرد.
2. درخواست provisioning با شناسه idempotency یکتا و company_id در یک جدول/outbox پایدار همان CRM ثبت می‌شود.
3. worker/provisioner مستقل، درخواست را claim می‌کند و key مورد انتظار را در Vault ایجاد یا وجود آن را بررسی می‌کند.
4. پس از تأیید metadata کلید، وضعیت provisioning به `ready` تغییر می‌کند.
5. در خطا، وضعیت `pending/failed` و retry با backoff/reconciliation انجام می‌شود.
6. تا وقتی وضعیت `ready` نیست، عملیات PayPing وابسته به KMS برای آن شرکت fail-closed است.
7. Runtime از روی company_id احراز‌شده، key reference مجاز را resolve می‌کند؛ هرگز key name یا company_id را از ورودی غیرقابل اعتماد کاربر نمی‌پذیرد.

### نام‌گذاری

پیشنهاد نام‌گذاری deterministic و بدون داده قابل تغییر، بر پایه شناسه عددی CRM است؛ برای مثال:

`karasanicrm-company-<company_id>`

این صرفاً الگوی پیشنهادی است؛ باید با قواعد نام‌گذاری Vault و سیاست namespace نهایی بررسی شود. نام شرکت، slug، شماره تماس یا شناسه پلتفرمی System API در نام کلید وارد نشود.

### عملیات رمزنگاری

KMS abstraction موجود باید adapter واقعی Transit داشته باشد. قرارداد دقیق wrap/unwrap باید با رفتار Transit و نسخه فعلی abstraction تطبیق داده شود. مواد کلید هرگز به PHP یا DB برنمی‌گردد؛ برنامه ciphertext و key reference/version را ذخیره می‌کند. اگر adapter از Transit encrypt/decrypt برای envelope DEK استفاده کند، قالب ciphertext، version، AAD و رفتار rewrap باید versioned و با تست compatibility پوشش داده شوند.

### Lifecycle

- ایجاد کلید: فقط Provisioner.
- مصرف کلید: فقط Runtime و در محدوده شرکت احراز‌شده.
- rotation: workflow مستقل و قابل audit؛ نسخه‌های قبلی تا پایان دوره مهاجرت/retention قابل decrypt بمانند.
- suspend company: دسترسی برنامه می‌تواند متوقف شود؛ کلید خودکار destroy نمی‌شود.
- delete company: حذف کلید فقط پس از سیاست retention، تأیید مالک داده و آزمون بازیابی/حذف مصوب.
- failed provisioning: PayPing آن شرکت غیرفعال؛ retry و reconciliation بدون ایجاد کلیدهای تکراری.
- key loss: fail-closed؛ هیچ fallback به plaintext، ENV یا کلید ثابت مجاز نیست.

## 9. مدل وضعیت provisioning

| وضعیت | معنی | رفتار PayPing |
|---|---|---|
| pending | درخواست ثبت شده و در انتظار Vault است | غیرفعال |
| ready | key صحیح در Vault تأیید شده و metadata ثبت شده | مجاز، مشروط به سایر کنترل‌ها |
| failed | تلاش‌ها شکست خورده و نیازمند retry/review است | غیرفعال |
| suspended (پیشنهادی) | استفاده موقتاً متوقف شده، بدون حذف کلید | غیرفعال |

این وضعیت‌ها باید در CRM و بر اساس company_id ذخیره شوند. جدول/outbox فعلی System API به‌صورت خودکار قابل استفاده فرض نمی‌شود؛ System API Tenant با CRM companies یکی نیست و برای استفاده مجدد نیاز به طراحی و نگاشت صریح دارد.

## 10. Handover امن به آقای X

### قبل از handover
- استقرار هدف در فضای تحت مالکیت X ساخته شود؛ ارائه‌دهنده صرفاً دسترسی موقت و محدود راه‌اندازی داشته باشد.
- حساب مالک، MFA، روش‌های recovery، policyها، audit و backup از ابتدا با مالکیت X تعریف شوند.
- X بتواند بدون حساب ارائه‌دهنده وارد کنترل مدیریتی شود و restore را اجرا کند.
- فهرست دسترسی‌ها و سرویس‌های وابسته، بدون secret، ثبت شود.

### آزمون تحویل
1. X دسترسی مالک/مدیر را با هویت خودش تأیید کند.
2. X backup را از مقصد مستقل restore کند.
3. X عملیات آزمایشی encrypt/decrypt را با Runtime مجاز انجام دهد.
4. X تأیید کند که Runtime قادر به مدیریت یا destroy key نیست.
5. ارائه‌دهنده دسترسی راه‌اندازی را revoke/expire کند.
6. با حساب‌های ارائه‌دهنده آزمون عدم دسترسی به Vault و عملیات مدیریتی انجام شود.
7. نتیجه و زمان لغو دسترسی‌ها ثبت شود.

### پس از handover
- آقای X مسئول key rotation، نگهداری backup، recovery، patching، audit و پاسخ به رخداد است.
- ارائه‌دهنده میزبانی فقط طبق قرارداد میزبانی به منابعی که لازم است دسترسی دارد؛ دسترسی دائمی به Vault یا کلیدهای CRM ندارد.
- هر دسترسی پشتیبانی موردی باید از سوی X مجاز، محدود به زمان، ثبت‌شده و پس از کار لغو شود.

## 11. تصمیم‌های نیازمند تأیید مالک محصول

هیچ‌یک از موارد زیر در این سند به‌جای مالک محصول تصمیم‌گیری نشده است:

1. **محل نهایی استقرار:** حساب/ابر مستقل X، سرور اختصاصی X یا گزینه دیگر.
2. **دسترس‌پذیری:** سه گره Production در failure domainهای مستقل یا پذیرش رسمی تک‌گره با downtime بیشتر.
3. **SLA / RPO / RTO:** زمان بازیابی و میزان داده قابل از دست‌رفتن قابل قبول.
4. **هزینه عملیاتی:** بودجه ماهانه زیرساخت، backup، audit و نگهداری.
5. **Seal/recovery model:** Shamir یا auto-unseal/KMS بیرونی؛ مالکیت و قابلیت بازیابی باید با X باشد.
6. **Workload auth:** JWT/OIDC/Kubernetes auth یا AppRole، بر اساس پلتفرم نهایی.
7. **Backup retention:** مدت نگهداری، محل ثانویه و مسئول آزمون restore.
8. **مسئولیت عملیات:** چه کسی patching، alerting و incident response را انجام می‌دهد؛ پس از handover مسئول نهایی X است.
9. **دوره انتقال:** آیا Vault فعلی فقط برای تست کنار گذاشته می‌شود یا داده آزمایشی قابل انتقالی دارد؛ هیچ انتقال کلید/داده بدون طرح مجزا انجام نمی‌شود.

## 12. ریسک‌ها و کنترل‌ها

| ریسک | پیامد | کنترل پیشنهادی |
|---|---|---|
| Vault تک‌گره‌ای | خرابی میزبان = قطع KMS | topology چند failure domain یا پذیرش مستند downtime |
| گم‌شدن seal/recovery material | عدم امکان دسترسی به Vault | مالکیت X، backup امن و آزمون recovery |
| DB backup بدون Vault backup سازگار | ciphertext غیرقابل decrypt | برنامه هماهنگ DB/Vault و restore test |
| token ثابت در ENV | دسترسی طولانی‌مدت و دشوار برای revoke | workload identity و TTL کوتاه |
| مجوز بیش‌ازحد Runtime | امکان تغییر/حذف کلید | policy حداقلی و تست negative ACL |
| اشتراک Vault با APP Host/ASANETNO | اختلاط مالکیت و دامنه اعتماد | Vault اختصاصی CRM و مرزهای جدا |
| provisioning غیر idempotent | کلیدهای تکراری یا orphan | unique identity، lock، outbox و reconciliation |
| حذف خودکار کلید | از دست‌رفتن دائمی داده | lifecycle/retention مستقل و منع destroy خودکار |
| handover بدون آزمون | وابستگی پنهان به ارائه‌دهنده | restore مستقل و revoke access test |

## 13. مرحله‌بندی و معیارهای پذیرش

### مرحله A — تصمیم معماری
- تصمیم‌های بخش 11 توسط مالک محصول تعیین شوند.
- topology، auth، backup، RPO/RTO و مسئولیت‌ها ثبت شوند.
- سند با اصلاحیه #32 و Scope Lock تطبیق داده شود.

### مرحله B — محیط Vault تحت مالکیت X
- استقرار اختصاصی و TLS.
- storage و audit.
- identity و policyهای مجزا.
- backup و restore آزمایش‌شده.
- هیچ اتصال به Production CRM تا پذیرش مرحله.

### مرحله C — Adapter و provisioning در محیط ایزوله
- adapter Transit با KMS abstraction.
- provisioning idempotent per company_id.
- pending/ready/failed، retry و reconciliation.
- runtime/provisioner separation.
- آزمون cross-tenant، ACL، fail-closed، rotation، tamper، concurrency و log leak.

### مرحله D — Sandbox integration
- اتصال CRM Sandbox به Vault اختصاصی آزمایشی تحت کنترل X.
- تست HTTP/PDO و ثبت شرکت.
- آزمون خرابی Vault و recovery.
- فقط با مجوز جداگانه؛ بدون فعال‌سازی Production/Worker.

### مرحله E — Handover و انتشار
- restore test توسط X.
- revoke دسترسی موقت ارائه‌دهنده.
- تکمیل handover record.
- Merge، Deploy و فعال‌سازی Worker فقط با مجوزهای مستقل.

**شرط بسته‌شدن ردیف Vault:** مالکیت و topology مصوب، Vault اختصاصی تحت کنترل X، Transit adapter واقعی، provisioning شرکت‌ها، policy/identity حداقلی، backup/restore و handover/revoke آزموده‌شده؛ صرف نصب Vault یا CI سبز کافی نیست.

## 14. شواهد مرجع و محدودیت این طرح

- [ROW-4-TO-9-PROGRESS-2026-12-17.md](https://github.com/karasaniarman-hub/karasani-payping-crm/blob/assistant/row-4-secure-secrets/docs/payping/ROW-4-TO-9-PROGRESS-2026-12-17.md) — اصلاحیه #31 وضعیت Vault و provisioning؛ اصلاحیه #32 مالکیت و handover.
- [ROW-9-INSTALL-RECOVERY-RUNBOOK.md](https://github.com/karasaniarman-hub/karasani-payping-crm/blob/assistant/row-4-secure-secrets/docs/payping/ROW-9-INSTALL-RECOVERY-RUNBOOK.md) — اصول نصب، backup/restore، rollback و handover.
- [SCOPE-LOCK.md](https://github.com/karasaniarman-hub/karasani-payping-crm/blob/assistant/row-4-secure-secrets/docs/payping/SCOPE-LOCK.md) — مرزهای کسب‌وکار و انتشار.
- [OPERATIONAL-CONTROL-AND-REMAINING-WORK.md](https://github.com/karasaniarman-hub/karasani-payping-crm/blob/assistant/row-4-secure-secrets/docs/payping/OPERATIONAL-CONTROL-AND-REMAINING-WORK.md) — برنامه رسمی ۹ بخشی و کنترل اجرای کار.

این سند فقط طرح معماری پیشنهادی است. هیچ آزمون restore، نصب Vault اختصاصی، اتصال شبکه، ساخت key/policy/auth، اتصال PHP، provisioning شرکت یا handover در این مرحله انجام نشده است.
