// ═══════════════════════════════════════════════════════════
//  cleanup-v1 — سرویس‌ورکر خودپاک‌کن
//
//  جایگزین سرویس‌ورکر اپ قدیمی. به‌جای کش کردن، خودش را باطل
//  می‌کند و همهٔ کش‌های قبلی را پاک می‌کند تا گوشی‌هایی که اپ
//  قدیمی را نصب کرده‌اند به نسخهٔ جدید منتقل شوند.
//
//  حذف مستقیم فایل کافی نبود: مرورگر سرویس‌ورکر ثبت‌شده را
//  نگه می‌دارد و تا وقتی خودش unregister نشود، نسخهٔ کش‌شده را
//  سرو می‌کند.
// ═══════════════════════════════════════════════════════════

self.addEventListener('install', function (e) {
    self.skipWaiting();
});

self.addEventListener('activate', function (e) {
    e.waitUntil((async function () {
        // همهٔ کش‌های این اپ پاک شوند
        try {
            const keys = await caches.keys();
            await Promise.all(keys.map(function (k) { return caches.delete(k); }));
        } catch (err) {}

        // ثبت خود سرویس‌ورکر باطل شود
        try { await self.registration.unregister(); } catch (err) {}

        // تب‌های باز به نسخهٔ جدید منتقل شوند
        try {
            const list = await self.clients.matchAll({ type: 'window' });
            list.forEach(function (c) {
                if (c.url.indexOf('/app/') !== -1) c.navigate('/visitor/');
            });
        } catch (err) {}
    })());
});

// هیچ درخواستی را رهگیری نمی‌کند — همه مستقیم به شبکه می‌روند
self.addEventListener('fetch', function (e) { return; });
