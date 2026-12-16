const API = '/api';

// XSS Guard
function esc(v){
    return String(v ?? '').replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}
(function(){ if(localStorage.getItem('kcrm_theme')==='light') document.documentElement.classList.add('light-pending'); })();
function applyTheme(){ if(localStorage.getItem('kcrm_theme')==='light') document.body.classList.add('light'); else document.body.classList.remove('light'); }
function toggleTheme(){ const l=document.body.classList.toggle('light'); localStorage.setItem('kcrm_theme', l?'light':'dark'); const b=document.getElementById('theme-btn'); if(b) b.innerHTML=themeIcon(l); }
function themeIcon(l){ return l
  ? '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><line x1="12" y1="1" x2="12" y2="3"/><line x1="12" y1="21" x2="12" y2="23"/><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"/><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"/><line x1="1" y1="12" x2="3" y2="12"/><line x1="21" y1="12" x2="23" y2="12"/><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"/><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"/></svg>'
  : '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>'; }
function toggleSidebar(){ const s=document.getElementById('sidebar'); let o=document.getElementById('drawer-overlay'); if(!o){ o=document.createElement('div'); o.id='drawer-overlay'; o.className='drawer-overlay'; o.onclick=toggleSidebar; document.body.appendChild(o); } s.classList.toggle('open'); o.classList.toggle('show'); }

let authToken = localStorage.getItem('kcrm_token');
let currentUser = JSON.parse(localStorage.getItem('kcrm_user') || 'null');

// ── API Helper ──
async function api(path, method = 'GET', body = null) {
    const opts = {
        method,
        headers: {
            'Content-Type': 'application/json',
            'Authorization': 'Bearer ' + authToken,
        }
    };
    if (body) opts.body = JSON.stringify(body);
    try {
        const res = await fetch(API + path, opts);
        const data = await res.json();
        if (res.status === 401) {
            logout();
            return null;
        }
        return data;
    } catch (e) {
        showToast('خطا در اتصال به سرور', 'error');
        return null;
    }
}

// ── Auth ──
async function login(username, password) {
    const data = await fetch(API + '/auth/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ username, password })
    }).then(r => r.json());

    if (!data.success) {
        showAlert('login-alert', data.error || 'خطا در ورود');
        return false;
    }

    if (data.user.role !== 'superadmin') {
        showAlert('login-alert', 'فقط سوپر ادمین می‌تواند وارد این پنل شود');
        return false;
    }

    authToken  = data.token;
    currentUser = data.user;
    localStorage.setItem('kcrm_token', authToken);
    localStorage.setItem('kcrm_user', JSON.stringify(currentUser));
    window.location.href = 'dashboard.html';
    return true;
}

function logout() {
    localStorage.removeItem('kcrm_token');
    localStorage.removeItem('kcrm_user');
    window.location.href = 'index.html';
}

function requireAuth() {
    if (!authToken || !currentUser) {
        window.location.href = 'index.html';
        return false;
    }
    return true;
}

// ── UI Helpers ──
function showToast(msg, type = 'success') {
    const t = document.createElement('div');
    t.style.cssText = `position:fixed;bottom:24px;left:24px;z-index:9999;background:${type==='error'?'#1a0a0a':'#0a1a0a'};border:1px solid ${type==='error'?'rgba(239,68,68,0.4)':'rgba(34,197,94,0.4)'};color:${type==='error'?'#EF4444':'#22C55E'};padding:12px 18px;border-radius:12px;font-size:13px;font-family:inherit;direction:rtl;animation:fadeUp .3s ease;box-shadow:0 8px 24px rgba(0,0,0,0.4);max-width:300px;`;
    t.textContent = (type === 'error' ? '' : '') + msg;
    document.body.appendChild(t);
    setTimeout(() => t.remove(), 3500);
}

function showAlert(id, msg) {
    const el = document.getElementById(id);
    if (el) { el.textContent = msg; el.style.display = 'flex'; }
}

function hideAlert(id) {
    const el = document.getElementById(id);
    if (el) el.style.display = 'none';
}

function setLoading(btnId, loading) {
    const btn = document.getElementById(btnId);
    if (!btn) return;
    btn.disabled = loading;
    btn.textContent = loading ? 'در حال بارگذاری...' : btn.dataset.label;
}

function openModal(id) {
    document.getElementById(id)?.classList.add('open');
}

function closeModal(id) {
    document.getElementById(id)?.classList.remove('open');
}

// ── Format ──
function formatNum(n) {
    return Number(n || 0).toLocaleString('en-US');
}

function formatDate(d) {
    if (!d) return '—';
    return new Date(d).toLocaleDateString('fa-IR-u-nu-latn');
}

function daysLeft(expires) {
    if (!expires) return 0;
    return Math.ceil((new Date(expires) - new Date()) / 86400000);
}

function planBadge(plan) {
    const map = {
        'برنزی':    'badge-orange',
        'نقره‌ای':  'badge-gray',
        'طلایی':    'badge-gold',
        'سازمانی':  'badge-purple',
    };
    return `<span class="badge ${map[plan]||'badge-gray'}">${plan||'—'}</span>`;
}

function statusBadge(status) {
    if (status === 'active')    return '<span class="badge badge-green"><span class="dot"></span>فعال</span>';
    if (status === 'expired')   return '<span class="badge badge-red"><span class="dot"></span>منقضی</span>';
    if (status === 'suspended') return '<span class="badge badge-orange"><span class="dot"></span>معلق</span>';
    return '<span class="badge badge-gray">—</span>';
}

function avatar(name, color = '#10B981', size = 'sm') {
    const letter = name?.[0] || '?';
    return `<span class="avatar avatar-${size}" style="background:${color}22;border:1.5px solid ${color}44;color:${color}">${letter}</span>`;
}

