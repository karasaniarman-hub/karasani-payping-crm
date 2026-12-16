const API = '/api';
let TOKEN = localStorage.getItem('kcrm_app_token');
let ME    = JSON.parse(localStorage.getItem('kcrm_app_user')    || 'null');
let COMP  = JSON.parse(localStorage.getItem('kcrm_app_company') || 'null');
let GPS   = null;
let AI_HISTORY  = [];
let deferredPrompt  = null;
let currentVisitId  = null;
// order-idempotency-v1 — شناسهٔ یکتای «تلاش ثبت سفارش».
// تا وقتی سفارش موفق ثبت نشده همین شناسه می‌ماند، پس اگر اینترنت
// وسط کار قطع شود و ویزیتور دوباره بزند، سرور همان سفارش قبلی را
// برمی‌گرداند و سفارش دوتایی ساخته نمی‌شود.
let pendingOrderRef = null;
let selectedStore   = null;
let allStores       = [];
let allProducts     = [];
let cart            = [];
// ═══ visitor-price-v1 — قیمت مؤثر با تخفیف ═══
function vDiscActive(p){
    const d = parseFloat(p.discount_percent) || 0;
    if (d <= 0) return false;
    // اگر سرور وضعیت را داده، همان معتبر است
    if (typeof p.discount_active !== 'undefined') return !!p.discount_active;
    const now = Date.now();
    if (p.discount_from && now < new Date(p.discount_from.replace(' ','T')).getTime()) return false;
    if (p.discount_to   && now > new Date(p.discount_to.replace(' ','T')).getTime())   return false;
    return true;
}

/** قیمت نهایی — تنها منبع قیمت در سمت اپ */
function vPrice(p){
    if (p && p.final_price != null) return Number(p.final_price);
    const base = Number(p.price) || 0;
    if (!vDiscActive(p)) return base;
    return Math.round(base * (1 - (parseFloat(p.discount_percent) || 0) / 100));
}

function saveCart(){ try{ localStorage.setItem('kcrm_cart', JSON.stringify(cart)); }catch(e){} }
function loadCart(){ try{ const d=localStorage.getItem('kcrm_cart'); if(d) cart=JSON.parse(d)||[]; }catch(e){ cart=[]; } }
let allMyOrders     = [];

// ── API ──
async function req(path, method='GET', body=null){
    const opts={method,headers:{'Content-Type':'application/json','Authorization':'Bearer '+TOKEN}};
    if(body) opts.body=JSON.stringify(body);
    try{
        const res=await fetch(API+path,opts);
        const data=await res.json();
        if(res.status===401){doLogout();return null;}
        return data;
    }catch(e){toast('خطا در اتصال','error');return null;}
}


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

        const logo = document.getElementById('visitor-login-brand-logo');
        if (logo) {
            logo.src = data.logo;
            logo.alt = data.name || 'لوگوی شرکت';
        }
    } catch (e) {
        // در صورت خطا، لوگوی پیش‌فرض KARASANI باقی می‌ماند.
    }
}

// ── Boot ──
window.addEventListener('load',()=>{
    if(TOKEN&&ME) initApp();
    else { showScreen('s-login'); loadLoginBrand(); }
    window.addEventListener('beforeinstallprompt',e=>{
        e.preventDefault();deferredPrompt=e;
        document.getElementById('install-banner')?.style.setProperty('display','flex');
    });
    if(navigator.geolocation){
        navigator.geolocation.watchPosition(
            pos=>{
                GPS={lat:pos.coords.latitude,lng:pos.coords.longitude,acc:Math.round(pos.coords.accuracy)};
                const dot=document.getElementById('gps-dot');
                if(dot){dot.style.background='#22C55E';dot.style.boxShadow='0 0 6px #22C55E';}
            },
            ()=>{GPS=null;},
            {enableHighAccuracy:true,maximumAge:10000}
        );
    }
    if('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/visitor/sw.js',{scope:'/visitor/'}).then(reg => {
            reg.update();
            reg.addEventListener('updatefound', () => {
                const nw = reg.installing;
                if (nw) nw.addEventListener('statechange', () => {
                    if (nw.state === 'installed' && navigator.serviceWorker.controller) {
                        nw.postMessage('skipWaiting');
                        window.location.reload();
                    }
                });
            });
        }).catch(()=>{});
        let _refreshed = false;
        navigator.serviceWorker.addEventListener('controllerchange', () => {
            if (_refreshed) return;
            _refreshed = true;
            window.location.reload();
        });
    }
});

function initApp(){
    showScreen('s-main');
    applyBrand();
    loadCart();
    navTo('home');
    if (typeof vtStartPoll === 'function') vtStartPoll();
    if (typeof trkStart === 'function') trkStart();   // visitor-track-v1
}

function applyBrand(){
    const color=COMP?.color||'#F5820A';
    document.documentElement.style.setProperty('--orange',color);
    document.documentElement.style.setProperty('--orange-dim',color+'15');
    document.documentElement.style.setProperty('--orange-border',color+'35');
    document.getElementById('biz-name').textContent=(COMP?.name||'KARASANI CRM').toUpperCase();
    document.getElementById('user-greet').textContent='سلام '+(ME?.name?.split(' ')[0]||'ویزیتور')+' ';
}

// ── Auth ──
/* kcrm-otp-login-v1 — ورود با کد پیامکی */
let OTP_PHONE = '';
let otpTimer  = null;

async function requestOtp(){
    const raw = (document.getElementById('l-phone').value || '').trim();
    const phone = raw.replace(/[^\d]/g, '');
    if(!/^09\d{9}$/.test(phone)){
        showAlert('l-alert','شماره موبایل معتبر نیست'); return;
    }
    hideAlert('l-alert');
    const btn = document.getElementById('l-btn');
    btn.disabled = true; btn.textContent = 'در حال ارسال...';
    try{
        const res = await fetch(API+'/auth/request-otp',{
            method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({phone})
        });
        const data = await res.json();
        btn.disabled = false; btn.textContent = 'دریافت کد ورود ←';
        if(!data.success){ showAlert('l-alert', data.error||'ارسال کد ناموفق بود'); return; }

        OTP_PHONE = phone;
        document.getElementById('lg-step1').style.display = 'none';
        document.getElementById('lg-step2').style.display = 'block';
        const code = document.getElementById('l-code');
        code.value = ''; code.focus();
        startOtpTimer(data.expires_in || 120);
    }catch{
        btn.disabled = false; btn.textContent = 'دریافت کد ورود ←';
        showAlert('l-alert','خطا در اتصال');
    }
}

function startOtpTimer(sec){
    const t = document.getElementById('l-timer');
    const r = document.getElementById('l-resend');
    if(otpTimer) clearInterval(otpTimer);
    r.style.display = 'none';
    let left = sec;
    const tick = () => {
        if(left <= 0){
            clearInterval(otpTimer); otpTimer = null;
            t.textContent = ''; r.style.display = 'inline';
            return;
        }
        const m = Math.floor(left/60), s2 = left % 60;
        t.textContent = 'اعتبار کد: ' + m + ':' + String(s2).padStart(2,'0');
        left--;
    };
    tick();
    otpTimer = setInterval(tick, 1000);
}

function backToPhone(){
    if(otpTimer){ clearInterval(otpTimer); otpTimer = null; }
    hideAlert('l-alert');
    document.getElementById('lg-step2').style.display = 'none';
    document.getElementById('lg-step1').style.display = 'block';
    document.getElementById('l-phone').focus();
}

async function verifyOtp(){
    const code = (document.getElementById('l-code').value || '').trim();
    if(!code){ showAlert('l-alert','کد را وارد کنید'); return; }
    hideAlert('l-alert');
    const btn = document.getElementById('l-btn2');
    btn.disabled = true; btn.textContent = 'در حال ورود...';
    const reset = () => { btn.disabled = false; btn.textContent = 'ورود به سیستم ←'; };
    try{
        const res = await fetch(API+'/auth/verify-otp',{
            method:'POST', headers:{'Content-Type':'application/json'},
            body: JSON.stringify({phone: OTP_PHONE, code})
        });
        const data = await res.json();
        if(!data.success){ showAlert('l-alert', data.error||'کد نادرست است'); reset(); return; }
        if(!['visitor','supervisor','manager'].includes(data.user.role)){
            showAlert('l-alert','این حساب دسترسی ندارد'); reset(); return;
        }
        if(otpTimer){ clearInterval(otpTimer); otpTimer = null; }
        TOKEN = data.token;
        ME = {...data.user, name: data.user.name||data.user.full_name||data.user.username};
        COMP = data.company;
        localStorage.setItem('kcrm_app_token', TOKEN);
        localStorage.setItem('kcrm_app_user', JSON.stringify(ME));
        localStorage.setItem('kcrm_app_company', JSON.stringify(COMP));
        initApp();
    }catch{ showAlert('l-alert','خطا در اتصال'); reset(); }
}

function doLogout(){
    ['kcrm_app_token','kcrm_app_user','kcrm_app_company'].forEach(k=>localStorage.removeItem(k));
    TOKEN=null;ME=null;COMP=null;cart=[];saveCart();AI_HISTORY=[];
    if(otpTimer){ clearInterval(otpTimer); otpTimer = null; }
    OTP_PHONE = '';
    showScreen('s-login');
    const ph = document.getElementById('l-phone'); if(ph) ph.value='';
    const cd = document.getElementById('l-code');  if(cd) cd.value='';
    const s2 = document.getElementById('lg-step2'); if(s2) s2.style.display='none';
    const s1 = document.getElementById('lg-step1'); if(s1) s1.style.display='block';
    const b1 = document.getElementById('l-btn');
    if(b1){ b1.disabled=false; b1.textContent='دریافت کد ورود ←'; }
    const b2 = document.getElementById('l-btn2');
    if(b2){ b2.disabled=false; b2.textContent='ورود به سیستم ←'; }
}

// ── Screens / Nav ──
function showScreen(id){
    document.querySelectorAll('.screen').forEach(s=>s.classList.remove('active'));
    document.getElementById(id)?.classList.add('active');
}

function navTo(tab){
    document.querySelectorAll('.fg-nav-btn').forEach(b=>b.classList.remove('active'));
    document.querySelector(`.fg-nav-btn[data-tab="${tab}"]`)?.classList.add('active');
    document.querySelectorAll('.tab-content').forEach(t=>t.style.display='none');
    const homeEl=document.getElementById('tab-home');
    if(homeEl) homeEl.style.display='none';
    const tc=document.getElementById('tab-'+tab);
    if(tc) tc.style.display=(tab==='ai'||tab==='map'||tab==='home')?'flex':'block';
    // ═══ gallery-v1 — دکمه‌های سربرگ در همهٔ تب‌ها ═══
    const topbar=document.getElementById('main-topbar');
    if(topbar) topbar.style.display=(tab==='home')?'none':'flex';
    galSyncHeader(tab);
    if(tab==='home')   loadHome();
    if(tab==='visit')  loadStoreList();
    if(tab==='orders') loadMyOrders();
    if(tab==='ai')     aiComingSoon();
    if(tab==='me')     loadProfile();
    if(tab==='map')    loadMap();
}

function showSheet(id){document.getElementById(id)?.classList.add('open');}
function hideSheet(id){document.getElementById(id)?.classList.remove('open');}

// ── Helpers ──
function fNum(n){return Number(n||0).toLocaleString('en-US');}
function toEn(s){return String(s==null?'':s).replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[٠-٩]/g,d=>'٠١٢٣٤٥٦٧٨٩'.indexOf(d));}
function fTime(d){if(!d)return'—';return new Date(d).toLocaleTimeString('en-US',{hour:'2-digit',minute:'2-digit',hour12:false});}
function toJalali(gy,gm,gd){
    var g_d_m=[0,31,59,90,120,151,181,212,243,273,304,334];
    var jy=(gy<=1600)?0:979; gy-=(gy<=1600)?621:1600;
    var gy2=(gm>2)?(gy+1):gy;
    var days=(365*gy)+(parseInt((gy2+3)/4))-(parseInt((gy2+99)/100))+(parseInt((gy2+399)/400))-80+gd+g_d_m[gm-1];
    jy+=33*parseInt(days/12053); days%=12053;
    jy+=4*parseInt(days/1461); days%=1461;
    jy+=parseInt((days-1)/365); if(days>365) days=(days-1)%365;
    var jm=(days<186)?1+parseInt(days/31):7+parseInt((days-186)/30);
    var jd=1+((days<186)?(days%31):((days-186)%30));
    return [jy,jm,jd];
}
function fDate(d){
    if(!d)return'—';
    var dt=new Date(d); if(isNaN(dt))return'—';
    var j=toJalali(dt.getFullYear(),dt.getMonth()+1,dt.getDate());
    var months=['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'];
    return j[2]+' '+months[j[1]-1]+' '+j[0];
}

function toast(msg,type='success'){
    const old=document.getElementById('_toast');
    if(old)old.remove();
    const t=document.createElement('div');
    t.id='_toast';
    t.style.cssText=`position:fixed;bottom:90px;left:50%;transform:translateX(-50%);z-index:9999;background:${type==='error'?'rgba(20,5,5,0.95)':'rgba(5,20,5,0.95)'};border:1px solid ${type==='error'?'rgba(239,68,68,0.5)':'rgba(34,197,94,0.5)'};color:${type==='error'?'#EF9A9A':'#86EFAC'};padding:11px 20px;border-radius:24px;font-size:13px;white-space:nowrap;box-shadow:0 8px 24px rgba(0,0,0,0.6);font-family:inherit;`;
    t.textContent=(type==='error'?' ':' ')+msg;
    document.body.appendChild(t);
    setTimeout(()=>t.style.opacity='0',2700);
    setTimeout(()=>t.remove(),3000);
}

function showAlert(id,msg){const e=document.getElementById(id);if(e){e.textContent=' '+msg;e.style.display='flex';}}
function hideAlert(id){const e=document.getElementById(id);if(e)e.style.display='none';}
function avatar(name,color='#F5820A',size=32){
    return`<span class="avatar" style="width:${size}px;height:${size}px;font-size:${Math.round(size*.38)}px;background:${color}20;border:1.5px solid ${color}35;color:${color};flex-shrink:0;">${name?.[0]||'?'}</span>`;
}

// ── HOME ──
async function loadHome(){
    // هدر: نام و آواتار جنسیتی
    const fullName=(ME?.name)||'ویزیتور';
    const greetEl=document.getElementById('fg-greet');
    if(greetEl) greetEl.textContent=fullName;
    const avEl=document.getElementById('fg-avatar');
    if(avEl){
        const female=(ME?.gender==='female');
        avEl.innerHTML=female
          ? '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M12 12c-3 0-5 2-5 5h10c0-3-2-5-5-5z"/><path d="M9 4c-1-1 0-3 3-3s4 2 3 3"/></svg>'
          : '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';
    }

    const today=new Date().toISOString().split('T')[0];
    const [vData,oData]=await Promise.all([req(`/visits?date=${today}`),req(`/orders?date=${today}`)]);
    const myVisits=(vData?.visits||[]).filter(v=>v.user_id==ME.id);
    const myOrders=(oData?.orders||[]).filter(o=>o.user_id==ME.id&&o.status!=='cancelled');
    const sales=myOrders.reduce((s,o)=>s+(parseInt(o.final_amount)||0),0);
    const conv=myVisits.length>0?Math.round(myOrders.length/myVisits.length*100):0;

    document.getElementById('k-visits').textContent=myVisits.length;
    document.getElementById('k-sales').textContent=sales.toLocaleString('en-US');
    document.getElementById('k-orders').textContent=myOrders.length;

    // هدف بازدید
    const target=20;
    const done=myVisits.filter(v=>v.status==='completed').length;
    const pct=Math.min(Math.round(done/target*100),100);
    document.getElementById('visit-progress').style.width=pct+'%';
    const pctEl=document.getElementById('visit-pct');
    pctEl.textContent=pct+'%';
    pctEl.style.color=(pct>=100)?'#10B981':'#EF4444';
    document.getElementById('visit-count').textContent=done+'/'+target;

    // پیشنهاد AI
    if(myVisits.length>0){
        const tipEl=document.getElementById('ai-tip');
        const tipTxt=document.getElementById('ai-tip-text');
        if(conv<50) tipTxt.textContent='نرخ تبدیلت '+conv+'٪ است — از دستیار AI کمک بگیر.';
        else tipTxt.textContent='عملکرد خوبیه! نرخ تبدیل '+conv+'٪ — ادامه بده!';
        tipEl.style.display='block';
    }

    // لیدربورد
    loadLeaderboard();
    loadHomeStats();

    // آخرین سفارشات (همه، نه فقط امروز)
    const allOrdersData=await req('/orders');
    const myAllOrders=(allOrdersData?.orders||[]).filter(o=>o.user_id==ME.id&&o.status!=='cancelled');
    const cntEl=document.getElementById('home-orders-count');
    if(cntEl) cntEl.textContent=myAllOrders.length+' سفارش';
    const listEl=document.getElementById('home-visits');
    if(!myAllOrders.length){
        listEl.innerHTML='<div class="fg-empty-card"><!-- empty-orders-block-v1 --><div class="fg-empty-ico"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 13h6"/><path d="M9 17h4"/></svg></div><div class="fg-empty-title">هنوز سفارشی ثبت نشده</div><div class="fg-empty-sub">اولین سفارش را ثبت کن تا اینجا نمایش داده شود</div></div>';
        return;
    }
    const storeIcon='<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m2 7 4.41-4.41A2 2 0 0 1 7.83 2h8.34a2 2 0 0 1 1.42.59L22 7"/><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><path d="M15 22v-4a2 2 0 0 0-2-2h-2a2 2 0 0 0-2 2v4"/><path d="M2 7h20"/></svg>';
    listEl.innerHTML=myAllOrders.map(o=>`
        <div class="fg-order-card">
            <div style="display:flex;align-items:center;gap:12px;">
                <div class="fg-store-avatar">${storeIcon}</div>
                <div style="text-align:right;">
                    <div style="font-size:14px;color:var(--fg);">${o.store_name||'—'}</div>
                    <div style="font-size:11px;color:#8b8f96;">${o.buyer_name||''}</div>
                </div>
            </div>
            <div style="text-align:left;">
                <div style="font-size:14px;color:#10B981;margin-bottom:3px;font-weight:600;direction:ltr;text-align:left;">${(parseInt(o.final_amount)||0).toLocaleString('en-US')} T</div>
                <div style="font-size:11px;color:#6b6f76;direction:ltr;text-align:left;">${fTime(o.created_at)}</div>
            </div>
        </div>
    `).join('');
}

