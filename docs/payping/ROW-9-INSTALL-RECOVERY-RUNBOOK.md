# Runbook نصب، مهاجرت، بازیابی و تحویل — PayPing CRM

**وضعیت:** پیش‌نویس اجرایی؛ هیچ محیط واقعی با این سند تغییر داده نشده است.  
**دامنه:** ردیف ۹؛ فقط آماده‌سازی توسعه/آزمون ایزوله.

## 1. اصل جداسازی محیط
- Development/CI، Sandbox و Production باید credential، DB، KMS key، callback URL و log مستقل داشته باشند.
- CI فقط fixture مصنوعی و Fake KMS دارد؛ هیچ کلید PayPing یا KMS واقعی وارد CI نمی‌شود.
- Sandbox واقعی فقط با تأیید جداگانه، دسترسی مشخص و برنامه تست محدود قابل استفاده است.
- Production و Worker خارج از این runbook تا زمان مجوز صریح باقی می‌مانند.

## 2. پیش‌نیازهای نصب
- PHP 8.3+ با PDO MySQL، OpenSSL، Sodium و cURL.
- MySQL 8.0+ با InnoDB و پشتیبانی از CHECK constraints.
- HTTPS معتبر برای callback و endpointهای اپ.
- ساعت سرور همگام با NTP؛ زمان‌های داخلی تراکنش UTC ذخیره شوند.
- KMS/HSM سازمانی با workload identity، key policy محدود و audit trail.
- مجوزهای فایل و شبکه حداقلی؛ web root نباید به dump، env، backup یا log دسترسی مستقیم داشته باشد.
- نسخه کد، migrationها و schema باید دقیقاً با هم تطبیق داشته باشند.

## 3. Preflight قبل از هر migration
1. تأیید نام محیط و شناسه DB؛ هرگز از نام یا credential محیط دیگر استفاده نشود.
2. ثبت commit SHA، نسخه PHP/MySQL، migrationهای اعمال‌شده و وضعیت Worker.
3. بررسی وجود جداول پایه و نوع کلیدهای خارجی با information_schema.
4. بررسی وجود دقیقاً یک ردیف تنظیمات provider برای هر Tenant و نبود token خام در ستون‌ها.
5. بررسی فضای دیسک، backup سالم و امکان restore در DB جدا.
6. بررسی KMS availability و مجوز workload identity با عملیات غیرتولیدی.
7. بررسی اینکه Worker خاموش است و cron/supervisor هیچ job PayPing را اجرا نمی‌کند.
8. اجرای dry-run و بازبینی SQL؛ در صورت هر اختلاف schema، توقف و اصلاح migration.

## 4. اعمال migration
- migrationها به ترتیب نسخه و روی clone ایزوله اجرا شوند.
- قبل از DDL backup سازگار گرفته شود؛ snapshot فایل به‌تنهایی backup عملیاتی محسوب نمی‌شود.
- migration 004 فقط جدول Vault را می‌سازد و به جدول موجود tenant_payment_provider_settings متکی است.
- migration 005 جدول claim یکتای پیامک لینک PayPing پس از تأیید سفارش را می‌سازد؛ قبل از فعال‌کردن گزینه tenant باید این migration روی DB همان محیط اعمال و schema بررسی شود.
- بعد از migration، کنترل FK به companies، unique keyهای Tenant/provider/version، طول ciphertext و نبود plaintext انجام شود.
- هیچ dump یا backup حاوی داده واقعی به GitHub یا CI منتقل نشود.
- migration روی Sandbox/Production تا تأیید و برنامه مجزا اجرا نمی‌شود.

## 5. Health checks
- DB اتصال و InnoDB transaction را برقرار کند.
- schema version با نسخه کد برابر باشد.
- KMS از workload مجاز پاسخ دهد؛ عدم دسترسی باید fail-closed باشد.
- یک DEK آزمایشی غیرحساس در محیط تست wrap/unwrap شود؛ هیچ PayPing Create در health check انجام نشود.
- وضعیت provider فقط metadata برگرداند و secret/ciphertext/wrapped DEK را نمایش ندهد.
- callback endpoint فقط HTTPS، اندازه و content-type مجاز را بپذیرد.
- Verify Worker به‌صورت پیش‌فرض disabled باشد؛ health check نباید آن را روشن کند.

