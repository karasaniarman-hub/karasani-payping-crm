/* pricing-wizard-v1 — محاسبه‌گر هوشمند قیمت کاراسانی
   اصل: هیچ قیمتی اینجا نیست. همهٔ اعداد از /api/pricing و /api/pricing/calculate می‌آید. */
(function () {
  'use strict';

  var CFG = null;      // خروجی /api/pricing
  var CALC = null;     // خروجی /api/pricing/calculate
  var step = 0;
  var calcTimer = null;

  var S = {
    business_type: '',
    visitors: 0, supervisors: 1, products: 0,
    warehouses: 1, drivers: 0,
    has_delivery: null, has_production: null,
    modules: [],       // bkey بسته‌های انتخابی
    sales_feats: [], dist_feats: [], fin_feats: [], prod_feats: [], adv_feats: []
  };

  var fa = function (n) {
    return String(n).replace(/[0-9]/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; });
  };
  var money = function (n) {
    if (n === 0) return 'رایگان';
    return fa(Number(n || 0).toLocaleString('en-US'));
  };
  var el = function (id) { return document.getElementById(id); };

  /* ── Analytics ── */
  function track(ev, data) {
    try {
      if (window.dataLayer) window.dataLayer.push(Object.assign({ event: ev }, data || {}));
      if (window.gtag) window.gtag('event', ev, data || {});
    } catch (e) {}
  }

  var BIZ = [
    { k: 'distribution', l: 'شرکت پخش', d: 'توزیع کالا به فروشگاه‌ها' },
    { k: 'producer', l: 'تولیدکننده', d: 'تولید محصول' },
    { k: 'producer_dist', l: 'تولید و پخش', d: 'تولید و توزیع مستقیم' },
    { k: 'wholesale', l: 'عمده‌فروش', d: 'فروش عمده' },
    { k: 'importer', l: 'واردکننده', d: 'واردات و توزیع' },
    { k: 'retail', l: 'فروشگاه زنجیره‌ای', d: 'فروش مستقیم' },
    { k: 'other', l: 'سایر', d: '' }
  ];

  var SALES_F = ['مدیریت ویزیتورها', 'ثبت و مدیریت بازدید', 'ثبت سفارش توسط ویزیتور',
    'مشاهدهٔ موقعیت ویزیتور روی نقشه', 'مدیریت مسیر بازدید', 'ثبت فروشگاه جدید',
    'تعیین هدف فروش', 'گزارش عملکرد ویزیتورها', 'محاسبهٔ پورسانت', 'گزارش نرخ تبدیل'];
  var DIST_F = ['مسیربندی سفارش‌ها', 'تخصیص سفارش به راننده', 'مدیریت ارسال',
    'مدیریت تحویل', 'پیگیری وضعیت سفارش', 'ردیابی راننده'];
  var WH_F = ['مدیریت چند انبار', 'حواله‌های انبار', 'کنترل موجودی', 'انبارگردانی و بارکد'];
  var FIN_F = ['فاکتور فروش', 'نسیه و مطالبات', 'تسویه حساب', 'گزارش مالی',
    'پورسانت و پاداش', 'هدف فروش و پاداش عملکرد'];
  var PROD_F = ['فرمول ساخت (BOM)', 'سفارش تولید', 'بهای تمام‌شده', 'سربار',
    'مدیریت موجودی مواد'];


  /* ═══ راهنمای هر مرحله — توضیح کامل آنچه مشتری می‌خرد ═══ */
  var GUIDE = {
    business: {
      t: 'چرا این سؤال مهم است؟',
      p: 'کاراسانی یک سامانهٔ ماژولار است؛ یعنی فقط بابت بخش‌هایی که واقعاً استفاده می‌کنید هزینه می‌دهید. نوع کسب‌وکار شما تعیین می‌کند چه سؤال‌هایی پرسیده شود و چه ماژول‌هایی به راهکار شما اضافه گردد. برای نمونه اگر تولیدکننده باشید، بخش فرمول ساخت و بهای تمام‌شده به شما پیشنهاد می‌شود و اگر صرفاً پخش‌کننده باشید، این بخش‌ها اصلاً نمایش داده نمی‌شوند تا هزینهٔ بی‌مورد نپردازید.',
      l: []
    },
    team: {
      t: 'ظرفیت تیم فروش چگونه محاسبه می‌شود؟',
      p: 'هر ویزیتور یک حساب کاربری مستقل با اپ موبایل اختصاصی دریافت می‌کند: مسیر ویزیت روزانه، ثبت بازدید با تأیید موقعیت GPS، کاتالوگ محصولات، ثبت سفارش و مشاهدهٔ پورسانت لحظه‌ای. سرپرست فروش نیز پنل کاملی برای مدیریت تیم، تأیید سفارش‌ها، تعیین هدف و امتیازدهی در اختیار دارد. تعدادی از این ظرفیت‌ها در پلن پایه رایگان است و فقط برای تعداد بیشتر هزینه می‌پردازید.',
      l: ['اپ موبایل نصب‌شدنی برای هر ویزیتور', 'ردیابی مسیر و ساعت کاری هر نفر جداگانه',
          'رتبه‌بندی و امتیازدهی چندعاملی تیم', 'گزارش عملکرد و نرخ تبدیل هر ویزیتور']
    },
    delivery: {
      t: 'بستهٔ پخش چه چیزی به شما می‌دهد؟',
      p: 'اگر کالا را با ناوگان خودتان به مشتری می‌رسانید، بستهٔ پخش چرخهٔ تحویل را کامل می‌کند. سفارش‌های آمادهٔ ارسال به‌صورت جغرافیایی خوشه‌بندی می‌شوند، به راننده تخصیص می‌یابند و مسیر بهینه برای هر روز ساخته می‌شود. راننده با اپ اختصاصی خود مسیر را می‌بیند، موقعیتش زنده ردیابی می‌شود و تحویل یا عدم تحویل را با دلیل ثبت می‌کند. اگر توزیع با شما نیست، این بسته را انتخاب نکنید تا هزینه‌اش به قیمت شما اضافه نشود.',
      l: ['خوشه‌بندی جغرافیایی و مسیر بهینهٔ تحویل', 'اپ موبایل راننده با ردیابی زنده',
          'تابلوی پیگیری وضعیت سفارش تا لحظهٔ تحویل', 'ثبت دلیل عدم تحویل']
    },
    fleet: {
      t: 'راننده و انبار چگونه قیمت‌گذاری می‌شوند؟',
      p: 'هر انبار موجودی مستقل، اسناد ورود و خروج، کاردکس و گزارش جداگانه دارد و می‌توانید کاربر مشخصی را به آن اختصاص دهید. تعدادی انبار و راننده در پلن پایه گنجانده شده و برای تعداد بیشتر، ظرفیت به‌صورت پلکانی خریداری می‌شود. اگر ماشین‌های پخش خود را نیز به‌عنوان انبار سیار تعریف کنید، موجودی هر خودرو جداگانه قابل رصد خواهد بود.',
      l: ['موجودی و کاردکس مستقل برای هر انبار', 'انتقال کالا بین انبارها با سند',
          'تخصیص کاربر به انبار مشخص']
    },
    products: {
      t: 'ظرفیت محصول یعنی چه؟',
      p: 'ظرفیت محصول یعنی حداکثر تعداد قلم کالایی که می‌توانید در کاتالوگ سامانه تعریف کنید. هر محصول می‌تواند تصویر، دسته‌بندی، قیمت و تخفیف گروهی با بازهٔ تاریخ شمسی داشته باشد. ویزیتور همین کاتالوگ را روی موبایل می‌بیند و سفارش را از روی آن ثبت می‌کند. تعدادی محصول در پلن پایه رایگان است و برای بیش از آن، ظرفیت به‌صورت بسته‌ای خریداری می‌شود.',
      l: ['کاتالوگ تصویری برای ویزیتور', 'دسته‌بندی درختی محصولات',
          'تخفیف گروهی با بازهٔ تاریخ شمسی', 'کنترل موجودی هنگام ثبت سفارش']
    },
    sales: {
      t: 'این امکانات چه کاری برای شما انجام می‌دهند؟',
      p: 'قلب کاراسانی همین بخش است و همهٔ آن در پلن پایه گنجانده شده. ویزیتور در محل مشتری بازدید را با تأیید موقعیت GPS ثبت می‌کند، سفارش می‌گیرد و فاکتور صادر می‌شود. مهم‌تر از همه، سامانه تناوب بازدید هر فروشگاه را می‌شناسد و اگر فروشگاهی سررسید بازدیدش گذشته باشد، آن را در مسیر ویزیتور برجسته می‌کند تا هیچ مشتری فراموش نشود. این قابلیت چیزی است که کنترل واقعی پوشش بازار را به شما می‌دهد.',
      l: ['مسیر ویزیت هوشمند بر اساس تناوب بازدید', 'برجسته‌سازی فروشگاه‌های معوق',
          'تأیید حضور ویزیتور با موقعیت GPS', 'امتیازدهی و رتبه‌بندی تیم فروش']
    },
    dist: {
      t: 'مدیریت پخش و انبار چگونه کار می‌کند؟',
      p: 'پس از تأیید سفارش توسط سرپرست فروش، سفارش وارد میز کار انبار می‌شود: حواله صادر می‌گردد، موجودی کسر و بسته‌بندی انجام می‌شود. سپس واحد پخش سفارش‌ها را بر اساس نزدیکی جغرافیایی خوشه‌بندی کرده و به راننده تخصیص می‌دهد. هر مرحله وضعیت مشخصی دارد و در هر لحظه می‌دانید سفارش کجاست. بستهٔ انبار علاوه بر این، انبارگردانی، چاپ بارکد و گزارش‌های Excel و PDF را نیز شامل می‌شود.',
      l: ['چرخهٔ شش‌مرحله‌ای سفارش تا تحویل', 'کاردکس کامل گردش هر کالا',
          'انبارگردانی و ثبت مغایرت', 'گزارش موجودی با خروجی Excel و PDF']
    },
    finance: {
      t: 'بخش مالی شامل چه چیزهایی است؟',
      p: 'صدور فاکتور رسمی برای هر سفارش در پلن پایه گنجانده شده است. اگر مدیریت مالی کامل‌تری می‌خواهید، پنل حسابداری امکان ثبت پرداخت‌ها، پیگیری مطالبات نسیه با تاریخ سررسید شمسی، تسویه حساب و گزارش‌های مالی را اضافه می‌کند. پورسانت ویزیتورها نیز بر اساس قواعدی که خودتان تعریف می‌کنید به‌صورت خودکار محاسبه می‌شود و ویزیتور آن را لحظهٔ ثبت سفارش می‌بیند.',
      l: ['فاکتور رسمی برای هر سفارش', 'روش پرداخت نقدی، اعتباری و امانی',
          'محاسبهٔ خودکار پورسانت با قواعد دلخواه', 'پیگیری مطالبات و تسویه']
    },
    prod: {
      t: 'ماژول تولید چه چیزی را حل می‌کند؟',
      p: 'اگر خودتان تولید می‌کنید، با تعریف فرمول ساخت هر محصول، سامانه می‌داند برای تولید یک مقدار مشخص چه میزان مادهٔ اولیه لازم است. با ثبت سفارش تولید، مواد از انبار کسر و محصول نهایی به موجودی اضافه می‌شود. بهای تمام‌شده شامل مواد، دستمزد و سربار در همان لحظهٔ تولید محاسبه و قفل می‌شود تا قیمت‌گذاری فروش شما بر پایهٔ عدد واقعی باشد. این ماژول بخشی از بستهٔ انبار است.',
      l: ['فرمول ساخت (BOM) برای هر محصول', 'محاسبهٔ خودکار نیاز مواد اولیه',
          'بهای تمام‌شده: مواد + دستمزد + سربار', 'ثبت مصرف واقعی و گزارش تولید']
    },
    advanced: {
      t: 'امکانات پیشرفته برای چه کسانی است؟',
      p: 'این موارد اختیاری‌اند و برای کسب‌وکارهایی طراحی شده‌اند که به تحلیل عمیق‌تر یا اتصال به سامانه‌های دیگر نیاز دارند. اگر در ابتدای مسیر هستید، می‌توانید هیچ‌کدام را انتخاب نکنید و بعداً هر زمان که لازم شد از پنل مدیرکل خود آن‌ها را فعال کنید. هزینهٔ هر مورد جداگانه محاسبه می‌شود و انتخاب نکردن آن‌ها هیچ محدودیتی در کارکرد اصلی سامانه ایجاد نمی‌کند.',
      l: ['قابل فعال‌سازی در هر زمان پس از خرید', 'بدون تأثیر بر کارکرد اصلی سامانه',
          'هزینهٔ مستقل برای هر سرویس']
    },
    result: {
      t: 'این قیمت شامل چه چیزهایی است و بعد چه می‌شود؟',
      p: 'مبلغ فعال‌سازی یک‌بار پرداخت می‌شود و شامل راه‌اندازی سامانه، ظرفیت‌های انتخابی و ماژول‌های شماست. زیرساخت، سرور، نگهداری و به‌روزرسانی‌ها بر عهدهٔ ماست و هزینهٔ جداگانه‌ای ندارد. تمدید پشتیبانی سالانه درصدی از قیمت روز است و شامل رفع اشکال، پشتیبانی فنی و دریافت نسخه‌های جدید می‌شود. هزینهٔ پیامک جداگانه و بر اساس مصرف واقعی محاسبه می‌گردد. هر زمان که کسب‌وکارتان رشد کرد، می‌توانید ظرفیت یا ماژول جدید را مستقیماً از پنل خود خریداری کنید.',
      l: ['بدون هزینهٔ سرور، نصب و نگهداری', 'به‌روزرسانی خودکار و رایگان',
          'دادهٔ شرکت شما کاملاً مجزا و ایزوله', 'امکان افزایش ظرفیت در هر زمان']
    }
  };

  function guideHTML(k) {
    var g = GUIDE[k];
    if (!g) return '';
    var h = '<div class="pw-guide"><div class="pw-guide-t">'
      + '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
      + 'stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">'
      + '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>'
      + g.t + '</div><p class="pw-guide-p">' + g.p + '</p>';
    if (g.l && g.l.length) {
      h += '<ul class="pw-guide-l">' + g.l.map(function (x) {
        return '<li>' + x + '</li>';
      }).join('') + '</ul>';
    }
    return h + '</div>';
  }

  /* ═══ مراحل پویا ═══ */
  function steps() {
    var out = [];
    out.push('business');
    out.push('team');
    out.push('delivery');
    if (S.has_delivery) out.push('fleet');
    out.push('products');
    out.push('sales');
    if (S.has_delivery) out.push('dist');
    out.push('finance');
    if (S.business_type === 'producer' || S.business_type === 'producer_dist') out.push('prod');
    out.push('advanced');
    out.push('result');
    return out;
  }

  function bundleByKey(k) {
    if (!CFG) return null;
    if (CFG.base && CFG.base.bkey === k) return CFG.base;
    for (var i = 0; i < (CFG.modules || []).length; i++)
      if (CFG.modules[i].bkey === k) return CFG.modules[i];
    return null;
  }

  function toggleModule(k) {
    var i = S.modules.indexOf(k);
    if (i >= 0) S.modules.splice(i, 1); else S.modules.push(k);
    track('module_selected', { module: k });
    render(); calc();
  }

  function toggleArr(arr, v) {
    var i = arr.indexOf(v);
    if (i >= 0) arr.splice(i, 1); else arr.push(v);
    render();
  }

  /* ═══ رندر مراحل ═══ */
  function render() {
    var st = steps(), cur = st[step], body = el('pw-body'), h = '';
    var pct = Math.round((step / (st.length - 1)) * 100);
    el('pw-fill').style.width = pct + '%';
    el('pw-stepno').textContent = cur === 'result'
      ? 'نتیجه' : 'مرحله ' + fa(step + 1) + ' از ' + fa(st.length - 1);
    el('pw-pct').textContent = cur === 'result' ? '' : fa(pct) + '٪';

    if (cur === 'business') {
      h = q('کسب‌وکار شما در چه حوزه‌ای فعالیت می‌کند؟', 'این انتخاب تعیین می‌کند چه سؤال‌هایی از شما پرسیده شود.');
      h += '<div class="pw-opts">' + BIZ.map(function (b) {
        return btn(b.l, b.d, S.business_type === b.k, "PW.biz('" + b.k + "')");
      }).join('') + '</div>';

    } else if (cur === 'team') {
      h = q('تیم فروش شما چند نفر است؟', 'ظرفیت ویزیتور و سرپرست بر اساس این عدد محاسبه می‌شود.');
      h += num('تعداد ویزیتور', 'visitors', 'نفر');
      h += num('تعداد سرپرست فروش', 'supervisors', 'نفر');

    } else if (cur === 'delivery') {
      h = q('آیا محصولات شما توسط راننده یا ناوگان توزیع به مشتری تحویل می‌شود؟',
            'اگر بله، ماژول پخش و مسیریابی به راهکار شما اضافه می‌شود.');
      h += '<div class="pw-opts">'
         + btn('بله', 'ناوگان توزیع داریم', S.has_delivery === true, 'PW.deliv(true)')
         + btn('خیر', 'مشتری خودش دریافت می‌کند', S.has_delivery === false, 'PW.deliv(false)')
         + '</div>';

    } else if (cur === 'fleet') {
      h = q('ناوگان و انبار شما چه اندازه است؟', '');
      h += num('تعداد راننده', 'drivers', 'نفر');
      h += num('تعداد انبار', 'warehouses', 'انبار');

    } else if (cur === 'products') {
      h = q('تقریباً چند محصول دارید؟', 'یک بازه را انتخاب کنید یا عدد دقیق را وارد کنید.');
      var ranges = [10, 50, 100, 500, 1000];
      h += '<div class="pw-opts" id="pw-prng">' + ranges.map(function (r) {
        return '<button type="button" class="pw-opt' + (S.products === r ? ' on' : '') + '" '
             + 'data-v="' + r + '" onclick="PW.pickProd(' + r + ')">تا ' + fa(r) + ' محصول</button>';
      }).join('') + '</div>';
      h += numLive('تعداد دقیق محصول', 'products', 'قلم');

    } else if (cur === 'sales') {
      h = q('امکانات مدیریت فروش و ویزیت شما',
            'همهٔ این امکانات در پلن پایه گنجانده شده‌اند و بدون هزینهٔ اضافه در اختیار شماست — نیازی به انتخاب نیست.');
      h += '<div class="pw-incbox"><div class="pw-incbox-h">'
         + '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
         + 'stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">'
         + '<circle cx="12" cy="12" r="10"/><path d="m8 12 3 3 5-6"/></svg>'
         + 'شامل پلن پایه — بدون هزینهٔ اضافه</div>'
         + '<div class="pw-inclist">' + SALES_F.map(function (f) {
             return '<span class="pw-incitem">'
               + '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
               + 'stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5L20 7"/></svg>'
               + f + '</span>';
           }).join('') + '</div></div>';

    } else if (cur === 'dist') {
      h = q('فرآیند پخش خود را چگونه مدیریت می‌کنید؟', 'برای این امکانات، بستهٔ پخش لازم است.');
      h += modCard('dispatch');
      h += '<div class="pw-opts" style="margin-top:12px">' + DIST_F.map(function (f) {
        return chip(f, S.dist_feats.indexOf(f) >= 0, "PW.tg('dist_feats','" + f + "')");
      }).join('') + '</div>';
      h += '<div class="pw-q" style="font-size:15px;margin-top:22px">مدیریت انبار</div>';
      h += modCard('warehouse');
      h += '<div class="pw-opts" style="margin-top:12px">' + WH_F.map(function (f) {
        return chip(f, S.dist_feats.indexOf(f) >= 0, "PW.tg('dist_feats','" + f + "')");
      }).join('') + '</div>';

    } else if (cur === 'finance') {
      h = q('کدام بخش‌های مالی برای شما اهمیت دارد؟', '');
      h += modCard('accounting');
      h += '<div class="pw-opts" style="margin-top:12px">' + FIN_F.map(function (f) {
        return chip(f, S.fin_feats.indexOf(f) >= 0, "PW.tg('fin_feats','" + f + "')");
      }).join('') + '</div>';

    } else if (cur === 'prod') {
      h = q('آیا می‌خواهید فرآیند تولید را نیز در کاراسانی مدیریت کنید؟',
            'ماژول تولید بخشی از بستهٔ انبار است.');
      h += modCard('warehouse');
      h += '<div class="pw-opts" style="margin-top:12px">' + PROD_F.map(function (f) {
        return chip(f, S.prod_feats.indexOf(f) >= 0, "PW.tg('prod_feats','" + f + "')");
      }).join('') + '</div>';

    } else if (cur === 'advanced') {
      h = q('آیا به امکانات پیشرفته نیاز دارید؟', 'هر مورد را می‌توانید جداگانه انتخاب کنید.');
      var advKeys = ['ai_analytics', 'ads', 'training', 'woocommerce'];
      h += advKeys.map(function (k) { return modCard(k); }).join('');

    } else if (cur === 'result') {
      h = resultHTML();
    }

    body.innerHTML = h + guideHTML(cur);
    navHTML(cur, st);
  }

  function q(t, hint) {
    return '<div class="pw-q">' + t + '</div>'
         + (hint ? '<div class="pw-hint">' + hint + '</div>' : '');
  }
  function btn(l, d, on, act) {
    return '<button type="button" class="pw-opt' + (on ? ' on' : '') + '" onclick="' + act + '">'
         + l + (d ? '<span class="d">' + d + '</span>' : '') + '</button>';
  }
  function chip(l, on, act) {
    return '<button type="button" class="pw-opt' + (on ? ' on' : '') + '" onclick="' + act + '" '
         + 'style="font-size:12.5px;padding:10px 12px">' + l + '</button>';
  }
  function numLive(label, key, sfx) {
    return '<div class="pw-num"><label>' + label + '</label>'
      + '<input type="number" min="0" id="pw-in-' + key + '" value="' + (S[key] || 0) + '" '
      + 'oninput="PW.typeNum(\'' + key + '\',this.value)"><span class="sfx">' + sfx + '</span></div>';
  }
  function num(label, key, sfx) {
    return '<div class="pw-num"><label>' + label + '</label>'
      + '<input type="number" min="0" value="' + (S[key] || 0) + '" '
      + 'oninput="PW.setNum(\'' + key + '\',this.value)"><span class="sfx">' + sfx + '</span></div>';
  }
  function modCard(bkey) {
    var b = bundleByKey(bkey);
    if (!b) return '';
    var on = S.modules.indexOf(bkey) >= 0;
    var soon = b.status === 'soon';
    var price = b.activation_price > 0
      ? money(b.activation_price) + ' تومان' : 'رایگان';
    return '<button type="button" class="pw-opt' + (on ? ' on' : '') + '" '
      + 'onclick="PW.mod(\'' + bkey + '\')" style="width:100%;margin-bottom:8px">'
      + (soon ? '<span class="pw-inc pw-soon">به‌زودی</span>' : '')
      + b.name + ' — ' + price
      + '<span class="d">' + (b.description || '') + '</span></button>';
  }

  function navHTML(cur, st) {
    var n = el('pw-nav'), h = '';
    // سمت راست: بازگشت به سایت + مرحلهٔ قبل
    h += '<div class="pw-nav-r">';
    h += '<a class="btn btn-ghost" href="https://www.crm.karasani.ir">'
      + '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
      + 'stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
      + '<path d="M3 12l9-9 9 9"/><path d="M9 21V12h6v9"/></svg>صفحهٔ اصلی</a>';
    if (step > 0) h += '<button class="btn btn-outline" onclick="PW.prev()">مرحلهٔ قبل</button>';
    h += '</div>';
    // سمت چپ: ادامه / محاسبهٔ مجدد
    if (cur !== 'result') {
      var ok = (cur !== 'business') || !!S.business_type;
      h += '<button class="btn btn-primary" onclick="PW.next()"' + (ok ? '' : ' disabled') + '>'
        + (st[step + 1] === 'result' ? 'محاسبهٔ قیمت من' : 'ادامه') + '</button>';
    } else {
      h += '<button class="btn btn-outline" onclick="PW.restart()">محاسبهٔ مجدد</button>';
    }
    n.innerHTML = h;
  }

  /* ═══ محاسبهٔ قیمت (سمت سرور) ═══ */
  function calc() {
    clearTimeout(calcTimer);
    var sum = el('pw-sum-body');
    sum.classList.add('pw-skel');
    calcTimer = setTimeout(function () {
      fetch('/api/pricing/calculate', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          business_type: S.business_type,
          visitors: S.visitors, supervisors: S.supervisors,
          products: S.products, warehouses: S.warehouses, drivers: S.drivers,
          modules: S.modules
        })
      }).then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || d.success === false) return;
          CALC = d;
          drawSummary();
          track('pricing_calculated', { activation: d.activation_fee });
          if (steps()[step] === 'result') render();
          drawSummary();
        })
        .catch(function () {})
        .then(function () { sum.classList.remove('pw-skel'); });
    }, 280);
  }

  function drawSummary() {
    if (!CALC) return;
    var h = '';
    var c = CALC.capacity || {};
    h += '<div class="pw-row"><span class="t">ویزیتور</span><span class="v">'
       + fa((c.visitor && c.visitor.provided) || 0) + ' نفر</span></div>';
    h += '<div class="pw-row"><span class="t">سرپرست فروش</span><span class="v">'
       + fa((c.supervisor && c.supervisor.provided) || 0) + ' نفر</span></div>';
    h += '<div class="pw-row"><span class="t">محصول</span><span class="v">'
       + fa((c.product && c.product.provided) || 0) + ' قلم</span></div>';
    h += '<div class="pw-row"><span class="t">انبار</span><span class="v">'
       + fa((c.warehouse && c.warehouse.provided) || 0) + '</span></div>';
    h += '<div class="pw-row"><span class="t">ماژول‌های انتخابی</span><span class="v">'
       + fa((CALC.modules || []).length) + ' مورد</span></div>';

    h += '<div class="pw-tot"><span class="t">هزینهٔ فعال‌سازی</span><span class="v">'
       + money(CALC.activation_fee) + '</span></div>';

    if (CALC.has_monthly) {
      h += '<div class="pw-row" style="margin-top:8px"><span class="t">اشتراک ماهانه</span><span class="v">'
         + money(CALC.monthly_price) + ' تومان</span></div>';
    }
    if (CALC.support && CALC.support.amount > 0) {
      h += '<div class="pw-row"><span class="t">پشتیبانی سالانه ('
         + fa(CALC.support.percent) + '٪)</span><span class="v">'
         + money(CALC.support.amount) + '</span></div>';
    }

    // breakdown با دلیل
    if ((CALC.breakdown || []).length) {
      h += '<div class="pw-bd"><div class="pw-row" style="border:0;padding-bottom:3px">'
         + '<span class="t" style="font-weight:700">ریز محاسبه</span></div>';
      CALC.breakdown.forEach(function (b) {
        h += '<div class="pw-bd-i"><div>' + b.title
           + (b.note ? '<div class="pw-bd-n">' + b.note + '</div>' : '') + '</div>'
           + '<b>' + money(b.activation) + '</b></div>';
      });
      h += '</div>';
    }
    h += '<div class="pw-note">مبالغ به تومان و بدون احتساب مالیات است. '
       + 'هزینهٔ پیامک بر اساس مصرف محاسبه می‌شود.</div>';

    if (steps()[step] === 'result') {
      h += '<div class="pw-ctacol">'
        + '<a class="btn btn-primary" href="/signup.html" onclick="PW.ev(\'checkout_started\')">خرید و فعال‌سازی</a>'
        + '<a class="btn btn-outline" href="/#features" onclick="PW.ev(\'demo_clicked\')">دموی راهکار من</a>'
        + '<button class="btn btn-outline" onclick="PW.quote()">دریافت پیش‌فاکتور</button>'
        + '</div>';
    }

    el('pw-sum-body').innerHTML = h;
    var mb = el('pw-mbar');
    if (mb) { mb.style.display = ''; el('pw-mval').textContent = money(CALC.activation_fee); }
  }

  function resultHTML() {
    if (!CALC) return '<div class="pw-hint">در حال محاسبه…</div>';
    var c = CALC.capacity || {};
    var bizName = (BIZ.filter(function (b) { return b.k === S.business_type; })[0] || {}).l || '—';
    var h = '<div class="pw-res"><h2>راهکار پیشنهادی کاراسانی برای شما</h2>'
      + '<div class="sub">بر اساس اطلاعاتی که وارد کردید، این ساختار برای کسب‌وکار شما پیشنهاد می‌شود.</div>';

    h += '<div class="pw-row"><span class="t">نوع کسب‌وکار</span><span class="v">' + bizName + '</span></div>';

    h += '<div class="pw-q" style="font-size:15px;margin:20px 0 10px">ظرفیت پیشنهادی</div><div class="pw-grid">';
    [['visitor', 'ویزیتور'], ['supervisor', 'سرپرست'], ['product', 'محصول'], ['warehouse', 'انبار']]
      .forEach(function (p) {
        if (!c[p[0]]) return;
        h += '<div class="pw-cap"><div class="n">' + fa(c[p[0]].provided) + '</div>'
           + '<div class="l">' + p[1] + '</div></div>';
      });
    h += '</div>';

    h += '<div class="pw-price"><div style="font-size:12.5px;color:var(--muted)">هزینهٔ فعال‌سازی (یک‌بار)</div>'
      + '<div class="big">' + money(CALC.activation_fee) + ' <span style="font-size:15px">تومان</span></div>';
    if (CALC.has_monthly) {
      h += '<div style="font-size:12.5px;color:var(--muted);margin-top:10px">اشتراک ماهانه</div>'
        + '<div style="font-size:18px;font-weight:800;color:var(--ink)">' + money(CALC.monthly_price) + ' تومان</div>';
    }
    if (CALC.support && CALC.support.amount > 0) {
      h += '<div style="font-size:12.5px;color:var(--muted);margin-top:10px">'
        + 'تمدید پشتیبانی سالانه (' + fa(CALC.support.percent) + '٪ از قیمت روز)</div>'
        + '<div style="font-size:18px;font-weight:800;color:var(--ink)">' + money(CALC.support.amount) + ' تومان</div>';
    }
    h += '</div>';

    h += '<div class="pw-note" style="margin-top:14px">هزینهٔ پیامک بر اساس مصرف محاسبه می‌شود'
      + (CALC.sms && CALC.sms.unit_price ? ' (هر پیامک ' + money(CALC.sms.unit_price) + ' تومان)' : '')
      + '.</div></div>';
    return h;
  }

  /* ═══ API عمومی ═══ */
  window.PW = {
    biz: function (k) { S.business_type = k; track('business_type_selected', { type: k }); render(); },
    deliv: function (v) {
      S.has_delivery = v;
      if (v && S.modules.indexOf('dispatch') < 0) S.modules.push('dispatch');
      if (!v) { var i = S.modules.indexOf('dispatch'); if (i >= 0) S.modules.splice(i, 1); S.drivers = 0; }
      track('distribution_selected', { has: v }); render(); calc();
    },
    mod: toggleModule,
    tg: function (arrName, v) { toggleArr(S[arrName], v); },
    setNum: function (k, v) {
      var n = parseInt(v, 10); if (isNaN(n) || n < 0) n = 0;
      S[k] = n;
      if (k === 'visitors') track('team_size_selected', { visitors: n });
      calc();
    },
    typeNum: function (k, v) {
      var n = parseInt(v, 10); if (isNaN(n) || n < 0) n = 0;
      S[k] = n;
      if (k === 'products') {
        var box = document.getElementById('pw-prng');
        if (box) [].forEach.call(box.children, function (b) {
          b.classList.toggle('on', parseInt(b.getAttribute('data-v'), 10) === n);
        });
      }
      calc();
    },
    pickProd: function (r) {
      S.products = r;
      var box = document.getElementById('pw-prng');
      if (box) [].forEach.call(box.children, function (b) {
        b.classList.toggle('on', parseInt(b.getAttribute('data-v'), 10) === r);
      });
      var inp = document.getElementById('pw-in-products');
      if (inp) inp.value = r;
      calc();
    },
    next: function () {
      var st = steps();
      if (st[step] === 'business' && !S.business_type) return;
      if (step < st.length - 1) step++;
      if (st[step] === 'result') calc();
      render(); drawSummary(); window.scrollTo({ top: 0, behavior: 'smooth' });
    },
    prev: function () { if (step > 0) step--; render(); window.scrollTo({ top: 0, behavior: 'smooth' }); },
    restart: function () { step = 0; render(); },
    ev: function (e) { track(e, {}); },
    quote: function () {
      if (!CALC) return;
      track('quote_generated', { activation: CALC.activation_fee });
      var no = String(Date.now()).slice(-8);
      try {
        sessionStorage.setItem('kcrm_quote', JSON.stringify({
          no: no,
          req: {
            business_type: S.business_type, visitors: S.visitors,
            supervisors: S.supervisors, products: S.products,
            warehouses: S.warehouses, drivers: S.drivers, modules: S.modules
          },
          calc: CALC,
          at: new Date().toISOString()
        }));
      } catch (e) {}
      window.open('/quote.html', '_blank');
    }
  };

  /* ═══ راه‌اندازی ═══ */
  fetch('/api/pricing').then(function (r) { return r.json(); }).then(function (d) {
    if (!d || d.success === false) throw new Error('cfg');
    CFG = d;
    track('pricing_started', {});
    // پیش‌فرض‌ها از پایهٔ رایگان
    (d.capacities || []).forEach(function (f) {
      if (f.fkey === 'visitor') S.visitors = f.base_included;
      if (f.fkey === 'product') S.products = f.base_included;
      if (f.fkey === 'supervisor') S.supervisors = f.base_included;
      if (f.fkey === 'warehouse') S.warehouses = f.base_included;
    });
    render(); calc();
  }).catch(function () {
    el('pw-body').innerHTML = '<div class="pw-hint">دریافت تعرفه ممکن نشد. لطفاً صفحه را دوباره باز کنید.</div>';
  });

  window.addEventListener('beforeunload', function () {
    if (steps()[step] !== 'result') track('pricing_abandoned', { step: steps()[step] });
  });
})();
