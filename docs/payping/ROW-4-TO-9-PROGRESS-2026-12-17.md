

## اصلاحیه #36 — آماده‌سازی جمع‌آوری شواهد میزبان، بدون تغییر زیرساخت — 2026-12-18

- برای جلوگیری از حدس‌زدن درباره Compose، شبکه و mountها، راهنمای `docs/payping/VAULT-CRM-READONLY-HOST-EVIDENCE-2026-12-18.md` به شاخه کاری اضافه شد.
- راهنما فقط چهار دسته metadata را از Docker می‌خواند: وضعیت کانتینرهای PHP و Vault، نام شبکه‌های متصل، mountهای دو کانتینر و labelهای Compose.
- فرمان‌ها عمداً ENV، محتوای فایل‌ها، token، کلید خصوصی، فایل `.env` یا محتوای Compose را چاپ نمی‌کنند.
- تا دریافت این شواهد، هیچ factory/runtime wiring جدیدی اضافه نمی‌شود؛ چون آدرس شبکه، CA path، token sink path و Compose فعال هنوز نباید حدس زده شوند.
- هیچ تغییری در میزبان، Docker network، Compose، Vault، auth method، policy، token، mount، CRM runtime، Sandbox، DB، Worker یا Production انجام نشده است.
- PR #2 همچنان Draft و ادغام‌نشده باقی می‌ماند. این اصلاحیه صرفاً مستندات است؛ برای commit مستندات، نتیجه CI کد ادعا نمی‌شود.

**گام بعد:** اجرای چهار مرحله read-only راهنمای جدید توسط مالک میزبان و ارسال فقط خروجی‌های مجاز؛ سپس تعیین دقیق‌ترین تغییر حداقلی، در صورت نیاز، برای تأیید جداگانه.


## اصلاحیه #37 — دریافت و تحلیل شواهد زنده Docker برای CRM و Vault — 2026-12-18

مالک میزبان خروجی چهار دسته بررسی فقط‌خواندنی Docker را با دسترسی root ارائه کرد.

### شواهد تأییدشده

- کانتینرهای `karasanicrm-php` و `karasani-vault` هر دو در زمان بررسی فعال بودند.
- کانتینر PHP با image `local/karasanicrm-php:8.3.6` و کانتینر Vault با image `hashicorp/vault:2.2.2` اجرا می‌شوند.
- شبکه‌های PHP فقط `karasanicrm_backend` و `karasanicrm_egress` هستند.
- شبکه Vault فقط `karasani-vault-internal` است.
- بنابراین در snapshot ارائه‌شده هیچ Docker network مشترکی بین CRM PHP و Vault وجود ندارد؛ مسیر مستقیم شبکه‌ای از PHP به Vault اثبات نشده و با توپولوژی فعلی قابل استفاده نیست.
- Mountهای PHP:
  - سورس برنامه: `/opt/karasani/stacks/karasanicrm/app` به `/var/www/karasanicrm`، فقط‌خواندنی.
  - فایل `.env`: `/opt/karasani/config/karasanicrm/app.env` به `/var/www/karasanicrm/.env`، فقط‌خواندنی.
  - لاگ، private، invoices و uploads با مسیرهای ثبت‌شده در خروجی؛ هیچ Mount مربوط به Vault CA یا Vault Agent token sink در خروجی PHP دیده نشد.
- Compose فعال PHP:
  - project: `karasanicrm`
  - service: `php`
  - config: `/opt/karasani/stacks/karasanicrm/deployment-stage1/kcrm_stage_v1/compose.yaml`
  - working directory: `/opt/karasani/stacks/karasanicrm/deployment-stage1/kcrm_stage_v1`
- Compose فعال Vault:
  - project/service: `vault` / `vault`
  - config: `/opt/karasani/stacks/vault/compose.yaml`
  - working directory: `/opt/karasani/stacks/vault`
- Vault CA و TLS certificate/key در خود کانتینر Vault به‌صورت read-only mount شده‌اند؛ این به معنی دسترسی PHP به CA نیست.
- MySQL اصلی CRM و MySQL مستقل PayPing Sandbox در فهرست کانتینرهای فعال دیده شدند. این مشاهده هیچ تغییری در DB را نشان نمی‌دهد.

### نتیجه و محدودیت

