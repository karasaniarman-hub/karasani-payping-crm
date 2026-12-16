/* ===== Persian Date Picker (Vanilla, no deps) ===== */
function _g2j(gy,gm,gd){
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
function _j2g(jy,jm,jd){
  jy+=1595;
  var days=-355668+(365*jy)+(parseInt(jy/33)*8)+parseInt(((jy%33)+3)/4)+jd+((jm<7)?(jm-1)*31:((jm-7)*30)+186);
  var gy=400*parseInt(days/146097); days%=146097;
  if(days>36524){ days--; gy+=100*parseInt(days/36524); days%=36524; if(days>=365) days++; }
  gy+=4*parseInt(days/1461); days%=1461;
  if(days>365){ gy+=parseInt((days-1)/365); days=(days-1)%365; }
  var gd=days+1;
  var sal_a=[0,31,((gy%4===0&&gy%100!==0)||(gy%400===0))?29:28,31,30,31,30,31,31,30,31,30,31];
  var gm=0;
  for(gm=1;gm<=12;gm++){ if(gd<=sal_a[gm]) break; gd-=sal_a[gm]; }
  return [gy,gm,gd];
}
var _jMonths=['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'];
var _jDayHead=['ش','ی','د','س','چ','پ','ج'];
function _faNum(s){ return String(s).replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[d]); }
function _jMonthLen(jy,jm){
  if(jm<=6) return 31;
  if(jm<=11) return 30;
  // اسفند: کبیسه
  var g=_j2g(jy,12,30);
  return (g[1]===12&&g[2]===30)?30:29;
}
// روز هفته شمسی: شنبه=0
function _jWeekDay(jy,jm,jd){
  var g=_j2g(jy,jm,jd);
  var wd=new Date(g[0],g[1]-1,g[2]).getDay(); // یکشنبه=0
  return (wd+1)%7; // شنبه=0
}

// state موقت هر پیکر
var _jdpState={};

// باز کردن پیکر برای یک فیلد مخفی + المان نمایش
function openJDatePicker(hiddenId, displayId){
  // مقدار اولیه از فیلد مخفی (ISO میلادی) یا امروز
  var iso=document.getElementById(hiddenId)?.value;
  var jy,jm,jd;
  if(iso){
    var p=iso.split('-');
    var j=_g2j(parseInt(p[0]),parseInt(p[1]),parseInt(p[2]));
    jy=j[0];jm=j[1];jd=j[2];
  }else{
    var t=new Date();
    var j=_g2j(t.getFullYear(),t.getMonth()+1,t.getDate());
    jy=j[0];jm=j[1];jd=j[2];
  }
  _jdpState={hiddenId,displayId,viewY:jy,viewM:jm,selY:jy,selM:jm,selD:jd};
  _renderJDP();
}

function _renderJDP(){
  var s=_jdpState;
  var existing=document.getElementById('jdp-overlay');
  if(existing) existing.remove();
  var len=_jMonthLen(s.viewY,s.viewM);
  var firstWd=_jWeekDay(s.viewY,s.viewM,1);
  var cells='';
  for(var i=0;i<firstWd;i++) cells+='<div></div>';
  for(var d=1;d<=len;d++){
    var sel=(d===s.selD&&s.viewY===s.selY&&s.viewM===s.selM);
    cells+=`<div onclick="_jdpPick(${d})" style="text-align:center;font-size:13px;color:#fff;padding:7px 0;border-radius:${sel?'10px':'8px'};cursor:pointer;${sel?'background:linear-gradient(135deg,#10B981,#0d9668);font-weight:700;box-shadow:0 3px 10px rgba(16,185,129,0.4);':''}">${_faNum(d)}</div>`;
  }
  var heads=_jDayHead.map(h=>`<div style="text-align:center;font-size:10px;color:#6b7280;padding:4px 0;">${h}</div>`).join('');
  var el=document.createElement('div');
  el.id='jdp-overlay';
  el.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,0.7);z-index:10000;display:flex;align-items:center;justify-content:center;padding:20px;font-family:Vazirmatn,IRANSans,Tahoma,sans-serif;';
  el.onclick=function(e){ if(e.target===el) el.remove(); };
  el.innerHTML=`
    <div style="background:linear-gradient(135deg,#191919,#202020);border:1px solid rgba(255,255,255,0.08);border-radius:16px;padding:16px;width:100%;max-width:320px;box-shadow:0 12px 40px rgba(0,0,0,0.6);direction:rtl;">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;">
        <button onclick="_jdpNav(1)" style="width:32px;height:32px;border-radius:8px;border:none;background:rgba(255,255,255,0.06);color:#fff;cursor:pointer;display:flex;align-items:center;justify-content:center;"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></button>
        <span style="font-size:14px;font-weight:700;color:#fff;">${_jMonths[s.viewM-1]} ${_faNum(s.viewY)}</span>
        <button onclick="_jdpNav(-1)" style="width:32px;height:32px;border-radius:8px;border:none;background:rgba(255,255,255,0.06);color:#fff;cursor:pointer;display:flex;align-items:center;justify-content:center;"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m15 18-6-6 6-6"/></svg></button>
      </div>
      <div style="display:grid;grid-template-columns:repeat(7,1fr);gap:4px;margin-bottom:8px;">${heads}</div>
      <div style="display:grid;grid-template-columns:repeat(7,1fr);gap:4px;">${cells}</div>
      <button onclick="document.getElementById('jdp-overlay').remove()" style="width:100%;margin-top:12px;background:transparent;border:1px solid rgba(255,255,255,0.1);border-radius:10px;padding:10px;color:#9ca3af;font-size:13px;cursor:pointer;font-family:inherit;">بستن</button>
    </div>`;
  document.body.appendChild(el);
}

function _jdpNav(dir){
  var s=_jdpState;
  s.viewM+=dir;
  if(s.viewM>12){ s.viewM=1; s.viewY++; }
  if(s.viewM<1){ s.viewM=12; s.viewY--; }
  _renderJDP();
}

function _jdpPick(d){
  var s=_jdpState;
  s.selY=s.viewY; s.selM=s.viewM; s.selD=d;
  // تبدیل به میلادی ISO
  var g=_j2g(s.selY,s.selM,d);
  var iso=g[0]+'-'+String(g[1]).padStart(2,'0')+'-'+String(g[2]).padStart(2,'0');
  var hidden=document.getElementById(s.hiddenId);
  if(hidden) hidden.value=iso;
  var disp=document.getElementById(s.displayId);
  if(disp) disp.textContent=_faNum(d)+' '+_jMonths[s.selM-1]+' '+_faNum(s.selY);
  document.getElementById('jdp-overlay')?.remove();
}
