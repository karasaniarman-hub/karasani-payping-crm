function _loginUrl(){
    try{
        const s=localStorage.getItem('kcrm_panel_slug');
        if(s) return '/'+s;
        const comp=JSON.parse(localStorage.getItem('kcrm_panel_company')||'null');
        if(comp && comp.slug) return '/'+comp.slug;
    }catch(e){}
    return '/panel/login-otp.html';
}
const API = '/api';
// اعمال تم ذخیره‌شده (روشن/تیره)
(function(){ if(localStorage.getItem('kcrm_theme')==='light') document.documentElement.classList.add('light-pending'); })();
function applyTheme(){ const t=localStorage.getItem('kcrm_theme'); if(t==='light') document.body.classList.add('light'); else document.body.classList.remove('light'); }
function toggleTheme(){ const isLight=document.body.classList.toggle('light'); localStorage.setItem('kcrm_theme', isLight?'light':'dark'); const b=document.getElementById('theme-btn'); if(b) b.innerHTML=themeIcon(isLight); }
function themeIcon(isLight){ return isLight
  ? '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>'
  : '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>'; }

let authToken   = localStorage.getItem('kcrm_panel_token');
let currentUser = JSON.parse(localStorage.getItem('kcrm_panel_user') || 'null');
let currentComp = JSON.parse(localStorage.getItem('kcrm_panel_company') || 'null');

async function api(path, method = 'GET', body = null) {
    const opts = { method, headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + authToken } };
    if (body) opts.body = JSON.stringify(body);
    try {
        const res  = await fetch(API + path, opts);
        const data = await res.json();
        if (res.status === 401) { logout(); return null; }
        return data;
    } catch(e) { showToast('خطا در اتصال به سرور', 'error'); return null; }
}

function doLogout() {
    const _u=_loginUrl();
    ['kcrm_panel_token','kcrm_panel_user','kcrm_panel_company','kcrm_panel_slug'].forEach(k=>localStorage.removeItem(k));
    location.href=_u;
}
function logout() {
    const _u=_loginUrl();
    ['kcrm_panel_token','kcrm_panel_user','kcrm_panel_company','kcrm_panel_slug'].forEach(k => localStorage.removeItem(k));
    window.location.href = _u;
}

function requireAuth() {
    if (!authToken || !currentUser) { window.location.href = _loginUrl(); return false; }
    if (!currentUser.full_name && currentUser.name) {
        currentUser.full_name = currentUser.name;
        localStorage.setItem('kcrm_panel_user', JSON.stringify(currentUser));
    }
    return true;
}

function showToast(msg, type = 'success') {
    const t = document.createElement('div');
    t.style.cssText = `position:fixed;bottom:24px;left:24px;z-index:9999;background:${type==='error'?'#1a0a0a':'#06140e'};border:1px solid ${type==='error'?'rgba(239,68,68,0.4)':'rgba(16,185,129,0.4)'};color:${type==='error'?'#EF4444':'#10B981'};padding:12px 18px;border-radius:12px;font-size:13px;font-family:inherit;direction:rtl;animation:fadeUp .3s ease;box-shadow:0 8px 24px rgba(0,0,0,0.4);`;
    t.style.display='flex'; t.style.alignItems='center'; t.style.gap='8px';
    t.innerHTML = (type==='error'
        ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>'
        : '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>') + '<span></span>';
    t.querySelector('span').textContent = msg;
    document.body.appendChild(t);
    setTimeout(()=>t.remove(), 3500);
}

function showAlert(id, msg) { const e=document.getElementById(id); if(e){e.textContent=msg;e.style.display='flex';} }
function hideAlert(id)       { const e=document.getElementById(id); if(e)e.style.display='none'; }
function setLoading(id, v)   { const b=document.getElementById(id); if(b){b.disabled=v;b.textContent=v?'در حال بارگذاری...':b.dataset.label;} }
function openModal(id)       { document.getElementById(id)?.classList.add('open'); }
function closeModal(id)      { document.getElementById(id)?.classList.remove('open'); }
function formatNum(n)        { return Number(n||0).toLocaleString('en-US'); }
function formatDate(d)       { if(!d)return '—'; return new Date(d).toLocaleDateString('fa-IR-u-nu-latn'); }
function daysLeft(e)         { if(!e)return 0; return Math.ceil((new Date(e)-new Date())/86400000); }