// ═══════ home-stats-v1 — خلاصه عملکرد + وضعیت فعالیت (ماه جاری) ═══════
async function loadHomeStats(){
    const setTxt=(id,v)=>{const el=document.getElementById(id);if(el)el.textContent=v;};
    try{
        const ym=new Date().toISOString().slice(0,7);
        const inMonth=(dt)=>String(dt||'').slice(0,7)===ym;
        const [vAll,oAll,tStats]=await Promise.all([
            req('/visits'), req('/orders'), req('/track/stats')
        ]);
        const mVisits=(vAll?.visits||[]).filter(v=>v.user_id==ME.id&&inMonth(v.created_at));
        const mOrders=(oAll?.orders||[]).filter(o=>o.user_id==ME.id&&o.status!=='cancelled'&&inMonth(o.created_at));
        const revenue=mOrders.reduce((s,o)=>s+(parseInt(o.final_amount)||0),0);
        const conv=mVisits.length>0?Math.round(mOrders.length/mVisits.length*100):0;
        const completed=mVisits.filter(v=>v.status==='completed').length;
        const pending=Math.max(mVisits.length-completed,0);
        setTxt('hs-sales',revenue.toLocaleString('en-US')+' T');
        setTxt('hs-orders',mOrders.length);
        setTxt('hs-visits',mVisits.length);
        setTxt('hs-conv',conv+'\u066a');
        setTxt('ha-success',completed);
        setTxt('ha-pending',pending);
        setTxt('ha-distance',(tStats?.distance_km??0)+' km');
        setTxt('ha-days',(tStats?.active_days??0)+' \u0631\u0648\u0632');
    }catch(e){/* در صورت خطا مقادیر — می‌مانند */}
}

async function loadLeaderboard(){
    const el=document.getElementById('home-leaderboard');
    if(!el) return;
    const data=await req('/leaderboard');
    const top=(data&&data.top)||[];
    if(!top.length){ el.innerHTML=''; return; }
    const rankColors={1:'#F97316',2:'#9aa0a6',3:'#b08d57'};
    const rankTextColors={1:'var(--fg)',2:'var(--d3)',3:'var(--fg)'};
    const maleIcon='<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>';
    const femaleIcon='<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M12 12c-3 0-5 2-5 5h10c0-3-2-5-5-5z"/><path d="M9 4c-1-1 0-3 3-3s4 2 3 3"/></svg>';
    el.innerHTML=top.map(p=>{
        const icon=(p.gender==='female')?femaleIcon:maleIcon;
        const firstName=(p.name||'').split(' ')[0];
        const border=(p.rank===1)?'#F9731677':'var(--d12)';
        return `<div class="fg-lb-item">
            <div class="fg-lb-avatar" style="border-color:${border};">${icon}</div>
            <span class="fg-lb-rank" style="background:${rankColors[p.rank]||'#444'};color:${rankTextColors[p.rank]||'var(--fg)'};">${p.rank}</span>
            <span class="fg-lb-name">${firstName}</span>
        </div>`;
    }).join('');
}

// ── STORES ──
async function loadStoreList(){
    const data=await req('/stores');
    allStores=data?.stores||[];
    renderStores(allStores);
}

function renderStores(list){
    const color=COMP?.color||'#F5820A';
    const el=document.getElementById('store-list');

    // Add new store button at top
    const newBtn=`<button onclick="addNewStore()" class="btn btn-ghost" style="width:100%;margin-bottom:10px;justify-content:center;border-style:dashed;">+ ثبت فروشگاه جدید</button>`;

    if(!list.length){
        el.innerHTML=newBtn+'<div class="empty"><span class="empty-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="M3 9h18l-1-5H4L3 9z"/><path d="M4 9v11a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V9"/><path d="M9 21v-6h6v6"/></svg></span><p>فروشگاهی یافت نشد</p></div>';
        return;
    }
    el.innerHTML=newBtn+list.map(s=>{
        const locParts=[s.county,s.district||s.area].filter(Boolean);
        const locStr=locParts.join('/');
        const isComplete=s.is_complete==1;
        return`<div class="store-card" onclick="selectStore(${s.id},'${s.name.replace(/'/g,"\\'")}','${locStr.replace(/'/g,"\\'")}')">
            <div style="position:relative;">
                ${avatar(s.name,color,42)}
                ${!isComplete?`<div style="position:absolute;bottom:-2px;right:-2px;width:14px;height:14px;background:#F5820A;border-radius:50%;border:2px solid var(--bg);font-size:7px;color:var(--d0);font-weight:900;display:flex;align-items:center;justify-content:center;">!</div>`:''}
            </div>
            <div style="flex:1;min-width:0;">
                <div style="display:flex;align-items:center;gap:6px;">
                    <div style="font-size:14px;font-weight:700;color:var(--text);">${s.name}</div>
                    ${!isComplete?`<span style="font-size:9px;background:rgba(245,130,10,0.15);color:${color};border-radius:4px;padding:1px 5px;">ناقص</span>`:''}
                </div>
                <div style="font-size:11px;color:var(--muted);margin-top:2px;">
                    ${locStr?`<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg> ${locStr} · `:''}
                    ${s.total_visits?`<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="M3 12a9 9 0 0 1 15-6.7L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15 6.7L3 16"/><path d="M3 21v-5h5"/></svg> ${s.total_visits} بازدید`:''}
                </div>
            </div>
            <button onclick="event.stopPropagation();editStore(${s.id})"
                style="background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.10);
                color:var(--muted);border-radius:8px;padding:6px 8px;cursor:pointer;
                display:flex;align-items:center;" title="ویرایش اطلاعات">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                     stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                </svg>
            </button>
            <div style="color:${color};font-size:18px;opacity:.6;">←</div>
        </div>`;
    }).join('');
}

function searchStores(){
    const q=document.getElementById('store-search').value.toLowerCase();
    renderStores(q?allStores.filter(s=>(s.name||'').toLowerCase().includes(q)||(s.area||'').toLowerCase().includes(q)):allStores);
}

async function selectStore(id,name,area){
    selectedStore={id,name,area};
    const data=await req(`/stores/${id}`);
    if(data?.store) selectedStore={...selectedStore,...data.store};
    const missing=getMissingFields(selectedStore);
    if(missing.length>0) showStoreInfoForm(selectedStore,missing);
    else showVisitSheet();
}

function getMissingFields(store){
    const missing=[];
    if(!store.buyer_name)  missing.push('نام مسئول خرید');
    if(!store.buyer_phone) missing.push('شماره همراه مسئول');
    if(!store.address)     missing.push('آدرس');
    // postal-optional-v1 — کد پستی اختیاری شد
    if(!store.lat||!store.lng) missing.push('لوکیشن GPS');
    return missing;
}

function showStoreInfoForm(store,missing){
    document.getElementById('sif-store-name').textContent=store.name;
    // ═══ visitor-store-edit-v1 ═══
    // در حالت ویرایش چیزی ناقص نیست، پس نوار پنهان می‌شود به
    // جای اینکه «فیلدهای ناقص:» خالی نشان دهد.
    const _miss=document.getElementById('sif-missing');
    if(missing && missing.length){
        _miss.textContent='فیلدهای ناقص: '+missing.join('، ');
        _miss.style.display='';
    } else {
        _miss.textContent='';
        _miss.style.display='none';
    }
    // visitor-store-edit-v1 — سه حالت: ثبت، تکمیل، ویرایش
    document.getElementById('sif-is-new').textContent =
        !store.id ? 'ثبت فروشگاه جدید'
        : (missing && missing.length) ? 'تکمیل اطلاعات'
        : 'ویرایش فروشگاه';
    document.getElementById('sif-name').value        =store.name        ||'';
    document.getElementById('sif-owner').value       =store.owner_name  ||'';
    document.getElementById('sif-buyer').value       =store.buyer_name  ||'';
    document.getElementById('sif-buyer-phone').value =store.buyer_phone ||'';
    document.getElementById('sif-phone').value       =store.phone       ||'';
    document.getElementById('sif-address').value     =store.address     ||'';
    document.getElementById('sif-postal').value      =store.postal_code ||'';
    document.getElementById('sif-area').value        =store.area        ||'';
    updateSIFGps();
    if(store.store_image){
        document.getElementById('sif-img-preview').src=store.store_image.startsWith('http')?store.store_image:store.store_image;
        document.getElementById('sif-img-preview').style.display='block';
    }
    // Init location selects
    if(typeof buildCitySelect==='function') buildCitySelect('sif-city');
    if(store.city) setLocationValues(store.city,store.county||'',store.district||'');
    showSheet('sheet-store-info');
}

function setLocationValues(city,county,district){
    if(typeof buildCitySelect!=='function') return;
    buildCitySelect('sif-city');
    const citySel=document.getElementById('sif-city');
    if(citySel&&city){
        citySel.value=city;
        if(typeof buildCountySelect==='function') buildCountySelect('sif-county',city);
        const countySel=document.getElementById('sif-county');
        if(countySel&&county){
            countySel.value=county;
            if(typeof buildDistrictSelect==='function') buildDistrictSelect('sif-district',city,county);
            const distSel=document.getElementById('sif-district');
            if(distSel&&district) distSel.value=district;
        }
    }
}

function updateSIFGps(){
    const el=document.getElementById('sif-gps');
    if(!el) return;
    el.style.cssText='border-radius:14px;padding:14px;display:flex;align-items:center;gap:10px;margin-bottom:0;cursor:pointer;';
    el.className='';
    if(GPS){
        el.style.background='rgba(16,185,129,0.08)';
        el.style.border='1px solid rgba(16,185,129,0.3)';
        el.onclick=null;
        el.innerHTML=`<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#10B981" stroke-width="2"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg><div style="flex:1;"><div style="font-size:13px;color:#10B981;font-weight:700;">موقعیت تأیید شد ✓</div><div style="font-size:11px;color:#9ca3af;margin-top:2px;direction:ltr;text-align:right;">${GPS.lat.toFixed(5)}° N · ${GPS.lng.toFixed(5)}° E</div></div><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#10B981" stroke-width="2.5"><path d="M20 6 9 17l-5-5"/></svg>`;
    }else{
        el.style.background='rgba(239,68,68,0.08)';
        el.style.border='1px solid rgba(239,68,68,0.3)';
        el.onclick=requestGPS;
        el.innerHTML=`<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#EF4444" stroke-width="2"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg><div style="flex:1;"><div style="font-size:13px;color:#EF4444;font-weight:700;">لوکیشن ثبت نشده</div><div style="font-size:11px;color:#9ca3af;margin-top:2px;">برای دریافت موقعیت لمس کنید</div></div><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#EF4444" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg>`;
    }
}

function requestGPS(){
    if(!navigator.geolocation) return;
    const el=document.getElementById('sif-gps');
    el.className='gps-loading';
    el.innerHTML=`<span class="spin" style="display:inline-block;width:14px;height:14px;border:2px solid rgba(245,130,10,0.3);border-top-color:var(--orange);border-radius:50%;flex-shrink:0;"></span><div style="font-size:12px;color:var(--orange);">در حال دریافت...</div>`;
    navigator.geolocation.getCurrentPosition(
        pos=>{GPS={lat:pos.coords.latitude,lng:pos.coords.longitude,acc:Math.round(pos.coords.accuracy)};updateSIFGps();},
        ()=>{updateSIFGps();},
        {enableHighAccuracy:true,timeout:10000}
    );
}

function triggerCamera(){document.getElementById('sif-camera').click();}

function handleImageCapture(input){
    const file=input.files[0];if(!file)return;
    const reader=new FileReader();
    reader.onload=e=>{
        const preview=document.getElementById('sif-img-preview');
        preview.src=e.target.result;preview.style.display='block';
        document.getElementById('sif-img-data').value=e.target.result;
        document.getElementById('sif-img-label').textContent='عکس انتخاب شد';
        document.getElementById('sif-img-label').style.color='#22C55E';
    };
    reader.readAsDataURL(file);
}

async function saveStoreInfo(){
    const name       =document.getElementById('sif-name').value.trim();
    const owner      =document.getElementById('sif-owner').value.trim();
    const buyer      =document.getElementById('sif-buyer').value.trim();
    const buyerPhone =document.getElementById('sif-buyer-phone').value.trim();
    const phone      =document.getElementById('sif-phone').value.trim();
    const address    =document.getElementById('sif-address').value.trim();
    const postal     =document.getElementById('sif-postal').value.trim();
    const imgData    =document.getElementById('sif-img-data').value;

    const province=document.getElementById('sif-city')?.value||'';
    const city    =province;
    const county  =document.getElementById('sif-county')?.value||'';
    const district=document.getElementById('sif-district')?.value||'';
    const area    =[county,district].filter(Boolean).join('/')||document.getElementById('sif-area').value;

    const errors=[];
    if(!name)       errors.push('نام فروشگاه');
    if(!buyer)      errors.push('نام مسئول خرید');
    if(!buyerPhone) errors.push('شماره همراه مسئول');
    if(!address)    errors.push('آدرس');
    // postal-optional-v1 — کد پستی اختیاری شد
    if(!GPS)        errors.push('موقعیت GPS');
    if(errors.length>0){toast('لطفاً تکمیل کنید: '+errors.join('، '),'error');return;}

    const btn=document.getElementById('sif-save-btn');
    btn.disabled=true;btn.textContent='در حال ذخیره...';

    const body={name,owner_name:owner,buyer_name:buyer,buyer_phone:buyerPhone,phone,address,postal_code:postal,area,province,city,county,district,lat:GPS?.lat,lng:GPS?.lng,status:'active'};
    let storeId=selectedStore.id;

    if(storeId){
        const data=await req(`/stores/${storeId}`,'PUT',body);
        if(!data?.success){toast(data?.error||'خطا','error');btn.disabled=false;btn.textContent='ذخیره و ادامه ←';return;}
    }else{
        const data=await req('/stores','POST',body);
        if(!data?.success){toast(data?.error||'خطا','error');btn.disabled=false;btn.textContent='ذخیره و ادامه ←';return;}
        storeId=data.id;
    }

    if(imgData) await req(`/stores/${storeId}/image`,'POST',{image:imgData});

    selectedStore={...selectedStore,...body,id:storeId};
    btn.disabled=false;btn.textContent='ذخیره و ادامه ←';
    toast('اطلاعات فروشگاه ذخیره شد <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>');
    hideSheet('sheet-store-info');
    // ═══ visitor-store-edit-v1 ═══
    // ویزیتوری که آمده آدرس را اصلاح کند نباید ناخواسته وارد
    // ثبت ویزیت شود.
    if(storeEditMode){
        storeEditMode = false;
        loadStoreList();
        return;
    }
    showVisitSheet();
}

// ═══ visitor-store-edit-v1 ═══
// ویرایش فروشگاهِ کامل. پیش از این فرم فقط وقتی باز می‌شد که
// فیلدی ناقص باشد، پس فروشگاه کامل دیگر قابل اصلاح نبود.
//
// saveStoreInfo از قبل وقتی شناسه هست PUT می‌زند و سرور هم نقش
// ویزیتور را می‌پذیرد، پس دسترسی تازه‌ای باز نمی‌شود.
let storeEditMode = false;

async function editStore(id){
    const data = await req(`/stores/${id}`);
    if(!data?.store){ toast(data?.error||'فروشگاه یافت نشد','error'); return; }
    selectedStore  = {...data.store};
    storeEditMode  = true;
    showStoreInfoForm(selectedStore, getMissingFields(selectedStore));
}

function addNewStore(){
    storeEditMode = false;   // visitor-store-edit-v1
    selectedStore={id:null,name:'',area:''};
    showStoreInfoForm(selectedStore,['نام فروشگاه','نام مسئول خرید','شماره همراه','آدرس','کد پستی','لوکیشن','عکس']);
}

function showVisitSheet(){
    document.getElementById('visit-store-name').textContent=selectedStore.name;
    document.getElementById('visit-store-area').textContent=selectedStore.area||'';
    const gpsEl=document.getElementById('gps-status');
    if(GPS){
        gpsEl.className='gps-ok';
        gpsEl.innerHTML=`<span class="dot blink" style="color:#22C55E;"></span><div><div style="font-size:12px;color:#22C55E;font-weight:700;">موقعیت تأیید شد ✓</div><div style="font-size:10px;color:var(--muted);">${GPS.lat.toFixed(5)}° N</div></div>`;
    }else{
        gpsEl.className='gps-err';
        gpsEl.innerHTML=`<span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span><div style="font-size:12px;color:#EF9A9A;">GPS در دسترس نیست</div>`;
    }
    showSheet('sheet-visit');
}

async function startVisit(){
    if(!selectedStore)return;
    const body={store_id:selectedStore.id,visit_type:document.getElementById('visit-type').value,note:document.getElementById('visit-note').value,lat:GPS?.lat,lng:GPS?.lng};
    const data=await req('/visits','POST',body);
    if(!data?.success){toast(data?.error||'خطا','error');return;}
    currentVisitId=data.id;
    pendingOrderRef=null;   // order-idempotency-v1 — بازدید تازه، سفارش تازه
    toast('بازدید ثبت شد');
    document.getElementById('visit-note').value='';
    hideSheet('sheet-visit');
    await loadOrderProducts();
    showSheet('sheet-order');
}

// ── ORDERS ──
async function loadOrderProducts(){
    document.getElementById('order-store-name').textContent=selectedStore?.name||'';
    const data=await req('/products?status=active');
    allProducts=data?.products||[];
    renderProductsGrouped();
    renderCart();
}

