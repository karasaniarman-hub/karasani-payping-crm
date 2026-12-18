/* ═══════════════════════════════════════════════════════════
   اپ راننده — Karasani CRM
   ═══════════════════════════════════════════════════════════ */

const API = '/api';
let TOKEN = localStorage.getItem('kcrm_drv_token');
let ME    = JSON.parse(localStorage.getItem('kcrm_drv_user') || 'null');
let COMP  = JSON.parse(localStorage.getItem('kcrm_drv_company') || 'null');

let ROUTE      = null;
let STOPS      = [];
let ALL_ORDERS = [];
let ORD_FILTER = 'all';
let CUR_STOP   = null;   // توقف در حال ثبت
let CUR_LINES  = [];     // اقلام با مقدار تحویلی
let PAY_METHOD = 'none';
let CUR_PAYMENT_LOCKED = true;
let CUR_PAYMENT_NOTE = 'وضعیت پرداخت هنوز بررسی نشده است';
let PHOTO_DATA = null;
let GPS        = null;
let watchId    = null;
let sendTimer  = null;
let mapObj     = null;
let mapMarkers = [];

const FAIL_REASONS = [
  'فروشگاه بسته بود',
  'مشتری در محل نبود',
  'مشتری سفارش را نپذیرفت',
  'آدرس اشتباه بود',
  'مشکل پرداخت',
  'خرابی خودرو یا حادثه',
  'سایر',
];

const EN = n => Number(n || 0).toLocaleString('en-US');

/* ── API ───────────────────────────────────────────────── */
async function api(path, method = 'GET', body = null) {
  const opts = {
    method,
    headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + TOKEN },
  };
  if (body) opts.body = JSON.stringify(body);
  try {
    const r = await fetch(API + path, opts);
    if (r.status === 401) { logout(); return null; }
    return await r.json();
  } catch (e) {
    return { success: false, error: 'ارتباط با سرور برقرار نشد' };
  }
}

function toast(msg, type = 'ok') {
  const w = document.getElementById('toast-wrap');
  const el = document.createElement('div');
  el.className = 'toast ' + (type === 'err' ? 'toast-err' : 'toast-ok');
  el.textContent = msg;
  w.appendChild(el);
  setTimeout(() => { el.classList.add('out'); setTimeout(() => el.remove(), 300); }, 2600);
}

/* ── ورود ──────────────────────────────────────────────── */

async function loadLoginBrand() {
  const slug = (new URLSearchParams(window.location.search).get('brand') || '').trim().toLowerCase();
  if (!/^[a-z0-9-]{3,30}$/.test(slug)) return;

  try {
    const response = await fetch(API + '/brand/' + encodeURIComponent(slug), {
      method: 'GET',
      headers: { 'Accept': 'application/json' },
      credentials: 'same-origin'
    });
    const data = await response.json();

    if (!response.ok || !data?.success ||
        !/^\/uploads\/company-logo_[a-f0-9]{32}\.webp$/.test(data.logo || '')) return;

    const logo = document.getElementById('driver-login-brand-logo');
    if (logo) {
      logo.src = data.logo;
      logo.alt = data.name || 'لوگوی شرکت';
    }
  } catch (e) {
    // در صورت خطا، لوگوی پیش‌فرض KARASANI باقی می‌ماند.
  }
}

document.addEventListener('DOMContentLoaded', () => {
  if (TOKEN && ME) initApp();
  else { showLogin(); loadLoginBrand(); }

  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('sw.js').catch(() => {});
  }
});

function showLogin() {
  document.getElementById('login-screen').style.display = 'flex';
  document.getElementById('app').style.display = 'none';
}

function lgMsg(t, err) {
  const el = document.getElementById('lg-msg');
  el.textContent = t;
  el.style.color = err ? 'var(--red)' : 'var(--muted)';
}

async function requestOtp() {
  const phone = (document.getElementById('lg-phone').value || '').trim();
  if (!/^09\d{9}$/.test(phone)) { lgMsg('شماره موبایل معتبر نیست', true); return; }
  lgMsg('در حال ارسال کد…');
  try {
    const r = await fetch(API + '/auth/request-otp', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ phone }),
    });
    const d = await r.json();
    if (d?.success) {
      document.getElementById('lg-step1').style.display = 'none';
      document.getElementById('lg-step2').style.display = 'block';
      lgMsg('کد به ' + phone + ' ارسال شد');
      document.getElementById('lg-code').focus();
    } else lgMsg(d?.error || 'ارسال کد ناموفق بود', true);
  } catch (e) { lgMsg('ارتباط با سرور برقرار نشد', true); }
}

function backToPhone() {
  document.getElementById('lg-step2').style.display = 'none';
  document.getElementById('lg-step1').style.display = 'block';
  lgMsg('');
}

async function verifyOtp() {
  const phone = (document.getElementById('lg-phone').value || '').trim();
  const code  = (document.getElementById('lg-code').value  || '').trim();
  if (!code) { lgMsg('کد را وارد کنید', true); return; }
  lgMsg('در حال بررسی…');
  try {
    const r = await fetch(API + '/auth/verify-otp', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ phone, code }),
    });
    const d = await r.json();
    if (!d?.success) { lgMsg(d?.error || 'کد نادرست است', true); return; }

    if (d.user && d.user.role !== 'driver') {
      lgMsg('این حساب راننده نیست. از اپ مربوط به نقش خود استفاده کنید.', true);
      return;
    }

    TOKEN = d.token;
    ME    = d.user;
    COMP  = d.company || null;
    localStorage.setItem('kcrm_drv_token', TOKEN);
    localStorage.setItem('kcrm_drv_user', JSON.stringify(ME));
    if (COMP) localStorage.setItem('kcrm_drv_company', JSON.stringify(COMP));
    initApp();
  } catch (e) { lgMsg('ارتباط با سرور برقرار نشد', true); }
}