function planBadge(plan) {
    const m={'برنزی':'badge-orange','نقره‌ای':'badge-gray','طلایی':'badge-gold','سازمانی':'badge-purple'};
    return `<span class="badge ${m[plan]||'badge-gray'}">${plan||'—'}</span>`;
}
function statusBadge(s) {
    if(s==='active')    return '<span class="badge badge-green"><span class="dot"></span>فعال</span>';
    if(s==='expired')   return '<span class="badge badge-red"><span class="dot"></span>منقضی</span>';
    if(s==='completed') return '<span class="badge badge-green"><span class="dot"></span>تکمیل</span>';
    if(s==='pending')   return '<span class="badge badge-orange"><span class="dot"></span>در انتظار</span>';
    if(s==='confirmed') return '<span class="badge badge-blue"><span class="dot"></span>تأیید شده</span>';
    if(s==='cancelled') return '<span class="badge badge-red"><span class="dot"></span>لغو شده</span>';
    return `<span class="badge badge-gray">${s||'—'}</span>`;
}
function avatar(name, color='#10B981', size='sm') {
    return `<span class="avatar avatar-${size}" style="background:${color}22;border:1.5px solid ${color}44;color:${color}">${name?.[0]||'?'}</span>`;
}

function confirmDialog(msg, cb) {
    const el = document.createElement('div');
    el.className = 'modal-bg open';
    el.innerHTML = `<div class="modal" style="max-width:360px;text-align:center;"><div style="color:#F5820A;margin-bottom:12px;display:flex;justify-content:center;"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div><div style="font-size:15px;font-weight:800;color:#F0EEE8;margin-bottom:8px;">تأیید عملیات</div><div style="font-size:13px;color:#9B98A8;margin-bottom:24px;">${msg}</div><div style="display:flex;gap:10px;justify-content:center;"><button class="btn btn-danger" id="cy">بله</button><button class="btn btn-ghost" id="cn">انصراف</button></div></div>`;
    document.body.appendChild(el);
    document.getElementById('cy').onclick = ()=>{ el.remove(); cb(true); };
    document.getElementById('cn').onclick = ()=>{ el.remove(); cb(false); };
}

function getLicenseDays() { return currentComp ? daysLeft(currentComp.expires) : 0; }


const MENU_ICONS = {
  '\uD83D\uDCCA':'<path d="M3 3v18h18"/><rect x="7" y="10" width="3" height="7"/><rect x="12" y="6" width="3" height="11"/><rect x="17" y="13" width="3" height="4"/>',
  '\uD83D\uDC65':'<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
  '\uD83D\uDC64':'<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
  '\uD83C\uDFED':'<path d="M2 20h20"/><path d="M2 20V8l6 4V8l6 4V8l6 4v8"/>',
  '\uD83C\uDFEA':'<path d="M3 9h18l-1-5H4L3 9z"/><path d="M4 9v11a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V9"/><path d="M9 21v-6h6v6"/>',
  '\uD83D\uDCC8':'<path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/>',
  '\u2699\uFE0F':'<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
  '\uD83D\uDED2':'<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/>',
  '\uD83D\uDCE6':'<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
  '\uD83D\uDCCD':'<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
  '\uD83D\uDCB8':'<rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/>',
  '\uD83D\uDCB0':'<line x1="12" y1="2" x2="12" y2="22"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
  '\uD83D\uDE9A':'<path d="M5 18H3a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h11a1 1 0 0 1 1 1v11"/><path d="M14 9h4l3 3v5a1 1 0 0 1-1 1h-2"/><circle cx="7.5" cy="18.5" r="2.5"/><circle cx="17.5" cy="18.5" r="2.5"/>',
  '\uD83D\uDCB3':'<rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/><line x1="6" y1="15" x2="10" y2="15"/>',
  '\uD83C\uDFE6':'<line x1="3" y1="22" x2="21" y2="22"/><line x1="6" y1="18" x2="6" y2="11"/><line x1="10" y1="18" x2="10" y2="11"/><line x1="14" y1="18" x2="14" y2="11"/><line x1="18" y1="18" x2="18" y2="11"/><polygon points="12 2 20 7 4 7"/>'
};
function svgIcon(emoji){
  const p = MENU_ICONS[emoji];
  if(!p) return emoji;
  return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'+p+'</svg>';
}