function renderProductsGrouped(){
    const color=COMP?.color||'#F5820A';
    const el=document.getElementById('product-list');
    if(!allProducts.length){el.innerHTML='<div class="empty"><span class="empty-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg></span><p>محصولی یافت نشد</p></div>';return;}
    const groups={};
    allProducts.forEach(p=>{
        const g=p.parent_category_name||p.category_name||'سایر';
        if(!groups[g]) groups[g]={icon:p.category_icon||'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg>',products:[]};
        groups[g].products.push(p);
    });
    el.innerHTML=Object.entries(groups).map(([group,data])=>`
        <div style="margin-bottom:14px;">
            <div style="font-size:11px;font-weight:700;color:${color};margin-bottom:8px;">${data.icon} ${group}</div>
            ${data.products.map(p=>productRow(p,color)).join('')}
        </div>
    `).join('');
}

function productRow(p,color){
    const inCart=cart.find(c=>c.id==p.id);
    const qty=inCart?.qty||0;
    const outStock=(p.stock==0);
    const disc=vDiscActive(p)?(parseFloat(p.discount_percent)||0):0;
    const finalPrice=vPrice(p);
    const img=p.image_url||p.image||'';
    const placeholder='<svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect width="18" height="18" x="3" y="3" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/></svg>';
    const cartIcon='<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>';
    const rating=(4+(p.id%10)/10).toFixed(1);
    const sold=((p.id*37)%200)+20;
    return `<div style="border-radius:16px;overflow:hidden;display:flex;flex-direction:column;background:linear-gradient(160deg,var(--d9),var(--d6));box-shadow:0 6px 20px rgba(0,0,0,0.5),inset 0 1px 0 var(--l5);opacity:${outStock?'.45':'1'};">
        <div style="position:relative;height:120px;background:linear-gradient(135deg,var(--d12),var(--d7));display:flex;align-items:center;justify-content:center;color:#444;cursor:pointer;overflow:hidden;" onclick="openProductView(${p.id})">
            ${img?`<img src="${img}" alt="" style="width:100%;height:100%;object-fit:cover;">`:placeholder}
            <div style="position:absolute;top:8px;left:8px;display:flex;align-items:center;gap:3px;padding:2px 7px;border-radius:99px;font-size:10px;background:rgba(0,0,0,0.6);color:#fbbf24;"><svg width="11" height="11" viewBox="0 0 24 24" fill="#fbbf24" stroke="#fbbf24" stroke-width="1"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>${rating}</div>
            ${disc>0?`<div style="position:absolute;top:8px;right:8px;padding:2px 8px;border-radius:99px;font-size:10px;font-weight:700;background:#EF4444;color:var(--fg);">${disc.toLocaleString('en-US')}%</div>`:''}
        </div>
        <div style="padding:12px;display:flex;flex-direction:column;gap:8px;flex:1;">
            <div style="font-size:13px;color:var(--fg);">${toEn(p.name)}</div>
            <div style="font-size:10px;color:var(--dim);">${sold} فروش</div>
            <div style="display:flex;align-items:center;justify-content:space-between;margin-top:auto;">
                ${outStock?'<span style="font-size:11px;color:#EF4444;">ناموجود</span>':
                  (qty>0?`<div style="display:flex;align-items:center;gap:4px;">
                    <button style="width:22px;height:22px;border-radius:50%;border:none;cursor:pointer;font-size:13px;font-weight:700;background:#10B981;color:var(--fg);display:flex;align-items:center;justify-content:center;" onclick="changeQty(${p.id},1)">+</button>
                    <span style="font-size:13px;font-weight:700;color:var(--fg);min-width:16px;text-align:center;" id="qty-${p.id}">${qty}</span>
                    <button style="width:22px;height:22px;border-radius:50%;border:none;cursor:pointer;font-size:14px;background:var(--l8);color:var(--fg);display:flex;align-items:center;justify-content:center;" onclick="changeQty(${p.id},-1)">−</button>
                  </div>`:
                  `<button style="background:none;border:none;padding:0;color:#F97316;cursor:pointer;display:flex;" onclick="changeQty(${p.id},1)">${cartIcon}</button>`)}
                <div style="font-size:12px;color:#10B981;direction:ltr;">${finalPrice.toLocaleString('en-US')} T</div>
            </div>
        </div>
    </div>`;
}


function changeQty(id,delta){
    const p=allProducts.find(x=>x.id==id);if(!p)return;
    const step=parseInt(p.order_step)||1;
    const minOrder=parseInt(p.min_order)||1;
    const maxOrder=parseInt(p.max_order)||0;
    const stock=parseInt(p.stock);
    const idx=cart.findIndex(c=>c.id==id);
    let currentQty=idx>-1?cart[idx].qty:0;

    if(delta>0){
        let newQty=currentQty===0?minOrder:currentQty+step;
        if(maxOrder>0&&newQty>maxOrder){toast(`حداکثر ${maxOrder} ${p.unit||'عدد'}`,'error');return;}
        if(stock>0&&newQty>stock){toast(`موجودی کافی نیست (${stock})`,'error');return;}
        if(idx===-1) cart.push({id,name:p.name,price:vPrice(p),unit:p.unit||'عدد',qty:newQty,step,minOrder,maxOrder});
        else cart[idx].qty=newQty;
    }else{
        if(idx===-1||currentQty<=0)return;
        let newQty=currentQty-step;
        if(newQty<=0||newQty<minOrder) cart.splice(idx,1);
        else cart[idx].qty=newQty;
    }

    const displayQty=cart.find(c=>c.id==id)?.qty||0;
    const el=document.getElementById('qty-'+id);
    if(el) el.textContent=displayQty;
    renderCart();
}

function renderCart(){
    const total=cart.reduce((s,c)=>s+(c.price*c.qty),0);
    const commission=Math.round(total*0.1);
    const tEl=document.getElementById('cart-total'); if(tEl) tEl.textContent=total.toLocaleString('en-US')+' T';
    const cmEl=document.getElementById('cart-commission'); if(cmEl) cmEl.textContent=commission.toLocaleString('en-US')+' T';
    const cnEl=document.getElementById('cart-count'); if(cnEl) cnEl.textContent=cart.length;
    const el=document.getElementById('cart-items');
    if(!el) return;
    if(!cart.length){
        el.innerHTML='<div style="text-align:center;color:var(--dim);font-size:13px;padding:40px 0;display:flex;flex-direction:column;align-items:center;gap:12px;"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#3a3a3a" stroke-width="1.5"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>سبد خرید خالی است</div>';
        return;
    }
    el.innerHTML=cart.map(c=>`
        <div style="background:linear-gradient(135deg,var(--d6),var(--d10));border-radius:16px;padding:14px;box-shadow:0 4px 16px rgba(0,0,0,0.45),inset 0 1px 0 var(--l4);margin-bottom:10px;">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                <div style="text-align:right;flex:1;min-width:0;">
                    <div style="font-size:14px;color:var(--fg);font-weight:600;margin-bottom:3px;">${toEn(c.name)}</div>
                    <div style="font-size:11px;color:var(--dim);direction:ltr;text-align:right;">${c.price.toLocaleString('en-US')} × ${c.qty}</div>
                </div>
                <button onclick="changeQty(${c.id},-(${c.qty}))" style="width:30px;height:30px;border-radius:50%;border:none;background:linear-gradient(135deg,var(--d12),var(--d7));color:#EF4444;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 3px 8px rgba(0,0,0,0.5),inset 0 1px 0 var(--l4);flex-shrink:0;">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                </button>
            </div>
            <div style="display:flex;align-items:center;justify-content:space-between;">
                <div style="display:flex;align-items:center;gap:12px;background:var(--l4);border-radius:12px;padding:6px 12px;">
                    <button onclick="changeQty(${c.id},-1)" style="width:28px;height:28px;border-radius:50%;border:none;background:linear-gradient(135deg,var(--d12),var(--d7));color:var(--fg);font-size:18px;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 6px rgba(0,0,0,0.4);">−</button>
                    <span style="font-size:15px;font-weight:700;color:var(--fg);min-width:24px;text-align:center;">${c.qty}</span>
                    <button onclick="changeQty(${c.id},1)" style="width:28px;height:28px;border-radius:50%;border:none;background:linear-gradient(135deg,#10B981,#0d9668);color:var(--fg);font-size:18px;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 3px 8px rgba(16,185,129,0.4);">+</button>
                </div>
                <span style="font-size:15px;font-weight:800;color:#10B981;direction:ltr;">${(c.qty*c.price).toLocaleString('en-US')} T</span>
            </div>
        </div>
    `).join('');
    saveCart();
}

function switchOrderTab(tab){
    document.getElementById('order-products-tab').style.display=tab==='products'?'block':'none';
    document.getElementById('order-cart-tab').style.display=tab==='cart'?'block':'none';
    document.querySelectorAll('#sheet-order .tab').forEach((t,i)=>t.classList.toggle('active',i===(tab==='products'?0:1)));
    if(tab==='cart') renderCart();
}


async function skipOrder(){
    if(currentVisitId) await req('/visits/'+currentVisitId,'PUT',{checkout:true,status:'completed'});
    currentVisitId=null;selectedStore=null;pendingOrderRef=null;   // order-idempotency-v1
    hideSheet('sheet-order');
    toast('بازدید بدون سفارش ثبت شد');
    navTo('home');
}

// ── MY ORDERS ──
async function loadMyOrders(){
    const data=await req('/orders');
    allMyOrders=(data?.orders||[]).filter(o=>o.user_id==ME.id);
    const total=allMyOrders.filter(o=>o.status!=='cancelled').reduce((s,o)=>s+(parseInt(o.final_amount)||0),0);
    document.getElementById('my-orders-total').textContent=fNum(total)+' ت';
    document.getElementById('my-orders-count').textContent=allMyOrders.length+' سفارش';
    renderMyOrders(allMyOrders);
}

function filterMyOrders(status){
    document.querySelectorAll('[id^="tab-ord-"]').forEach(t=>t.classList.remove('active'));
    document.getElementById('tab-ord-'+status)?.classList.add('active');
    const filtered=status==='all'?allMyOrders:allMyOrders.filter(o=>status==='confirmed'?['confirmed','delivered'].includes(o.status):o.status===status);
    renderMyOrders(filtered);
}

function renderMyOrders(list){
    const color=COMP?.color||'#F5820A';
    document.getElementById('my-orders-list').innerHTML=list.length
        ?list.slice(0,30).map(o=>`
            <div class="card" style="margin-bottom:10px;">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                    <span style="font-family:monospace;font-size:11px;color:${color};">${o.order_no}</span>
                    <span class="badge ${['confirmed','delivered'].includes(o.status)?'badge-green':o.status==='cancelled'?'badge-red':'badge-orange'}">${['confirmed','delivered'].includes(o.status)?'✓ تأیید':o.status==='cancelled'?'لغو':'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="M5 22h14"/><path d="M5 2h14"/><path d="M17 22v-4.172a2 2 0 0 0-.586-1.414L12 12l-4.414 4.414A2 2 0 0 0 7 17.828V22"/><path d="M7 2v4.172a2 2 0 0 0 .586 1.414L12 12l4.414-4.414A2 2 0 0 0 17 6.172V2"/></svg> در انتظار'}</span>
                </div>
                <div style="font-size:14px;font-weight:700;color:var(--text);margin-bottom:4px;">${o.store_name||'—'}</div>
                <div style="display:flex;justify-content:space-between;">
                    <span style="font-size:11px;color:var(--muted);">${fDate(o.created_at)}</span>
                    <span style="font-size:16px;font-weight:900;color:#22C55E;">${fNum(o.final_amount)} ت</span>
                </div>
                ${o.status === 'cancelled' ? '' : `
                <div style="display:flex;gap:8px;margin-top:10px;">
                    <button onclick="viewInvoice(${o.id})" style="flex:1;background:rgba(255,255,255,.06);
                        color:var(--text);border:1px solid rgba(255,255,255,.10);border-radius:9px;
                        padding:7px 10px;font-family:inherit;font-size:11.5px;font-weight:700;
                        cursor:pointer;">مشاهدهٔ فاکتور</button>
                    <button onclick="shareInvoice(${o.id})" style="flex:1;background:${color};
                        color:#fff;border:none;border-radius:9px;padding:7px 10px;
                        font-family:inherit;font-size:11.5px;font-weight:700;
                        cursor:pointer;">ارسال برای مشتری</button>
                </div>`}
            </div>
        `).join('')
        :'<div class="empty"><span class="empty-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg></span><p>سفارشی ثبت نشده</p></div>';
}

// ── AI ──
function initAI(){
    const msgs=document.getElementById('ai-msgs');
    if(msgs.children.length===0){
        addBubble('ai','سلام '+(ME?.name?.split(' ')[0]||'')+' <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="M18 11V6a2 2 0 0 0-2-2a2 2 0 0 0-2 2"/><path d="M14 10V4a2 2 0 0 0-2-2a2 2 0 0 0-2 2v2"/><path d="M10 10.5V6a2 2 0 0 0-2-2a2 2 0 0 0-2 2v8"/><path d="M18 8a2 2 0 1 1 4 0v6a8 8 0 0 1-8 8h-2c-2.8 0-4.5-.86-5.99-2.34l-3.6-3.6a2 2 0 0 1 2.83-2.82L7 15"/></svg>\n\nمربی فروش هوشمند آماده‌ام!\nچه چالشی داری؟');
    }
}

function addBubble(role,text,typing=false){
    const msgs=document.getElementById('ai-msgs');
    const wrap=document.createElement('div');
    wrap.style.cssText=`display:flex;justify-content:${role==='user'?'flex-start':'flex-end'};margin-bottom:10px;`;
    wrap.id=typing?'typing-bubble':'';
    if(typing){
        wrap.innerHTML=`<div class="bubble bubble-ai"><span class="typing-dot"></span><span class="typing-dot"></span><span class="typing-dot"></span></div>`;
    }else{
        const div=document.createElement('div');
        div.className=`bubble bubble-${role}`;
        div.textContent=text;
        wrap.appendChild(div);
    }
    msgs.appendChild(wrap);
    msgs.scrollTop=9999;
}

async function sendAI(){
    const inp=document.getElementById('ai-input');
    const msg=inp.value.trim();if(!msg)return;
    inp.value='';
    document.getElementById('ai-send').disabled=true;
    addBubble('user',msg);
    addBubble('ai','',true);
    AI_HISTORY.push({role:'user',content:msg});
    const data=await req('/ai/chat','POST',{message:msg,history:AI_HISTORY.slice(-12)});
    document.getElementById('typing-bubble')?.remove();
    const reply=data?.reply||'خطا در دریافت پاسخ.';
    addBubble('ai',reply);
    AI_HISTORY.push({role:'assistant',content:reply});
    document.getElementById('ai-send').disabled=false;
}

function quickAsk(q){document.getElementById('ai-input').value=q;sendAI();}

// ── PROFILE ──
async function loadProfile(){
    const color=COMP?.color||'#F5820A';
    document.getElementById('prof-name').textContent    =ME?.name||'—';
    document.getElementById('prof-username').textContent='@'+(ME?.username||'—');
    document.getElementById('prof-avatar').textContent  =(ME?.name||'V')[0];
    document.getElementById('prof-avatar').style.cssText+=`;background:${color}22;border:2px solid ${color}44;color:${color};`;
    document.getElementById('prof-role').textContent    =ME?.role==='visitor'?'ویزیتور':ME?.role==='supervisor'?'سرپرست':'مدیر';
    document.getElementById('prof-company').textContent =COMP?.name||'—';
    document.getElementById('prof-comp').textContent    =COMP?.name||'—';
    const days=COMP?.expires?Math.ceil((new Date(COMP.expires)-new Date())/86400000):0;
    const licEl=document.getElementById('prof-license');
    licEl.textContent=days>0?days+' روز باقی':'منقضی شده';
    licEl.style.color=days<=7?'#EF4444':days<=30?'#F5820A':'#22C55E';

    const month=new Date().toISOString().slice(0,7);
    const data=await req(`/analytics/visitor/${ME.id}?month=${month}`);
    if(data?.summary){
        document.getElementById('ps-visits').textContent=data.summary.visits||0;
        document.getElementById('ps-orders').textContent=data.summary.orders||0;
        document.getElementById('ps-conv').textContent=(data.summary.conv_rate||0)+'٪';
    }
}

// ── PWA ──
async function installPWA(){
    if(!deferredPrompt)return;
    deferredPrompt.prompt();
    const{outcome}=await deferredPrompt.userChoice;
    if(outcome==='accepted'){toast('اپ نصب شد!');document.getElementById('install-banner').style.display='none';}
    deferredPrompt=null;
}

// ── New Store Selection Flow ──
window.selectStore = async function(id, name, area) {
    selectedStore = {id, name, area};

    // Show catalog immediately
    document.getElementById('order-store-name').textContent = name;
    await loadOrderProducts();
    showSheet('sheet-order');

    // Check completeness in background
    const data = await req(`/stores/${id}`);
    if (data?.store) selectedStore = {...selectedStore, ...data.store};
};

// ── Category filter tabs ──
let currentCat = '';

// ═══ visitor-filter-v1 ═══
// دستهٔ فرعی انتخاب‌شده و وضعیت نمایش کالای صفر.
let currentSub = '';
let vShowZero  = false;
let vHiddenZero = 0;

// دستهٔ اصلی: اگر محصول دستهٔ فرعی دارد، والدش اصلی است.
function vMain(p) {
    return p.parent_category_name || p.category_name || 'سایر';
}

// دستهٔ فرعی: فقط وقتی والد دارد. پیش از این، نام والد جای این
// می‌نشست و دستهٔ فرعی هرگز دیده نمی‌شد.
function vSub(p) {
    return p.parent_category_name ? (p.category_name || '') : '';
}

