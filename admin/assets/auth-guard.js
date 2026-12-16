// گارد احراز هویت پنل سوپرادمین — باید اولین اسکریپت هر صفحه باشد
(function(){
  function kick(){
    localStorage.removeItem('kcrm_token');
    localStorage.removeItem('kcrm_user');
    location.replace('/admin/index.html');
  }
  try{
    var t = localStorage.getItem('kcrm_token');
    if(!t) return kick();
    var u = JSON.parse(localStorage.getItem('kcrm_user')||'null');
    if(!u || u.role !== 'superadmin') return kick();
    var payload = JSON.parse(atob(t.split('.')[1]));
    if(!payload.exp || payload.exp < Math.floor(Date.now()/1000)) return kick();
  }catch(e){ kick(); }
})();