function renderSidebar(active){
    active = active || 'dashboard';
    const color = currentComp?.color || '#10B981';
    const role  = currentUser?.role || 'manager';
    const roleLabels = {
        manager:'مدیرکل', supervisor:'سرپرست تبلیغات', visitor:'ویزیتور',
        marketing:'سرپرست فروش', warehouse:'سرپرست انبار',
        dispatcher:'سرپرست پخش', accountant:'سرپرست حسابداری', driver:'راننده'
    };
    const navMap = {
        manager:[
            {s:'منو اصلی'},
            {h:'dash-manager.html',    i:'📊', l:'داشبورد',        k:'dashboard'},
            {h:'staff.html',        i:'👥', l:'مدیریت کاربران', k:'staff'},
            {h:'warehouses.html',   i:'🏭', l:'انبارها',        k:'warehouses'},
            {h:'analytics.html',    i:'📈', l:'گزارشات',        k:'analytics'},
            // wallet-hide-v1 — آیتم کیف پول از منو حذف شد
            {h:'wooconnect.html',   i:'🌐', l:'اتصال ووکامرس',  k:'wooconnect'},  // woo-connect-v3
            {h:'settings.html',     i:'⚙️', l:'تنظیمات',        k:'settings'},
                    {h:'tickets.html',    i:'🔔', l:'تیکت‌ها',       k:'tickets'},
                    {h:'wh-reports.html', i:'📋', l:'گزارش انبار', k:'wh-reports'},
        ],
        supervisor:[
            {s:'فروش'},
            {h:'dash-ads.html',    i:'📊', l:'داشبورد',     k:'dashboard'},
            {h:'salesmanager.html', i:'👤', l:'ویزیتورها',   k:'visitors'},
            {h:'scoring.html',      i:'🏆', l:'امتیازدهی ویزیتورها', k:'scoring'},  // scoring-page-v1
            {h:'stores.html',       i:'🏪', l:'فروشگاه‌ها',  k:'stores'},
            {h:'visits.html',       i:'📍', l:'بازدیدها',    k:'visits'},
            {h:'orders.html',       i:'🛒', l:'سفارشات',     k:'orders'},
            {h:'analytics.html',    i:'📈', l:'تحلیل‌ها',    k:'analytics'},
            {h:'commissions.html',  i:'💸', l:'پورسانت',     k:'commissions'},
                    {h:'tickets.html',    i:'🔔', l:'تیکت‌ها',       k:'tickets'},
        ],
        marketing:[
            {s:'فروش'},
            {h:'dash-sales.html',    i:'📊', l:'داشبورد',     k:'dashboard'},
            {h:'salesmanager.html', i:'👤', l:'ویزیتورها',   k:'visitors'},
            {h:'scoring.html',      i:'🏆', l:'امتیازدهی ویزیتورها', k:'scoring'},  // scoring-page-v1
            {h:'stores.html',       i:'🏪', l:'فروشگاه‌ها',  k:'stores'},
            {h:'products.html',     i:'📦', l:'محصولات',     k:'products'},
            {h:'visits.html',       i:'📍', l:'بازدیدها',    k:'visits'},
            {h:'orders.html',       i:'🛒', l:'سفارشات',     k:'orders'},
            {h:'sitecustomers.html', i:'🌐', l:'مشتریان سایت', k:'sitecustomers'},  // woo-connect-v3
            {h:'analytics.html',    i:'📈', l:'تحلیل‌ها',    k:'analytics'},
            {h:'commissions.html',  i:'💸', l:'پورسانت',     k:'commissions'},
                    {h:'tickets.html',    i:'🔔', l:'تیکت‌ها',       k:'tickets'},
        ],
        warehouse:[
            {s:'مدیریت انبار'},
            {h:'dash-warehouse.html',  i:'📊', l:'داشبورد',   k:'dashboard'},
            // stock-authority-v3 — «محصولات» حذف شد: کاتالوگ با سرپرست فروش است
            {h:'orders.html',     i:'🛒', l:'سفارشات',   k:'orders'},
                    {h:'tickets.html',    i:'🔔', l:'تیکت‌ها',       k:'tickets'},
                    {h:'warehouse-panel.html', i:'🏭', l:'انبار', k:'warehouse-panel'},
                    {h:'wh-reports.html', i:'📋', l:'گزارش انبار', k:'wh-reports'},
                    {h:'wh-count.html', i:'📏', l:'انبارگردانی', k:'wh-count'},
                    {h:'wh-production.html', i:'⚙️', l:'تولید', k:'wh-production'},
        ],
        dispatcher:[
            {s:'مدیریت پخش'},
            {h:'dash-dispatch.html',  i:'📊', l:'داشبورد',   k:'dashboard'},
            {h:'dispatch.html',   i:'🚚', l:'مسیربندی',  k:'dispatch'},
            {h:'drivers.html',    i:'🧑‍✈️', l:'رانندگان',   k:'drivers'},
            // ship-methods-v1 — تعریف روش‌های ارسال توسط سرپرست پخش
            {h:'ship-methods.html', i:'⚙️', l:'روش‌های ارسال', k:'ship-methods'},
            {h:'orders.html',     i:'🛒', l:'سفارشات',   k:'orders'},
                    {h:'tickets.html',    i:'🔔', l:'تیکت‌ها',       k:'tickets'},
        ],
        accountant:[
            {s:'مدیریت مالی'},
            {h:'dash-accounting.html',  i:'📊', l:'داشبورد',        k:'dashboard'},
            {h:'accounting.html', i:'💰', l:'حسابداری',       k:'accounting'},
            {h:'orders.html',     i:'🛒', l:'فاکتورها',        k:'orders'},
            // finance-panel-v1 — دفتر وصولی و بدهی فروشگاه‌ها
            {h:'settlements.html', i:'🧾', l:'وصولی و بدهی', k:'settlements'},
            // commission-fix-v1 — حسابدار پورسانت را پرداخت می‌کند،
            // پس باید به صفحه‌اش دسترسی داشته باشد
            {h:'commissions.html', i:'💸', l:'پورسانت', k:'commissions'},
            // accounting-core-v1 — دفتر روزنامه و کدینگ حساب
            {h:'journal.html',  i:'📒', l:'دفتر روزنامه', k:'journal'},
            {h:'accounts.html', i:'🗂️', l:'کدینگ حساب',  k:'accounts'},
            // cleanup-v1 — «اطلاعات بانکی» حذف شد: در اختیار مدیرکل می‌ماند
                    {h:'tickets.html',    i:'🔔', l:'تیکت‌ها',       k:'tickets'},
        ],
    };

    const items = navMap[role] || navMap.manager;
    const links = items.map(item => {
        if(item.s) return `<div class="nav-section">${item.s}</div>`;
        const isActive = active === item.k;
        const st = isActive ? `border-right-color:${color};color:${color};background:${color}15;` : '';
        return `<a href="${item.h}" class="nav-item ${isActive?'active':''}" style="${st}">${item.l}</a>`;
    }).join('');

    const userName = currentUser?.full_name || currentUser?.name || 'کاربر';
    const expDays  = currentComp?.expires ? Math.ceil((new Date(currentComp.expires)-new Date())/86400000) : 0;
    const companyLogo = (typeof currentComp?.logo === 'string' && /^\/uploads\/[A-Za-z0-9_-]+\.(?:png|jpe?g|webp)$/i.test(currentComp.logo)) ? currentComp.logo : '';
    const companyInitial = currentComp?.name?.[0] || 'K';

    return `<div class="sidebar">
        <div class="sidebar-brand">
            <div style="position:relative;width:64px;height:64px;flex:0 0 64px;">
                <div class="logo" style="background:${color};position:absolute;inset:0;${companyLogo?'display:none;':''}">${companyInitial}</div>
                ${companyLogo ? `<img src="${companyLogo}" alt="" style="position:absolute;inset:0;width:64px;height:64px;object-fit:contain;background:transparent;" onerror="this.previousElementSibling.style.display='flex';this.remove()">` : ''}
            </div>
            <div>
                <div class="name">${currentComp?.name||'CRM'}</div>
                <div class="role" style="color:${color};">${roleLabels[role]||role}</div>
            </div>
        </div>
        <div class="sidebar-nav">${links}</div>
        <div class="sidebar-footer">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;">
                <div>
                    <div style="font-size:12px;font-weight:700;color:#F0EEE8;">${userName}</div>
                    <div style="font-size:10px;color:#6B6878;">${roleLabels[role]||role}</div>
                </div>
                <div style="width:32px;height:32px;background:${color}22;border:1.5px solid ${color}44;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:900;color:${color};">${userName[0]}</div>
            </div>
            ${expDays>0&&expDays<=30?`<div class="badge badge-orange" style="width:100%;justify-content:center;margin-bottom:8px;">⏳ ${expDays} روز تا انقضا</div>`:''}
            <button onclick="doLogout()" class="btn btn-ghost btn-sm" style="width:100%;justify-content:center;">خروج</button>
        </div>
    </div>`;
}