// کلید ماندگاری شامل شناسهٔ شرکت — انتخاب یک مستاجر به دیگری
// سرایت نکند.
function vZeroKey() {
    var c = 'x';
    try { if (COMP && COMP.id) c = COMP.id; } catch (e) {}
    return 'kcrm_vis_zero_' + c;
}
function vLoadZero() {
    try { return localStorage.getItem(vZeroKey()) === '1'; } catch (e) { return false; }
}
function vSaveZero(v) {
    try { localStorage.setItem(vZeroKey(), v ? '1' : '0'); } catch (e) {}
}

// stock = -1 یعنی بدون کنترل موجودی؛ هرگز پنهان نمی‌شود.
function vIsZero(p) { return Number(p.stock) === 0; }
function vZeroSale(p) { return Number(p.allow_zero_sale) === 1; }

function vEsc(s) {
    return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

// تنها نقطهٔ فیلتر. پیش از این همین شرط در سه جا تکرار شده بود
// و هر اصلاحی باید در هر سه انجام می‌شد.
function vFilter() {
    var q = '';
    try { q = (document.getElementById('product-search').value || '').toLowerCase(); } catch (e) {}
    var hidden = 0;
    var out = (allProducts || []).filter(function (p) {
        if (currentCat && vMain(p) !== currentCat) return false;
        if (currentSub && vSub(p) !== currentSub) return false;
        if (q) {
            var n = (p.name || '').toLowerCase();
            var s = (p.sku  || '').toLowerCase();
            if (n.indexOf(q) === -1 && s.indexOf(q) === -1) return false;
        }
        if (!vShowZero && vIsZero(p) && !vZeroSale(p)) { hidden++; return false; }
        return true;
    });
    vHiddenZero = hidden;
    return out;
}

window.vFilterSub = function (sub) {
    currentSub = sub;
    renderProductsList(vFilter());
};

window.vToggleZero = function () {
    vShowZero = !vShowZero;
    vSaveZero(vShowZero);
    renderProductsList(vFilter());
};

// نوار دستهٔ فرعی و نوار خبر. داخل product-list تزریق می‌شوند تا
// index.html و switchOrderTab دست نخورند.
function vHeaderHtml() {
    var h = '';

    if (currentCat) {
        var subs = [];
        (allProducts || []).forEach(function (p) {
            if (vMain(p) !== currentCat) return;
            var s = vSub(p);
            if (s && subs.indexOf(s) === -1) subs.push(s);
        });
        if (subs.length) {
            h += '<div style="display:flex;gap:6px;overflow-x:auto;padding:0 2px 10px;">';
            h += '<button class="cat-tab' + (currentSub === '' ? ' active' : '') + '"'
               + ' onclick="vFilterSub(\'\')">همه</button>';
            subs.forEach(function (s) {
                h += '<button class="cat-tab' + (currentSub === s ? ' active' : '') + '"'
                   + ' onclick="vFilterSub(&quot;' + vEsc(s) + '&quot;)">' + vEsc(s) + '</button>';
            });
            h += '</div>';
        }
    }

    if (vHiddenZero > 0) {
        h += '<div style="background:rgba(245,130,10,0.10);border:1px solid rgba(245,130,10,0.35);'
           + 'border-radius:10px;padding:8px 12px;margin-bottom:10px;font-size:12px;color:#F5820A;'
           + 'display:flex;justify-content:space-between;align-items:center;gap:8px;">'
           + '<span>' + vHiddenZero + ' کالا موجودی صفر دارند و نمایش داده نمی‌شوند</span>'
           + '<a onclick="vToggleZero()" style="cursor:pointer;text-decoration:underline;white-space:nowrap;">نمایش صفرها</a>'
           + '</div>';
    } else if (vShowZero) {
        h += '<div style="background:rgba(255,255,255,0.04);border-radius:10px;padding:8px 12px;'
           + 'margin-bottom:10px;font-size:12px;color:#9B98A8;'
           + 'display:flex;justify-content:space-between;align-items:center;gap:8px;">'
           + '<span>کالاهای ناموجود هم نمایش داده می‌شوند</span>'
           + '<a onclick="vToggleZero()" style="cursor:pointer;text-decoration:underline;white-space:nowrap;">پنهان کردن</a>'
           + '</div>';
    }
    return h;
}

function buildCatTabs(products) {
    const color = COMP?.color || '#F5820A';
    const groups = {};
    products.forEach(p => {
        const g = vMain(p);   // visitor-filter-v1
        const icon = p.category_icon || '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg>';
        groups[g] = icon;
    });

    const tabsEl = document.getElementById('cat-tabs');
    tabsEl.innerHTML = `<button class="cat-tab ${currentCat===''?'active':''}" onclick="filterByCat('')" id="cat-all">همه (${products.length})</button>`;

    Object.entries(groups).forEach(([name, icon]) => {
        const count = products.filter(p => vMain(p) === name).length;   // visitor-filter-v1
        tabsEl.innerHTML += `<button class="cat-tab ${currentCat===name?'active':''}" onclick="filterByCat('${name}')">${name} (${count})</button>`;
    });
}

function filterByCat(cat) {
    currentCat = cat;
    document.querySelectorAll('.cat-tab').forEach(t => t.classList.remove('active'));
    event?.target?.classList.add('active');
    // visitor-filter-v1 — با عوض شدن دستهٔ اصلی، دستهٔ فرعی صفر می‌شود
    currentSub = '';
    renderProductsList(vFilter());
}

window.filterProducts = function() {
    // visitor-filter-v1 — همان تابع مشترک
    renderProductsList(vFilter());
};

// ── Load products for order ──
window.loadOrderProducts = async function() {
    document.getElementById('product-list').innerHTML = '<div class="spinner"></div>';
    currentCat = '';
    currentSub = '';                 // visitor-filter-v1
    vShowZero  = vLoadZero();        // visitor-filter-v1
    const data = await req('/products?status=active');
    allProducts = data?.products || [];
    buildCatTabs(allProducts);
    renderProductsGrouped();
    renderCart();
    // Switch to products tab
    switchOrderTab('products');
};

window.renderProductsGrouped = function() {
    renderProductsList(allProducts);
};

function renderProductsList(list) {
    const color = COMP?.color || '#F5820A';
    const el = document.getElementById('product-list');
    if (!list.length) {
        el.innerHTML = '<div class="empty"><span class="empty-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg></span><p>محصولی یافت نشد</p></div>';
        return;
    }
    el.innerHTML = '<div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">' + list.map(p => productRow(p, color)).join('') + '</div>';
}


function productCard(p, color) {
    const inCart = cart.find(c => c.id == p.id);
    const qty = inCart ? inCart.qty : 0;
    const outStock = p.stock == 0;
    const discHtml = (p.discount_percent > 0 && vDiscActive(p))
        ? `<div class="fg-prod-disc">${p.discount_percent}%</div>` : '';
    const ratingHtml = p.rating
        ? `<div class="fg-prod-rating">\u2605 ${p.rating}</div>` : '';
    const pkgSvg = `<svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="#555" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>`;
    const imgSrc = p.image_url || p.image || null;
    const imgHtml = imgSrc
        ? `<img src="${imgSrc}" alt="${p.name}" loading="lazy">` : pkgSvg;
    const outBadge = outStock
        ? `<div style="position:absolute;inset:0;background:rgba(0,0,0,0.6);display:flex;align-items:center;justify-content:center;"><span style="color:#EF4444;font-weight:900;font-size:13px;">\u0646\u0627\u0645\u0648\u062c\u0648\u062f</span></div>` : '';
    const soldHtml = p.sold_count
        ? `<div class="fg-prod-sold">${fNum(p.sold_count)} \u0641\u0631\u0648\u0634</div>` : '';
    return `<div class="fg-prod-card" style="opacity:${outStock ? '.45' : '1'};">
        <div class="fg-prod-img" onclick="openProductView(${p.id})">${imgHtml}${ratingHtml}${discHtml}${outBadge}</div>
        <div class="fg-prod-body">
            <div class="fg-prod-name" onclick="openProductView(${p.id})">${toEn(p.name)}</div>
            ${soldHtml}
            <div class="fg-prod-foot">
                <div class="fg-prod-price">${fNum(vPrice(p))} \u062a</div>
                <div id="fg-foot-${p.id}">${cardFootHtml(p, qty)}</div>
            </div>
        </div>
    </div>`;
}

// ═══ visitor-filter-v1 ═══
// همان الگوی _origRenderCart که خود فایل دارد: تابع اصلی
// دست‌نخورده می‌ماند و نوارها پس از آن تزریق می‌شوند.
const _vOrigRenderList = renderProductsList;
renderProductsList = function (list) {
    _vOrigRenderList(list);
    try {
        const el = document.getElementById('product-list');
        const h  = vHeaderHtml();
        if (el && h) el.insertAdjacentHTML('afterbegin', h);
    } catch (e) {}
};


function cardFootHtml(p, qty) {
    // ═══ visitor-filter-v1 ═══
    // کالای صفر سفارش‌پذیر نیست مگر سرپرست فروش اجازه داده باشد
    // (products.allow_zero_sale). کالای -1 اصلاً صفر نیست.
    if (Number(p.stock) === 0 && Number(p.allow_zero_sale) !== 1) return '';
    const cartSvg = `<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>`;
    if (!qty || qty <= 0) {
        return `<button class="fg-cart-btn" onclick="event.stopPropagation();changeQty(${p.id},1);updateCardFoot(${p.id})">${cartSvg}</button>`;
    }
    return `<div class="fg-prod-qty">
        <button class="fg-qty-btn fg-qty-minus" onclick="event.stopPropagation();changeQty(${p.id},-1);updateCardFoot(${p.id})">\u2212</button>
        <span class="fg-qty-val" id="qty-${p.id}">${qty}</span>
        <button class="fg-qty-btn fg-qty-plus" onclick="event.stopPropagation();changeQty(${p.id},1);updateCardFoot(${p.id})">+</button>
    </div>`;
}

function updateCardFoot(id) {
    const list = (typeof allProducts !== 'undefined') ? allProducts : [];
    const p = list.find(x => x.id == id);
    if (!p) return;
    const inCart = cart.find(c => c.id == id);
    const qty = inCart ? inCart.qty : 0;
    const el = document.getElementById('fg-foot-' + id);
    if (el) el.innerHTML = cardFootHtml(p, qty);
}

// ── Override renderCart to update badge ──
const _origRenderCart = window.renderCart;
window.renderCart = function() {
    _origRenderCart();
    // Update cart badge
    const badge = document.getElementById('cart-badge');
    if (badge) badge.textContent = cart.length;
    // Update submit button
    const btn = document.getElementById('submit-order-btn');
    if (btn) btn.innerHTML = `✓ ثبت سفارش (<span id="cart-count">${cart.length}</span> قلم)`;
    // Refresh product list to show qty highlights
    // visitor-filter-v1 — همان تابع مشترک
    const filtered = vFilter();
    if (filtered.length) renderProductsList(filtered);
};

// ── Override switchOrderTab ──
window.switchOrderTab = function(tab) {
    document.getElementById('order-products-tab').style.display = tab==='products' ? 'flex' : 'none';
    document.getElementById('order-products-tab').style.flexDirection = 'column';
    document.getElementById('order-cart-tab').style.display    = tab==='cart'     ? 'block' : 'none';
    document.getElementById('cat-tabs').style.display          = tab==='products' ? 'flex'  : 'none';
    document.getElementById('product-search').closest('div').style.display = tab==='products' ? 'block' : 'none';
    const onav = document.getElementById('order-bottomnav');
    if (onav) onav.style.display = tab==='products' ? 'flex' : 'none';
    if (tab==='cart') renderCart();
};


// ── Mini confirm dialog ──
function showMiniConfirm(title, msg, confirmBtn, cancelBtn) {
    return new Promise(resolve => {
        const el = document.createElement('div');
        el.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.8);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;';
        el.innerHTML = `
            <div style="background:var(--card);border:1px solid rgba(245,130,10,0.3);border-radius:16px;padding:20px;width:100%;max-width:340px;">
                <div style="font-size:15px;font-weight:800;color:var(--text);margin-bottom:8px;">${title}</div>
                <div style="font-size:12px;color:var(--muted);margin-bottom:18px;line-height:1.6;">${msg}</div>
                <div style="display:flex;gap:8px;">
                    <button id="mc-cancel" style="flex:1;padding:11px;border:1px solid var(--l10);border-radius:10px;background:transparent;color:var(--sub);cursor:pointer;font-family:inherit;font-size:13px;">${cancelBtn}</button>
                    <button id="mc-confirm" style="flex:1;padding:11px;border:none;border-radius:10px;background:var(--orange);color:var(--d0);cursor:pointer;font-family:inherit;font-size:13px;font-weight:700;">${confirmBtn}</button>
                </div>
            </div>`;
        document.body.appendChild(el);
        document.getElementById('mc-confirm').onclick = () => { el.remove(); resolve(true); };
        document.getElementById('mc-cancel').onclick  = () => { el.remove(); resolve(false); };
    });
}

// ── Override skipOrder ──
window.skipOrder = async function() {
    if (currentVisitId) await req('/visits/'+currentVisitId, 'PUT', {checkout:true, status:'completed'});
    currentVisitId=null; selectedStore=null; pendingOrderRef=null;   // order-idempotency-v1
    hideSheet('sheet-order');
    toast('بازدید بدون سفارش ثبت شد');
    navTo('home');
};

// ── Open Catalog without store ──
async function openCatalog() {
    // اگر سبد ناتمام از قبل مانده، بپرس ادامه یا سبد جدید
    if(cart.length > 0){
        const cnt = cart.length;
        const keep = await showMiniConfirm(
            'سبد ناتمام',
            `یک سبد ناتمام با ${cnt.toLocaleString('en-US')} قلم کالا از قبل دارید. می‌خواهید ادامه دهید یا سبد جدید شروع کنید؟`,
            'ادامه سبد قبلی',
            'سبد جدید'
        );
        if(!keep){
            cart = [];
            saveCart();
        }
    }
    selectedStore = null;
    currentVisitId = null;
    pendingOrderRef = null;   // order-idempotency-v1 — سفارش تازه، شناسهٔ تازه
    document.getElementById('order-store-name').textContent = 'انتخاب فروشگاه هنگام ثبت';
    await loadOrderProducts();
    showSheet('sheet-order');
    renderCart();
}


// ── Store selector modal ──
function showStoreSelector() {
    return new Promise(async resolve => {
        const data = await req('/stores');
        const stores = data?.stores || [];
        const color = COMP?.color || '#F5820A';

        const el = document.createElement('div');
        el.id = 'store-selector';
        el.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.85);z-index:9999;display:flex;align-items:flex-end;';
        el.innerHTML = `
            <div style="background:var(--surface);border-radius:20px 20px 0 0;width:100%;max-height:80vh;overflow-y:auto;padding:20px 16px;padding-bottom:calc(20px + var(--safe-bottom));">
                <div style="width:36px;height:4px;background:var(--l12);border-radius:2px;margin:0 auto 16px;"></div>
                <div style="font-size:16px;font-weight:900;color:var(--text);margin-bottom:14px;"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="M3 9h18l-1-5H4L3 9z"/><path d="M4 9v11a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V9"/><path d="M9 21v-6h6v6"/></svg> انتخاب فروشگاه</div>
                <button onclick="addNewStoreInline()" style="width:100%;background:${color}15;border:1px dashed ${color}40;border-radius:12px;padding:12px;font-size:13px;color:${color};cursor:pointer;font-family:inherit;font-weight:700;margin-bottom:12px;">+ ثبت فروشگاه جدید</button>
                <input type="text" placeholder="جستجو..." class="form-input" oninput="filterSelectorStores(this.value)" style="margin-bottom:12px;border-radius:20px;">
                <div id="selector-store-list">
                    ${stores.map(s => {
                        const locParts = [s.county, s.district||s.area].filter(Boolean);
                        const locStr = locParts.join('/');
                        const isComplete = s.is_complete == 1;
                        return `<div onclick="selectStoreForOrder(${s.id})" 
                            style="display:flex;align-items:center;gap:10px;padding:12px;background:var(--l3);border:1px solid var(--l6);border-radius:12px;margin-bottom:8px;cursor:pointer;">
                            <span style="width:36px;height:36px;background:${color}20;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:16px;font-weight:900;color:${color};flex-shrink:0;">${s.name[0]}</span>
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:13px;font-weight:700;color:var(--text);">${s.name}${!isComplete?` <span style="font-size:9px;background:${color}20;color:${color};border-radius:4px;padding:1px 5px;">ناقص</span>`:''}</div>
                                <div style="font-size:11px;color:var(--muted);">${locStr||'—'}</div>
                            </div>
                            <span style="color:${color};font-size:18px;opacity:.6;">←</span>
                        </div>`;
                    }).join('')}
                </div>
                <button onclick="document.getElementById('store-selector').remove()" style="width:100%;background:var(--l5);border:1px solid var(--l10);border-radius:12px;padding:12px;font-size:13px;color:var(--muted);cursor:pointer;font-family:inherit;margin-top:8px;">انصراف</button>
            </div>`;
        document.body.appendChild(el);

        window._storeSelectorResolve = resolve;
        window._selectorStores = stores;
    });
}

function filterSelectorStores(q) {
    const stores = window._selectorStores || [];
    const color = COMP?.color || '#F5820A';
    const filtered = q ? stores.filter(s => (s.name||'').includes(q) || (s.area||'').includes(q)) : stores;
    document.getElementById('selector-store-list').innerHTML = filtered.map(s => {
        const locParts = [s.county, s.district||s.area].filter(Boolean);
        const locStr = locParts.join('/');
        const isComplete = s.is_complete == 1;
        return `<div onclick="selectStoreForOrder(${s.id})"
            style="display:flex;align-items:center;gap:10px;padding:12px;background:var(--l3);border:1px solid var(--l6);border-radius:12px;margin-bottom:8px;cursor:pointer;">
            <span style="width:36px;height:36px;background:${color}20;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:16px;font-weight:900;color:${color};flex-shrink:0;">${s.name[0]}</span>
            <div style="flex:1;min-width:0;">
                <div style="font-size:13px;font-weight:700;color:var(--text);">${s.name}${!isComplete?` <span style="font-size:9px;background:${color}20;color:${color};border-radius:4px;padding:1px 5px;">ناقص</span>`:''}</div>
                <div style="font-size:11px;color:var(--muted);">${locStr||'—'}</div>
            </div>
            <span style="color:${color};font-size:18px;opacity:.6;">←</span>
        </div>`;
    }).join('');
}