function logout() {
  stopTracking();
  localStorage.removeItem('kcrm_drv_token');
  localStorage.removeItem('kcrm_drv_user');
  localStorage.removeItem('kcrm_drv_company');
  TOKEN = null; ME = null;
  location.reload();
}

/* ── شروع اپ ───────────────────────────────────────────── */
/* تنظیم امن متن یک عنصر — اگر عنصر نبود، بی‌صدا رد می‌شود */
function setText(id, val) {
  const el = document.getElementById(id);
  if (el) el.textContent = val;
}

function initApp() {
  const lg = document.getElementById('login-screen');
  const ap = document.getElementById('app');
  if (lg) lg.style.display = 'none';
  if (ap) ap.style.display = 'block';

  const nm = ME?.full_name || 'راننده';
  setText('hd-name', nm);
  setText('me-name', nm);
  setText('me-phone', ME?.phone || '—');
  setText('hd-date',
    (typeof jDateString === 'function') ? jDateString(new Date())
                                        : new Date().toLocaleDateString('fa-IR-u-nu-latn'));

  buildFailReasons();
  loadToday();
  setTimeout(initMap, 300);

  const sw = document.getElementById('sw-track');
  if (localStorage.getItem('kcrm_drv_track') === '1') {
    if (sw) sw.checked = true;
    startTracking();
  }
  flushQueue();
}

/* باز و بستن بلوک‌های جمع‌شونده */
function toggleBlock(which) {
  const map = { orders: ['orders-wrap', 'tg-orders', loadOrders],
                hist:   ['hist-wrap',   'tg-hist',   loadHistory] };
  const [wrapId, btnId, loader] = map[which] || [];
  if (!wrapId) return;
  const w = document.getElementById(wrapId);
  const b = document.getElementById(btnId);
  if (!w) return;
  const open = w.style.display === 'none';
  w.style.display = open ? 'block' : 'none';
  if (b) { b.textContent = open ? 'بستن' : 'نمایش'; b.classList.toggle('on', open); }
  if (open && loader) loader();
}

/* ── تب مسیر ───────────────────────────────────────────── */
async function loadToday() {
  const d = await api('/driver/today');
  if (!d?.success) {
    document.getElementById('route-stops').innerHTML = emptyState('دریافت اطلاعات ناموفق بود');
    return;
  }
  ROUTE = d.route;
  renderRouteHead(d.stats);

  if (!ROUTE) {
    document.getElementById('route-stops').innerHTML =
      emptyState('برای امروز مسیری به شما اختصاص داده نشده است');
    STOPS = [];
    return;
  }
  const r = await api('/driver/route/' + ROUTE.id);
  STOPS = r?.stops || [];
  renderStops();
  initMap();
}

function renderRouteHead(st) {
  const done = (st.delivered || 0) + (st.partial || 0) + (st.failed || 0);
  const pct  = st.total ? Math.round(done / st.total * 100) : 0;
  const started = ROUTE && ROUTE.started_at;

  document.getElementById('route-head').innerHTML = `
    <div class="fg-balance">
      <div style="font-size:13px;font-weight:700;color:#10B981;margin-bottom:8px;text-align:left;">
        وصولی امروز</div>
      <div style="font-size:33px;font-weight:800;letter-spacing:-.5px;line-height:1;
                  margin-bottom:14px;direction:ltr;text-align:left;color:var(--fg);">
        ${EN(st.collected)}<span style="margin-left:8px;font-size:20px;">T</span></div>
      <div style="font-size:13px;color:#F97316;margin-bottom:14px;">
        ${EN(done)} از ${EN(st.total)} توقف انجام شد · ${pct}٪</div>

      <div class="progress-track" style="margin-bottom:16px;">
        <div class="progress-fill" style="width:${pct}%"></div></div>

      <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px;">
        <div class="fg-action" style="cursor:default;color:var(--fg);">
          <b style="font-size:17px;">${EN(st.total)}</b><span>کل</span></div>
        <div class="fg-action" style="cursor:default;color:#22C55E;">
          <b style="font-size:17px;">${EN(st.delivered)}</b><span>تحویل</span></div>
        <div class="fg-action" style="cursor:default;color:#F5820A;">
          <b style="font-size:17px;">${EN(st.partial)}</b><span>جزئی</span></div>
        <div class="fg-action" style="cursor:default;color:#EF4444;">
          <b style="font-size:17px;">${EN(st.failed)}</b><span>ناموفق</span></div>
      </div>

      ${ROUTE && !started ? `<button class="btn btn-primary btn-lg"
          style="width:100%;justify-content:center;margin-top:16px;"
          onclick="startRoute()">شروع مسیر</button>` : ''}
    </div>`;
}