- مانع شبکه‌ای اتصال واقعی CRM PHP به Vault اکنون با خروجی Docker تأیید شده است؛ این دیگر صرفاً فرض مبتنی بر بررسی قبلی نیست.
- نبود CA/token sink در فهرست mountهای PHP نیز ثبت شد. درباره وجود یا عدم وجود token sink در سایر مسیرهای میزبان ادعایی نمی‌شود.
- تا پیش از طرح و تأیید صریح تغییر حداقلی زیرساخت، هیچ factory عملیاتی یا تنظیم runtime برای Vault به CRM اضافه نمی‌شود.
- `.env` همچنان نباید محل نگهداری Vault token یا secret جدید باشد.
- هیچ تغییری در Docker network، Compose، Vault، auth method، policy، token، mount، CRM runtime، Sandbox، DB، Worker یا Production انجام نشده است.
- PR #2 همچنان OPEN / DRAFT / NOT MERGED است؛ این اصلاحیه صرفاً مستندات و وضعیت شواهد را به‌روز می‌کند و ادعای CI جدید ندارد.

### گام بعد

ابتدا طرح حداقلی و جداگانه‌ای برای دسترسی شبکه‌ای کنترل‌شده PHP به Vault و فراهم‌کردن CA trust و token sink با مجوزهای حداقلی تهیه شود. پیش از هر تغییر باید مسیر Compose فعال، شیوه احراز هویت workload و سطح دسترسی Vault مشخص و طرح برای تأیید ارائه شود. هیچ secret یا token نباید در چت ارسال شود.


### یادداشت تکمیلی همان بررسی Docker — وضعیت Worker

در خروجی `docker ps -a`، کانتینر `karasani-system-worker` با وضعیت `Up 45 hours` دیده شد. این صرفاً وضعیت کانتینر Worker پلتفرم است؛ از این مشاهده نمی‌توان نتیجه گرفت که Worker پرداخت/یادآوری CRM فعال شده یا باید به آن متصل شود. هیچ اقدامی روی این کانتینر انجام نشده و مرز عدم فعال‌سازی Workerهای CRM بدون مجوز صریح پابرجاست.


## اصلاحیه #38 — بازبینی مسیر واقعی بارگذاری و نقطه اتصال KMS در CRM — 2026-12-18

### فایل‌های بازبینی‌شده در شاخه کاری

- `api/index.php`: ابتدا `api/config.php` و `api/helpers.php` بارگذاری می‌شوند؛ route مربوط به PayPing سپس `api/routes/payping.php` را بارگذاری می‌کند.
- `api/routes/payping.php`: bootstrap PayPing را بارگذاری می‌کند؛ عملیات PUT تنظیم کلید و مسیر Create پرداخت، `KmsRuntime::service()` را فراخوانی می‌کنند.
- `api/payping/bootstrap.php`: کلاس‌های Vault client، token-file provider و KMS adapter را بارگذاری می‌کند؛ اما هیچ instance عملیاتی نمی‌سازد و host factory را ثبت نمی‌کند.
- `api/payping/Security/KmsRuntime.php`: تنها نقطه اتصال، تابع سراسری `karasani_payping_kms_key_service()` است؛ در صورت نبود تابع یا بازگشت نوع نادرست، fail-closed می‌کند.
- `api/config.php`: فایل `.env` را بارگذاری می‌کند و متغیرها را در process environment قرار می‌دهد. Vault token نباید از این مسیر یا از `.env` تأمین شود.
- کلاس‌های `VaultTokenFileProvider`، `VaultTransitClient` و `VaultTransitKmsKeyEncryptionService` آماده‌اند، اما سازنده/تنظیمات میزبان و ثبت factory در مسیر اجرای CRM وجود ندارد.

### نتیجه فنی

در وضعیت فعلی، افزودن یک factory صرفاً در سورس بدون محل امن و تأییدشده برای دریافت آدرس Vault، مسیر CA و مسیر فایل token sink، اتصال واقعی را برقرار نمی‌کند. ثبت hook با مقادیر حدسی یا خواندن token از ENV/`.env` نیز پذیرفته نیست. از طرف دیگر، افزودن factory بلااستفاده فقط پیچیدگی و سطح نگهداری ایجاد می‌کند؛ بنابراین در این مرحله تغییر اجرایی در PHP اعمال نشد.