async function selectStoreForOrder(id) {
    document.getElementById('store-selector')?.remove();
    const s = (window._selectorStores || []).find(x => x.id == id);
    if (!s) return;
    const locStr = [s.county, s.district || s.area].filter(Boolean).join('/');
    selectedStore = {...s, area: locStr};
    document.getElementById('order-store-name').textContent = s.name;

    // Check completeness
    const missing = getMissingFields(selectedStore);
    if (missing.length > 0) {
        hideSheet('sheet-order');
        showStoreInfoForm(selectedStore, missing);
        return;
    }

    // فروشگاه کامل است → برو صفحه پرداخت
    hideSheet('sheet-order');
    showPaymentSheet();
}

function addNewStoreInline() {
    document.getElementById('store-selector')?.remove();
    hideSheet('sheet-order');
    addNewStore();
    // After store info saved, come back to catalog
}

// ── Update selectStore from store list ──
window.selectStore = async function(id, name, area) {
    selectedStore = {id, name, area};
    document.getElementById('order-store-name').textContent = name;
    await loadOrderProducts();
    showSheet('sheet-order');
    // Load full store data in background
    const data = await req(`/stores/${id}`);
    if (data?.store) selectedStore = {...selectedStore, ...data.store};
};

// ── Payment System ──
let selectedPayment = 'cash';
let pendingCart = [];

function selectPayment(type) {
    selectedPayment = type;
    document.querySelectorAll('.pay-opt').forEach(el => el.classList.remove('active'));
    document.getElementById('pay-'+type)?.classList.add('active');

    // Show/hide fields
    const setD=(id,show)=>{const el=document.getElementById(id); if(el) el.style.display=show?'block':'none';};
    setD('pay-info-cash',   type==='cash');
    setD('credit-fields',   type==='credit');
    setD('check-fields',    type==='check');
    setD('consignment-fields', type==='consignment');

    if(type==='consignment') checkConsignmentLimit();
}

async function checkConsignmentLimit() {
    if(!selectedStore?.id) return;
    const data = await req(`/orders?store_id=${selectedStore.id}&payment_type=consignment&status=confirmed`);
    const warnEl = document.getElementById('consignment-limit-warn');
    // Simple check - just show info
    warnEl.style.display = 'none';
}

// ── روش ارسال (ترجیح مشتری) ──
let SHIP_METHODS = [];
let selectedShipping = 0;   // 0 = بدون ترجیح

async function loadShippingMethods(){
    if(SHIP_METHODS.length) return;
    const d = await req('/shipping-methods');
    SHIP_METHODS = (d && d.methods) ? d.methods : [];
}
function shipIcon(kind){
    const sw = '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">';
    if(kind === 'driver')  return sw+'<path d="M10 17h4V5H2v12h3"/><path d="M20 17h2v-3.34a4 4 0 0 0-1.17-2.83L19 9h-5v8h1"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="17.5" cy="17.5" r="2.5"/></svg>';
    if(kind === 'none')    return sw+'<circle cx="12" cy="12" r="10"/><path d="M8 12h8"/></svg>';
    return sw+'<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg>';
}
function renderShipOpts(){
    const box = document.getElementById('ship-opts');
    if(!box) return;
    const opts = [{id:0, name:'بدون ترجیح', kind:'none'}].concat(SHIP_METHODS);
    box.innerHTML = opts.map(m => {
        const on = Number(selectedShipping) === Number(m.id);
        return `<div onclick="selectShipping(${m.id})" style="flex:1;min-width:calc(50% - 4px);display:flex;align-items:center;gap:7px;background:${on?'rgba(16,185,129,0.12)':'var(--l4)'};border:1.5px solid ${on?'#10B981':'var(--l10)'};border-radius:13px;padding:11px 12px;cursor:pointer;transition:all .15s;">
            <span style="display:flex;align-items:center;color:${on?'#10B981':'#9ca3af'};">${shipIcon(m.id===0?'none':m.kind)}</span>
            <span style="font-size:12.5px;font-weight:${on?'800':'600'};color:${on?'#10B981':'#d1d5db'};">${m.name}</span>
        </div>`;
    }).join('');
}
function selectShipping(id){ selectedShipping = Number(id); renderShipOpts(); }

function showPaymentSheet() {
    loadShippingMethods().then(renderShipOpts);
    // چک سبد خالی
    if(!cart.length){ toast('سبد خالی است','error'); return; }

    // چک انتخاب فروشگاه — اگر انتخاب نشده، لیست انتخاب فروشگاه (با گزینه ثبت جدید) باز شود
    if(!selectedStore || !selectedStore.id){
        showStoreSelector();
        return;
    }

    // چک تکمیل اطلاعات فروشگاه — اگر ناقص، برو فرم تکمیل
    const missing = getMissingFields(selectedStore);
    if(missing.length > 0){
        toast('ابتدا اطلاعات فروشگاه را تکمیل کنید','error');
        showStoreInfoForm(selectedStore, missing);
        return;
    }

    // Calculate totals
    const total = cart.reduce((s,c) => s+(c.price*c.qty), 0);
    const commission = Math.round(total * 0.1);
    document.getElementById('pay-total').textContent = fNum(total) + ' تومان';
    document.getElementById('pay-commission').textContent = fNum(commission) + ' تومان';

    // Set default credit date to 30 days from now
    const d = new Date();
    d.setDate(d.getDate()+30);
    const isoDef = d.toISOString().split('T')[0];
    document.getElementById('credit-date').value = isoDef;
    // نمایش شمسی پیش‌فرض
    if(typeof _g2j==='function'){
        const j=_g2j(d.getFullYear(),d.getMonth()+1,d.getDate());
        const fa=s=>String(s).replace(/[0-9]/g,x=>'۰۱۲۳۴۵۶۷۸۹'[x]);
        const mn=['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'];
        const cd=document.getElementById('credit-date-disp');
        if(cd) cd.textContent=fa(j[2])+' '+mn[j[1]-1]+' '+fa(j[0]);
    }
    // ریست نمایش امانی
    const consD=document.getElementById('consignment-date-disp');
    if(consD) consD.textContent='انتخاب تاریخ';
    const consH=document.getElementById('consignment-date');
    if(consH) consH.value='';

    // Reset payment type
    selectPayment('cash');
    showSheet('sheet-payment');
}

function newOrderRef() {
    try {
        if (window.crypto?.randomUUID) return 'w' + crypto.randomUUID().replace(/-/g, '');
    } catch (e) {}
    return 'w' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
}

async function confirmOrder() {
    // Validate payment fields
    if(selectedPayment === 'credit') {
        const dueDate = document.getElementById('credit-date').value;
        if(!dueDate) { toast('تاریخ تسویه الزامی است', 'error'); return; }
    }
    if(selectedPayment === 'consignment') {
        const cd = document.getElementById('consignment-date')?.value;
        if(!cd) { toast('تاریخ پایان امانت الزامی است', 'error'); return; }
    }
    if(!cart.length) { toast('سبد خرید خالی است', 'error'); return; }

    const btn = document.getElementById('confirm-order-btn');
    if (btn.disabled) return;                 // جلوگیری از دوبار زدن دکمه
    btn.disabled = true; btn.textContent = 'در حال ثبت...';

    const restoreBtn = () => { btn.disabled = false; btn.textContent = '✓ تأیید و ثبت سفارش'; };

    // Register visit if not done
    if(!currentVisitId && selectedStore?.id) {
        const vData = await req('/visits','POST',{
            store_id: selectedStore.id,
            visit_type: 'sale',
            lat: GPS?.lat, lng: GPS?.lng,
        });
        if(vData?.id) currentVisitId = vData.id;
    }

    // شناسهٔ تلاش: فقط یک بار ساخته می‌شود و تا موفقیت حفظ می‌شود
    if (!pendingOrderRef) pendingOrderRef = newOrderRef();

    const body = {
        store_id:     selectedStore?.id,
        visit_id:     currentVisitId,
        client_ref:   pendingOrderRef,
        items:        cart.map(c=>({product_id:c.id, qty:c.qty, unit_price:c.price})),
        note:         document.getElementById('order-note')?.value || '',
        payment_type: selectedPayment,
        shipping_method_id: selectedShipping || null,
        payment_due_date: selectedPayment==='credit' ? document.getElementById('credit-date').value
                        : selectedPayment==='consignment' ? document.getElementById('consignment-date').value
                        : null,
    };

    const data = await req('/orders','POST', body);
    restoreBtn();

    // قطعی شبکه: پاسخی نرسیده، ولی شاید سرور ثبت کرده باشد.
    // شناسه را نگه می‌داریم تا تلاش بعدی سفارش تکراری نسازد.
    if (data === null) {
        toast('اتصال قطع شد. دوباره بزنید — سفارش تکراری ثبت نمی‌شود', 'error');
        return;
    }
    if (!data.success) {
        // سرور صریحاً رد کرده (مثلاً موجودی کم) → شناسه باید تازه شود
        pendingOrderRef = null;
        toast(data.error || 'خطا در ثبت', 'error');
        return;
    }

    // موفق: شناسه مصرف شد
    pendingOrderRef = null;

    // بستن بازدید — اگر این هم شکست بخورد، سفارش از دست نمی‌رود
    if(currentVisitId) {
        try { await req('/visits/'+currentVisitId,'PUT',{checkout:true,status:'completed'}); }
        catch(e) {}
    }

    hideSheet('sheet-payment');
    hideSheet('sheet-order');

    // invoice-link-v1 — لینک امضاشده از سرور می‌آید؛ دیگر توکن ویزیتور
    // داخل آدرس نمی‌رود، چون همین لینک برای مشتری فرستاده می‌شود.
    const invoiceUrl = data.invoice_url || '';
    if (data.duplicate) toast('این سفارش قبلاً ثبت شده بود');
    showInvoiceSuccess(data.order_no, data.commission, invoiceUrl);

    cart = []; saveCart(); currentVisitId = null; selectedStore = null; selectedShipping = 0;
    navTo('home');
}

function showInvoiceSuccess(orderNo, commission, invoiceUrl) {
    // invoice-link-v1 — بدون درون‌گذاری رشته در onclick.
    // مقادیر با textContent و addEventListener ست می‌شوند تا هیچ
    // کاراکتری در شمارهٔ سفارش یا لینک، دکمه‌ها را نشکند.
    document.getElementById('invoice-success-overlay')?.remove();

    const el = document.createElement('div');
    el.id = 'invoice-success-overlay';
    el.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,0.85);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;';
    el.innerHTML = `
        <div style="background:linear-gradient(135deg,var(--d6),var(--d10));border:1px solid rgba(16,185,129,0.25);border-radius:22px;padding:28px 24px;width:100%;max-width:340px;text-align:center;box-shadow:0 12px 40px rgba(0,0,0,0.6);font-family:'Vazirmatn','IRANSans',Tahoma,sans-serif;">
            <div style="width:72px;height:72px;border-radius:50%;background:linear-gradient(135deg,#10B981,#0d9668);display:flex;align-items:center;justify-content:center;margin:0 auto 18px;box-shadow:0 6px 20px rgba(16,185,129,0.45);">
                <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="var(--fg)" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
            </div>
            <div style="font-size:18px;font-weight:800;color:var(--fg);margin-bottom:8px;">سفارش ثبت شد</div>
            <div id="inv-no" style="font-family:monospace;color:#F97316;font-size:14px;margin-bottom:8px;direction:ltr;"></div>
            <div id="inv-com" style="font-size:13px;color:#10B981;margin-bottom:22px;"></div>
            <div style="display:flex;flex-direction:column;gap:9px;">
                <button id="inv-view" style="background:linear-gradient(135deg,#10B981,#0d9668);border:none;border-radius:14px;padding:13px;color:var(--fg);font-size:14px;font-weight:700;cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:8px;box-shadow:0 4px 14px rgba(16,185,129,0.35);">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M16 13H8M16 17H8M10 9H8"/></svg>
                    مشاهده فاکتور
                </button>
                <button id="inv-share" style="background:var(--l6);border:1px solid var(--l10);border-radius:14px;padding:13px;color:var(--fg);font-size:14px;font-weight:700;cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:8px;">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><path d="m16 6-4-4-4 4"/><path d="M12 2v13"/></svg>
                    ارسال برای فروشگاه
                </button>
                <button id="inv-close" style="background:transparent;border:none;border-radius:12px;padding:11px;color:var(--dim);font-size:13px;cursor:pointer;font-family:inherit;margin-top:2px;">
                    بستن
                </button>
            </div>
        </div>`;
    document.body.appendChild(el);

    el.querySelector('#inv-no').textContent  = orderNo || '';
    el.querySelector('#inv-com').textContent =
        'پورسانت شما: ' + Number(commission || 0).toLocaleString('en-US') + ' تومان';

    const viewBtn  = el.querySelector('#inv-view');
    const shareBtn = el.querySelector('#inv-share');

    if (invoiceUrl) {
        viewBtn.addEventListener('click',  () => window.open(invoiceUrl, '_blank'));
        shareBtn.addEventListener('click', () => shareInvoiceLink(invoiceUrl, orderNo));
    } else {
        // اگر سرور لینک نداد، دکمه‌ها به‌جای شکستن، غیرفعال می‌شوند
        [viewBtn, shareBtn].forEach(b => {
            b.disabled = true;
            b.style.opacity = '.45';
            b.style.cursor  = 'not-allowed';
        });
        toast('لینک فاکتور در دسترس نیست', 'error');
    }

    el.querySelector('#inv-close').addEventListener('click', () => el.remove());
}

// ═══ visitor-invoice-v1 ═══
// لینک فاکتور امضاشده و کوتاه‌عمر است، پس هر بار تازه گرفته
// می‌شود. ذخیره‌اش در رابط یعنی پس از انقضا دکمه کار نمی‌کند.
//
// اندپوینت /invoices/{id}/link نقش ویزیتور را از قبل می‌پذیرد و
// خودش قید شرکت دارد، پس دسترسی تازه‌ای باز نشده است.
let _invBusy = false;

async function _invLink(orderId) {
    const d = await req('/invoices/' + orderId + '/link');
    if (!d || !d.success || !d.url) {
        toast((d && d.error) || 'فاکتور در دسترس نیست', 'error');
        return null;
    }
    return d;
}

async function viewInvoice(orderId) {
    if (_invBusy) return;                 // جلوگیری از دوبار زدن
    _invBusy = true;
    try {
        const d = await _invLink(orderId);
        if (d) window.open(d.url, '_blank');
    } finally { _invBusy = false; }
}

async function shareInvoice(orderId) {
    if (_invBusy) return;
    _invBusy = true;
    try {
        const d = await _invLink(orderId);
        // shareInvoiceLink از قبل هست: navigator.share یا رونوشت
        if (d) await shareInvoiceLink(d.url, d.order_no || '');
    } catch (e) { /* کاربر اشتراک‌گذاری را لغو کرده */ }
    finally { _invBusy = false; }
}


async function shareInvoiceLink(url, orderNo) {
    if(navigator.share) {
        await navigator.share({
            title: 'فاکتور فروش ' + orderNo,
            text: 'فاکتور خرید شما آماده است',
            url: url,
        });
    } else {
        await navigator.clipboard.writeText(url);
        toast('لینک فاکتور کپی شد');
    }
}


// ══════════════════════════════════════════
// ── MAP TAB ──
// ══════════════════════════════════════════
let _map = null;
let _mapMarkers = [];
let _mapSelected = []; // [{id, name, lat, lng}]
let _mapStores = [];
let _routeLayer = null;

// route-week-v1 — مسیر ویزیت هفتگی روی نقشه
let _routeDays=null, _routeSel=0, _routeMarkers=[], _routeLine=null;
async function loadRoute(){
    const week=document.getElementById('route-week');
    try{
        const d=await req('/visits/route');
        _routeDays=(d&&d.days)||[];
        renderWeekStrip();
        let first=_routeDays.findIndex(function(x){return x.count>0;});
        if(first<0) first=0;
        showRouteDay(first);
    }catch(e){ if(week) week.innerHTML='<div class="route-empty">خطا در بارگذاری مسیر</div>'; }
}
function renderWeekStrip(){
    const el=document.getElementById('route-week'); if(!el) return;
    if(!_routeDays||!_routeDays.length){ el.innerHTML='<div class="route-empty">مسیری برای این هفته نیست</div>'; return; }
    el.innerHTML=_routeDays.map(function(d,i){return '<button class="rw-chip'+(i===_routeSel?' active':'')+(d.count>0?'':' rw-empty')+'" onclick="showRouteDay('+i+')"><span class="rw-dow">'+d.dow+'</span><span class="rw-cnt">'+d.count+'</span></button>';}).join('');
}
function showRouteDay(i){
    _routeSel=i; renderWeekStrip();
    const day=_routeDays?_routeDays[i]:null;
    const stores=(day&&day.stores)||[];
    _routeMarkers.forEach(function(m){m.remove();}); _routeMarkers=[];
    if(_routeLine){_routeLine.remove(); _routeLine=null;}
    if(typeof _routeLayer!=='undefined' && _routeLayer){ _routeLayer.remove(); _routeLayer=null; }
    if(typeof _mapMarkers!=='undefined' && _mapMarkers){ _mapMarkers.forEach(function(m){m.remove();}); _mapMarkers=[]; }
    const list=document.getElementById('route-daylist');
    if(list){
        list.innerHTML = stores.length ? stores.map(function(s){return '<div class="rd-item" onclick="focusRouteStore('+s.lat+','+s.lng+')"><div class="rd-seq" style="background:'+(s.overdue?'#F5820A':'#A855F7')+'">'+s.seq+'</div><div class="rd-body"><div class="rd-name">'+s.name+'</div><div class="rd-meta">'+(s.area||'—')+' · '+s.visits_month+' از '+s.visit_freq+' این ماه · '+(s.last_visit?('آخرین: '+fDate(s.last_visit)):'هرگز')+'</div></div><div class="rd-badge '+(s.overdue?'rd-overdue':'rd-free')+'">'+(s.overdue?'معوق':'آزاد')+'</div></div>';}).join('') : '<div class="route-empty">این روز فروشگاهی ندارد</div>';
    }
    if(!_map||!stores.length) return;
    const pts=[];
    stores.forEach(function(s){
        const icon=L.divIcon({className:'',html:'<div style="width:30px;height:30px;border-radius:50%;background:'+(s.overdue?'#F5820A':'#A855F7')+';border:2px solid #fff;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;color:#fff;box-shadow:0 2px 6px rgba(0,0,0,0.4);">'+s.seq+'</div>',iconSize:[30,30],iconAnchor:[15,15]});
        const m=L.marker([s.lat,s.lng],{icon}).addTo(_map).bindPopup('<div style="direction:rtl;font-weight:700;min-width:120px;">'+s.seq+'. '+s.name+'</div>');
        _routeMarkers.push(m); pts.push([s.lat,s.lng]);
    });
    if(pts.length>1){ _routeLine=L.polyline(pts,{color:'#10B981',weight:3,opacity:0.75,dashArray:'6,7'}).addTo(_map); }
    try{ _map.fitBounds(L.latLngBounds(pts),{padding:[45,45],maxZoom:15}); }catch(e){}
}
function focusRouteStore(lat,lng){ if(_map) _map.setView([lat,lng],16); }

