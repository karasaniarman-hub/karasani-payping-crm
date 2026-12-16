/* ═══════════════════════════════════════════════════════════
   نوار پیشنهاد نصب — کاراسانی
   اندروید: از رویداد beforeinstallprompt استفاده می‌کند
   آیفون: راهنمای دستی نشان می‌دهد (سافاری این رویداد را ندارد)
   ═══════════════════════════════════════════════════════════ */
(function () {
  var KEY = 'kcrm_install_dismissed';
  var deferred = null;

  function isStandalone() {
    return window.matchMedia('(display-mode: standalone)').matches ||
           window.navigator.standalone === true;
  }
  function isIOS() {
    return /iphone|ipad|ipod/i.test(navigator.userAgent) && !window.MSStream;
  }
  function dismissedRecently() {
    var t = localStorage.getItem(KEY);
    if (!t) return false;
    return (Date.now() - parseInt(t, 10)) < 7 * 24 * 3600 * 1000;  // ۷ روز
  }

  function css() {
    if (document.getElementById('kcrm-inst-css')) return;
    var st = document.createElement('style');
    st.id = 'kcrm-inst-css';
    st.textContent =
      '#kcrm-inst{position:fixed;left:12px;right:12px;bottom:calc(14px + env(safe-area-inset-bottom,0px));' +
      'z-index:9999;background:#13131A;border:1px solid rgba(255,255,255,.10);border-radius:18px;' +
      'padding:15px;box-shadow:0 10px 34px rgba(0,0,0,.6);display:flex;gap:13px;align-items:center;' +
      'font-family:inherit;animation:kcrmUp .32s cubic-bezier(.4,0,.2,1);max-width:460px;margin:0 auto;}' +
      '#kcrm-inst img{width:46px;height:46px;border-radius:12px;flex-shrink:0;}' +
      '#kcrm-inst .tx{flex:1;min-width:0;}' +
      '#kcrm-inst .t1{font-size:13.5px;font-weight:700;color:#F0EEE8;line-height:1.5;}' +
      '#kcrm-inst .t2{font-size:11.5px;color:#6B6878;margin-top:2px;line-height:1.6;}' +
      '#kcrm-inst .go{background:#10B981;color:#fff;border:none;border-radius:11px;' +
      'padding:10px 17px;font-family:inherit;font-size:12.5px;font-weight:800;cursor:pointer;flex-shrink:0;}' +
      '#kcrm-inst .x{background:none;border:none;color:#6B6878;font-size:19px;cursor:pointer;' +
      'padding:2px 5px;line-height:1;flex-shrink:0;}' +
      '@keyframes kcrmUp{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}' +
      '#kcrm-ios{position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.86);' +
      'backdrop-filter:blur(5px);display:flex;align-items:flex-end;justify-content:center;padding:18px;}' +
      '#kcrm-ios .bx{background:#13131A;border:1px solid rgba(255,255,255,.10);border-radius:20px;' +
      'padding:24px;max-width:400px;width:100%;text-align:center;}';
    document.head.appendChild(st);
  }

  function hide() {
    var b = document.getElementById('kcrm-inst');
    if (b) b.remove();
  }

  function show() {
    if (document.getElementById('kcrm-inst')) return;
    css();
    var bar = document.createElement('div');
    bar.id = 'kcrm-inst';
    bar.innerHTML =
      '<img src="/visitor/icon-192.png" alt="کاراسانی">' +
      '<div class="tx"><div class="t1">کاراسانی را روی گوشی نصب کنید</div>' +
      '<div class="t2">دسترسی سریع‌تر، بدون نوار مرورگر</div></div>' +
      '<button class="go">نصب</button>' +
      '<button class="x" aria-label="بستن">✕</button>';
    document.body.appendChild(bar);

    bar.querySelector('.go').onclick = function () {
      if (deferred) {
        deferred.prompt();
        deferred.userChoice.then(function () { deferred = null; hide(); });
      } else if (isIOS()) {
        iosGuide();
      }
    };
    bar.querySelector('.x').onclick = function () {
      localStorage.setItem(KEY, String(Date.now()));
      hide();
    };
  }

  function iosGuide() {
    hide(); css();
    var ov = document.createElement('div');
    ov.id = 'kcrm-ios';
    ov.innerHTML =
      '<div class="bx">' +
      '<img src="/visitor/icon-192.png" style="width:66px;height:66px;border-radius:16px;margin-bottom:14px;">' +
      '<div style="font-size:16px;font-weight:800;color:#F0EEE8;margin-bottom:16px;">افزودن به صفحه اصلی</div>' +
      '<div style="text-align:right;font-size:13.5px;color:#9B98A8;line-height:2.2;margin-bottom:20px;">' +
      '۱. روی دکمه <b style="color:#10B981;">اشتراک‌گذاری</b> پایین سافاری بزنید<br>' +
      '۲. گزینه <b style="color:#10B981;">Add to Home Screen</b> را انتخاب کنید<br>' +
      '۳. روی <b style="color:#10B981;">Add</b> بزنید</div>' +
      '<button style="width:100%;background:#10B981;color:#fff;border:none;border-radius:12px;' +
      'padding:13px;font-family:inherit;font-size:14px;font-weight:800;cursor:pointer;">متوجه شدم</button></div>';
    document.body.appendChild(ov);
    ov.querySelector('button').onclick = function () {
      localStorage.setItem(KEY, String(Date.now()));
      ov.remove();
    };
    ov.onclick = function (e) { if (e.target === ov) ov.remove(); };
  }

  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferred = e;
    if (!isStandalone() && !dismissedRecently()) setTimeout(show, 2500);
  });

  window.addEventListener('appinstalled', function () {
    hide();
    localStorage.setItem(KEY, String(Date.now()));
  });

  // آیفون: رویداد نصب وجود ندارد، پس دستی نشان می‌دهیم
  document.addEventListener('DOMContentLoaded', function () {
    if (isIOS() && !isStandalone() && !dismissedRecently()) setTimeout(show, 3000);
  });

  // امکان فراخوانی دستی از منوی اپ
  window.kcrmShowInstall = function () {
    localStorage.removeItem(KEY);
    if (deferred) { deferred.prompt(); deferred.userChoice.then(function(){ deferred = null; }); }
    else if (isIOS()) iosGuide();
    else show();
  };
})();
