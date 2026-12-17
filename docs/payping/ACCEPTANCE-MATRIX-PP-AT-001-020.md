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
| PP-AT-007 | تخصیص نسخه هم‌زمان | دو اتصال هم‌زمان version تکراری نگیرند | PASS | CI run 49988915385؛ دو PHP process مستقل و دو PDO/MySQL connection، نسخه‌های ۳ و ۴ بدون تکرار؛ دو commit جداگانه Vault |
| PP-AT-008 | نقش مجاز تنظیمات | manager Tenant مجاز؛ نقش‌های دیگر رد | PASS محدود (HTTP/JWT + auth helper) | CI run 50001135338 و 49989171777؛ endpoint واقعی از api/index.php با JWT امضاشده manager پاسخ 200 داد؛ supervisor پاسخ 403 گرفت؛ آزمون helper نقش‌های دیگر را نیز رد کرده است. این آزمون، همه نقش‌ها را از مسیر HTTP جداگانه پوشش نمی‌دهد |
| PP-AT-009 | دسترسی cross-tenant API | JWT Tenant A نتواند Tenant B را بخواند/تغییر دهد | PASS محدود (HTTP/JWT + route scope) | CI run 50001135338 و 49999240553؛ درخواست HTTP با JWT متعلق به Tenant 1 و query جعلی company_id=2 فقط metadata Tenant 1 را دید؛ DELETE فقط Tenant 1 را تغییر داد. پوشش به endpoint secrets محدود است |
| PP-AT-010 | عدم نشت secret | response/log/error و trace فاقد token و key material باشند | PASS محدود (GET/PUT HTTP + server error log) | CI run 50001135338؛ پاسخ GET فقط metadata را برگرداند؛ PUT با KMS provision نشده پاسخ عمومی 503 داد؛ token آزمایشی در پاسخ HTTP و server error log دیده نشد. سایر مسیرهای log/trace و کل سامانه هنوز ممیزی جامع نشده‌اند |
| PP-AT-011 | Create موفق | یک attempt رزرو و یک لینک معتبر برگردد | PASS محدود (آفلاین سرویس) | CI run 49978320884؛ Fake Transport + repository حافظه‌ای؛ HTTP/DB/Provider واقعی نیست |
| PP-AT-012 | Create idempotency | همان key همان attempt را برگرداند و Create دوم انجام نشود | PASS محدود (آفلاین سرویس) | CI run 49978320884؛ replay بدون تماس دوم Create |
| PP-AT-013 | Create timeout مبهم | reservation فعال بماند؛ Create تکرار نشود | PASS محدود (آفلاین سرویس) | CI run 49978320884؛ timeout مبهم به manual_review و بدون retry |
| PP-AT-014 | callback معتبر | callback فقط صف Verify را بسازد؛ سند مالی نسازد | PASS محدود (آفلاین سرویس) | CI run 49980840094؛ Fake Repository/Parser؛ route و PDO واقعی نیست |
| PP-AT-015 | callback تکراری | duplicate بدون side-effect تکراری acknowledge شود | PASS محدود (آفلاین سرویس) | CI run 49980840094؛ duplicate بدون queue دوم؛ route و PDO واقعی نیست |
| PP-AT-016 | Verify ناموفق/مبهم | پرداخت نهایی نشود و برای retry/review بماند | PASS محدود (آفلاین سرویس) | CI run 49980840094؛ retry transport/502/exception، secret failure، amount mismatch و 409 بدون callback معتبر |
| PP-AT-017 | Verify موفق | allocation، settlement و journal اتمیک و یک‌بار ثبت شوند | PASS محدود (MySQL integration) | CI run 49981184036؛ ۱۵ assertion Finalizer DB؛ Verify Worker تا PDO Finalizer در یک E2E واحد متصل نشده |
| PP-AT-018 | سقف مانده/وصول مجدد | پرداخت بیش از مانده و دریافت دوباره مسدود شود | PASS محدود (MySQL integration) | CI run 49981184036؛ ۱۳ assertion actual manual route + PayPing finalizer؛ interleaving ترتیبی، نه رقابت هم‌زمان Create |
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
1. ممیزی جامع log/trace در کل سامانه و گسترش تست HTTP/ACL به نقش‌ها و روش‌های باقی‌مانده.
2. تست concurrency با چند PDO connection و دو process.
3. تست MySQL/PDO واقعی برای Initiation و endpoint route؛ تست فعلی Initiation در حافظه است.
4. تست Callback/Verify و Finalizer با Fake Transport و DB.
5. KMS/HSM واقعی و recovery.
6. Sandbox واقعی فقط پس از مجوز صریح و با credential اختصاصی Sandbox.