async function loadMap() {
    /* fix-map-parent-v1 */
    try{var _h=document.getElementById("tab-home"),_tm=document.getElementById("tab-map");if(_h&&_tm&&_tm.parentElement!==_h.parentElement){_h.parentElement.appendChild(_tm);if(window._map)setTimeout(function(){try{window._map.invalidateSize()}catch(e){}},120);}}catch(e){}
    // اگه نقشه قبلاً ساخته شده فقط resize بده
    if (_map) { setTimeout(() => _map.invalidateSize(), 100); loadRoute(); return; }

    // منتظر KMap
    let tries = 0;
    while (!window.KMap && tries++ < 20) await new Promise(r => setTimeout(r, 150));
    if (!window.KMap) { toast('نقشه بارگذاری نشد', 'error'); return; }

    const token = localStorage.getItem('kcrm_token') || '';
    _map = await window.KMap.create('map-container', { center: [35.7, 51.4], zoom: 11 }, token);
    setTimeout(() => _map.invalidateSize(), 200);

    await fetchMapStores();
    await loadRoute();
}

async function fetchMapStores() {
    try {
        const data = await req('/stores?limit=500');
        if (!data) { toast('خطا در بارگذاری فروشگاه‌ها', 'error'); return; }
        _mapStores = (data.data || data.stores || []).filter(s => s.lat && s.lng);
        renderMapMarkers();
        const el = document.getElementById('map-store-count');
        if (el) el.textContent = _mapStores.length + ' فروشگاه';
    } catch(e) { toast('خطا در بارگذاری فروشگاه‌ها', 'error'); }
}

function renderMapMarkers() {
    _mapMarkers.forEach(m => m.remove());
    _mapMarkers = [];

    _mapStores.forEach(store => {
        const isSelected = _mapSelected.find(s => s.id === store.id);
        const icon = L.divIcon({
            className: '',
            html: `<div style="width:28px;height:28px;border-radius:50%;background:${isSelected ? '#F5820A' : '#3B82F6'};border:2px solid var(--fg);display:flex;align-items:center;justify-content:center;font-size:13px;box-shadow:0 2px 6px rgba(0,0,0,0.4);"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><path d="M3 9h18l-1-5H4L3 9z"/><path d="M4 9v11a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V9"/><path d="M9 21v-6h6v6"/></svg></div>`,
            iconSize: [28, 28],
            iconAnchor: [14, 14]
        });
        const marker = L.marker([store.lat, store.lng], { icon })
            .addTo(_map)
            .bindPopup(`
                <div style="font-family:inherit;min-width:160px;direction:rtl;">
                    <div style="font-weight:700;margin-bottom:4px;">${store.name}</div>
                    <div style="font-size:11px;color:#666;margin-bottom:8px;">${store.address || '—'}</div>
                    <button onclick="toggleMapStore(${store.id},'${store.name.replace(/'/g,"\\'")}',${store.lat},${store.lng})"
                        style="width:100%;padding:6px;background:${isSelected ? '#ef4444' : '#F5820A'};color:var(--fg);border:none;border-radius:6px;cursor:pointer;font-size:12px;">
                        ${isSelected ? '✕ حذف از مسیر' : '✓ افزودن به مسیر'}
                    </button>
                </div>
            `);
        _mapMarkers.push(marker);
    });

    // اگه فروشگاه داریم نقشه رو center کن
    if (_mapStores.length > 0 && _mapSelected.length === 0) {
        const bounds = L.latLngBounds(_mapStores.map(s => [s.lat, s.lng]));
        _map.fitBounds(bounds, { padding: [30, 30] });
    }
}

function toggleMapStore(id, name, lat, lng) {
    const idx = _mapSelected.findIndex(s => s.id === id);
    if (idx >= 0) {
        _mapSelected.splice(idx, 1);
    } else {
        _mapSelected.push({ id, name, lat, lng });
    }
    _map.closePopup();
    renderMapMarkers();
    updateMapSelectedBar();
}

function updateMapSelectedBar() {
    const bar = document.getElementById('map-selected-bar');
    const label = document.getElementById('map-selected-label');
    const list = document.getElementById('map-selected-list');
    const routeBtn = document.getElementById('map-route-btn');
    const clearBtn = document.getElementById('map-clear-btn');

    if (_mapSelected.length === 0) {
        bar.style.display = 'none';
        routeBtn.style.display = 'none';
        clearBtn.style.display = 'none';
        return;
    }

    bar.style.display = 'block';
    routeBtn.style.display = 'inline-flex';
    clearBtn.style.display = 'inline-flex';
    label.textContent = _mapSelected.length + ' فروشگاه انتخاب شده';
    list.innerHTML = _mapSelected.map((s, i) =>
        `<span style="background:rgba(245,130,10,0.15);border:1px solid rgba(245,130,10,0.4);color:var(--orange);border-radius:20px;padding:3px 10px;font-size:11px;">
            ${i+1}. ${s.name}
            <span onclick="toggleMapStore(${s.id},'',${s.lat},${s.lng})" style="cursor:pointer;margin-right:4px;">✕</span>
        </span>`
    ).join('');
}

function clearMapSelection() {
    _mapSelected = [];
    if (_routeLayer) { _routeLayer.remove(); _routeLayer = null; }
    renderMapMarkers();
    updateMapSelectedBar();
}

async function startRouting() {
    if (_mapSelected.length < 2) { toast('حداقل ۲ فروشگاه انتخاب کن', 'error'); return; }
    let origin = GPS ? [GPS.lat, GPS.lng] : [_mapSelected[0].lat, _mapSelected[0].lng];
    if (!GPS) toast('موقعیت GPS ندارید — از اولین فروشگاه شروع می‌شود', 'error');
    const destination = [_mapSelected[_mapSelected.length-1].lat, _mapSelected[_mapSelected.length-1].lng];
    const waypoints = _mapSelected.slice(0, -1).map(s => [s.lat, s.lng]);
    toast('در حال محاسبه مسیر...', 'success');
    try {
        const data = await req('/routing', 'POST', { origin, destination, waypoints });
        if (!data || !data.success || !data.polyline) {
            toast((data && data.error) || 'مسیریابی ناموفق بود', 'error');
            return;
        }
        if (_routeLayer) { _routeLayer.remove(); _routeLayer = null; }
        const coords = decodePolyline(data.polyline);
        _routeLayer = L.polyline(coords, { color: '#F5820A', weight: 4, opacity: 0.8 }).addTo(_map);
        _map.fitBounds(_routeLayer.getBounds(), { padding: [30, 30] });
        toast(`مسیر: ${data.distance_km} کیلومتر · ${data.duration_min} دقیقه`, 'success');
    } catch(e) { toast('خطا در مسیریابی', 'error'); }
}

async function getServiceKey() {
    try {
        const data = await req('/admin/settings');
        return (data && data.settings || {}).neshan_service_key || '';
    } catch(e) { return ''; }
}

function decodePolyline(encoded) {
    let index = 0, lat = 0, lng = 0, coords = [];
    while (index < encoded.length) {
        let b, shift = 0, result = 0;
        do { b = encoded.charCodeAt(index++) - 63; result |= (b & 0x1f) << shift; shift += 5; } while (b >= 0x20);
        lat += (result & 1) ? ~(result >> 1) : (result >> 1);
        shift = 0; result = 0;
        do { b = encoded.charCodeAt(index++) - 63; result |= (b & 0x1f) << shift; shift += 5; } while (b >= 0x20);
        lng += (result & 1) ? ~(result >> 1) : (result >> 1);
        coords.push([lat / 1e5, lng / 1e5]);
    }
    return coords;
}


/* ═══════ FIGMA PRODUCT FULLSCREEN VIEW ═══════ */
let _pviewId = null;

function openProductView(id) {
    const p = allProducts.find(pr => pr.id == id);
    if (!p) return;
    _pvQty = parseInt(p.min_order)||1;
    
    const disc = vDiscActive(p) ? (parseFloat(p.discount_percent) || 0) : 0;
    const finalPrice = vPrice(p);
    const profit = p.consumer_price ? Math.round(((p.consumer_price - finalPrice) / finalPrice) * 100) : 0;
    const img = p.image_url || p.image || '';
    const rating = (4 + (p.id % 10) / 10).toFixed(1);
    const sold = ((p.id * 37) % 200) + 20;
    
    const placeholderSvg = '<svg width="70" height="70" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.2"><rect width="18" height="18" x="3" y="3" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/></svg>';
    const ratingSvg = '<svg width="13" height="13" viewBox="0 0 24 24" fill="#fbbf24" stroke="#fbbf24" stroke-width="1"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>';
    const cartSvg = '<svg width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>';
    const closeSvg = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
    
    const html = `
        <div class="fg-fs-container" id="fs-overlay">
            <div class="fg-fs-sheet">
                <button class="fg-fs-close" onclick="closeProductView()">
                    ${closeSvg}
                </button>
                
                <div class="fg-fs-img-container">
                    ${img ? `<img src="${img}" class="fg-fs-img" alt="">` : `<div class="fg-fs-img-placeholder">${placeholderSvg}</div>`}
                    ${disc > 0 ? `<div class="fg-fs-discount-badge">${disc.toLocaleString('en-US')}٪ تخفیف</div>` : ''}
                </div>
                
                <div class="fg-fs-body">
                    <div class="fg-fs-rating">
                        <div class="fg-fs-rating-badge">
                            ${ratingSvg}
                            ${rating}
                        </div>
                        <span class="fg-fs-rating-text">${sold.toLocaleString('en-US')} فروش</span>
                    </div>
                    
                    <div class="fg-fs-name">${p.name}</div>
                    <div class="fg-fs-meta">${p.category_name || 'بدون دسته'} · ${p.unit || 'عدد'} · موجودی: ${(p.stock || 0).toLocaleString('en-US')}</div>
                    
                    <div class="fg-fs-prices">
                        ${disc > 0 ? `
                            <div class="fg-fs-price-row">
                                <span class="fg-fs-price-label">قیمت فروش</span>
                                <span class="fg-fs-price-value original">${p.price.toLocaleString('en-US')} T</span>
                            </div>
                            <div class="fg-fs-price-row">
                                <span class="fg-fs-price-label">تخفیف</span>
                                <span class="fg-fs-price-value discount">${disc.toLocaleString('en-US')}٪ −</span>
                            </div>
                        ` : ''}
                        
                        <div class="fg-fs-price-row final">
                            <span class="fg-fs-price-label final">${disc > 0 ? 'قیمت نهایی' : 'قیمت فروش'}</span>
                            <span class="fg-fs-price-value final">${finalPrice.toLocaleString('en-US')} T</span>
                        </div>
                        
                        <div class="fg-fs-price-row">
                            <span class="fg-fs-price-label">قیمت مصرف‌کننده</span>
                            <span class="fg-fs-price-value">${(p.consumer_price || 0).toLocaleString('en-US')} T</span>
                        </div>
                        
                        <div class="fg-fs-price-row">
                            <span class="fg-fs-price-label">سود فروشگاه</span>
                            <span class="fg-fs-price-value profit">${profit.toLocaleString('en-US')}٪</span>
                        </div>
                    </div>
                    
                    <div style="display:flex;align-items:center;gap:12px;margin-top:auto;padding-top:8px;">
                        <div style="display:flex;align-items:center;gap:14px;background:var(--l5);border-radius:14px;padding:8px 14px;">
                            <button onclick="pvStep(${id},-1)" style="width:32px;height:32px;border-radius:50%;border:none;cursor:pointer;background:var(--l8);color:var(--fg);font-size:20px;display:flex;align-items:center;justify-content:center;padding:0;">−</button>
                            <span id="pv-qty" style="font-size:17px;font-weight:800;color:var(--fg);min-width:24px;text-align:center;">1</span>
                            <button onclick="pvStep(${id},1)" style="width:32px;height:32px;border-radius:50%;border:none;cursor:pointer;background:#10B981;color:var(--fg);font-size:20px;display:flex;align-items:center;justify-content:center;padding:0;">+</button>
                        </div>
                        <button onclick="addFromProductView(${id})" style="flex:1;background:linear-gradient(135deg,#10B981,#0d9668);border:none;border-radius:14px;padding:14px;color:var(--fg);font-size:15px;font-weight:700;cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:8px;box-shadow:0 4px 16px rgba(16,185,129,0.4);">
                            ${cartSvg}
                            افزودن به سبد
                        </button>
                    </div>
                </div>
            </div>
        </div>
    `;
    
    document.body.insertAdjacentHTML('beforeend', html);
    document.getElementById('fs-overlay').addEventListener('click', e => {
        if (e.target.id === 'fs-overlay') closeProductView();
    });
}

function closeProductView() {
    const el = document.getElementById('fs-overlay');
    if (el) el.remove();
}

let _pvQty=1;
function pvStep(id,delta){
    const p=allProducts.find(pr=>pr.id==id);if(!p)return;
    const step=parseInt(p.order_step)||1;
    const minOrder=parseInt(p.min_order)||1;
    const maxOrder=parseInt(p.max_order)||0;
    const stock=parseInt(p.stock)||0;
    let q=_pvQty+delta*step;
    if(q<minOrder) q=minOrder;
    if(maxOrder>0&&q>maxOrder){toast(`حداکثر ${maxOrder} ${p.unit||'عدد'}`,'error');q=maxOrder;}
    if(stock>0&&q>stock){toast(`موجودی کافی نیست (${stock})`,'error');q=stock;}
    _pvQty=q;
    const el=document.getElementById('pv-qty');
    if(el) el.textContent=q.toLocaleString('en-US');
}
function addFromProductView(id){
    const p=allProducts.find(pr=>pr.id==id);if(!p)return;
    const idx=cart.findIndex(c=>c.id==id);
    const step=parseInt(p.order_step)||1;
    const minOrder=parseInt(p.min_order)||1;
    const maxOrder=parseInt(p.max_order)||0;
    const stock=parseInt(p.stock)||0;
    let qty=_pvQty;
    if(qty<minOrder) qty=minOrder;
    if(maxOrder>0&&qty>maxOrder) qty=maxOrder;
    if(stock>0&&qty>stock) qty=stock;
    if(idx===-1) cart.push({id,name:p.name,price:vPrice(p),unit:p.unit||'عدد',qty,step,minOrder,maxOrder});
    else cart[idx].qty=qty;
    renderCart();
    const qEl=document.getElementById('qty-'+id);
    if(qEl) qEl.textContent=qty;
    toast(`${p.name} (${qty.toLocaleString('en-US')} ${p.unit||'عدد'}) به سبد اضافه شد <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-2px;flex-shrink:0;"><circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/></svg>`);
    closeProductView();
}

function renderPviewCart() {
    if (_pviewId == null) return;
    const p = ((typeof allProducts !== 'undefined') ? allProducts : []).find(x => x.id == _pviewId);
    const btn = document.getElementById('fg-fs-cartbtn');
    if (!p || !btn) return;
    const inCart = cart.find(c => c.id == _pviewId);
    const qty = inCart ? inCart.qty : 0;
    if (p.stock == 0) {
        btn.outerHTML = `<div id="fg-fs-cartbtn" style="color:#EF4444;font-weight:800;font-size:15px;">ناموجود</div>`;
        return;
    }
    const cartSvg = `<svg width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>`;
    if (qty <= 0) {
        btn.outerHTML = `<button class="fg-fs-cartbtn" id="fg-fs-cartbtn" onclick="changeQty(${_pviewId},1);renderPviewCart();updateCardFoot(${_pviewId})">${cartSvg}</button>`;
    } else {
        btn.outerHTML = `<div id="fg-fs-cartbtn" style="display:flex;align-items:center;gap:18px;">
            <button class="fg-qty-btn fg-qty-minus" style="width:44px;height:44px;font-size:22px;" onclick="changeQty(${_pviewId},-1);renderPviewCart();updateCardFoot(${_pviewId})">−</button>
            <span style="font-size:22px;font-weight:800;color:var(--fg);min-width:30px;text-align:center;">${qty}</span>
            <button class="fg-qty-btn fg-qty-plus" style="width:44px;height:44px;font-size:22px;background:#10B981;" onclick="changeQty(${_pviewId},1);renderPviewCart();updateCardFoot(${_pviewId})">+</button>
        </div>`;
    }
}