### گام لازم برای ادامه

پس از تأیید و آماده‌سازی تغییر حداقلی میزبان، باید یک فایل تنظیمات غیرمحرمانه و read-only برای endpoint/CA/key name و یک mount مجزای read-only برای token sink در اختیار PHP قرار گیرد؛ سپس host bootstrap باید factory را با `VaultTokenFileProvider`، `VaultTransitClient` و `VaultTransitKmsKeyEncryptionService` بسازد و hook را قبل از اجرای route ثبت کند. Token فقط از فایل sink خوانده می‌شود و هرگز در source، ENV، `.env`، log یا پاسخ API قرار نمی‌گیرد.

تا آن زمان:
- KMS واقعی BLOCKED باقی می‌ماند و مسیرهای ثبت credential/Create در محیط عملیاتی نباید فعال شوند.
- هیچ تغییری در میزبان، شبکه، Compose، Vault، token، policy، mount، CRM runtime، Sandbox، DB، Worker یا Production انجام نشده است.
- هیچ CI جدیدی با این اصلاحیه ادعا نمی‌شود.
- PR #2 همچنان OPEN / DRAFT / NOT MERGED باقی می‌ماند.



## اصلاحیه #39 — سخت‌گیری مجوز فایل Vault Agent token sink — 2026-12-18

### تغییر سورس
- در `api/payping/Security/VaultTokenFileProvider.php` شرط مجوز فایل سخت‌گیرانه‌تر شد: هرگونه permission برای group یا other رد می‌شود؛ فقط مجوزهای مالک فایل مجاز است (الگوی معمول sink برابر 0600).
- علت: token هویت workload نباید حتی به کاربران/پردازه‌های دیگر همان گروه یا سایر کاربران کانتینر قابل‌خواندن باشد.
- در `tests/payping/verify-vault-token-file-provider.php` آزمون مستقل برای رد مجوز group-readable با حالت 0640 اضافه شد؛ تعداد assertionها از 8 به 9 رسید.
- این تغییر همچنان token را فقط از فایل sink می‌خواند؛ هیچ token یا secret وارد source، ENV یا log نشده است.

### اعتبارسنجی
- Commit تغییر provider: `f5448e309754f398092defa46f43fbf471179666`
- Commit آزمون: `a1cbc6ba9621cb7dc2e7b17bc612d924984a2b91`
- GitHub Actions push run #351 و pull_request run #352 برای HEAD فوق آغاز شده‌اند؛ نتیجه نهایی تا زمان ثبت این اصلاحیه هنوز در دست انتظار است و PASS ادعا نمی‌شود.

### مرز اجرا
- فقط دو فایل سورس/تست در شاخه `assistant/row-4-secure-secrets` تغییر کردند.
- هیچ تغییری در میزبان، Vault، Docker، شبکه، Compose، token، policy، mount، CRM runtime، Sandbox، DB، Worker یا Production انجام نشده است.
- PR #2 همچنان Draft و ادغام‌نشده است.



## اصلاحیه #40 — نتیجه CI برای تغییر مجوز token sink — 2026-12-18

- GitHub Actions run #352 (رویداد pull_request، شناسه `50249241105`) برای commit کد `a1cbc6ba9621cb7dc2e7b17bc612d924984a2b91` با وضعیت `completed / success` پایان یافت.
- Job اصلی `php-and-mysql` موفق شد؛ از جمله مرحله `Vault token file provider contract` که آزمون جدید 9-assertion را اجرا می‌کند.
- این نتیجه، تغییر کد و آزمون را روی همان commit تأیید می‌کند؛ اتصال واقعی به Vault یا عملکرد live Wrap/Unwrap را تأیید نمی‌کند.
- پس از commit کد، اصلاحیه مستندات #39 با commit `f36a8abf2cf51f539f543a3a1204b8e78c16af82` ثبت شد. اجرای CI برای HEAD مستنداتی جداگانه است و تا زمان این ثبت هنوز در حال اجرا بود؛ نتیجه run #352 به آن تعمیم داده نمی‌شود.
- PR #2 همچنان OPEN / DRAFT / NOT MERGED است.



## اصلاحیه #41 — اتصال KmsRuntime به تنظیمات غیرمحرمانه میزبان — 2026-12-18