function renderStops() {
  const el = document.getElementById('route-stops');
  setText('stops-count', STOPS.length ? EN(STOPS.length) + ' توقف' : '');
  if (!STOPS.length) { el.innerHTML = emptyState('توقفی در این مسیر نیست'); return; }

  const COLORS = { delivered: 'var(--green)', partial: 'var(--orange)', failed: 'var(--red)',
                   on_way: 'var(--blue)', pending: 'var(--muted)', packed: 'var(--muted)' };
  const LABELS = { delivered: 'تحویل شد', partial: 'تحویل جزئی', failed: 'ناموفق',
                   on_way: 'در راه', pending: 'در انتظار', packed: 'آماده' };

  el.innerHTML = STOPS.map((s, i) => {
    const col  = COLORS[s.status] || 'var(--muted)';
    const done = ['delivered', 'partial', 'failed'].includes(s.status);
    return `
    <div class="stop ${done ? 'done' : ''}">
      <div class="stop-bar" style="background:${col}"></div>
      <div style="display:flex;gap:11px;align-items:flex-start;">
        <div class="stop-num" style="color:${col}">${i + 1}</div>
        <div style="flex:1;min-width:0;">
          <div class="stop-title">${esc(s.store_name || '—')}</div>
          <div class="stop-addr">${esc(s.address || 'بدون آدرس')}</div>
          <div class="stop-meta">
            <span>${esc(s.order_no || '')}</span>
            <span style="color:var(--green);">${EN(s.final_amount)} ت</span>
            <span style="color:${col};">${LABELS[s.status] || s.status}</span>
            ${Number(s.collected_amount) > 0
              ? `<span style="color:var(--green);">وصول: ${EN(s.collected_amount)}</span>` : ''}
          </div>
        </div>
      </div>
      ${!done ? `
      <div class="stop-actions">
        ${s.lat && s.lng ? `<button class="btn btn-ghost btn-sm" onclick="navigate(${s.lat},${s.lng})">مسیریابی</button>` : ''}
        ${s.phone ? `<a class="btn btn-ghost btn-sm" href="tel:${esc(s.phone)}" style="text-decoration:none;">تماس</a>` : ''}
        <button class="btn btn-primary btn-sm" onclick="openDeliver(${s.id})">ثبت تحویل</button>
      </div>` : ''}
    </div>`;
  }).join('');
}

async function startRoute() {
  if (!ROUTE) return;
  const d = await api('/driver/route/' + ROUTE.id + '/start', 'POST');
  if (d?.success) {
    toast('مسیر شروع شد');
    if (!watchId) { document.getElementById('sw-track').checked = true; startTracking(); }
    loadToday();
  } else toast(d?.error || 'خطا', 'err');
}

// ═══ driver-nav-neshan-v1 ═══
// مسیریاب از گوگل مپ به نشان تغییر کرد.
// شکل نشانی از لینک اشتراک‌گذاری خود اپ نشان گرفته شده.
// https است نه طرح اختصاصی، پس اگر اپ نصب نباشد
// سایت نشان باز می‌شود و راننده به بن‌بست نمی‌خورد.
function navigate(lat, lng) {
  const la = Number(lat), ln = Number(lng);
  if (!isFinite(la) || !isFinite(ln)) { toast('مختصات مقصد ثبت نشده', 'err'); return; }
  window.open(`https://neshan.org/maps#c${la}-${ln}-16z-0p`, '_blank');
}

/* ── شیت تحویل ─────────────────────────────────────────── */
async function openDeliver(stopId) {
  const d = await api('/driver/stop/' + stopId);
  if (!d?.success) { toast(d?.error || 'دریافت اطلاعات ناموفق بود', 'err'); return; }

  CUR_STOP  = d.stop;
  // Fail closed for collections when payment status cannot be verified.
  CUR_PAYMENT_LOCKED = true;
  CUR_PAYMENT_NOTE = 'در حال بررسی وضعیت پرداخت…';
  const paymentStatus = await api('/payping/order/' + CUR_STOP.order_id + '/status');
  if (paymentStatus?.success) {
    const p = paymentStatus.data || paymentStatus;
    CUR_PAYMENT_LOCKED = !!p.already_paid || Number(p.reserved_amount || 0) > 0;
    CUR_PAYMENT_NOTE = p.already_paid
      ? 'این سفارش تسویه شده است؛ وجه دیگری دریافت نکنید.'
      : (Number(p.reserved_amount || 0) > 0
        ? 'برای این سفارش لینک پرداخت فعال وجود دارد؛ تا تعیین نتیجه، وجه دستی دریافت نکنید.'
        : 'مانده قابل پرداخت: ' + EN(p.remaining_amount) + ' تومان');
  } else {
    CUR_PAYMENT_LOCKED = true;
    CUR_PAYMENT_NOTE = 'بررسی وضعیت پرداخت ممکن نشد؛ ثبت وصولی غیرفعال است.';
  }
  CUR_LINES = (d.items || []).map(it => ({
    order_item_id: it.order_item_id,
    product_id: it.product_id,
    name: it.product_name,
    unit: it.unit || 'عدد',
    ordered_qty: parseInt(it.qty) || 0,
    delivered_qty: parseInt(it.delivered_qty ?? it.qty) || 0,
  }));

  document.getElementById('dv-store').textContent = CUR_STOP.store_name || '—';
  document.getElementById('dv-order').textContent =
    (CUR_STOP.order_no || '') + ' · ' + EN(CUR_STOP.final_amount) + ' تومان';
  document.getElementById('dv-total').textContent = EN(CUR_STOP.final_amount);
  document.getElementById('dv-receiver').value =
    CUR_STOP.buyer_name || CUR_STOP.owner_name || '';
  document.getElementById('dv-notes').value = '';
  document.getElementById('dv-amount').value = '';
  PHOTO_DATA = null;
  document.getElementById('dv-photo-slot').innerHTML = '<span>افزودن عکس</span>';

  setPay('none');
  const paymentNote = document.getElementById('dv-payment-status');
  if (paymentNote) {
    paymentNote.textContent = CUR_PAYMENT_NOTE;
    paymentNote.style.display = 'block';
  }
  const paymentControls = document.getElementById('dv-pay');
  if (paymentControls) {
    paymentControls.style.opacity = CUR_PAYMENT_LOCKED ? '.45' : '1';
    paymentControls.style.pointerEvents = CUR_PAYMENT_LOCKED ? 'none' : 'auto';
  }
  renderLines();
  // ═══ driver-sign-fix-v1 ═══
  // اول شیت باز شود، بعد بوم اندازه بگیرد. پیش از این برعکس
  // بود و getBoundingClientRect روی عنصر پنهان صفر برمی‌گرداند،
  // پس بوم ۱×۱ پیکسل می‌شد.
  openSheet('sheet-deliver');
  initSig();

  api('/driver/stop/' + stopId + '/start', 'POST');
}