// ── VISIT REPORT (طراحی Figma) ──
async function loadVisitReport(){
    loadVrMap();
    const data=await req('/stores');
    const stores=data?.stores||[];
    const ranked=stores
        .map(s=>({name:s.name,visits:parseInt(s.total_visits)||0}))
        .filter(s=>s.visits>0)
        .sort((a,b)=>b.visits-a.visits);
    const total=ranked.reduce((sum,s)=>sum+s.visits,0);
    const todayStr=new Date().toISOString().split('T')[0];
    const vToday=await req(`/visits?date=${todayStr}`);
    const todayCount=(vToday?.visits||[]).filter(v=>v.user_id==ME.id).length;
    const activeStores=ranked.length;
    const avg=activeStores>0?Math.round(total/activeStores):0;
    document.getElementById('vr-total').textContent=total.toLocaleString('en-US');
    document.getElementById('vr-today').textContent=todayCount.toLocaleString('en-US');
    document.getElementById('vr-avg').textContent=avg.toLocaleString('en-US');
    const wkLabels=['ی','د','س','چ','پ','ج','ش'];
    const chartDays=[];
    for(let i=6;i>=0;i--){
        const d=new Date();
        d.setDate(d.getDate()-i);
        chartDays.push(d);
    }
    const todayStrC=new Date().toISOString().split('T')[0];
    const chartCounts=await Promise.all(chartDays.map(async d=>{
        const ds=d.toISOString().split('T')[0];
        const res=await req(`/visits?date=${ds}`);
        return (res?.visits||[]).filter(v=>v.user_id==ME.id).length;
    }));
    // weekly-line-chart-v1 — نمودار خطی SVG
    const maxC=Math.max(...chartCounts,1);
    const chartEl=document.getElementById('vr-chart');
    (function(){
        const W=320,H=140,padL=14,padR=14,padT=18,baseY=108,labelY=128;
        const n=chartDays.length;
        const stepX=(W-padL-padR)/(n-1);
        const X=i=>padL+i*stepX;
        const Y=v=>baseY-(v/maxC)*(baseY-padT);
        const pts=chartCounts.map((c,i)=>[X(i),Y(c)]);
        const line=pts.map((p,i)=>(i?'L':'M')+p[0].toFixed(1)+' '+p[1].toFixed(1)).join(' ');
        const area=line+' L'+X(n-1).toFixed(1)+' '+baseY+' L'+X(0).toFixed(1)+' '+baseY+' Z';
        let dots='',vals='',labs='';
        chartDays.forEach((d,i)=>{
            const ds=d.toISOString().split('T')[0];
            const isToday=(ds===todayStrC);
            const x=X(i),y=Y(chartCounts[i]);
            if(isToday){
                dots+=`<circle cx="${x.toFixed(1)}" cy="${y.toFixed(1)}" r="5.5" fill="#10B981" stroke="var(--d7)" stroke-width="2.5"/>`;
            }else{
                dots+=`<circle cx="${x.toFixed(1)}" cy="${y.toFixed(1)}" r="3.2" fill="#10B981"/>`;
            }
            if(chartCounts[i]>0){
                vals+=`<text x="${x.toFixed(1)}" y="${(y-9).toFixed(1)}" text-anchor="middle" font-size="10" font-weight="700" style="fill:${isToday?'#10B981':'var(--dim)'}">${chartCounts[i]}</text>`;
            }
            labs+=`<text x="${x.toFixed(1)}" y="${labelY}" text-anchor="middle" font-size="11" style="fill:${isToday?'#10B981':'var(--dim)'};font-weight:${isToday?'700':'400'}">${wkLabels[d.getDay()]}</text>`;
        });
        chartEl.innerHTML=`<svg viewBox="0 0 ${W} ${H}" width="100%" height="auto" preserveAspectRatio="xMidYMid meet" style="display:block;overflow:visible;">
            <defs><linearGradient id="vrGrad" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0" stop-color="#10B981" stop-opacity="0.30"/>
              <stop offset="1" stop-color="#10B981" stop-opacity="0"/>
            </linearGradient></defs>
            <path d="${area}" fill="url(#vrGrad)"/>
            <path d="${line}" fill="none" stroke="#10B981" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
            ${dots}${vals}${labs}
        </svg>`;
    })();
    const listEl=document.getElementById('vr-list');
    if(!ranked.length){
        listEl.innerHTML='<div style="text-align:center;color:var(--dim);font-size:13px;padding:30px 0;">هنوز بازدیدی ثبت نشده</div>';
        return;
    }
    const storeIcon='<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>';
    listEl.innerHTML=ranked.map(s=>`
        <div class="fg-order-card">
            <div style="display:flex;align-items:center;gap:12px;">
                <div class="fg-store-avatar">${storeIcon}</div>
                <div style="text-align:right;">
                    <div style="font-size:14px;color:var(--fg);">${s.name}</div>
                </div>
            </div>
            <div style="text-align:left;">
                <div style="font-size:16px;color:#10B981;font-weight:700;direction:ltr;text-align:left;">${s.visits.toLocaleString('en-US')}</div>
                <div style="font-size:11px;color:#6b6f76;">بازدید</div>
            </div>
        </div>
    `).join('');
}

// ── VISIT REPORT MAP (نقاط بازدید/سفارش امروز) ──
let _vrMap=null, _vrMarkers=[];
async function loadVrMap(){
    let tries=0;
    while(!window.KMap && tries++<20) await new Promise(r=>setTimeout(r,150));
    if(!window.KMap){ return; }
    if(!_vrMap){
        _vrMap=await window.KMap.create('vr-map',{center:[35.7,51.4],zoom:11},TOKEN);
    }
    setTimeout(()=>_vrMap.invalidateSize&&_vrMap.invalidateSize(),200);
    const today=new Date().toISOString().split('T')[0];
    const [vData,oData]=await Promise.all([
        req(`/visits?date=${today}`),
        req(`/orders?date=${today}`)
    ]);
    const visits=(vData?.visits||[]).filter(v=>v.user_id==ME.id);
    const orders=(oData?.orders||[]).filter(o=>o.user_id==ME.id&&o.status!=='cancelled');
    const orderedStores=new Set(orders.map(o=>String(o.store_id)));
    _vrMarkers.forEach(m=>{try{m.remove();}catch(e){}});
    _vrMarkers=[];
    const bounds=[];
    visits.forEach((v,i)=>{
        if(!v.lat||!v.lng) return;
        const lat=parseFloat(v.lat), lng=parseFloat(v.lng);
        bounds.push([lat,lng]);
        const hasOrder=orderedStores.has(String(v.store_id));
        const c=hasOrder?'#22C55E':'#EF4444';
        const icon=L.divIcon({
            html:`<div style="position:relative;"><div style="width:30px;height:30px;background:${c};border-radius:50% 50% 50% 0;transform:rotate(-45deg);border:3px solid var(--fg);box-shadow:0 4px 12px ${c}88;display:flex;align-items:center;justify-content:center;"><span style="transform:rotate(45deg);color:var(--fg);font-size:11px;font-weight:900;">${i+1}</span></div></div>`,
            iconSize:[30,30], iconAnchor:[15,30], className:''
        });
        const m=L.marker([lat,lng],{icon}).addTo(_vrMap);
        m.bindPopup(`<div style="direction:rtl;font-family:Tahoma;min-width:160px;"><div style="font-weight:700;font-size:13px;">${v.store_name||'—'}</div><div style="font-size:11px;color:#666;">${v.store_area||''}</div><div style="margin-top:4px;"><span style="background:${c}22;color:${c};padding:2px 8px;border-radius:10px;font-size:10px;">${hasOrder?'سفارش ثبت شد':'فقط بازدید'}</span></div></div>`);
        _vrMarkers.push(m);
    });
    if(bounds.length>1){
        const pl=L.polyline(bounds,{color:'#F97316',weight:2,opacity:.6,dashArray:'6,10'}).addTo(_vrMap);
        _vrMarkers.push(pl);
        _vrMap.fitBounds(bounds,{padding:[30,30]});
    } else if(bounds.length===1){
        _vrMap.setView(bounds[0],15);
    }
}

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
//  تیکت — visitor-tickets-v1
// ═══════════════════════════════════════════════════════════
let VT = { view:'list', list:[], cur:null, peers:null, imgs:[], timer:null };

async function vtPoll(){
    try {
        const d = await req('/tickets/unread');
        if (d?.success) vtBadge(d.count || 0);
    } catch(e){}
}

function vtBadge(n){
    const b = document.getElementById('vt-badge');
    const k = document.getElementById('vt-bell');
    if (!b) return;
    n = parseInt(n) || 0;
    b.textContent = n > 99 ? '99+' : n;
    b.style.display = n > 0 ? 'block' : 'none';
    if (k) k.style.color = n > 0 ? 'var(--orange)' : 'var(--sub)';
}

function vtStartPoll(){
    vtPoll();
    if (VT.timer) clearInterval(VT.timer);
    VT.timer = setInterval(function(){ if (!document.hidden) vtPoll(); }, 60000);
}

function vtOpen(){
    VT.view = 'list';
    showSheet('sheet-tickets');
    vtList();
}

function vtBack(){
    if (VT.view === 'thread' || VT.view === 'new') { VT.view = 'list'; vtList(); return; }
    hideSheet('sheet-tickets');
}

function vtHead(title, sub){
    document.getElementById('vt-title').textContent = title;
    document.getElementById('vt-sub').textContent   = sub;
}

async function vtList(){
    vtHead('تیکت‌ها', 'ارتباط با تیم');
    document.getElementById('vt-foot').style.display = 'block';
    const el = document.getElementById('vt-body');
    el.innerHTML = '<div style="text-align:center;padding:40px;color:#6b7280;font-size:13px;">در حال بارگذاری…</div>';

    const d = await req('/tickets?box=all');
    if (!d?.success) { el.innerHTML = '<div style="text-align:center;padding:40px;color:var(--red);font-size:13px;">'+(d?.error||'خطا')+'</div>'; return; }

    VT.list = d.tickets || [];
    vtBadge(d.unread || 0);

    if (!VT.list.length) {
        el.innerHTML = '<div style="text-align:center;padding:50px 20px;color:#6b7280;font-size:13px;line-height:2;">'
            + 'تیکتی ندارید<br><span style="font-size:12px;">برای ارتباط با سرپرست یا انبار تیکت بزنید</span></div>';
        return;
    }

    el.innerHTML = VT.list.map(t => {
        const stL = {open:'باز', answered:'پاسخ داده', closed:'بسته'}[t.status] || t.status;
        const pri = t.priority > 1
            ? '<span class="vt-pri p'+t.priority+'">'+(t.priority===3?'فوری':'مهم')+'</span>' : '';
        return '<div class="vt-item '+(t.unread?'unread':'')+'" onclick="vtThread('+t.id+')">'
            + '<div class="vt-subj">'+(t.unread?'<span class="vt-dot"></span>':'')
            + '<span style="flex:1;">'+vtEsc(t.subject)+'</span>'+pri+'</div>'
            + '<div class="vt-meta"><span>'+(t.is_mine?'به: '+vtEsc(t.to_name):'از: '+vtEsc(t.from_name))+'</span>'
            + '<span class="vt-st '+t.status+'">'+stL+'</span></div>'
            + (t.last ? '<div class="vt-last">'+vtEsc(t.last)+'</div>' : '')
            + '</div>';
    }).join('');
}

async function vtThread(id){
    VT.view = 'thread'; VT.cur = id; VT.imgs = [];
    document.getElementById('vt-foot').style.display = 'none';
    const el = document.getElementById('vt-body');
    el.innerHTML = '<div style="text-align:center;padding:40px;color:#6b7280;">در حال بارگذاری…</div>';

    const d = await req('/tickets/' + id);
    if (!d?.success) { el.innerHTML = '<div style="text-align:center;padding:40px;color:var(--red);">'+(d?.error||'خطا')+'</div>'; return; }
    vtBadge(d.unread || 0);

    const t = d.ticket;
    vtHead(t.subject, t.is_mine ? ('به: '+t.to_name) : ('از: '+t.from_name));

    const msgs = (d.replies||[]).map(r =>
        '<div class="vt-msg '+(r.is_mine?'me':'them')+'">'
        + '<div class="vt-who">'+vtEsc(r.name)+' · '+vtEsc(r.role)+'</div>'
        + vtEsc(r.body) + vtImgHtml(r.images) + '</div>').join('');

    const closed = t.status === 'closed';
    el.innerHTML = msgs + (closed
        ? '<div style="text-align:center;padding:18px;color:#6b7280;font-size:12.5px;">این تیکت بسته شده است</div>'
        : '<div style="margin-top:14px;border-top:1px solid var(--border);padding-top:14px;">'
          + '<textarea id="vt-reply" class="input" rows="3" placeholder="پاسخ خود را بنویسید..." style="width:100%;"></textarea>'
          + '<div class="vt-imgs" id="vt-pick" style="margin-top:8px;"></div>'
          + '<input type="file" id="vt-file" accept="image/*" multiple style="display:none" onchange="vtPickImg(this)">'
          + '<button class="btn btn-primary" onclick="vtReply()" id="vt-send" style="width:100%;margin-top:10px;">ارسال پاسخ</button>'
          + '</div>');

    if (!closed) vtRenderPick();
    vtLoadImgs(el);
}

async function vtReply(){
    const body = (document.getElementById('vt-reply').value||'').trim();
    if (body.length < 2) { toast('متن پاسخ را بنویسید'); return; }
    const b = document.getElementById('vt-send');
    b.disabled = true; b.textContent = 'در حال ارسال…';
    const d = await req('/tickets/'+VT.cur+'/reply','POST',{ body, images: VT.imgs });
    b.disabled = false; b.textContent = 'ارسال پاسخ';
    if (!d?.success) { toast(d?.error||'خطا'); return; }
    VT.imgs = [];
    vtThread(VT.cur);
}

async function vtNew(){
    VT.view = 'new'; VT.imgs = [];
    vtHead('تیکت جدید', 'به سرپرست یا همکار');
    document.getElementById('vt-foot').style.display = 'none';
    const el = document.getElementById('vt-body');

    if (!VT.peers) {
        el.innerHTML = '<div style="text-align:center;padding:40px;color:#6b7280;">در حال بارگذاری…</div>';
        const d = await req('/tickets/peers');
        if (!d?.success) { el.innerHTML = '<div style="text-align:center;padding:40px;color:var(--red);">'+(d?.error||'خطا')+'</div>'; return; }
        VT.peers = d;
    }

    let opts = '<option value="">— انتخاب کنید —</option>';
    (VT.peers.roles||[]).forEach(r => {
        opts += '<option value="role:'+r.role+'">همهٔ '+vtEsc(r.label)+' ('+r.count+' نفر)</option>';
    });
    (VT.peers.users||[]).forEach(u => {
        opts += '<option value="user:'+u.id+'">'+vtEsc(u.name)+' — '+vtEsc(u.role_label)+'</option>';
    });

    el.innerHTML =
        '<div style="margin-bottom:12px;"><label class="label">گیرنده</label>'
        + '<select id="vt-to" class="input" style="width:100%;">'+opts+'</select></div>'
        + '<div style="margin-bottom:12px;"><label class="label">موضوع</label>'
        + '<input type="text" id="vt-subj" class="input" style="width:100%;" maxlength="200"></div>'
        + '<div style="margin-bottom:12px;"><label class="label">اولویت</label>'
        + '<select id="vt-pri" class="input" style="width:100%;">'
        + '<option value="1">عادی</option><option value="2">مهم</option><option value="3">فوری</option>'
        + '</select></div>'
        + '<div style="margin-bottom:12px;"><label class="label">متن</label>'
        + '<textarea id="vt-body-txt" class="input" rows="5" style="width:100%;" maxlength="5000"></textarea></div>'
        + '<div style="margin-bottom:14px;"><label class="label">تصاویر (اختیاری)</label>'
        + '<div class="vt-imgs" id="vt-pick"></div>'
        + '<input type="file" id="vt-file" accept="image/*" multiple style="display:none" onchange="vtPickImg(this)"></div>'
        + '<button class="btn btn-primary" onclick="vtSend()" id="vt-send" style="width:100%;">ارسال تیکت</button>';

    vtRenderPick();
}

async function vtSend(){
    const to = document.getElementById('vt-to').value;
    const subject = (document.getElementById('vt-subj').value||'').trim();
    const body = (document.getElementById('vt-body-txt').value||'').trim();
    if (!to) { toast('گیرنده را انتخاب کنید'); return; }
    if (subject.length < 3) { toast('موضوع را وارد کنید'); return; }
    if (body.length < 3) { toast('متن تیکت را وارد کنید'); return; }

    const p = { subject, body, priority: parseInt(document.getElementById('vt-pri').value)||1,
                images: VT.imgs };
    if (to.indexOf('role:') === 0) p.to_role = to.slice(5);
    else p.to_user_id = parseInt(to.slice(5));

    const b = document.getElementById('vt-send');
    b.disabled = true; b.textContent = 'در حال ارسال…';
    const d = await req('/tickets','POST',p);
    b.disabled = false; b.textContent = 'ارسال تیکت';
    if (!d?.success) { toast(d?.error||'خطا'); return; }
    toast('تیکت ثبت شد');
    VT.imgs = [];
    VT.view = 'list'; vtList();
}

// ── تصاویر ──
function vtPickImg(input){
    const files = Array.from(input.files||[]); input.value = '';
    files.forEach(f => {
        if (VT.imgs.length >= 3) { toast('حداکثر ۳ تصویر'); return; }
        if (!f.type.startsWith('image/')) return;
        const rd = new FileReader();
        rd.onload = () => {
            const img = new Image();
            img.onload = () => {
                const sc = Math.min(1, 1600/Math.max(img.width,img.height));
                const cv = document.createElement('canvas');
                cv.width = Math.round(img.width*sc); cv.height = Math.round(img.height*sc);
                cv.getContext('2d').drawImage(img,0,0,cv.width,cv.height);
                VT.imgs.push(cv.toDataURL('image/jpeg',0.8));
                vtRenderPick();
            };
            img.src = rd.result;
        };
        rd.readAsDataURL(f);
    });
}

function vtRenderPick(){
    const el = document.getElementById('vt-pick');
    if (!el) return;
    let h = VT.imgs.map((src,i) =>
        '<div class="vt-thumb"><img src="'+src+'"><b onclick="vtDelImg('+i+')">✕</b></div>').join('');
    if (VT.imgs.length < 3)
        h += '<div class="vt-addimg" onclick="document.getElementById(\'vt-file\').click()">+</div>';
    el.innerHTML = h;
}