### تغییر سورس
- `KmsRuntime::service()` دیگر به hook تعریف‌نشده `karasani_payping_kms_key_service()` وابسته نیست.
- Runtime اکنون مستقیماً `VaultTokenFileProvider`، `VaultTransitClient` و `VaultTransitKmsKeyEncryptionService` را از چهار مقدار غیرمحرمانه process config می‌سازد:
  - `PAYPING_VAULT_ADDR`
  - `PAYPING_VAULT_CA_FILE`
  - `PAYPING_VAULT_TOKEN_FILE` (فقط مسیر فایل؛ نه مقدار token)
  - `PAYPING_VAULT_TRANSIT_KEY`
- اگر هر مقدار خالی/غایب باشد، یا endpoint غیر HTTPS باشد، runtime fail-closed می‌کند.
- تست `tests/payping/verify-kms-runtime-wiring.php` اضافه و در workflow CI ثبت شد: نبود config، ساخت adapter با config معتبر و رد endpoint غیر TLS را بررسی می‌کند.
- راهنمای `docs/payping/VAULT-RUNTIME-CONFIG.md` الزامات و نمونه مقادیر غیرمحرمانه را مستند می‌کند. Token واقعی همچنان فقط از sink file خوانده می‌شود و نباید در `.env` یا ENV قرار گیرد.

### اصلاح نتیجه‌گیری قبلی
- اصلاحیه #38 می‌گفت factory میزبان باید hook را پیش از route ثبت کند. این نیاز اکنون در سورس حذف شده است؛ host دیگر به تعریف آن تابع نیاز ندارد.
- مانع شبکه و mount پابرجاست: طبق شواهد Docker، PHP و Vault شبکه مشترک ندارند و CA/token sink در PHP mount نشده‌اند. بنابراین ساخت adapter در سورس به معنی اتصال زنده نیست؛ runtime تا زمان فراهم‌شدن مقادیر و mountهای واقعی fail-closed خواهد ماند.
- مثال آدرس/مسیر در سند runtime صرفاً نمونه است و نباید بدون بررسی Compose فعال در میزبان کپی شود.

### مرز اجرا
- فقط سورس، تست، workflow و مستندات شاخه GitHub تغییر کردند.
- هیچ تغییری در میزبان، Docker، Vault، شبکه، Compose، token، policy، mount، CRM runtime، Sandbox، DB، Worker یا Production انجام نشده است.
- CI برای commitهای جدید باید جداگانه بررسی شود؛ نتیجه runهای قبلی به این تغییرات تعمیم داده نمی‌شود.
- PR #2 همچنان OPEN / DRAFT / NOT MERGED است.


## اصلاحیه #42 — اثبات اجرای موفق GitHub Actions روی APP Host — 2026-12-18

### اتصال Runner و اجرای واقعی
- برای رفع وابستگی به اجرای دستی دستورات، workflow میزبان به trigger محدود push روی شاخه assistant/row-4-secure-secrets و فقط هنگام تغییر فایل خودش مجهز شد؛ workflow_dispatch نیز حفظ شد.
- Commit فعال‌سازی: 8300bc21abc93bc0f0fe1152a12afe25fba779f2.
- GitHub Actions run شماره 1، شناسه 50253002098، workflow با نام Vault host preflight، روی Runner اختصاصی karasani-app-01-vault-preflight و machine karasani-app-01 اجرا شد.
- نتیجه: completed / success. Job preflight و step اجرای فرمان هر دو موفق بودند.
- فرمان از طریق GitHub Actions اجرا شد: sudo -n /usr/local/sbin/karasani-payping-vault-connect preflight. بنابراین مسیر GitHub → self-hosted Runner → APP Host عملاً اثبات شده است.
- Workflow فقط entrypoint ثابت و root-owned را با آرگومان ثابت preflight فراخوانی می‌کند؛ checkout سورس یا اجرای کد PR روی host انجام نمی‌شود.

### شواهد زنده میزبان از گزارش workflow
- PHP container: karasanicrm-php، وضعیت running، image local/karasanicrm-php:8.3.6، Compose project/service برابر karasanicrm/php.
- شبکه‌های PHP: karasanicrm_backend و karasanicrm_egress.
- Vault container: karasani-vault، وضعیت running، image hashicorp/vault:2.2.2، شبکه فقط karasani-vault-internal.
- SHARED_DOCKER_NETWORK=NO.
- Mountهای PHP شامل source، .env، logs، private، invoices و uploads هستند؛ CA گواهی Vault و token sink در mountهای PHP دیده نشدند.
- Vault دارای CA و server certificate/key mount است؛ گزارش فقط مقصد و mode را ثبت می‌کند و محتوای فایل‌ها را نمی‌خواند.