function renderTopbar(title, subtitle='') {
    setTimeout(applyTheme,0);
    const isLight=localStorage.getItem('kcrm_theme')==='light';
    return `<div class="topbar">
        <button class="menu-toggle" onclick="toggleSidebar()"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="4" y1="6" x2="20" y2="6"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="18" x2="20" y2="18"/></svg></button>
        <div>
            <div style="font-size:16px;font-weight:900;color:var(--text);">${title}</div>
            ${subtitle?`<div style="font-size:11px;color:var(--muted);">${subtitle}</div>`:''}
        </div>
        <div style="display:flex;align-items:center;gap:10px;">
            ${kcBellHtml()}<button id="theme-btn" onclick="toggleTheme()" title="تغییر تم" style="width:34px;height:34px;border-radius:9px;border:1px solid var(--border);background:var(--card);color:var(--text);display:flex;align-items:center;justify-content:center;cursor:pointer;">${themeIcon(isLight)}</button>
            <div style="font-size:11px;color:var(--muted);">${new Date().toLocaleDateString('fa-IR-u-nu-latn',{weekday:'long',year:'numeric',month:'long',day:'numeric'})}</div>
            <span class="badge badge-green"><span class="dot"></span>آنلاین</span>
        </div>
    </div>`;
}

// ── منوی موبایل (همبرگری) ──
function toggleSidebar(){
    const sb = document.querySelector('#sidebar .sidebar') || document.querySelector('.sidebar');
    if(!sb) return;
    let ov = document.getElementById('sb-overlay');
    if(!ov){
        ov = document.createElement('div');
        ov.id = 'sb-overlay';
        ov.className = 'sidebar-overlay';
        ov.onclick = closeSidebar;
        document.body.appendChild(ov);
    }
    const opening = !sb.classList.contains('open');
    sb.classList.toggle('open', opening);
    ov.classList.toggle('show', opening);
}
function closeSidebar(){
    const sb = document.querySelector('#sidebar .sidebar') || document.querySelector('.sidebar');
    const ov = document.getElementById('sb-overlay');
    if(sb) sb.classList.remove('open');
    if(ov) ov.classList.remove('show');
}