function vtDelImg(i){ VT.imgs.splice(i,1); vtRenderPick(); }

function vtImgHtml(images){
    if (!images || !images.length) return '';
    return '<div class="vt-imgs">' + images.map(im =>
        '<img data-vimg="'+im.id+'" alt="">').join('') + '</div>';
}

async function vtLoadImgs(root){
    const els = (root||document).querySelectorAll('img[data-vimg]:not([data-done])');
    for (const el of els) {
        el.setAttribute('data-done','1');
        try {
            const res = await fetch(API + '/tickets/img/' + el.getAttribute('data-vimg'),
                { headers: { 'Authorization': 'Bearer ' + TOKEN } });
            if (res.ok) el.src = URL.createObjectURL(await res.blob());
        } catch(e){}
    }
}

function vtEsc(x){
    return String(x==null?'':x).replace(/[&<>"']/g,
        c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
}

// ═══════════════════════════════════════════════════════════
//  گالری محصولات — gallery-v1
//  معرفی محصول به مغازه‌دار؛ جدا از سفارش‌گیری.
// ═══════════════════════════════════════════════════════════
let GL = { all: [], cat: '', q: '', sub: '' };   // visitor-gallery-v1

// ═══ visitor-gallery-v1 ═══
// شمارندهٔ کالاهای صفرِ پنهان‌شده در این صفحه. جدا از شمارندهٔ
// صفحهٔ سفارش است چون فهرست‌ها فرق دارند، ولی وضعیت vShowZero
// مشترک است تا انتخاب کاربر بین دو صفحه یکی بماند.
let glHiddenZero = 0;

// ظرف نوارها پیش از gl-grid ساخته می‌شود. داخل خودش گذاشته
// نمی‌شود چون gl-grid یک شبکهٔ CSS است و نوار تمام‌عرض آن را
// می‌شکند.
function glBarsBox() {
    const g = document.getElementById('gl-grid');
    if (!g || !g.parentNode) return null;
    let b = document.getElementById('gl-bars');
    if (!b) {
        b = document.createElement('div');
        b.id = 'gl-bars';
        g.parentNode.insertBefore(b, g);
    }
    return b;
}

window.glSub = function (sub) {
    GL.sub = sub;
    glRender();
};

window.glToggleZero = function () {
    vShowZero = !vShowZero;
    vSaveZero(vShowZero);          // همان کلید مقید به شرکت
    glRender();
};

function glRenderBars() {
    const box = glBarsBox();
    if (!box) return;
    let h = '';

    if (GL.cat) {
        const subs = [];
        (GL.all || []).forEach(function (p) {
            if (vMain(p) !== GL.cat) return;
            const s = vSub(p);
            if (s && subs.indexOf(s) === -1) subs.push(s);
        });
        if (subs.length) {
            h += '<div style="display:flex;gap:6px;overflow-x:auto;padding:0 2px 10px;">';
            h += '<button class="gl-cat' + (GL.sub === '' ? ' on' : '') + '"'
               + ' onclick="glSub(\'\')">همه</button>';
            subs.forEach(function (s) {
                h += '<button class="gl-cat' + (GL.sub === s ? ' on' : '') + '"'
                   + ' onclick="glSub(&quot;' + vEsc(s) + '&quot;)">' + vEsc(s) + '</button>';
            });
            h += '</div>';
        }
    }

    if (glHiddenZero > 0) {
        h += '<div style="background:rgba(245,130,10,0.10);border:1px solid rgba(245,130,10,0.35);'
           + 'border-radius:10px;padding:8px 12px;margin-bottom:10px;font-size:12px;color:#F5820A;'
           + 'display:flex;justify-content:space-between;align-items:center;gap:8px;">'
           + '<span>' + glHiddenZero + ' کالا موجودی صفر دارند و نمایش داده نمی‌شوند</span>'
           + '<a onclick="glToggleZero()" style="cursor:pointer;text-decoration:underline;white-space:nowrap;">نمایش صفرها</a>'
           + '</div>';
    } else if (vShowZero) {
        h += '<div style="background:rgba(255,255,255,0.04);border-radius:10px;padding:8px 12px;'
           + 'margin-bottom:10px;font-size:12px;color:#9B98A8;'
           + 'display:flex;justify-content:space-between;align-items:center;gap:8px;">'
           + '<span>کالاهای ناموجود هم نمایش داده می‌شوند</span>'
           + '<a onclick="glToggleZero()" style="cursor:pointer;text-decoration:underline;white-space:nowrap;">پنهان کردن</a>'
           + '</div>';
    }

    box.innerHTML = h;
}

/** دکمه‌های سربرگ در تب‌های غیر از خانه */
function galSyncHeader(tab){
    const bar = document.getElementById('main-topbar');
    if (!bar || tab === 'home') return;
    let box = document.getElementById('tb-actions');
    if (!box) {
        box = document.createElement('div');
        box.id = 'tb-actions';
        box.style.cssText = 'display:flex;align-items:center;gap:4px;';
        const right = bar.querySelector('div[style*="align-items:center"]');
        if (right) right.insertBefore(box, right.firstChild);
        else bar.appendChild(box);
    }
    if (!box.children.length) {
        const mk = (id, cls, fn, title) => {
            const b = document.createElement('button');
            if (id) b.id = id;
            if (cls) b.className = cls;
            b.title = title;
            b.onclick = fn;
            b.style.cssText = 'position:relative;background:none;border:none;padding:0;' +
                'width:32px;height:32px;display:flex;align-items:center;justify-content:center;' +
                'color:var(--sub);cursor:pointer;flex-shrink:0;';
            return b;
        };
        if (typeof thmToggle === 'function') box.appendChild(mk(null, 'thm-btn', thmToggle, 'تغییر تم'));
        if (typeof vtOpen === 'function') {
            const bell = mk('vt-bell-2', null, vtOpen, 'تیکت‌ها');
            bell.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" ' +
                'stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
                '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/>' +
                '<path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>';
            box.appendChild(bell);
        }
        if (typeof thmApply === 'function') {
            try { thmApply(document.documentElement.getAttribute('data-theme') || 'dark'); } catch(e){}
        }
    }
}

/** درصد سود فروشگاه — اگر قابل محاسبه نباشد null */
function glProfit(p){
    const cons = Number(p.consumer_price) || 0;
    const sell = (typeof vPrice === 'function') ? vPrice(p) : (Number(p.price) || 0);
    if (cons <= 0 || sell <= 0 || cons <= sell) return null;
    return Math.round((cons - sell) / cons * 100);
}

async function openGallery(){
    showSheet('sheet-gallery');
    const g = document.getElementById('gl-grid');
    g.innerHTML = '<div class="gl-empty">در حال بارگذاری…</div>';

    const d = await req('/products');
    if (!d?.success) {
        g.innerHTML = '<div class="gl-empty">' + (d?.error || 'خطا در دریافت محصولات') + '</div>';
        return;
    }

    GL.all = (d.products || []).filter(p => p.status !== 'inactive');
    GL.cat = ''; GL.q = ''; GL.sub = '';   // visitor-gallery-v1
    const qEl = document.getElementById('gl-q');
    if (qEl) qEl.value = '';

    // دسته‌ها از دادهٔ واقعی همین شرکت
    // visitor-gallery-v1 — vMain همان تابع صفحهٔ سفارش است
    const cats = [...new Set(GL.all.map(p => vMain(p)).filter(Boolean))];

    document.getElementById('gl-cats').innerHTML =
        '<button class="gl-cat on" onclick="glCat(\'\',this)">همه</button>' +
        cats.map(c => '<button class="gl-cat" onclick="glCat(' +
            JSON.stringify(c).replace(/"/g, '&quot;') + ',this)">' + glEsc(c) + '</button>').join('');

    glRender();
}

function glCat(c, el){
    GL.cat = c;
    GL.sub = '';                                  // visitor-gallery-v1
    // فقط دکمه‌های نوار اصلی پاک می‌شوند، نه نوار فرعی
    const bar = document.getElementById('gl-cats');
    if (bar) bar.querySelectorAll('.gl-cat').forEach(b => b.classList.remove('on'));
    if (el) el.classList.add('on');
    glRender();
}

function glFilter(){
    GL.q = (document.getElementById('gl-q').value || '').trim().toLowerCase();
    glRender();
}

function glRender(){
    const g = document.getElementById('gl-grid');
    let list = GL.all;

    // ═══ visitor-gallery-v1 ═══
    if (GL.cat) list = list.filter(p => vMain(p) === GL.cat);
    if (GL.sub) list = list.filter(p => vSub(p) === GL.sub);
    if (GL.q) list = list.filter(p =>
        (p.name || '').toLowerCase().includes(GL.q) ||
        (p.sku || '').toLowerCase().includes(GL.q));

    // کالای -1 (بدون کنترل موجودی) هرگز پنهان نمی‌شود.
    glHiddenZero = 0;
    if (!vShowZero) {
        list = list.filter(function (p) {
            if (vIsZero(p) && !vZeroSale(p)) { glHiddenZero++; return false; }
            return true;
        });
    }
    glRenderBars();

    document.getElementById('gl-count').textContent =
        list.length ? (list.length.toLocaleString('en-US') + ' محصول') : 'محصولی نیست';

    if (!list.length) {
        g.innerHTML = '<div class="gl-empty">' +
            (GL.all.length ? 'محصولی با این فیلتر پیدا نشد'
                           : 'هنوز محصولی ثبت نشده است') + '</div>';
        return;
    }

    const PH = '<svg class="ph" width="40" height="40" viewBox="0 0 24 24" fill="none" ' +
        'stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">' +
        '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4' +
        'A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/>' +
        '<path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg>';

    g.innerHTML = list.map(p => {
        const pr = glProfit(p);
        const disc = (typeof vDiscActive === 'function' && vDiscActive(p))
            ? Math.round(parseFloat(p.discount_percent) || 0) : 0;
        const img = p.image_url || p.image;
        return '<div class="gl-card" onclick="glDetail(' + p.id + ')">' +
            '<div class="gl-img">' +
                (img ? '<img src="' + glEsc(img) + '" alt="" loading="lazy">' : PH) +
                (disc > 0 ? '<div class="gl-off">' + disc + '%-</div>' : '') +
            '</div>' +
            '<div class="gl-body">' +
                '<div class="gl-name">' + glEsc(p.name) + '</div>' +
                '<div class="gl-profit"><span>سود فروشگاه</span>' +
                (pr !== null ? '<b>' + pr + '%</b>' : '<span class="none">—</span>') +
                '</div>' +
            '</div></div>';
    }).join('');
}

function glDetail(id){
    const p = GL.all.find(x => String(x.id) === String(id));
    if (!p) return;

    document.getElementById('gd-title').textContent = p.name || 'محصول';
    const pr = glProfit(p);
    const disc = (typeof vDiscActive === 'function' && vDiscActive(p))
        ? Math.round(parseFloat(p.discount_percent) || 0) : 0;
    const img = p.image_url || p.image;

    let h = '<div class="gd-img">' +
        (img ? '<img src="' + glEsc(img) + '" alt="">'
             : '<svg width="60" height="60" viewBox="0 0 24 24" fill="none" stroke="currentColor" ' +
               'stroke-width="1.2" style="color:var(--muted);opacity:.4;">' +
               '<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4' +
               'A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/>' +
               '<path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/></svg>') +
        (disc > 0 ? '<div class="gl-off" style="font-size:13px;padding:5px 12px;">' +
                    disc + '% تخفیف</div>' : '') +
        '</div>';

    h += '<div style="font-size:18px;font-weight:800;color:var(--text);' +
         'line-height:1.7;margin-bottom:4px;">' + glEsc(p.name) + '</div>';

    if (p.category_name)
        h += '<div style="font-size:12.5px;color:var(--muted);margin-bottom:14px;">' +
             glEsc(p.parent_category_name ? p.parent_category_name + ' › ' : '') +
             glEsc(p.category_name) + '</div>';

    h += '<div class="gd-profit">' +
         (pr !== null
            ? '<div class="n">' + pr + '%</div><div class="l">سود فروشگاه از هر فروش</div>'
            : '<div class="n" style="color:var(--muted);">—</div>' +
              '<div class="l">درصد سود محاسبه نشده است</div>') +
         '</div>';

    if (p.sku)  h += '<div class="gd-row"><span>کد کالا</span><b style="direction:ltr;">' + glEsc(p.sku) + '</b></div>';
    if (p.unit) h += '<div class="gd-row"><span>واحد</span><b>' + glEsc(p.unit) + '</b></div>';
    if (Number(p.min_order) > 1)
        h += '<div class="gd-row"><span>حداقل سفارش</span><b>' +
             Number(p.min_order).toLocaleString('en-US') + ' ' + glEsc(p.unit || '') + '</b></div>';

    if (p.description)
        h += '<div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border);">' +
             '<div style="font-size:13px;font-weight:700;color:var(--text);margin-bottom:9px;">توضیحات</div>' +
             '<div style="font-size:13px;color:var(--sub);line-height:2.1;white-space:pre-wrap;">' +
             glEsc(p.description) + '</div></div>';

    h += '<button class="btn btn-primary" onclick="glToOrder(' + p.id + ')" ' +
         'style="width:100%;margin-top:22px;">افزودن به سفارش</button>';

    document.getElementById('gd-body').innerHTML = h;
    showSheet('sheet-gdetail');
}

/** از گالری به سفارش */
async function glToOrder(id){
    hideSheet('sheet-gdetail');
    hideSheet('sheet-gallery');
    if (typeof openCatalog === 'function') {
        await openCatalog();
        setTimeout(function(){
            const el = document.querySelector('[data-product-id="' + id + '"]');
            if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }, 400);
    }
}

function glEsc(x){
    return String(x == null ? '' : x).replace(/[&<>"']/g,
        c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
}

// ═══ ai-soon-v1 — دستیار فروش در حال توسعه ═══
function aiComingSoon(){
    const tab = document.getElementById('tab-ai');
    if (!tab) return;
    tab.innerHTML =
      '<div style="flex:1;display:flex;flex-direction:column;align-items:center;' +
      'justify-content:center;padding:40px 28px;text-align:center;">' +

        '<div style="width:84px;height:84px;border-radius:26px;' +
        'background:rgba(245,130,10,.10);border:1px solid rgba(245,130,10,.24);' +
        'display:flex;align-items:center;justify-content:center;margin-bottom:22px;">' +
          '<svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="var(--orange)" ' +
          'stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' +
          '<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/>' +
          '<path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/>' +
          '</svg>' +
        '</div>' +

        '<div style="font-size:19px;font-weight:800;color:var(--text);margin-bottom:10px;">' +
        'دستیار فروش هوشمند</div>' +

        '<div style="font-size:13.5px;color:var(--orange);font-weight:700;' +
        'margin-bottom:18px;">به‌زودی</div>' +

        '<div style="font-size:13px;color:var(--sub);line-height:2.2;max-width:290px;">' +
        'مربی فروش اختصاصی شما در حال آماده‌سازی است.<br>' +
        'به‌زودی می‌توانید دربارهٔ مذاکره، پاسخ به اعتراض مشتری ' +
        'و افزایش فروش از او راهنمایی بگیرید.</div>' +

        '<div style="margin-top:26px;padding:14px 18px;background:var(--l4);' +
        'border:1px solid var(--border);border-radius:14px;max-width:290px;">' +
          '<div style="font-size:11.5px;color:var(--muted);line-height:2;">' +
          'تا آن زمان، برای هر سؤالی می‌توانید از بخش تیکت با سرپرست خود در ارتباط باشید.</div>' +
        '</div>' +

      '</div>';
    tab.style.alignItems = 'stretch';
}

// ═══ visitor-track-v1 — ردیابی مسیر ═══
let TRK = { timer: null, watch: null, interval: 120, on: false, last: null };

async function trkStart(){
    if (TRK.on) return;
    try {
        const d = await req('/track/start', 'POST', {});
        if (!d?.success) return;
        TRK.interval = d.interval || 120;
        TRK.on = true;
        trkPing();
        TRK.timer = setInterval(trkPing, TRK.interval * 1000);
    } catch(e){}
}

async function trkEnd(){
    if (TRK.timer) { clearInterval(TRK.timer); TRK.timer = null; }
    if (TRK.watch != null && navigator.geolocation) {
        navigator.geolocation.clearWatch(TRK.watch);
        TRK.watch = null;
    }
    TRK.on = false;
    try { await req('/track/end', 'POST', {}); } catch(e){}
}

function trkPing(){
    if (!navigator.geolocation) return;
    navigator.geolocation.getCurrentPosition(
        async pos => {
            const c = pos.coords;
            const body = {
                lat: c.latitude, lng: c.longitude,
                accuracy: c.accuracy ? Math.round(c.accuracy) : null,
                speed: (c.speed != null && c.speed >= 0) ? Math.round(c.speed * 3.6) : null,
            };
            // درصد باتری اگر در دسترس بود
            try {
                if (navigator.getBattery) {
                    const b = await navigator.getBattery();
                    body.battery = Math.round(b.level * 100);
                }
            } catch(e){}

            try {
                const d = await req('/track/ping', 'POST', body);
                if (d?.interval && d.interval !== TRK.interval) {
                    TRK.interval = d.interval;
                    if (TRK.timer) {
                        clearInterval(TRK.timer);
                        TRK.timer = setInterval(trkPing, TRK.interval * 1000);
                    }
                }
            } catch(e){}
        },
        () => {},
        { enableHighAccuracy: true, timeout: 20000, maximumAge: 60000 }
    );
}

// هنگام بسته‌شدن اپ
window.addEventListener('pagehide', () => {
    if (TRK.on && navigator.sendBeacon) {
        try {
            navigator.sendBeacon(API + '/track/end',
                new Blob([JSON.stringify({})], { type: 'application/json' }));
        } catch(e){}
    }
});

// route-ui-v2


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