function renderLines() {
  document.getElementById('dv-lines').innerHTML = CUR_LINES.map((l, i) => `
    <div class="line-row">
      <div class="line-name">${esc(l.name)}
        <small>سفارش: ${EN(l.ordered_qty)} ${esc(l.unit)}</small></div>
      <div class="qty-ctl">
        <button type="button" onclick="chLine(${i},-1)">−</button>
        <input type="tel" inputmode="numeric" id="ln-${i}" value="${l.delivered_qty}"
               onchange="setLine(${i},this.value)">
        <button type="button" onclick="chLine(${i},1)">+</button>
      </div>
    </div>`).join('');
}

function chLine(i, d) {
  const l = CUR_LINES[i];
  l.delivered_qty = Math.max(0, Math.min(l.ordered_qty, l.delivered_qty + d));
  document.getElementById('ln-' + i).value = l.delivered_qty;
}
function setLine(i, v) {
  const l = CUR_LINES[i];
  l.delivered_qty = Math.max(0, Math.min(l.ordered_qty, parseInt(v) || 0));
  document.getElementById('ln-' + i).value = l.delivered_qty;
}

function setPay(m) {
  if (CUR_PAYMENT_LOCKED && m !== 'none') {
    toast(CUR_PAYMENT_NOTE || 'ثبت وصولی در حال حاضر مجاز نیست', 'err');
    m = 'none';
  }
  PAY_METHOD = m;
  document.querySelectorAll('#dv-pay button').forEach(b =>
    b.classList.toggle('on', b.dataset.pm === m));
  const wrap = document.getElementById('dv-amount-wrap');
  wrap.style.display = (m === 'none') ? 'none' : 'block';
  if (m !== 'none' && !document.getElementById('dv-amount').value && CUR_STOP) {
    document.getElementById('dv-amount').value = EN(CUR_STOP.final_amount);
  }
}

function fmtAmount(el) {
  const n = (el.value || '').replace(/[^\d]/g, '');
  el.value = n ? Number(n).toLocaleString('en-US') : '';
}

/* ── امضا ──────────────────────────────────────────────── */
let sigCtx = null, sigDrawn = false;
let sigTries = 0;                       // driver-sign-fix-v1

function initSig() {
  const c = document.getElementById('sig-pad');
  if (!c) return;

  // ═══ driver-sign-fix-v1 ═══
  // اگر شیت هنوز چیده نشده، اندازه صفر است و بوم ۱×۱ می‌شود.
  // چند فریم صبر می‌کنیم، ولی نه بی‌پایان.
  const r = c.getBoundingClientRect();
  if (r.width < 2 || r.height < 2) {
    if (sigTries++ < 30) requestAnimationFrame(initSig);
    return;
  }
  sigTries = 0;

  const dpr = window.devicePixelRatio || 1;
  c.width  = Math.max(1, Math.round(r.width  * dpr));
  c.height = Math.max(1, Math.round(r.height * dpr));
  sigCtx = c.getContext('2d');
  sigCtx.scale(dpr, dpr);

  // ═══ driver-sign-fix-v1 ═══
  // بوم متغیر CSS را نمی‌شناسد. 'var(--fg)' بی‌صدا نادیده گرفته
  // می‌شد و رنگ روی #000000 پیش‌فرض می‌ماند — کاغذ سیاه، مرکب
  // سیاه، امضا نامرئی. مقدار را در زمان اجرا از خود عنصر
  // می‌خوانیم تا با هر دو تم کار کند.
  const cs    = getComputedStyle(c);
  const paper = (cs.getPropertyValue('--fg') || '').trim() || '#FFFFFF';
  const ink   = (cs.getPropertyValue('--d3') || '').trim() || '#111111';

  sigCtx.fillStyle = paper;
  sigCtx.fillRect(0, 0, r.width, r.height);
  sigCtx.strokeStyle = ink;
  sigCtx.lineWidth = 2.2;
  sigCtx.lineCap = 'round';
  sigCtx.lineJoin = 'round';
  sigDrawn = false;

  let drawing = false;
  const pos = e => {
    const b = c.getBoundingClientRect();
    const t = e.touches ? e.touches[0] : e;
    return { x: t.clientX - b.left, y: t.clientY - b.top };
  };
  const start = e => {
    e.preventDefault(); drawing = true; sigDrawn = true;
    // driver-sign-fix-v1 — تا اگر انگشت از لبه بیرون رفت و
    // برگشت، خط نشکند
    try { c.setPointerCapture(e.pointerId); } catch (err) {}
    const p = pos(e);
    sigCtx.beginPath(); sigCtx.moveTo(p.x, p.y);
    // یک ضربهٔ ساده هم باید نقطه بگذارد
    sigCtx.lineTo(p.x + 0.01, p.y); sigCtx.stroke();
  };
  const move  = e => { if (!drawing) return; e.preventDefault();
    const p = pos(e); sigCtx.lineTo(p.x, p.y); sigCtx.stroke(); };
  const end   = e => {
    drawing = false;
    try { if (e && e.pointerId != null) c.releasePointerCapture(e.pointerId); }
    catch (err) {}
  };

  c.onpointerdown = start; c.onpointermove = move;
  c.onpointerup = end; c.onpointercancel = end;
}

