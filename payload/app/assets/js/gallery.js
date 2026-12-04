(()=>{if(window.__twfGalleryLoaded)return;window.__twfGalleryLoaded=true;
  function layout(g){
    const gap=Number(g.dataset.gap||14), min=Number(g.dataset.minCol||220), w=g.clientWidth;
    if(!w)return;
    const cols=Math.max(1,Math.floor((w+gap)/(min+gap)));
    const cw=Math.floor((w-(cols-1)*gap)/cols);
    const heights=Array(cols).fill(0);
    g.querySelectorAll(':scope > .bwp-gallery__item').forEach(item=>{
      const img=item.querySelector('img');
      const ratio=(img&&img.naturalWidth)?img.naturalHeight/img.naturalWidth:.75;
      const cap=item.querySelector('figcaption');
      const capH=(cap&&getComputedStyle(cap).position!=='absolute')?cap.offsetHeight:0;
      const h=Math.round(cw*ratio)+capH;
      let col=0;
      for(let i=1;i<cols;i++)if(heights[i]<heights[col])col=i;
      item.style.width=cw+'px';
      item.style.transform=`translate(${col*(cw+gap)}px,${heights[col]}px)`;
      heights[col]+=h+gap;
    });
    g.style.height=Math.max(0,Math.max(...heights)-gap)+'px';
    g.classList.add('bwp-gallery--ready');
  }


let dialog,items=[],index=0,trigger, start=null,oldOverflow='';
const nl=document.documentElement.lang.toLowerCase().startsWith('nl');
const tr=(a,b)=>nl?a:b;
function ensure(){if(dialog)return;dialog=document.createElement('dialog');dialog.className='twf-image-viewer';dialog.setAttribute('aria-label',tr('Afbeeldingen','Image viewer'));dialog.innerHTML=`<button type="button" class="twf-iv-close" aria-label="${tr('Sluiten','Close')}">×</button><button type="button" class="twf-iv-prev" aria-label="${tr('Vorige','Previous')}">‹</button><figure><img alt=""><figcaption></figcaption><div class="twf-iv-count" aria-live="polite"></div></figure><button type="button" class="twf-iv-next" aria-label="${tr('Volgende','Next')}">›</button>`;document.body.append(dialog);
 dialog.querySelector('.twf-iv-close').onclick=()=>dialog.close();dialog.querySelector('.twf-iv-prev').onclick=()=>show(index-1);dialog.querySelector('.twf-iv-next').onclick=()=>show(index+1);
 dialog.addEventListener('click',e=>{if(e.target===dialog)dialog.close()});dialog.addEventListener('close',()=>{document.documentElement.style.overflow=oldOverflow;dialog.querySelector('img').removeAttribute('src');trigger?.focus({preventScroll:true});start=null});
 dialog.addEventListener('keydown',e=>{if(['ArrowLeft','ArrowRight'].includes(e.key)){e.preventDefault();show(index+(e.key==='ArrowRight'?1:-1))}});
 dialog.addEventListener('touchstart',e=>{start=[e.changedTouches[0].clientX,e.changedTouches[0].clientY]},{passive:true});dialog.addEventListener('touchend',e=>{if(!start)return;const dx=e.changedTouches[0].clientX-start[0],dy=e.changedTouches[0].clientY-start[1];start=null;if(Math.abs(dx)>50&&Math.abs(dx)>Math.abs(dy))show(index+(dx<0?1:-1))},{passive:true});dialog.addEventListener('touchcancel',()=>start=null);
}
function show(n){index=(n+items.length)%items.length;const item=items[index],img=dialog.querySelector('img'),cap=dialog.querySelector('figcaption');img.src=item.src;img.alt=item.alt;cap.textContent=item.caption;cap.hidden=!item.caption;dialog.querySelector('.twf-iv-count').textContent=`${index+1} / ${items.length}`;for(const b of dialog.querySelectorAll('.twf-iv-prev,.twf-iv-next'))b.hidden=items.length<2;}
function open(group,n,el){if(typeof HTMLDialogElement==='undefined')return false;items=group.map(el=>{const img=el.querySelector('img'),a=el.matches('a')?el:el.querySelector('a');return {src:el.dataset.fullSrc||img.dataset.fullSrc||a?.href||img.currentSrc||img.src,alt:img.alt||'',caption:el.dataset.caption||el.closest('figure')?.querySelector('figcaption')?.textContent||''}});if(!items.length)return false;ensure();trigger=el;oldOverflow=document.documentElement.style.overflow;document.documentElement.style.overflow='hidden';show(n);dialog.showModal();dialog.querySelector('.twf-iv-close').focus();return true;}
function bind(group){group=group.filter(el=>el.querySelector('img'));group.forEach((el,i)=>{if(el.dataset.twfBound)return;el.dataset.twfBound='1';if(!el.matches('a,button')){el.tabIndex=0;el.setAttribute('role','button');el.setAttribute('aria-label',tr('Open afbeelding','Open image')+': '+el.querySelector('img').alt);el.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){if(open(group,i,el))e.preventDefault()}})}el.addEventListener('click',e=>{if(e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;if(open(group,i,el))e.preventDefault()})});}
function init(){document.querySelectorAll('[data-bwp-gallery]').forEach(g=>{const run=()=>layout(g);const group=[...g.querySelectorAll(':scope > .bwp-gallery__item')];bind(group);group.forEach(el=>{const img=el.querySelector('img');if(img&&!img.complete){img.addEventListener('load',run,{once:true});img.addEventListener('error',run,{once:true})}});run();if('ResizeObserver'in window)new ResizeObserver(run).observe(g);else window.addEventListener('resize',run,{passive:true})});document.querySelectorAll('.tlf-photo-gallery,.mb-project-gallery,[data-twf-gallery]').forEach(g=>bind([...g.querySelectorAll('a')].filter(a=>a.querySelector('img'))));}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