// ═══ panel-pwa-v1 — هویت اپ بر اساس شرکت و نقش ═══
function kcApplyPwaIdentity(){
    try {
        const roleLabels = {
            manager:'مدیرکل', marketing:'سرپرست فروش', supervisor:'سرپرست تبلیغات',
            warehouse:'سرپرست انبار', dispatcher:'سرپرست پخش', accountant:'حسابداری'
        };
        const role = (currentUser && currentUser.role) || '';
        const slug = localStorage.getItem('kcrm_panel_slug') || (currentComp && currentComp.slug) || '';
        const name = (currentComp && currentComp.name) || '';
        const lbl  = roleLabels[role] || 'پنل';

        // manifest پویا
        const link = document.getElementById('kc-manifest');
        if (link && (slug || role)) {
            link.href = '/panel/manifest.php?c=' + encodeURIComponent(slug) +
                        '&r=' + encodeURIComponent(role);
        }

        // عنوان صفحه — همان چیزی که زیر آیکون هم دیده می‌شود
        if (name) document.title = lbl + ' ' + name + ' — کاراسانی';
        else      document.title = lbl + ' — کاراسانی';

        // نام اپ برای iOS
        let m = document.querySelector('meta[name="apple-mobile-web-app-title"]');
        if (!m) {
            m = document.createElement('meta');
            m.name = 'apple-mobile-web-app-title';
            document.head.appendChild(m);
        }
        m.content = name ? (lbl + ' ' + name) : ('کاراسانی — ' + lbl);
    } catch (e) { /* بی‌صدا */ }
}