function clearSig() { initSig(); }

/* ── عکس ───────────────────────────────────────────────── */
function pickPhoto(input) {
  const f = input.files && input.files[0];
  if (!f) return;
  const rd = new FileReader();
  rd.onload = () => {
    const img = new Image();
    img.onload = () => {
      // فشرده‌سازی تا حداکثر ۱۰۰۰ پیکسل
      const max = 1000;
      const sc = Math.min(1, max / Math.max(img.width, img.height));
      const cv = document.createElement('canvas');
      cv.width = Math.round(img.width * sc);
      cv.height = Math.round(img.height * sc);
      cv.getContext('2d').drawImage(img, 0, 0, cv.width, cv.height);
      PHOTO_DATA = cv.toDataURL('image/jpeg', 0.72);
      document.getElementById('dv-photo-slot').innerHTML =
        `<img src="${PHOTO_DATA}" alt="عکس تحویل">`;
    };
    img.src = rd.result;
  };
  rd.readAsDataURL(f);
}

/* ── ثبت تحویل ─────────────────────────────────────────── */
async function submitDelivery() {
  if (!CUR_STOP) return;
  const btn = document.getElementById('dv-submit');
  btn.disabled = true; btn.textContent = 'در حال ثبت…';

  // Re-check immediately before posting; unknown status must never permit collection.
  const latestPaymentStatus = await api('/payping/order/' + CUR_STOP.order_id + '/status');
  const latestPayment = latestPaymentStatus?.success
    ? (latestPaymentStatus.data || latestPaymentStatus) : null;
  if (!latestPayment || latestPayment.already_paid || Number(latestPayment.reserved_amount || 0) > 0) {
    CUR_PAYMENT_LOCKED = true;
    CUR_PAYMENT_NOTE = !latestPayment
      ? 'بررسی مجدد وضعیت پرداخت ناموفق بود؛ وصولی ثبت نشد.'
      : (latestPayment.already_paid
        ? 'سفارش تسویه شده است؛ وصولی جدید ثبت نشد.'
        : 'لینک پرداخت فعال است؛ وصولی دستی ثبت نشد.');
    setPay('none');
    const paymentNote = document.getElementById('dv-payment-status');
    if (paymentNote) paymentNote.textContent = CUR_PAYMENT_NOTE;
    toast(CUR_PAYMENT_NOTE, 'err');
  }
  const amount = parseInt((document.getElementById('dv-amount').value || '').replace(/[^\d]/g, '')) || 0;
  const body = {
    lines: CUR_LINES.map(l => ({
      order_item_id: l.order_item_id, product_id: l.product_id,
      ordered_qty: l.ordered_qty, delivered_qty: l.delivered_qty,
    })),
    collected_amount: PAY_METHOD === 'none' ? 0 : amount,
    payment_method: PAY_METHOD,
    receiver_name: document.getElementById('dv-receiver').value,
    notes: document.getElementById('dv-notes').value,
    lat: GPS?.lat || null, lng: GPS?.lng || null,
  };
  if (sigDrawn) body.signature = document.getElementById('sig-pad').toDataURL('image/png');
  if (PHOTO_DATA) body.photo = PHOTO_DATA;

  const d = await api('/driver/stop/' + CUR_STOP.id + '/deliver', 'POST', body);
  btn.disabled = false; btn.textContent = 'ثبت تحویل';

  if (d?.success) {
    toast(d.message || 'تحویل ثبت شد');
    closeSheet('sheet-deliver');
    loadToday();
  } else toast(d?.error || 'ثبت ناموفق بود', 'err');
}

/* ── عدم تحویل ─────────────────────────────────────────── */
let failReason = '';

function buildFailReasons() {
  document.getElementById('fail-reasons').innerHTML = FAIL_REASONS.map(r =>
    `<button class="btn btn-ghost" style="width:100%;justify-content:flex-start;margin-bottom:7px;"
       data-fr="${esc(r)}" onclick="pickReason('${esc(r)}')">${esc(r)}</button>`).join('');
}

function pickReason(r) {
  failReason = r;
  document.querySelectorAll('#fail-reasons button').forEach(b =>
    b.classList.toggle('btn-primary', b.dataset.fr === r));
}

function openFail() { failReason = ''; buildFailReasons(); openSheet('sheet-fail'); }

async function submitFail() {
  if (!CUR_STOP) return;
  if (!failReason) { toast('دلیل را انتخاب کنید', 'err'); return; }
  const body = {
    reason: failReason,
    notes: document.getElementById('fl-notes').value,
    lat: GPS?.lat || null, lng: GPS?.lng || null,
  };
  if (PHOTO_DATA) body.photo = PHOTO_DATA;

  const d = await api('/driver/stop/' + CUR_STOP.id + '/fail', 'POST', body);
  if (d?.success) {
    toast('عدم تحویل ثبت شد');
    closeSheet('sheet-fail'); closeSheet('sheet-deliver');
    loadToday();
  } else toast(d?.error || 'ثبت ناموفق بود', 'err');
}