## 6. Backup و بازیابی
- backup دیتابیس به‌تنهایی برای بازیابی Vault کافی نیست؛ نسخه KMS key و policy دسترسی نیز باید قابل بازیابی باشد.
- نگهداری و بازیابی KMS key مطابق سیاست سازمان و جدای از backup دیتابیس باشد.
- restore ابتدا در محیط جداگانه انجام شود؛ سپس دسترسی workload identity، unwrap یک رکورد آزمایشی و tenant isolation بررسی شود.
- در صورت KMS key loss یا permission failure، secretها غیرقابل استفاده فرض شوند؛ به plaintext، ENV fallback یا کلید ثابت برنگردید.
- log بازیابی باید زمان، نسخه کد/schema، شناسه key و نتیجه را ثبت کند؛ هرگز DEK یا token را ثبت نکند.

## 7. Rollback
- rollback کد و rollback DB دو عملیات مستقل‌اند.
- قبل از اجرای migration، rollback script و اثر آن روی نسخه‌های secret بررسی شود.
- حذف جدول Vault یا نسخه‌های کلید، rollback پیش‌فرض نیست؛ ممکن است داده غیرقابل بازیابی را حذف کند.
- اگر migration ساختاری برگشت‌ناپذیر یا داده‌دار شد، به‌جای DROP خودکار، forward-fix یا restore کنترل‌شده استفاده شود.
- هنگام rollback، provider غیرفعال بماند و هر attempt مبهم/رزروشده برای بررسی مالی حفظ شود.
- هیچ rollbackی نباید settlement، journal یا پرداخت تأییدشده را حذف یا معکوس کند.

## 8. فعال‌سازی مرحله‌ای
1. تکمیل Row 4 و تأیید KMS/ACL.
2. تست Create/Callback/Verify با transport شبیه‌سازی‌شده و DB ایزوله.
3. اجرای PP-AT-001 تا PP-AT-020 با evidence.
4. تأیید مجزای Sandbox واقعی و انجام تست کم‌ریسک با credential مخصوص Sandbox.
5. بازبینی مالی و امنیتی و امضای گزارش تحویل.
6. مجوز جداگانه برای merge، deployment، Worker و Production؛ هرکدام تصمیم مستقل‌اند.

## 9. بسته تحویل
- commit SHA و branch، migration version و checksum artifact.
- ماتریس تست با وضعیت PASS/FAIL/BLOCKED و لینک runها.
- تنظیمات وابستگی‌ها بدون مقادیر secret.
- راهنمای provision/rotation/recovery KMS.
- نقشه callback، Verify retry، صف Worker و روش توقف اضطراری.
- روش backup/restore/rollback آزموده‌شده.
- فهرست موارد باز و مالک هر مانع.
- تأییدیه‌های جداگانه محیطی و انتشار.

## 10. پیامک لینک پرداخت پس از تأیید سفارش
- گزینه tenant به‌صورت پیش‌فرض خاموش است؛ فعال‌سازی آن نیازمند نصب migration 005 است.
- فقط سفارش نقدی با وضعیت confirmed وارد جریان می‌شود؛ سفارش‌های چکی، اعتباری و امانی از این جریان خارج‌اند.
- claim یکتا بر اساس company_id/order_id قبل از PayPing Create و ارسال Homa درج می‌شود. تکرار تأیید، Create یا SMS را تکرار نمی‌کند.
- وضعیت‌های processing/payment_pending/sent/failed/unknown/manual_review/skipped نگهداری می‌شوند؛ نتیجه مبهم به‌صورت خودکار replay نمی‌شود و بررسی دستی لازم دارد.
- ارسال در همان درخواست تأیید ولی بعد از ثبت وضعیت سفارش و حواله انبار اجرا می‌شود؛ خطا وضعیت سفارش را rollback نمی‌کند، اما ممکن است پاسخ HTTP را تا timeout سرویس‌های خارجی به تأخیر بیندازد.
- اجرای واقعی PayPing/Homa، KMS و نصب migration 005 در Sandbox هنوز انجام نشده است. گزینه را تا نصب migration و تست محیطی خاموش نگه دارید.

## 11. مواردی که هنوز آزموده نشده‌اند
- Provision و recovery واقعی KMS/HSM.
- Migration روی Sandbox واقعی.
- Restore Vault به‌همراه KMS در محیط بازیابی.
- End-to-end PayPing Sandbox Create/Callback/Verify.
- زمان‌بندی SMS و timezone واقعی Tenant.
- UI راننده و پنل حسابداری در اپ واقعی.
- فعال‌سازی Worker، deployment و Production؛ هیچ‌کدام مجاز یا انجام‌شده نیستند.
