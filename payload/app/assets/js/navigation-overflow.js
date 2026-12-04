/* TLF Core — width-aware horizontal navigation overflow. */
(function(){
  'use strict';
  var MORE_CLASS='tlf-nav-overflow-more';
  function directItems(list){return Array.from(list.children).filter(function(el){return el.tagName==='LI'&&!el.classList.contains(MORE_CLASS);});}
  function isHorizontal(list,items){
    if(items.length<2) return false;
    var cs=getComputedStyle(list);
    if(cs.display==='flex' && cs.flexDirection.indexOf('column')!==0) return true;
    if(cs.display==='grid') return false;
    var a=items[0].getBoundingClientRect(), b=items[1].getBoundingClientRect();
    return Math.abs(a.top-b.top)<4;
  }
  function restore(list){
    directItems(list).forEach(function(li){li.classList.remove('tlf-nav-overflow-hidden');li.removeAttribute('aria-hidden');});
    var old=list.querySelector(':scope > .'+MORE_CLASS); if(old) old.remove();
  }
  function makeMore(list){
    var li=document.createElement('li'); li.className=MORE_CLASS;
    var btn=document.createElement('button'); btn.type='button'; btn.className='tlf-nav-overflow-button'; btn.textContent='More'; btn.setAttribute('aria-expanded','false');
    var menu=document.createElement('ul'); menu.className='tlf-nav-overflow-menu'; menu.hidden=true;
    li.appendChild(btn); li.appendChild(menu); list.appendChild(li); return {li:li,button:btn,menu:menu};
  }
  function cloneForMenu(item){
    var c=item.cloneNode(true); c.classList.remove('tlf-nav-overflow-hidden',MORE_CLASS); c.removeAttribute('aria-hidden');
    c.querySelectorAll('[id]').forEach(function(el){el.removeAttribute('id');}); return c;
  }
  function fit(list){
    if(!list || list.closest('[hidden],[aria-hidden="true"]')) return;
    restore(list); var items=directItems(list); if(!isHorizontal(list,items)) return;
    // Only intervene when the list itself does not fit its available width.
    if(list.scrollWidth<=list.clientWidth+2) return;
    var more=makeMore(list), hidden=[];
    for(var i=items.length-1;i>=0 && list.scrollWidth>list.clientWidth+2;i--){
      // Keep the current/home first item visible whenever possible.
      if(i===0 && items.length>1) break;
      items[i].classList.add('tlf-nav-overflow-hidden'); items[i].setAttribute('aria-hidden','true'); hidden.unshift(items[i]);
    }
    if(!hidden.length){more.li.remove();return;}
    hidden.forEach(function(item){more.menu.appendChild(cloneForMenu(item));});
    more.button.setAttribute('aria-label','More navigation items ('+hidden.length+')');
  }
  function candidates(){
    return Array.from(document.querySelectorAll('nav ul')).filter(function(list){
      return !list.closest('.tlf-nav-overflow-menu') && list.parentElement && list.parentElement.closest('nav');
    });
  }
  function fitAll(){candidates().forEach(fit);}
  document.addEventListener('click',function(e){
    var btn=e.target.closest('.tlf-nav-overflow-button');
    document.querySelectorAll('.tlf-nav-overflow-menu:not([hidden])').forEach(function(menu){if(!btn||menu!==btn.nextElementSibling){menu.hidden=true;var b=menu.previousElementSibling;if(b)b.setAttribute('aria-expanded','false');}});
    if(!btn) return; e.preventDefault(); e.stopPropagation(); var menu=btn.nextElementSibling; menu.hidden=!menu.hidden; btn.setAttribute('aria-expanded',menu.hidden?'false':'true');
  });
  document.addEventListener('keydown',function(e){if(e.key==='Escape'){document.querySelectorAll('.tlf-nav-overflow-menu:not([hidden])').forEach(function(menu){menu.hidden=true;var b=menu.previousElementSibling;if(b){b.setAttribute('aria-expanded','false');b.focus();}});}});
  var timer; window.addEventListener('resize',function(){clearTimeout(timer);timer=setTimeout(fitAll,100);},{passive:true});
  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',fitAll,{once:true}); else fitAll();
  if(document.fonts&&document.fonts.ready) document.fonts.ready.then(fitAll);
})();