/* ── تب سفارش‌ها ───────────────────────────────────────── */
async function loadOrders() {
  const d = await api('/driver/orders');
  ALL_ORDERS = d?.orders || [];
  renderOrders();
}

function filterOrders(f) {
  ORD_FILTER = f;
  document.querySelectorAll('#tab-orders .seg button').forEach(b =>
    b.classList.toggle('on', b.dataset.of === f));
  renderOrders();
}

function renderOrders() {
  const el = document.getElementById('orders-list');
  let list = ALL_ORDERS;
  if (ORD_FILTER === 'pending')   list = list.filter(o => !['delivered','partial','failed'].includes(o.status));
  if (ORD_FILTER === 'delivered') list = list.filter(o => ['delivered','partial'].includes(o.status));
  if (ORD_FILTER === 'failed')    list = list.filter(o => o.status === 'failed');

  if (!list.length) { el.innerHTML = emptyState('سفارشی یافت نشد'); return; }

  const COLORS = { delivered:'var(--green)', partial:'var(--orange)', failed:'var(--red)',
                   on_way:'var(--blue)' };
  const LABELS = { delivered:'تحویل شد', partial:'تحویل جزئی', failed:'ناموفق',
                   on_way:'در راه', pending:'در انتظار', packed:'آماده' };

  el.innerHTML = list.map(o => {
    const col = COLORS[o.status] || 'var(--muted)';
    return `
    <div class="stop">
      <div class="stop-bar" style="background:${col}"></div>
      <div class="stop-title">${esc(o.store_name || '—')}</div>
      <div class="stop-addr">${esc(o.address || 'بدون آدرس')}</div>
      <div class="stop-meta">
        <span>${esc(o.order_no || '')}</span>
        <span style="color:var(--green);">${EN(o.final_amount)} ت</span>
        <span style="color:${col};">${LABELS[o.status] || o.status}</span>
        <span>${esc(o.route_date || '')}</span>
      </div>
    </div>`;
  }).join('');
}

/* ── تاریخچه ───────────────────────────────────────────── */
async function loadHistory() {
  const d = await api('/driver/history');
  const el = document.getElementById('me-history');
  const h = d?.history || [];
  if (!h.length) { el.innerHTML = '<div style="color:var(--muted);font-size:12.5px;">سابقه‌ای ثبت نشده</div>'; return; }

  const tot = h.reduce((a, r) => ({
    stops: a.stops + Number(r.stops || 0),
    delivered: a.delivered + Number(r.delivered || 0),
    collected: a.collected + Number(r.collected || 0),
  }), { stops: 0, delivered: 0, collected: 0 });

  el.innerHTML = `
    <div class="kpi-row" style="grid-template-columns:repeat(3,1fr);margin-bottom:14px;">
      <div class="kpi-box"><b>${EN(tot.stops)}</b><span>کل توقف</span></div>
      <div class="kpi-box"><b style="color:var(--green)">${EN(tot.delivered)}</b><span>تحویل شد</span></div>
      <div class="kpi-box"><b style="font-size:15px;color:var(--green)">${EN(tot.collected)}</b><span>وصولی</span></div>
    </div>
    ${h.slice(0, 10).map(r => `
      <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid var(--border);font-size:12.5px;">
        <span style="color:var(--muted);">${esc(r.route_date)}</span>
        <span>${EN(r.delivered)}/${EN(r.stops)} توقف</span>
        <span style="color:var(--green);">${EN(r.collected)} ت</span>
      </div>`).join('')}`;
}

/* ── ردیابی موقعیت ─────────────────────────────────────── */
function toggleTracking(on) {
  localStorage.setItem('kcrm_drv_track', on ? '1' : '0');
  on ? startTracking() : stopTracking();
}

function setGpsDot(cls, txt) {
  const d = document.getElementById('gps-dot');
  if (d) d.className = 'gps-dot' + (cls ? ' ' + cls : '');
  setText('gps-txt', txt);
}

function startTracking() {
  if (!navigator.geolocation) { setGpsDot('err', 'بدون GPS'); return; }
  if (watchId) return;

  watchId = navigator.geolocation.watchPosition(
    p => {
      GPS = {
        lat: p.coords.latitude, lng: p.coords.longitude,
        accuracy: Math.round(p.coords.accuracy || 0),
        speed: p.coords.speed != null ? Math.round(p.coords.speed * 3.6) : null,
        heading: p.coords.heading != null ? Math.round(p.coords.heading) : null,
        recorded_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
      };
      setGpsDot('on', 'فعال');
    },
    () => setGpsDot('err', 'خطا'),
    { enableHighAccuracy: true, maximumAge: 15000, timeout: 20000 }
  );

  // ارسال هر ۴۵ ثانیه
  if (!sendTimer) sendTimer = setInterval(pushLocation, 45000);
  setGpsDot('', 'در حال اتصال…');
}

function stopTracking() {
  if (watchId) { navigator.geolocation.clearWatch(watchId); watchId = null; }
  if (sendTimer) { clearInterval(sendTimer); sendTimer = null; }
  setGpsDot('', 'خاموش');
}

async function pushLocation() {
  if (!GPS) return;
  const pt = Object.assign({}, GPS, { route_id: ROUTE?.id || null });
  try {
    const b = await navigator.getBattery?.();
    if (b) pt.battery = Math.round(b.level * 100);
  } catch (e) { /* پشتیبانی نمی‌شود */ }

  const d = await api('/driver/location', 'POST', pt);
  if (!d?.success) queuePoint(pt);
}