### تصمیم ایمنی و مرز تغییر
- Runner bridge اکنون عملیاتی و آزموده‌شده است؛ از این پس preflightهای ثابت را می‌توان از GitHub Actions اجرا کرد، بدون درخواست اجرای دستی از کاربر.
- با این حال، PHP شناسایی‌شده عضو Compose project karasanicrm است و شواهد این preflight ثابت نمی‌کند که این سرویس Sandbox مستقل است. بنابراین اتصال آن به شبکه Vault، افزودن CA/token mounts یا تغییر Compose فعلاً اجرا نشد تا احتمال تغییر ناخواسته محیط فعال/Production حذف شود.
- هیچ تغییری در Docker network، Compose، Vault، token، policy، mount، CRM runtime، DB، Worker یا Production انجام نشده است. فقط فایل workflow در شاخه GitHub تغییر کرده است.
- PR #2 همچنان OPEN / DRAFT / NOT MERGED است؛ main تغییر نکرده است.
- اجرای موفق preflight فقط اتصال Runner و مشاهده metadata میزبان را اثبات می‌کند؛ اتصال واقعی PHP به Vault، TLS، token policy و Transit wrap/unwrap هنوز اثبات نشده‌اند.


## اصلاحیه #43 — تطبیق بسته Sandbox تحویلی با شواهد زنده Runner — 2026-12-18

- بسته `PAYPING-SANDBOX-FULL-20261211-140421.tar.gz` در مکالمه موجود و محتوای آن به‌صورت محلی بررسی شد؛ timestamp بسته 2026-12-11 است و به‌تنهایی وضعیت زنده امروز را اثبات نمی‌کند.
- بسته، مسیر Sandbox را ` /opt/karasani/staging/payping-crm-app-sbx-20261210/app-v05-core-integrated-20261210 ` ثبت می‌کند.
- در snapshot مورخ 2026-12-11، کانتینر `payping-callback-http-test-20261210` به‌صورت read-only مسیر Sandbox فوق را روی `/work` mount کرده و به شبکه `kcrm_payping_sbx_clean_net_20261210` وصل بوده است؛ کانتینر `kcrm-payping-sbx-mysql-clean-20261210` نیز روی همان شبکه بوده است.
- این شواهد تاریخی نشان می‌دهند Sandbox مستقل از سرویس Compose اصلی `karasanicrm` طراحی شده بوده است؛ اما چون تاریخ snapshot قدیمی است، قبل از هر اتصال یا deploy باید وجود و mount و شبکه فعلی آن زنده تأیید شود.
- اجرای موفق Runner در اصلاحیه #42 فقط دو کانتینر `karasanicrm-php` و `karasani-vault` را inspect کرد و شبکه مشترک نداشتند. preflight فعلی هنوز اطلاعات زنده کانتینر `payping-callback-http-test-20261210` و مسیر Sandbox را جمع‌آوری نکرده است.
- Workflow توسعه یافت تا مسیر Sandbox ثبت‌شده را بدون sudo و فقط‌خواندنی بررسی کند؛ commitهای 2649c68 و 606693a. اجرای این نسخه توسعه‌یافته هنوز تأیید نشده و هیچ نتیجه‌ای برای وجود فعلی Sandbox ادعا نمی‌شود.
- محدودیت اجرایی: دسترسی sudo فعلی Runner فقط به فرمان ثابت `karasani-payping-vault-connect preflight` محدود است. این محدودیت عمداً مانع اجرای دستورات عمومی root است. برای توسعه inventory root-only یا تغییر شبکه/Compose باید entrypoint ثابت و allowlist جدید، با بررسی امنیتی و محدودیت به عملیات مشخص، نصب شود؛ دور زدن این مرز مجاز نیست.
- هیچ تغییر شبکه، Compose، mount، Vault، CRM runtime، DB، Worker یا Production انجام نشده است. PR #2 همچنان Draft و merge نشده است.
