# جمع‌آوری شواهد Read-only برای اتصال CRM PHP به Vault

تاریخ: 2026-12-18  
دامنه: فقط مشاهده وضعیت فعلی Docker؛ بدون تغییر سرویس، شبکه، mount، Vault، token، policy یا فایل‌ها.

## هدف

پیش از نوشتن factory نهایی KMS، باید مشخص شود آیا کانتینر PHP فعلی می‌تواند از طریق یک شبکه داخلی به Vault برسد و آیا mount امن CA و Vault Agent sink در استقرار فعلی وجود دارد. این سند عمداً هیچ طرح شبکه یا نام فایل sink را حدس نمی‌زند.

## قواعد ایمنی

- فرمان‌ها فقط اطلاعات متادیتا را می‌خوانند؛ هیچ exec داخل کانتینر، restart، reload، attach/detach شبکه یا تغییر فایل انجام نمی‌شود.
- خروجی `docker inspect .Config.Env`، `docker compose config`، محتوای فایل‌ها، tokenها، کلیدهای TLS و فایل‌های `.env` را ارسال نکنید.
- اگر خروجی شامل IP عمومی، دامنه خصوصی یا شناسه حساس میزبان بود، پیش از ارسال آن را بپوشانید؛ نام سرویس/شبکه، مسیر mount و مقصد mount را حفظ کنید.
- این بررسی را روی میزبان Docker اجرا کنید؛ نه داخل کانتینر.

## مرحله ۱ — تأیید نام و وضعیت کانتینرها

```bash
docker ps --format 'table {{.Names}}\t{{.Status}}\t{{.Image}}' | grep -E '^(NAMES|karasaniCRM-php|karasani-vault)$'
```

انتظار: فقط وضعیت و image دو کانتینر CRM PHP و Vault دیده شود. اگر نام‌ها متفاوت‌اند، فرمان‌های بعدی را با نام واقعی جایگزین کنید.

## مرحله ۲ — شبکه‌های متصل به هر کانتینر

```bash
for c in karasaniCRM-php karasani-vault; do
  echo "===== $c networks ====="
  docker inspect "$c" --format '{{range $name, $net := .NetworkSettings.Networks}}{{printf "%s\\n" $name}}{{end}}'
done
```

این خروجی فقط نام شبکه‌ها را نشان می‌دهد؛ IPها و متغیرهای محیطی چاپ نمی‌شوند.

## مرحله ۳ — mountهای دو کانتینر

```bash
for c in karasaniCRM-php karasani-vault; do
  echo "===== $c mounts ====="
  docker inspect "$c" --format '{{range .Mounts}}{{printf "%s -> %s (RW=%v, Type=%s)\\n" .Source .Destination .RW .Type}}{{end}}'
done
```

محتوای mountها خوانده نمی‌شود. مسیرهای مربوط به CA، Vault Agent sink یا socket احتمالی را مشخص کنید؛ وجودشان را حدس نزنید.

## مرحله ۴ — metadata مربوط به Compose

```bash
for c in karasaniCRM-php karasani-vault; do
  echo "===== $c compose labels ====="
  docker inspect "$c" --format '{{range $k, $v := .Config.Labels}}{{if or (eq $k "com.docker.compose.project") (eq $k "com.docker.compose.service") (eq $k "com.docker.compose.project.working_dir") (eq $k "com.docker.compose.project.config_files")}}{{printf "%s=%s\\n" $k $v}}{{end}}{{end}}'
done
```

این فرمان فقط labelهای نام پروژه، سرویس و مسیر فایل Compose را می‌خواند؛ هیچ محتوای Compose یا ENV چاپ نمی‌شود.

## خروجی موردنیاز برای تصمیم بعدی

فقط این چهار بخش را ارسال کنید:
1. نام و وضعیت دو کانتینر (مرحله ۱).
2. نام شبکه‌های متصل به هر دو کانتینر (مرحله ۲).
3. فهرست mountهای دو کانتینر (مرحله ۳).
4. labelهای Compose (مرحله ۴).

با این شواهد می‌توان مشخص کرد:
- آیا مسیر شبکه‌ای موجودی برای PHP تا Vault وجود دارد یا خیر؛
- آیا CA و sink از قبل mount شده‌اند یا باید جداگانه طراحی شوند؛
- فایل Compose فعال هر سرویس کجاست تا پیشنهاد بعدی دقیق و محدود باشد.

## توقف و مجوز

این مرحله هیچ تغییری ایجاد نمی‌کند. پس از بررسی خروجی‌ها، هر تغییر احتمالی در شبکه، Compose، Vault Agent، policy/auth یا mount جداگانه شرح داده می‌شود و فقط پس از تأیید صریح انجام خواهد شد. هیچ token، secret، private key یا محتوای `.env` لازم نیست و نباید ارسال شود.