/* صف آفلاین */
function queuePoint(pt) {
  try {
    const q = JSON.parse(localStorage.getItem('kcrm_drv_queue') || '[]');
    q.push(pt);
    localStorage.setItem('kcrm_drv_queue', JSON.stringify(q.slice(-200)));
  } catch (e) { /* حافظه پر است */ }
}

async function flushQueue() {
  let q = [];
  try { q = JSON.parse(localStorage.getItem('kcrm_drv_queue') || '[]'); } catch (e) { return; }
  if (!q.length) return;
  const d = await api('/driver/location', 'POST', { points: q });
  if (d?.success) localStorage.removeItem('kcrm_drv_queue');
}
window.addEventListener('online', flushQueue);

/* ── نقشه ──────────────────────────────────────────────── */
let mapBusy = false;

async function initMap() {
  if (typeof L === 'undefined') {
    document.getElementById('drv-map').innerHTML =
      '<div class="empty-state"><p>کتابخانه نقشه بارگذاری نشد</p></div>';
    return;
  }
  if (mapBusy) return;

  if (!mapObj) {
    mapBusy = true;
    try {
      // KMap کلید نشان را می‌گیرد؛ بدون کلید به OSM برمی‌گردد
      mapObj = (typeof KMap !== 'undefined')
        ? await KMap.create('drv-map', { center: [35.6892, 51.389], zoom: 12 }, TOKEN)
        : L.map('drv-map', { center: [35.6892, 51.389], zoom: 12 });
      if (typeof KMap === 'undefined') {
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
                    { attribution: '© OpenStreetMap', maxZoom: 19 }).addTo(mapObj);
      }
    } catch (e) {
      document.getElementById('drv-map').innerHTML =
        '<div class="empty-state"><p>بارگذاری نقشه ناموفق بود</p></div>';
      mapBusy = false;
      return;
    }
    mapBusy = false;
  }
  mapMarkers.forEach(m => mapObj.removeLayer(m));
  mapMarkers = [];

  const COL = { delivered:'#22C55E', partial:'#F5820A', failed:'#EF4444',
                on_way:'#3B82F6', pending:'#6B6878', packed:'#6B6878' };
  const LBL = { delivered:'تحویل شد', partial:'تحویل جزئی', failed:'ناموفق',
                on_way:'در راه', pending:'در انتظار', packed:'آماده' };

  const pts = [];
  const line = [];

  STOPS.forEach((s, i) => {
    if (!s.lat || !s.lng) return;
    const col = COL[s.status] || '#6B6878';
    const ll = [Number(s.lat), Number(s.lng)];

    const m = L.marker(ll, {
      icon: L.divIcon({
        className: '',
        html: `<div style="width:30px;height:30px;border-radius:50%;background:${col};
               color:var(--fg);display:flex;align-items:center;justify-content:center;
               font-weight:800;font-size:13px;border:2.5px solid var(--fg);
               box-shadow:0 2px 8px rgba(0,0,0,.5);">${i + 1}</div>`,
        iconSize: [30, 30], iconAnchor: [15, 15],
      }),
    }).addTo(mapObj).bindPopup(
      `<b>${esc(s.store_name || '')}</b><br>${esc(s.address || 'بدون آدرس')}` +
      `<br><span style="color:${col}">${LBL[s.status] || s.status}</span>`);

    mapMarkers.push(m);
    pts.push(ll);
    line.push(ll);
  });

  // خط سیر مسیر به ترتیب توقف‌ها
  if (line.length > 1) {
    const path = L.polyline(line, {
      color: '#F5820A', weight: 3.5, opacity: .85,
      dashArray: '9 7', lineJoin: 'round',
    }).addTo(mapObj);
    mapMarkers.push(path);
  }

  // موقعیت راننده
  if (GPS) {
    const me = L.circleMarker([GPS.lat, GPS.lng], {
      radius: 8, color: 'var(--fg)', weight: 3,
      fillColor: '#3B82F6', fillOpacity: 1,
    }).addTo(mapObj).bindPopup('موقعیت شما');
    mapMarkers.push(me);
    pts.push([GPS.lat, GPS.lng]);
  }

  if (pts.length) mapObj.fitBounds(pts, { padding: [40, 40], maxZoom: 15 });
  setTimeout(() => mapObj.invalidateSize(), 150);

}