if (document.readyState === 'loading')
    document.addEventListener('DOMContentLoaded', kcApplyPwaIdentity);
else
    kcApplyPwaIdentity();

// ═══ tickets-v1 — زنگولهٔ تیکت ═══
let KC_BELL_TIMER = null;

function kcBellHtml(){
    return '<a href="tickets.html" id="kc-bell" title="تیکت‌ها" ' +
        'style="position:relative;display:inline-flex;align-items:center;justify-content:center;' +
        'width:38px;height:38px;border-radius:11px;background:rgba(255,255,255,.04);' +
        'border:1px solid rgba(255,255,255,.08);color:var(--muted);text-decoration:none;' +
        'transition:.15s;flex-shrink:0;">' +
        '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" ' +
        'stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
        '<path d="M10.268 21a2 2 0 0 0 3.464 0"/>' +
        '<path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673' +
        'C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/>' +
        '</svg>' +
        '<span id="kc-bell-badge" style="display:none;position:absolute;top:-4px;left:-4px;' +
        'min-width:18px;height:18px;padding:0 4px;border-radius:9px;background:#EF4444;' +
        'color:#fff;font-size:10.5px;font-weight:800;line-height:18px;text-align:center;">' +
        '</span></a>';
}

function kcSetBell(n){
    const b = document.getElementById('kc-bell-badge');
    const a = document.getElementById('kc-bell');
    if (!b) return;
    n = parseInt(n) || 0;
    if (n > 0) {
        b.textContent = n > 99 ? '۹۹+' : Number(n).toLocaleString('en-US');
        b.style.display = 'block';
        if (a) { a.style.borderColor = 'rgba(239,68,68,.35)'; a.style.color = '#EF4444'; }
    } else {
        b.style.display = 'none';
        if (a) { a.style.borderColor = 'rgba(255,255,255,.08)'; a.style.color = 'var(--muted)'; }
    }
}

async function kcPollBell(){
    try {
        const res = await fetch(API + '/tickets/unread',
            { headers: { 'Authorization': 'Bearer ' + authToken } });
        const d = await res.json();
        if (d?.success) kcSetBell(d.count || 0);
    } catch (e) { /* بی‌صدا */ }
}

function kcStartBell(){
    if (!document.getElementById('kc-bell')) return;
    kcPollBell();
    if (KC_BELL_TIMER) clearInterval(KC_BELL_TIMER);
    KC_BELL_TIMER = setInterval(function(){
        if (!document.hidden) kcPollBell();
    }, 60000);
}

if (document.readyState === "loading")
    document.addEventListener("DOMContentLoaded", function(){ setTimeout(kcStartBell, 400); });
else setTimeout(kcStartBell, 400);

// ═══ panel-theme-fix-v1 — همگام‌سازی دو سازوکار تم ═══
(function(){
    function sync(){
        var light = document.body.classList.contains('light');
        document.documentElement.setAttribute('data-theme', light ? 'light' : 'dark');
    }
    // هنگام بارگذاری
    if (document.readyState === 'loading')
        document.addEventListener('DOMContentLoaded', sync);
    else sync();

    // هنگام تغییر تم
    var orig = window.toggleTheme;
    if (typeof orig === 'function') {
        window.toggleTheme = function(){ orig.apply(this, arguments); sync(); };
    }
})();