## به‌روزرسانی شواهد — commit `c4540d8f5187e85b58734e65a22cf2f80067efb9`
- [Push run 49980832397](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49980832397) و [PR run 49980840094](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49980840094) هر دو Success.
- Job شامل PHP lint، CORS preflight، Payment Initiation (۵ سناریو)، Callback/Verify flow (۱۰ assertion رفتاری)، Verify retry (۴ حالت) و Tenant Secret Vault (۱۰ assertion MySQL) بود.
- اجرای commit `c4540d8f5187e85b58734e65a22cf2f80067efb9` با Push و PR هر دو Success شد؛ لاگ، ۱۰ assertion رفتاری Callback/Verify را PASS ثبت کرد.
- PASS محدود PP-AT-014 تا 016 فقط آزمون سرویس با Fake Transport/Repository است؛ به معنی تست HTTP route، PDO integration یا Sandbox نیست.

## دروازه‌های باز (همچنان الزامی)
1. PP-AT-007: تخصیص version هم‌زمان با چند اتصال/فرآیند مستقل.
2. PP-AT-008/009: تست واقعی HTTP/ACL و جداسازی Tenant؛ تطبیق نقش `manager` با «مدیرکل» مصوب.
3. PP-AT-010: تست عدم نشت secret در response/log/error/trace.
4. PP-AT-017/018: MySQL/PDO یکپارچه برای Finalizer اتمیک، مانده، وصول دستی و جلوگیری از دوباره‌وصول.
5. PP-AT-019: اثبات وضعیت خاموش Worker در runtime/cron محیط هدف.
6. PP-AT-020: KMS/HSM واقعی، backup/restore و recovery.
7. E2E واقعی PayPing Sandbox فقط پس از مجوز صریح و credential اختصاصی Sandbox.


## شواهد MySQL ردیف ۵ — HEAD `35fa44c7d6bde68d5755e69562c0cb2bc46505b0`
- [Push run 49981175742](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49981175742) و [PR run 49981184036](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49981184036) هر دو Success.
- `verify-finalizer-mysql.php`: ۱۵ assertion PASS؛ شامل atomic rollback، replay، partial payment، overpayment و tenant isolation.
- `verify-manual-route-finalizer-mysql.php`: ۱۳ assertion PASS؛ شامل actual manual settlement route، manual-first/PayPing-first و جلوگیری از over-collection.
- این دو مورد PASS محدودند؛ جایگزین E2E کامل Verify Worker + PDO + Provider Sandbox نیستند.

## وضعیت شمارشی ماتریس
- PASS کامل: ۷ مورد (PP-AT-001..007).
- PASS محدود: ۱۱ مورد (PP-AT-008..018).
- NOT RUN: ۱ مورد (PP-AT-019).
- BLOCKED: ۱ مورد (PP-AT-020).
- جمع: ۲۰ مورد؛ ۷ + ۱۱ + ۱ + ۱ = ۲۰.

## اصلاحیه شواهد صف پیامک — HEAD c3b598b
- CI run [49996439927](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49996439927) با نتیجه SUCCESS؛ هر ۱۹ مرحله اصلی workflow موفق شدند.
- تست Migration 005/006 در MySQL، یکتایی (company_id, order_id)، قرنطینه‌کردن رکورد processing قدیمی در manual_review و وجود ستون‌های outbox را بررسی کرد.
- تست دو اتصال مستقل MySQL، رفتار FOR UPDATE SKIP LOCKED را بررسی کرد تا اتصال دوم بتواند ردیف بعدی را claim کند؛ Lease منقضی‌شده در processing/payment_pending نیز به manual_review منتقل شد.
- تست قرارداد Worker، enqueue بدون تماس شبکه، cash/confirmed eligibility و feature gate خاموش پیش‌فرض را بررسی کرد.
- این شواهد، تست‌های صف و claim را در CI تأیید می‌کنند؛ PP-AT-019 همچنان NOT RUN است، چون وضعیت runtime/Cron در محیط هدف بررسی نشده است.
- Homa helper تنظیمات homa_enabled، homa_token و سایر تنظیمات ارسال را از system_settings سراسری می‌خواند. این CI معماری global Homa را تغییر نداده و هیچ پیامک واقعی ارسال نکرده است.
- Worker و tenant opt-in همچنان خاموش هستند؛ Sandbox/Production اجرا نشده است.


