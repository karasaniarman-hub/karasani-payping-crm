const CACHE = 'kcrm-visitor-v1785911826';
const ASSETS = [
  '/visitor/',
  '/visitor/index.html',
  '/visitor/style.css',
  '/visitor/app.js',
];
self.addEventListener('install', e => {
  e.waitUntil(caches.open(CACHE).then(c => c.addAll(ASSETS)));
  self.skipWaiting();
});
self.addEventListener('message', e => {
  if (e.data === 'skipWaiting') self.skipWaiting();
});
self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k !== CACHE).map(k => caches.delete(k)))
    )
  );
  self.clients.claim();
});
self.addEventListener('fetch', e => {
  const url = e.request.url;
  // API calls — always network
  if (url.includes('/api/') || url.includes('anthropic.com') || url.includes('googleapis.com') || url.includes('neshan.org')) {
    e.respondWith(fetch(e.request).catch(() => new Response('{"error":"offline"}', {headers:{'Content-Type':'application/json'}})));
    return;
  }
  // HTML + JS + CSS — network first (always fresh, fallback to cache offline)
  if (url.includes('/visitor/index.html') || url.endsWith('/visitor/') || url.includes('/visitor/app.js') || url.includes('/visitor/style.css')) {
    e.respondWith(
      fetch(e.request).then(res => {
        if (res.ok) {
          const clone = res.clone();
          caches.open(CACHE).then(c => c.put(e.request, clone));
        }
        return res;
      }).catch(() => caches.match(e.request).then(c => c || caches.match('/visitor/index.html')))
    );
    return;
  }
  // Other static assets — cache first
  e.respondWith(
    caches.match(e.request).then(cached => {
      if (cached) return cached;
      return fetch(e.request).then(res => {
        if (res.ok) {
          const clone = res.clone();
          caches.open(CACHE).then(c => c.put(e.request, clone));
        }
        return res;
      }).catch(() => caches.match('/visitor/index.html'));
    })
  );
});
self.addEventListener('sync', e => {
  if (e.tag === 'sync-orders') {
    e.waitUntil(syncOfflineOrders());
  }
});
async function syncOfflineOrders() {
  console.log('Syncing offline orders...');
}
