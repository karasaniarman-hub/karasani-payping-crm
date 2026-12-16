// اپ راننده — سرویس‌ورکر
// استراتژی: «اول شبکه» برای HTML/JS/CSS تا به‌روزرسانی فوری اعمال شود،
// و کش فقط به‌عنوان پشتیبان آفلاین استفاده شود.
const CACHE = 'kcrm-driver-v1785532381';

self.addEventListener('install', e => {
  self.skipWaiting();
});

self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys()
      .then(keys => Promise.all(keys.filter(k => k !== CACHE).map(k => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', e => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET') return;
  if (url.pathname.startsWith('/api/')) return;      // هرگز کش نشود
  if (url.origin !== location.origin) return;

  e.respondWith(
    fetch(e.request)
      .then(res => {
        if (res && res.status === 200) {
          const copy = res.clone();
          caches.open(CACHE).then(c => c.put(e.request, copy));
        }
        return res;
      })
      .catch(() => caches.match(e.request))          // آفلاین → کش
  );
});
