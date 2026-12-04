/* TWF r27i – adaptive theme navigation. No dependencies; no project data changes. */
(()=>{'use strict';
const nl=()=>document.documentElement.lang.toLowerCase().startsWith('nl');
const direct=(e,s)=>e?.querySelector(':scope > '+s);
function enhanceList(container){
 if(!container)return;
 for(const li of container.querySelectorAll('li')){
  const sub=direct(li,'ul');if(!sub||!sub.children.length)continue;
  if(direct(li,'.twf-nav-row'))continue;
  const label=direct(li,'a')||direct(li,'span');if(!label)continue;
  const row=document.createElement('div');row.className='twf-nav-row';li.insertBefore(row,label);row.append(label);
  const b=document.createElement('button');b.type='button';b.className='twf-nav-disclosure';b.textContent='▾';b.setAttribute('aria-expanded','false');b.setAttribute('aria-label',(nl()?'Subpagina’s: ':'Subpages: ')+label.textContent.trim());row.append(b);
 }
}
function setBranch(li,open){li.classList.toggle('twf-sub-open',open);direct(direct(li,'.twf-nav-row'),'.twf-nav-disclosure')?.setAttribute('aria-expanded',String(open));if(!open)li.querySelectorAll('.twf-sub-open').forEach(child=>{child.classList.remove('twf-sub-open');direct(direct(child,'.twf-nav-row'),'.twf-nav-disclosure')?.setAttribute('aria-expanded','false');});}
function setup(root,opts){
 if(!root||root.dataset.twfAdaptive)return;const q=s=>root.querySelector(s),inner=q(opts.inner)||root,desktop=q(opts.desktop),panel=q(opts.panel),button=q(opts.button);if(!desktop||!panel||!button)return;
 root.dataset.twfAdaptive='1';root.classList.add('twf-nav-enhanced');desktop.classList.add('twf-nav-desktop');panel.classList.add('twf-nav-panel');button.classList.add('twf-nav-button');
 const explicitDrawer=opts.drawer?.(root)??false;root.classList.toggle('twf-explicit-drawer',explicitDrawer);
 enhanceList(desktop);if(panel!==desktop)enhanceList(panel);
 let open=false,compact=false;
 const clear=()=>root.querySelectorAll('.twf-sub-open').forEach(li=>setBranch(li,false));
 function setMenu(v,focus=false){open=!!v&&compact;root.classList.toggle('twf-menu-open',open);panel.classList.toggle('open',open);button.setAttribute('aria-expanded',String(open));button.textContent=open?'×':'☰';button.setAttribute('aria-label',open?(nl()?'Menu sluiten':'Close menu'):(nl()?'Menu openen':'Open menu'));if(panel!==desktop){panel.inert=!open;desktop.inert=compact;}else panel.inert=compact&&!open;if(!open){clear();if(focus)button.focus();}}
 function fit(){
  const brand=q(opts.brand),tools=opts.tools?q(opts.tools):null;
  const cs=getComputedStyle(inner),gap=parseFloat(cs.columnGap)||0,pad=(parseFloat(cs.paddingLeft)||0)+(parseFloat(cs.paddingRight)||0);
  // Measure independent of current open/compact state. In particular a hidden
  // single-panel menu (Atlas/Modern Business) must never measure as zero.
  const measure=(element,isNav=false)=>{if(!element)return 0;const probe=element.cloneNode(true);probe.removeAttribute('id');probe.querySelectorAll('[id]').forEach(x=>x.removeAttribute('id'));probe.classList.remove('twf-nav-panel','open');probe.setAttribute('aria-hidden','true');probe.inert=true;probe.hidden=false;const force=(el,styles)=>Object.entries(styles).forEach(([k,v])=>el.style.setProperty(k,v,'important'));force(probe,{position:'absolute',inset:'0 auto auto 0',visibility:'hidden',display:isNav?(element.matches('.mb-nav')?'flex':'block'):'flex',width:'max-content','min-width':'0','max-width':'none','flex':'none','flex-wrap':'nowrap','white-space':'nowrap',transform:'none','pointer-events':'none',margin:'0'});if(isNav){const ul=direct(probe,'ul');if(ul){force(ul,{display:'flex',width:'max-content','max-width':'none','flex-direction':'row','flex-wrap':'nowrap','white-space':'nowrap'});ul.querySelectorAll(':scope > li').forEach(li=>{force(li,{'flex':'none','white-space':'nowrap'});li.querySelectorAll(':scope > a,:scope > .twf-nav-row > a,:scope > .twf-nav-row > span').forEach(a=>force(a,{'white-space':'nowrap'}));});ul.querySelectorAll('li > ul').forEach(sub=>force(sub,{display:'none'}));}}else probe.querySelectorAll('.twf-nav-button').forEach(b=>force(b,{display:'none'}));inner.append(probe);const width=probe.getBoundingClientRect().width;probe.remove();return width;};
  const need=measure(desktop,true);
  const available=inner.clientWidth-pad-(brand&&opts.reserveBrand!==false?measure(brand):0)-(tools?measure(tools):0)-gap*2-12;
  const next=explicitDrawer||innerWidth<=opts.breakpoint||need>available;
  if(next!==compact){compact=next;root.classList.toggle('twf-compact',compact);setMenu(false);}else{root.classList.toggle('twf-compact',compact);if(panel!==desktop){panel.inert=!open;desktop.inert=compact;}else panel.inert=compact&&!open;}
  button.hidden=!compact; if(!compact&&panel!==desktop)panel.inert=true;
 }
 button.addEventListener('click',()=>setMenu(!open));
 root.addEventListener('click',e=>{
  const b=e.target.closest('.twf-nav-disclosure');if(b){const li=b.closest('li'),v=!li.classList.contains('twf-sub-open');for(const sib of li.parentElement.children)if(sib!==li)setBranch(sib,false);setBranch(li,v);if(v&&!compact){const sub=direct(li,'ul');if(sub){li.classList.remove('twf-align-end');if(sub.getBoundingClientRect().right>innerWidth-8)li.classList.add('twf-align-end');}}return;}
  if(e.target.closest('.twf-nav-panel a,.twf-nav-desktop a')){if(open)setMenu(false);else clear();}
 });
 document.addEventListener('click',e=>{if(!root.contains(e.target)){if(open)setMenu(false);else clear();}});
 document.addEventListener('keydown',e=>{if(e.key==='Escape'){if(open){setMenu(false,true);}else{const b=root.querySelector('.twf-sub-open > .twf-nav-row > button');clear();if(b)b.focus();}}});
 const backdrop=q('.bj-nav-backdrop,.sf-nav-backdrop,.bf-nav-backdrop');backdrop?.addEventListener('click',()=>setMenu(false,true));
 let raf=0;const schedule=()=>{cancelAnimationFrame(raf);raf=requestAnimationFrame(fit);};window.addEventListener('resize',schedule);if(window.ResizeObserver)new ResizeObserver(schedule).observe(inner);document.fonts?.ready.then(schedule);fit();
}
function init(){
 setup(document.querySelector('.bj-navbar'),{inner:'.bj-nav-inner',desktop:'.bj-desktop-nav',panel:'.bj-mobile-nav',button:'.bj-menu-button',brand:'.bj-brand',tools:'.bj-tools',breakpoint:900,drawer:r=>r.classList.contains('bj-nav-layout-drawer')});
 setup(document.querySelector('.sf-navbar'),{inner:'.sf-nav-inner',desktop:'.sf-desktop-nav',panel:'.sf-mobile-nav',button:'.sf-menu-button',brand:'.sf-brand',tools:'.sf-tools',breakpoint:900,drawer:r=>r.classList.contains('sf-nav-layout-drawer')});
 setup(document.querySelector('.bf-navbar'),{inner:'.bf-navbar-inner',desktop:'.bf-top-nav',panel:'.bf-mobile-nav',button:'.bf-menu-button',brand:'.bf-brand',breakpoint:900,drawer:r=>r.classList.contains('bf-nav-layout-drawer')||document.body.classList.contains('bf-layout-drawer')});
 setup(document.querySelector('.mb-header'),{inner:'.mb-header-inner',desktop:'.mb-nav',panel:'.mb-nav',button:'.mb-menu-toggle',brand:'.mb-brand',tools:'.mb-header-actions',breakpoint:900});
 for(const root of document.querySelectorAll('.atlas-nav'))setup(root,{inner:'.atlas-nav-panel-unused',desktop:'.atlas-nav-panel',panel:'.atlas-nav-panel',button:'.atlas-menu-toggle',brand:'.atlas-brand',reserveBrand:false,breakpoint:768});
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
})();


(()=>{'use strict';const sel=".sf-hero-photo,.sf-article-photo,.sf-related-photo,.sf-card img,.bf-lead-image img,.bf-lowkey-page-visual img,.bf-lowkey-profile-media img,.bf-lite-avatar";const init=()=>document.querySelectorAll(sel).forEach(img=>{
 const fail=()=>{img.hidden=true;img.classList.add('twf-missing-media');const wrapper=img.closest(".bf-lead-image,.bf-lowkey-page-visual,.bf-lowkey-profile-media");if(wrapper){wrapper.hidden=true;wrapper.classList.add('twf-missing-media');}const hero=img.closest('.bj-split,.sf-hero,.mb-hero,.atlas-home-hero');if(hero){hero.classList.remove('has-image');hero.classList.add('twf-no-image');}};
 img.addEventListener('error',fail,{once:true});if(img.complete&&!img.naturalWidth)fail();});if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();})();