## شواهد جدید — آزمون هم‌زمانی PP-AT-007
- HEAD: `2dea24f3a094be8e4d1496841e77aa9c6510e8be`.
- [Push run 49988903704](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49988903704) و [PR run 49988915385](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49988915385)، هر دو Success.
- تست MySQL دو process مستقل PHP را با دو اتصال PDO هم‌زمان اجرا کرد؛ هر دو rotation commit شدند و versionهای ۳ و ۴ بدون تکرار تخصیص یافتند. دو assertion جدید PASS شدند.
- این شواهد PP-AT-007 را می‌بندد؛ به HTTP/ACL، KMS واقعی یا recovery تعمیم داده نمی‌شود.


## شواهد جدید — آزمون ACL نقش PP-AT-008
- HEAD: `aeb3cb1d44b7d754bf4ce1b870d99dedf70a9f4a`.
- [Push run 49989164835](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49989164835) و [PR run 49989171777](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49989171777) هر دو Success.
- تست جدید `verify-tenant-secret-auth-helper.php` تابع واقعی `require_role()` را با JWT امضاشده در processهای مستقل اجرا می‌کند: manager پذیرفته شد و پنج نقش دیگر رد شدند.
- این نتیجه فقط ACL helper را ثابت می‌کند؛ تست route HTTP، tenant cid و دسترسی cross-tenant همچنان باز است.


## شواهد جدید — endpoint وضعیت پرداخت سفارش (ردیف ۶)
- HEAD: `6d18cadf4faaaf1712f394cafc53c933276b2387`.
- [Push run 49989796784](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49989796784) و [PR run 49989804448](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49989804448)، هر دو Success.
- مسیر فقط‌خواندنی `GET /api/payping/order/{order_id}/status` اضافه شد. Tenant از JWT گرفته می‌شود؛ visitor فقط سفارش خودش و driver فقط سفارشی را می‌بیند که به مسیر خودش تخصیص یافته؛ نقش‌های مالی/مدیریتی مجازند.
- خروجی شامل مبلغ فاکتور، وصول‌شده، مانده، رزروهای فعال و ۱۰ تلاش اخیر PayPing است؛ هیچ token، secretRef یا redirect URL برنمی‌گرداند. پنج assertion قراردادی جدید PASS شده‌اند.
- این بخش صرفاً endpoint خواندن وضعیت است؛ UI راننده/حسابداری، انتخاب کارت‌خوان/لینک، مقصد شماره مستقل و endpoint ساخت لینک برای راننده هنوز پیاده نشده‌اند. PP-AT-017/018 مربوط به finalizer قبلی است و از این تست route نتیجه‌گیری نمی‌شود.


## ردیف ۶ — اتصال اولیه پنل راننده به وضعیت پرداخت
- در شیت تحویل راننده، وضعیت پرداخت از endpoint tenant-scoped خوانده می‌شود و مانده قابل پرداخت نمایش داده می‌شود.
- اگر سفارش تسویه شده باشد، رزرو فعال PayPing داشته باشد، یا بررسی وضعیت به هر دلیل ناموفق باشد، انتخاب روش وصول دستی غیرفعال می‌شود؛ ثبت خود تحویل کالا همچنان ممکن است.
- پیش از ارسال ثبت تحویل، وضعیت پرداخت دوباره خوانده می‌شود تا پنجرهٔ زمانی وصول مجدد کوچک‌تر شود؛ در وضعیت نامطمئن، مبلغ وصولی به صفر برگردانده می‌شود.
- این کنترل در UI راننده است و به‌تنهایی تضمین race-free سمت سرور نیست؛ آزمون HTTP مرورگر/DB و کنترل تراکنشی server-side هنوز لازم است. شماره مقصد مستقل، ایجاد لینک توسط راننده و اتصال پنل حسابداری نیز باز هستند.
- این تغییر تا اجرای CI جدید هنوز تأییدشده محسوب نمی‌شود.