// ═══ supervise-v1 — نوار بازگشت از حالت نظارت ═══
(function(){
    // ═══ admin-banner-v1 ═══
    // شرط گسترش پیدا کرد، جایگزین نشد: نظارت مدیرکل با
    // sv_back_token، ورود سوپرادمین با sv_admin_return.
    let back = null, svAdmin = null;
    try {
        back    = sessionStorage.getItem('sv_back_token');
        svAdmin = sessionStorage.getItem('sv_admin_return');
    } catch(e){ return; }
    if (!back && !svAdmin) return;

    function show(){
        if (document.getElementById('sv-bar')) return;
        const label = sessionStorage.getItem('sv_label') || '';
        // supervise-name-v1 — نام کاربر، اگر ثبت شده باشد
        const who = sessionStorage.getItem('sv_user') || '';
        const bar = document.createElement('div');
        bar.id = 'sv-bar';
        bar.style.cssText = 'position:fixed;bottom:0;left:0;right:0;z-index:9999;' +
            'background:rgba(245,130,10,.95);color:#fff;padding:9px 16px;' +
            'display:flex;align-items:center;justify-content:center;gap:14px;' +
            'font-family:inherit;font-size:12.5px;font-weight:700;' +
            'box-shadow:0 -3px 14px rgba(0,0,0,.35);';
        // admin-banner-v1 — نام شرکت فقط در حالت ادمین معنا دارد
        const co  = sessionStorage.getItem('sv_company') || '';
        const txt = svAdmin
            ? 'حالت ادمین — ' + (co ? co + ' · ' : '') + label + (who ? ': ' + who : '')
            : 'حالت نظارت — پنل ' + label + (who ? ': ' + who : '');
        const btn = svAdmin ? 'بازگشت به پنل ادمین' : 'بازگشت به پنل مدیرکل';
        bar.innerHTML =
            '<span>' + txt + '</span>' +
            '<button onclick="svBack()" style="background:#fff;color:#B45309;border:none;' +
            'border-radius:8px;padding:5px 14px;font-family:inherit;font-size:12px;' +
            'font-weight:800;cursor:pointer;">' + btn + '</button>';
        document.body.appendChild(bar);
        document.body.style.paddingBottom = '46px';
    }

    window.svBack = function(){
        // ═══ admin-banner-v1 ═══
        // حالت ادمین: توکن بازگشتی وجود ندارد چون تب تازه است.
        // به جایش نشست قبلی همین اپ برمی‌گردد و به پنل ادمین
        // می‌رویم. نشست خود سوپرادمین (kcrm_token) اصلاً لمس
        // نشده، پس تب اصلی سالم است.
        if (svAdmin) {
            try {
                const kt = sessionStorage.getItem('sv_app_token_key');
                const ku = sessionStorage.getItem('sv_app_user_key');
                const pt = sessionStorage.getItem('sv_prev_token');
                const pu = sessionStorage.getItem('sv_prev_user');
                if (kt) { if (pt) localStorage.setItem(kt, pt); else localStorage.removeItem(kt); }
                if (ku) { if (pu) localStorage.setItem(ku, pu); else localStorage.removeItem(ku); }
                ['sv_admin_return', 'sv_company', 'sv_label', 'sv_user',
                 'sv_prev_token', 'sv_prev_user',
                 'sv_app_token_key', 'sv_app_user_key']
                    .forEach(function(k){ sessionStorage.removeItem(k); });
            } catch(e){}
            window.location.replace(svAdmin);
            return;
        }
        try {
            const t = sessionStorage.getItem('sv_back_token');
            const u = sessionStorage.getItem('sv_back_user');
            if (t) localStorage.setItem('kcrm_panel_token', t);
            if (u) localStorage.setItem('kcrm_panel_user', u);
            sessionStorage.removeItem('sv_back_token');
            sessionStorage.removeItem('sv_back_user');
            sessionStorage.removeItem('sv_label');
            // supervise-name-v1 — کلیدهای بسته‌های تازه هم پاک شوند
            ['sv_user', 'sv_prev_token', 'sv_prev_user',
             'sv_app_token_key', 'sv_app_user_key']
                .forEach(function(k){ sessionStorage.removeItem(k); });
        } catch(e){}
        window.location.replace('dash-manager.html?sv=' + Date.now());
    };

    if (document.readyState === 'loading')
        document.addEventListener('DOMContentLoaded', show);
    else show();
})();
