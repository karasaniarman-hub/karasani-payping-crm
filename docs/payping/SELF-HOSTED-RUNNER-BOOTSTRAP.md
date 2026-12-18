# محدودسازی Runner اختصاصی برای بررسی اتصال Vault

## تصمیم امنیتی

برای این پروژه Runner دائمی با دسترسی Docker group یا Root توصیه نمی‌شود. هر Workflow که روی Runner اجرا شود عملاً می‌تواند به سطح دسترسی همان حساب برسد؛ عضویت در گروه `docker` نیز عملاً دسترسی بسیار بالایی می‌دهد.

راه کم‌ریسک‌تر برای میزبان فعلی:

1. Runner با حساب غیرممتاز و فقط برچسب اختصاصی `karasani-sandbox` نصب شود.
2. Runner فقط Workflowهای همین مخزن را اجرا کند؛ اجرای pull requestهای fork و کدهای تأییدنشده روی آن ممنوع باشد.
3. Runner عضو گروه `docker` نشود و هیچ کلید SSH، توکن Vault یا فایل محرمانه‌ای در محیط runner قرار نگیرد.
4. تنها مجوز ممتاز، اجرای یک اسکریپت root-owned و ثابت برای عملیات مشخص باشد؛ نه shell عمومی و نه `docker` یا `docker compose` آزاد.
5. شروع کار فقط با preflight خواندنی باشد. هر تغییر شبکه، Compose، mount یا Vault پس از مشاهده خروجی preflight و ساخت تغییر دقیق و قابل بازگشت انجام شود.

## راه‌اندازی یک‌باره

این مراحل باید توسط مدیر میزبان در APP Host انجام شوند؛ از راه دور در دسترس این اتصال GitHub نیست.

1. در GitHub مخزن `karasaniarman-hub/karasani-payping-crm` را باز کنید: Settings → Actions → Runners → New self-hosted runner.
2. Linux و معماری واقعی میزبان را انتخاب کنید. دستورات نصب رسمی همان صفحه را روی میزبان اجرا کنید. Registration token کوتاه‌عمر است؛ آن را در چت، Issue، فایل مخزن یا log قرار ندهید.
3. Runner را با حساب اختصاصی غیر root نصب کنید و برچسب اختصاصی `karasani-sandbox` به آن بدهید. Runner را به‌صورت سرویس اجرا کنید.
4. قبل از فعال‌سازی Workflow، اسکریپت root-owned با مسیر ثابت `/usr/local/sbin/karasani-payping-vault-connect` باید توسط مدیر میزبان نصب شود. این اسکریپت در فاز اول فقط عملیات `preflight` خواندنی را بپذیرد، ورودی آزاد نگیرد، اسرار را چاپ نکند و خروجی را به metadata محدود کند.
5. در `/etc/sudoers.d/karasani-payping-preflight` فقط اجازه اجرای همان مسیر با آرگومان ثابت `preflight` را به حساب Runner بدهید. از wildcard، shell، docker، compose و دسترسی عمومی Root استفاده نکنید. فایل sudoers را با `visudo -cf` اعتبارسنجی کنید.
6. پس از تأیید این محدودیت‌ها، Workflow دستی `Vault host preflight` را اجرا کنید.

## اطلاعاتی که preflight مجاز است گزارش کند

- وجود/عدم وجود شبکه مشترک PHP و Vault و نام شبکه‌ها
- وجود/عدم وجود mount مربوط به CA و token sink، فقط مسیر مقصد و حالت read-only
- نام Compose project/service و مسیر فایل Compose
- وضعیت کلی کانتینرها و نتیجه DNS/TCP/TLS بدون نمایش token، environment، فایل کلید یا محتوای credential

## ممنوع

- چاپ `docker inspect .Config.Env`، `.env`، توکن‌ها، فایل‌های کلید خصوصی یا محتوای sink
- استفاده از Vault root token برای CRM
- افزودن PHP به گروه docker
- بازکردن Vault روی اینترنت
- تغییر Production، فعال‌سازی Worker یا اجرای پرداخت واقعی
- اجرای کد PR غيرمطمئن روی Runner میزبان

## چرا اجرای اولیه دستی لازم است؟

GitHub نمی‌تواند بدون یک عامل اجرایی که از قبل روی میزبان نصب و ثبت شده باشد، به شبکه خصوصی Docker میزبان دسترسی پیدا کند. ابزار GitHub متصل در این گفتگو مجوز SSH یا نصب Runner روی APP Host ندارد. پس نصب اولیه باید یک‌بار در خود میزبان انجام شود؛ پس از آن preflight از GitHub قابل اجراست.