// ── Active nav ──
function setActiveNav() {
    const page = location.pathname.split('/').pop();
    document.querySelectorAll('.nav-item').forEach(el => {
        el.classList.toggle('active', el.dataset.page === page);
    });
}

// ── Mini chart bars ──
function miniBar(data, color = '#10B981') {
    const max = Math.max(...data, 1);
    return data.map(v => {
        const h = Math.round((v / max) * 100);
        return `<div style="flex:1;background:${v===max?color:color+'44'};height:${h}%;border-radius:2px 2px 0 0;"></div>`;
    }).join('');
}

// ── Confirm dialog ──
function confirm(msg, cb) {
    const el = document.createElement('div');
    el.className = 'modal-bg open';
    el.innerHTML = `
    <div class="modal" style="max-width:380px;text-align:center;">
        <div style="font-size:36px;margin-bottom:12px;"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div>
        <div style="font-size:15px;font-weight:800;color:#F0EEE8;margin-bottom:8px;">تأیید عملیات</div>
        <div style="font-size:13px;color:#9B98A8;margin-bottom:24px;">${msg}</div>
        <div style="display:flex;gap:10px;justify-content:center;">
            <button class="btn btn-danger" id="confirm-yes">بله، ادامه بده</button>
            <button class="btn btn-ghost" id="confirm-no">انصراف</button>
        </div>
    </div>`;
    document.body.appendChild(el);
    document.getElementById('confirm-yes').onclick = () => { el.remove(); cb(true); };
    document.getElementById('confirm-no').onclick  = () => { el.remove(); cb(false); };
}

// ── Sidebar HTML ──
function renderSidebar(activePage) {
    return `
    <div class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <div class="logo">K</div>
            <div class="name">Karasani CRM</div>
            <div class="role">SUPER ADMIN</div>
        </div>
        <nav class="sidebar-nav">
            <div class="nav-section">منو اصلی</div>
            <a href="dashboard.html" class="nav-item ${activePage==='dashboard'?'active':''}" data-page="dashboard.html">
                <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="20" x2="12" y2="10"/><line x1="18" y1="20" x2="18" y2="4"/><line x1="6" y1="20" x2="6" y2="16"/></svg></span> داشبورد
            </a>
            <a href="companies.html" class="nav-item ${activePage==='companies'?'active':''}" data-page="companies.html">
                <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/><line x1="9" y1="9" x2="9" y2="9.01"/><line x1="9" y1="12" x2="9" y2="12.01"/><line x1="9" y1="15" x2="9" y2="15.01"/></svg></span> شرکت‌ها
            </a>
            <a href="licenses.html" class="nav-item ${activePage==='licenses'?'active':''}" data-page="licenses.html">
                <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3"/></svg></span> اشتراک‌ها
            </a>
            <a href="signups.html" class="nav-item ${activePage==='signups'?'active':''}" data-page="signups.html">
                <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/></svg></span> درخواست‌های ثبت‌نام
            </a>
            <div class="nav-section">گزارشات</div>
            <a href="reports.html" class="nav-item ${activePage==='reports'?'active':''}" data-page="reports.html">
                <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></span> گزارش مالی
            </a>
            <a href="users.html" class="nav-item ${activePage==='users'?'active':''}" data-page="users.html">
                <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></span> کاربران
            </a>
            <div class="nav-section">سیستم</div>
            <a href="subscription.html" class="nav-item ${activePage==='subscription'?'active':''}" data-page="subscription.html">
                <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg></span> سیاست‌گذاری اشتراک
            </a>
            <a href="settings.html" class="nav-item ${activePage==='settings'?'active':''}" data-page="settings.html">
                <span class="icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg></span> تنظیمات
            </a>
        </nav>
        <div class="sidebar-footer">
            <div style="display:flex;align-items:center;gap:10px;">
                ${avatar(currentUser?.name||'A','#10B981','sm')}
                <div style="flex:1;min-width:0;">
                    <div style="font-size:12px;font-weight:700;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${currentUser?.name||'آرمان'}</div>
                    <div style="font-size:10px;color:var(--muted);">Super Admin</div>
                </div>
                <button onclick="logout()" style="background:rgba(239,68,68,0.1);border:1px solid rgba(239,68,68,0.2);color:#EF4444;border-radius:7px;padding:5px 8px;cursor:pointer;font-size:11px;">خروج</button>
            </div>
        </div>
    </div>`;
}

// ── Topbar HTML ──
function renderTopbar(title, subtitle = '') {
    return `
    <div class="topbar">
        <div style="display:flex;align-items:center;gap:10px;">
            <button class="menu-btn" onclick="toggleSidebar()"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg></button>
            <div>
                <div style="font-size:16px;font-weight:900;color:var(--text);">${title}</div>
                ${subtitle ? `<div style="font-size:11px;color:var(--muted);">${subtitle}</div>` : ''}
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:10px;">
            <div style="font-size:11px;color:var(--muted);" class="topbar-date">${new Date().toLocaleDateString('fa-IR-u-nu-latn',{weekday:'long',year:'numeric',month:'long',day:'numeric'})}</div>
            <button id="theme-btn" onclick="toggleTheme()" style="background:none;border:1px solid var(--border2);border-radius:8px;padding:6px 8px;color:var(--text);cursor:pointer;display:flex;align-items:center;">${themeIcon(document.body.classList.contains('light'))}</button>
            <span class="badge badge-green"><span class="dot"></span><span class="topbar-online-text">آنلاین</span></span>
        </div>
    </div>`;
}

document.addEventListener('DOMContentLoaded', applyTheme);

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