/* تمرکز نقشه روی یک توقف */
function focusStop(i) {
  const s = STOPS[i];
  if (!s || !s.lat || !s.lng || !mapObj) return;
  mapObj.setView([Number(s.lat), Number(s.lng)], 16, { animate: true });
  const mk = mapMarkers[i];
  if (mk && mk.openPopup) mk.openPopup();
  document.getElementById('drv-map')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

/* ── ابزار ─────────────────────────────────────────────── */
function esc(s) {
  return String(s == null ? '' : s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

function emptyState(msg) {
  return `<div class="empty-state">
    <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor"
         stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
      <path d="M5 18H3a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h11a1 1 0 0 1 1 1v11"/>
      <path d="M14 9h4l3 3v5a1 1 0 0 1-1 1h-2"/>
      <circle cx="7.5" cy="18.5" r="2.5"/><circle cx="17.5" cy="18.5" r="2.5"/>
    </svg>
    <p>${esc(msg)}</p></div>`;
}

function openSheet(id)  { document.getElementById(id).classList.add('open'); }
function closeSheet(id) { document.getElementById(id).classList.remove('open'); }

// ═══ theme-all-v1 — تم روشن و تیره ═══
const THM_ICON = {
    moon: '<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>',
    sun:  '<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>'
};

function thmApply(mode){
    const light = mode === 'light';
    document.documentElement.setAttribute('data-theme', light ? 'light' : 'dark');
    document.querySelectorAll('.thm-btn').forEach(b => {
        b.innerHTML = light ? THM_ICON.moon : THM_ICON.sun;
    });
    const m = document.querySelector('meta[name="theme-color"]');
    if (m) m.setAttribute('content', light ? '#FFFFFF' : '#070709');
    try { localStorage.setItem('kcrm_theme', light ? 'light' : 'dark'); } catch(e){}
}

function thmToggle(){
    thmApply(document.documentElement.getAttribute('data-theme') === 'light' ? 'dark' : 'light');
}

function thmInit(){
    let m = 'dark';
    try { m = localStorage.getItem('kcrm_theme') || 'dark'; } catch(e){}
    thmApply(m);
}

if (document.readyState === 'loading')
    document.addEventListener('DOMContentLoaded', thmInit);
else thmInit();


// ═══════════════════════════════════════════════════════════
//  supervise-banner-v1 — نوار بازگشت از حالت نظارت
//
//  همتای نوار panel/assets/app.js، ولی برای این اپ.
//
//  بالای صفحه می‌نشیند نه پایین: این اپ .bottomnav ثابت دارد و
//  نوار پایینی رویش می‌افتاد. هدر ثابت ندارد، پس padding-top
//  روی body چیدمان را درست جابه‌جا می‌کند.
// ═══════════════════════════════════════════════════════════
(function () {
    // ═══ admin-banner-v1 ═══
    // شرط گسترش پیدا کرد: نظارت مدیرکل یا ورود سوپرادمین.
    var back = null, svAdmin = null;
    try {
        back    = sessionStorage.getItem('sv_back_token');
        svAdmin = sessionStorage.getItem('sv_admin_return');
    } catch (e) { return; }
    if (!back && !svAdmin) return;

    function show() {
        if (document.getElementById('sv-bar')) return;
        var label = '';
        var who = '';   // supervise-name-v1
        var co  = '';   // admin-banner-v1
        try {
            label = sessionStorage.getItem('sv_label')   || '';
            who   = sessionStorage.getItem('sv_user')    || '';
            co    = sessionStorage.getItem('sv_company') || '';
        } catch (e) {}

        var bar = document.createElement('div');
        bar.id = 'sv-bar';
        bar.style.cssText = 'position:fixed;top:0;left:0;right:0;z-index:9999;' +
            'background:rgba(245,130,10,.95);color:#fff;padding:9px 16px;' +
            'display:flex;align-items:center;justify-content:center;gap:14px;' +
            'font-family:inherit;font-size:12.5px;font-weight:700;' +
            'box-shadow:0 3px 14px rgba(0,0,0,.35);';
        // admin-banner-v1
        var txt = svAdmin
            ? 'حالت ادمین — ' + (co ? co + ' · ' : '') + label + (who ? ': ' + who : '')
            : 'حالت نظارت — ' + label + (who ? ': ' + who : '');
        var btnTxt = svAdmin ? 'بازگشت به پنل ادمین' : 'بازگشت به پنل مدیرکل';
        bar.innerHTML =
            '<span>' + txt + '</span>' +
            '<button id="sv-bar-btn" style="background:#fff;color:#B45309;border:none;' +
            'border-radius:8px;padding:5px 14px;font-family:inherit;font-size:12px;' +
            'font-weight:800;cursor:pointer;">' + btnTxt + '</button>';
        document.body.appendChild(bar);
        // sv-bar-scroll-fix-v1 — این خط اسکرول را می‌شکست:
        // body با height:100% و overflow:hidden قفل است، پس padding
        // ارتفاع مفید را بیشتر می‌کرد بدون اینکه جایی برود.
        // document.body.style.paddingTop = '42px';

        var btn = document.getElementById('sv-bar-btn');
        if (btn) btn.addEventListener('click', window.svBack);
    }

    window.svBack = function () {
        try {
            // نشست قبلی همین اپ برگردد؛ اگر نبود، کلید پاک شود تا
            // نشست نظارتی روی دستگاه نماند.
            var kt = sessionStorage.getItem('sv_app_token_key');
            var ku = sessionStorage.getItem('sv_app_user_key');
            var pt = sessionStorage.getItem('sv_prev_token');
            var pu = sessionStorage.getItem('sv_prev_user');
            if (kt) { if (pt) localStorage.setItem(kt, pt); else localStorage.removeItem(kt); }
            if (ku) { if (pu) localStorage.setItem(ku, pu); else localStorage.removeItem(ku); }

            ['sv_back_token', 'sv_back_user', 'sv_label', 'sv_user',
             'sv_prev_token', 'sv_prev_user',
             'sv_app_token_key', 'sv_app_user_key',
             'sv_admin_return', 'sv_company']          // admin-banner-v1
                .forEach(function (k) { sessionStorage.removeItem(k); });
        } catch (e) {}
        // admin-banner-v1 — مقصد بسته به مبدأ
        window.location.replace(svAdmin
            ? svAdmin
            : '/panel/dash-manager.html?sv=' + Date.now());
    };

    if (document.readyState === 'loading')
        document.addEventListener('DOMContentLoaded', show);
    else show();
})();