## اصلاحیه وضعیت Routeهای Tenant Secret — 2026-12-17

- HEAD تست‌شده: `1c7593d1bc3c5f577805a93bf6305af63085ea26`.
- Push CI [49999240553](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/49999240553) completed/success؛ تست جدید route با MySQL ایزوله نیز موفق شد.
- `verify-tenant-secret-route-mysql.php` شش assertion اجرایی را PASS کرد: GET واقعی route و metadata برای Tenant JWT، بی‌اثر بودن company_id جعلی در ورودی، عدم نمایش secret/vault material در پاسخ GET، رد نقش supervisor، و DELETE فقط برای Tenant احراز‌شده بدون تغییر تنظیمات Tenant دیگر.
- PP-AT-008 از «PASS محدود (auth helper)» به «PASS محدود (JWT role helper + route execution)» ارتقا یافت؛ هنوز تست HTTP واقعی از طریق web server و integration با auth middleware کامل اجرا نشده است.
- PP-AT-009 از NOT RUN به «PASS محدود (route-level tenant scope)» ارتقا یافت؛ آزمون از subprocess با claimهای احراز‌شده استفاده می‌کند و ثابت نمی‌کند حمله HTTP end-to-end با JWT واقعی در وب‌سرور مسدود می‌شود.
- PP-AT-010 از NOT RUN به «PASS محدود (GET response metadata only)» ارتقا یافت؛ پاسخ GET از token، ciphertext، wrapped DEK، auth tag و secretRef خالی است. بررسی جامع log/error/trace و تمام مسیرهای PUT/DELETE همچنان باز است.
- شمارش به‌روز در زمان ثبت این اصلاحیه: PASS کامل ۷؛ PASS محدود ۱۱ (PP-AT-008..018)؛ NOT RUN ۱ (PP-AT-019)؛ BLOCKED ۱ (PP-AT-020). جمع دقیق ۲۰ مورد است.
- Push run موفق به‌تنهایی نتیجه PR workflow را ثابت نمی‌کند؛ PR-triggered run `49999248501` در زمان ثبت این اصلاحیه هنوز در حال اجرا بود.


## اصلاحیه شمارش و جدول PP-AT-009/010 — 2026-12-17
- جدول اصلی PP-AT-009 به PASS محدود (route-level tenant scope) و PP-AT-010 به PASS محدود (GET response metadata only) اصلاح شد؛ هر دو بر اساس شش assertion route-level موفق در CI run 49999240553.
- شمارش نهایی ماتریس ۲۰ مورد است: ۷ PASS کامل، ۱۱ PASS محدود، ۱ NOT RUN (PP-AT-019)، ۱ BLOCKED (PP-AT-020). شمارش قبلی ۷+۱۲+۱+۱ اشتباه و جمع آن ۲۱ بود؛ اصلاح شد.
- PASS محدود برای PP-AT-009 اثبات HTTP واقعی از طریق JWT middleware نیست. PASS محدود PP-AT-010 فقط پاسخ GET را پوشش می‌دهد، نه همه log/error/trace یا همه عملیات.


## اصلاحیه آزمون HTTP/JWT تنظیمات محرمانه — HEAD 44cf432e
- Push CI [50001129416](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/50001129416) و PR CI [50001135338](https://github.com/karasaniarman-hub/karasani-payping-crm/actions/runs/50001135338)، هر دو Success.
- تست `verify-tenant-secret-http-mysql.php` از مسیر واقعی `api/index.php` و PHP built-in HTTP server با JWT امضاشده و MySQL ایزوله اجرا شد؛ ۱۰ assertion موفق: عدم توکن، JWT نامعتبر، manager مجاز، tenant scope با query جعلی، metadata-only GET، رد supervisor، fail-closed بودن PUT در نبود KMS، عدم بازتاب token در پاسخ و server error log، DELETE و عدم تغییر Tenant دیگر.
- PP-AT-008/009/010 در جدول بالا بر اساس همین دامنه به‌روزرسانی شدند و همچنان PASS محدود هستند؛ این شواهد، ممیزی کامل تمام log/traceها، KMS واقعی، Sandbox یا Production را ثابت نمی‌کنند.
