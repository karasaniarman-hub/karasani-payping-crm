/* ===== KChart — موتور نمودار سبک با Canvas خالص (بدون وابستگی) ===== */
(function(global){
  'use strict';

  function dpr(){ return window.devicePixelRatio || 1; }

  function setupCanvas(canvas){
    const ratio = dpr();
    const rect = canvas.getBoundingClientRect();
    const w = rect.width || canvas.clientWidth || (canvas.parentElement ? canvas.parentElement.clientWidth : 0) || 300;
    const h = rect.height || canvas.clientHeight || 180;
    canvas.width = w * ratio;
    canvas.height = h * ratio;
    const ctx = canvas.getContext('2d');
    ctx.scale(ratio, ratio);
    return { ctx, w, h };
  }

  // ===== نمودار خطی دوخطه =====
  // opts: { labels:[], current:[], previous:[], colorCur, colorPrev }
  function lineChart(canvas, opts){
    const { ctx, w, h } = setupCanvas(canvas);
    const labels = opts.labels || [];
    const cur = opts.current || [];
    const prev = opts.previous || [];
    const colorCur = opts.colorCur || '#F5820A';
    const colorPrev = opts.colorPrev || '#666';
    const padL = 38, padR = 10, padT = 12, padB = 22;
    const cw = w - padL - padR;
    const ch = h - padT - padB;

    const allVals = cur.concat(prev).filter(v=>typeof v==='number');
    let maxV = Math.max.apply(null, allVals.length?allVals:[0]);
    if(maxV <= 0) maxV = 1;
    maxV = maxV * 1.15;

    ctx.clearRect(0,0,w,h);

    // خطوط افقی راهنما + اعداد محور Y
    ctx.font = '9px Tahoma';
    ctx.textAlign = 'right';
    ctx.textBaseline = 'middle';
    const gridLines = 4;
    for(let i=0;i<=gridLines;i++){
      const y = padT + (ch/gridLines)*i;
      ctx.strokeStyle = 'rgba(255,255,255,0.04)';
      ctx.lineWidth = 1;
      ctx.beginPath(); ctx.moveTo(padL, y); ctx.lineTo(w-padR, y); ctx.stroke();
      const val = maxV * (1 - i/gridLines);
      ctx.fillStyle = '#6B6878';
      ctx.fillText(fmtShort(val), padL-6, y);
    }

    const n = labels.length;
    const stepX = n>1 ? cw/(n-1) : cw;
    function px(i){ return padL + stepX*i; }
    function py(v){ return padT + ch - (v/maxV)*ch; }

    // خط هفته قبل (خط‌چین)
    if(prev.length){
      ctx.strokeStyle = colorPrev;
      ctx.lineWidth = 1.5;
      ctx.setLineDash([4,3]);
      ctx.beginPath();
      prev.forEach((v,i)=>{ const x=px(i),y=py(v); i===0?ctx.moveTo(x,y):ctx.lineTo(x,y); });
      ctx.stroke();
      ctx.setLineDash([]);
    }

    // ناحیه پر زیر خط جاری
    if(cur.length){
      const grad = ctx.createLinearGradient(0,padT,0,padT+ch);
      grad.addColorStop(0, hexA(colorCur,0.16));
      grad.addColorStop(1, hexA(colorCur,0));
      ctx.fillStyle = grad;
      ctx.beginPath();
      ctx.moveTo(px(0), padT+ch);
      cur.forEach((v,i)=> ctx.lineTo(px(i), py(v)) );
      ctx.lineTo(px(cur.length-1), padT+ch);
      ctx.closePath(); ctx.fill();

      // خط جاری
      ctx.strokeStyle = colorCur;
      ctx.lineWidth = 2.5;
      ctx.lineJoin = 'round';
      ctx.beginPath();
      cur.forEach((v,i)=>{ const x=px(i),y=py(v); i===0?ctx.moveTo(x,y):ctx.lineTo(x,y); });
      ctx.stroke();

      // نقطه‌ها
      ctx.fillStyle = colorCur;
      cur.forEach((v,i)=>{ ctx.beginPath(); ctx.arc(px(i),py(v),2.8,0,Math.PI*2); ctx.fill(); });
    }

    // برچسب محور X
    ctx.fillStyle = '#6B6878';
    ctx.font = '9px Tahoma';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';
    labels.forEach((lb,i)=> ctx.fillText(lb, px(i), padT+ch+6) );
  }

  // ===== نمودار دونات =====
  // opts: { data:[], colors:[] }
  function doughnut(canvas, opts){
    const { ctx, w, h } = setupCanvas(canvas);
    const data = opts.data || [];
    const colors = opts.colors || ['#F5820A','#10B981','rgba(245,130,10,0.5)','rgba(16,185,129,0.5)'];
    const total = data.reduce((s,v)=>s+v,0) || 1;
    const cx = w/2, cy = h/2;
    const r = Math.min(w,h)/2 - 4;
    const rInner = r * 0.62;

    ctx.clearRect(0,0,w,h);
    let start = -Math.PI/2;
    data.forEach((v,i)=>{
      const ang = (v/total)*Math.PI*2;
      ctx.beginPath();
      ctx.moveTo(cx,cy);
      ctx.arc(cx,cy,r,start,start+ang);
      ctx.closePath();
      ctx.fillStyle = colors[i % colors.length];
      ctx.fill();
      start += ang;
    });
    // سوراخ وسط (رنگ کارت)
    ctx.globalCompositeOperation = 'destination-out';
    ctx.beginPath(); ctx.arc(cx,cy,rInner,0,Math.PI*2); ctx.fill();
    ctx.globalCompositeOperation = 'source-over';
  }

  // ===== کمکی‌ها =====
  function hexA(c,a){
    if(c.indexOf('rgba')===0) return c;
    if(c.indexOf('rgb')===0) return c;
    let h = c.replace('#','');
    if(h.length===3) h = h.split('').map(x=>x+x).join('');
    const r=parseInt(h.slice(0,2),16), g=parseInt(h.slice(2,4),16), b=parseInt(h.slice(4,6),16);
    return 'rgba('+r+','+g+','+b+','+a+')';
  }
  function fmtShort(v){
    v = Math.round(v);
    if(v>=1e9) return (v/1e9).toFixed(1)+'B';
    if(v>=1e6) return (v/1e6).toFixed(1)+'M';
    if(v>=1e3) return (v/1e3).toFixed(0)+'K';
    return String(v);
  }

  global.KChart = { line: lineChart, doughnut: doughnut };
})(window);
