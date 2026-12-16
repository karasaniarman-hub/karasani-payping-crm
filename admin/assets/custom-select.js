(function(){
function buildDropdown(sel, selected, dropdown){
    dropdown.innerHTML = '';
    Array.from(sel.options).forEach(function(opt, i){
        var item = document.createElement('div');
        item.className = 'cs-item';
        item.textContent = opt.text;
        item.dataset.value = opt.value;
        item.style.cssText = 'padding:10px 14px;cursor:pointer;color:#F0EEE8;font-size:13px;transition:background .15s;';
        if(sel.selectedIndex === i){
            item.style.background = '#F5820A';
            item.style.color = '#000';
            item.style.fontWeight = '700';
        }
        item.addEventListener('mouseenter', function(){
            if(i !== sel.selectedIndex) item.style.background = 'rgba(245,130,10,0.15)';
        });
        item.addEventListener('mouseleave', function(){
            if(i !== sel.selectedIndex) item.style.background = '';
        });
        item.addEventListener('click', function(){
            sel.value = opt.value;
            sel.dispatchEvent(new Event('change', {bubbles:true}));
            selected.querySelector('span').textContent = opt.text;
            buildDropdown(sel, selected, dropdown);
            dropdown.style.display = 'none';
        });
        dropdown.appendChild(item);
    });
    selected.querySelector('span').textContent = sel.options[sel.selectedIndex]?.text || '—';
}

function initCustomSelects(){
    document.querySelectorAll('select:not(.custom-select-done)').forEach(function(sel){
        sel.classList.add('custom-select-done');
        sel.style.display = 'none';

        var wrapper = document.createElement('div');
        wrapper.className = 'cs-wrapper';
        wrapper.style.cssText = 'position:relative;width:100%;';

        var selected = document.createElement('div');
        selected.className = 'cs-selected';
        selected.style.cssText = 'background:#13131A;color:#F0EEE8;border:1.5px solid rgba(255,255,255,0.1);border-radius:10px;padding:10px 14px;cursor:pointer;display:flex;justify-content:space-between;align-items:center;font-family:inherit;font-size:14px;';
        selected.innerHTML = '<span>' + (sel.options[sel.selectedIndex]?.text || '—') + '</span><span style="color:#F5820A;">▾</span>';

        var dropdown = document.createElement('div');
        dropdown.className = 'cs-dropdown';
        dropdown.style.cssText = 'display:none;position:absolute;top:calc(100% + 4px);right:0;left:0;background:#13131A;border:1.5px solid rgba(245,130,10,0.3);border-radius:10px;z-index:9999;overflow:hidden;box-shadow:0 8px 24px rgba(0,0,0,0.5);max-height:220px;overflow-y:auto;';

        buildDropdown(sel, selected, dropdown);

        selected.addEventListener('click', function(e){
            e.stopPropagation();
            var isOpen = dropdown.style.display === 'block';
            document.querySelectorAll('.cs-dropdown').forEach(function(d){ d.style.display = 'none'; });
            dropdown.style.display = isOpen ? 'none' : 'block';
            selected.style.borderColor = isOpen ? 'rgba(255,255,255,0.1)' : '#F5820A';
        });

        document.addEventListener('click', function(){
            dropdown.style.display = 'none';
            selected.style.borderColor = 'rgba(255,255,255,0.1)';
        });

        wrapper.appendChild(selected);
        wrapper.appendChild(dropdown);
        sel.parentNode.insertBefore(wrapper, sel.nextSibling);

        // Watch for new options added to select
        var observer = new MutationObserver(function(){
            buildDropdown(sel, selected, dropdown);
        });
        observer.observe(sel, {childList:true});
    });
}

window.refreshCustomSelects = function(){ initCustomSelects(); };
document.addEventListener('DOMContentLoaded', function(){
    initCustomSelects();
    var mo = new MutationObserver(function(){ initCustomSelects(); });
    mo.observe(document.body, {childList:true, subtree:true});
});
})();
