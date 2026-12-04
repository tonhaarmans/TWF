(() => {
  'use strict';
  const toggle=document.querySelector('.paper-menu-toggle'), drawer=document.getElementById('paper-drawer');
  const close=drawer?.querySelector('.paper-drawer-close'), backdrop=document.querySelector('.paper-drawer-backdrop'), reading=document.querySelector('.paper-reading');
  if(!toggle||!drawer||!backdrop) return;
  const mq=matchMedia('(min-width:1200px)');
  const header=document.querySelector('.paper-header'), top=document.querySelector('.paper-top-nav');
  function fitTop(){if(!top||!header)return; const brand=header.querySelector('.paper-brand'), actions=header.querySelector('.paper-header-actions'); const links=[...top.children]; const hasNested=!!drawer.querySelector('.has-children'); const need=links.reduce((n,a)=>n+a.scrollWidth,0)+Math.max(0,links.length-1)*20; const fits=!hasNested && need+brand.scrollWidth+actions.scrollWidth+112<header.clientWidth; header.classList.toggle('paper-top-fits',fits); if(fits&&isOpen())sync(false); }
  if(top&&header){new ResizeObserver(fitTop).observe(header);document.fonts?.ready.then(fitTop);}
  const persistent=()=>mq.matches && document.body.classList.contains('header-full');
  const isOpen=()=>drawer.classList.contains('is-open');
  function sync(open,focus=false){
    const fixed=persistent(); open=!!open||fixed;
    drawer.classList.toggle('is-open',open);
    drawer.inert=!open;
    toggle.setAttribute('aria-expanded',String(open));
    backdrop.hidden=!open||fixed;
    document.body.classList.toggle('paper-drawer-open',open&&!fixed);
    if(open&&!fixed){ if(reading) reading.open=false; if(focus) close?.focus(); }
    else if(focus&&!fixed) toggle.focus();
  }
  toggle.addEventListener('click',()=>sync(!isOpen(),true));
  close?.addEventListener('click',()=>sync(false,true));
  backdrop.addEventListener('click',()=>sync(false,true));
  drawer.addEventListener('click',e=>{if(!persistent()&&e.target.closest('a'))sync(false);});
  document.addEventListener('keydown',e=>{if(e.key==='Escape'){if(isOpen()&&!persistent())sync(false,true);else if(reading?.open){reading.open=false;reading.querySelector('summary')?.focus();}}});
  reading?.addEventListener('toggle',()=>{if(reading.open&&isOpen()&&!persistent())sync(false);});
  document.addEventListener('click',e=>{if(reading?.open&&!reading.contains(e.target))reading.open=false;});
  mq.addEventListener('change',()=>sync(false));
  sync(false);
  fitTop();
})();


(()=>{'use strict';const sel="figure.page-image img";const init=()=>document.querySelectorAll(sel).forEach(img=>{
 const fail=()=>{img.hidden=true;img.classList.add('twf-missing-media');const wrapper=img.closest("figure.page-image");if(wrapper){wrapper.hidden=true;wrapper.classList.add('twf-missing-media');}const hero=img.closest('.bj-split,.sf-hero,.mb-hero,.atlas-home-hero');if(hero){hero.classList.remove('has-image');hero.classList.add('twf-no-image');}};
 img.addEventListener('error',fail,{once:true});if(img.complete&&!img.naturalWidth)fail();});if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();})();

