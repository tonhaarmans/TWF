(()=>{
 const b=document.querySelector('[data-td-toggle]'),m=document.querySelector('[data-td-mobile]'),bd=document.querySelector('[data-td-backdrop]'),row=document.querySelector('.td-navbar-inner'),nav=document.querySelector('.td-top-nav'),brand=document.querySelector('.td-brand'),tools=document.querySelector('.td-reading');
 if(!b||!m||!row||!nav||!brand)return;
 const header=row.closest('.td-navbar'),list=nav.querySelector('.td-nav-top');
 const set=o=>{document.body.classList.toggle('td-menu-open',o);b.setAttribute('aria-expanded',String(o));if(o){if(tools)tools.open=false;m.querySelector('[data-td-close]')?.focus();}};
 const close=()=>{set(false);b.focus();};
 b.addEventListener('click',()=>document.body.classList.contains('td-menu-open')?close():set(true));
 m.querySelector('[data-td-close]')?.addEventListener('click',close);bd?.addEventListener('click',close);
 document.addEventListener('keydown',e=>{if(e.key==='Escape'&&document.body.classList.contains('td-menu-open'))close();});
 tools?.addEventListener('toggle',()=>{if(tools.open)set(false);});
 const fit=()=>{
  const css=getComputedStyle(row),gap=parseFloat(css.columnGap)||0,space=row.clientWidth-parseFloat(css.paddingLeft)-parseFloat(css.paddingRight);
  const needed=brand.scrollWidth+(list?.scrollWidth||0)+(tools?.offsetWidth||0)+gap*(tools?2:1);
  const compact=window.matchMedia('(max-width:900px)').matches||space<needed+4||header.classList.contains('td-nav-layout-drawer');
  row.classList.toggle('td-nav-compact',compact);
  if(!compact||window.matchMedia('(max-width:900px)').matches)set(false);
  document.documentElement.style.setProperty('--td-header-height',header.offsetHeight+'px');
 };
 new ResizeObserver(fit).observe(row); if(list)new ResizeObserver(fit).observe(list); if(tools)new ResizeObserver(fit).observe(tools);
 window.addEventListener('resize',fit);document.fonts?.ready.then(fit);fit();
})();

(()=>{
 const side=document.querySelector('.td-sidebar'),section=side?.querySelector('.td-section-toggle');if(!section)return;
 const mq=matchMedia('(max-width:900px)'),current=side.querySelector('[data-td-primary-current]');
 const reveal=()=>{if(!current||!section.open)return;const scroll=mq.matches?section.querySelector(':scope > ul'):side;const a=current.getBoundingClientRect(),b=scroll.getBoundingClientRect();if(a.height&&(a.top<b.top||a.bottom>b.bottom))scroll.scrollTop+=a.top-b.top-(b.height-a.height)/2;};
 const sync=()=>{section.open=!mq.matches&&!side.classList.contains('td-sidebar-mobile-only');requestAnimationFrame(reveal);};
 section.addEventListener('toggle',()=>{if(section.open)requestAnimationFrame(reveal);});
 sync();mq.addEventListener('change',sync);document.fonts?.ready.then(reveal);
})();
