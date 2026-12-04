(()=>{
  const galleries=[];
  let lb=null;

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

  function ensureLightbox(){
    if(lb)return lb;
    const wrap=document.createElement('div');
    wrap.className='bwp-lightbox';
    wrap.hidden=true;
    wrap.setAttribute('role','dialog');
    wrap.setAttribute('aria-modal','true');
    wrap.setAttribute('aria-label','Image viewer');
    wrap.innerHTML=`<div class="bwp-lightbox__backdrop" data-bwp-lb-close></div>
      <div class="bwp-lightbox__stage">
        <button class="bwp-lightbox__close" type="button" aria-label="Close image viewer" data-bwp-lb-close>×</button>
        <button class="bwp-lightbox__prev" type="button" aria-label="Previous image">‹</button>
        <figure class="bwp-lightbox__figure">
          <img class="bwp-lightbox__image" alt="">
          <figcaption class="bwp-lightbox__caption" aria-live="polite"></figcaption>
        </figure>
        <button class="bwp-lightbox__next" type="button" aria-label="Next image">›</button>
      </div>`;
    document.body.appendChild(wrap);
    lb={
      wrap,
      img:wrap.querySelector('.bwp-lightbox__image'),
      cap:wrap.querySelector('.bwp-lightbox__caption'),
      prev:wrap.querySelector('.bwp-lightbox__prev'),
      next:wrap.querySelector('.bwp-lightbox__next'),
      close:wrap.querySelector('.bwp-lightbox__close'),
      gallery:null,index:0,lastFocus:null,startX:null
    };
    wrap.querySelectorAll('[data-bwp-lb-close]').forEach(el=>el.addEventListener('click',closeLightbox));
    lb.prev.addEventListener('click',()=>step(-1));
    lb.next.addEventListener('click',()=>step(1));
    wrap.addEventListener('pointerdown',e=>{lb.startX=e.clientX});
    wrap.addEventListener('pointerup',e=>{if(lb.startX===null)return;const d=e.clientX-lb.startX;lb.startX=null;if(Math.abs(d)>55)step(d<0?1:-1)});
    document.addEventListener('keydown',e=>{
      if(!lb||lb.wrap.hidden)return;
      if(e.key==='Escape'){e.preventDefault();closeLightbox();return}
      if(e.key==='ArrowLeft'){e.preventDefault();step(-1);return}
      if(e.key==='ArrowRight'){e.preventDefault();step(1);return}
      if(e.key==='Tab')trapFocus(e);
    });
    return lb;
  }

  function getItems(g){
    return Array.from(g.querySelectorAll(':scope > .bwp-gallery__item')).map(item=>{
      const img=item.querySelector('img'), cap=item.querySelector('figcaption');
      return {src:img.currentSrc||img.src,alt:img.alt||'',caption:cap?cap.textContent.trim():(img.alt||'')};
    });
  }

  function show(){
    const items=getItems(lb.gallery);
    if(!items.length)return;
    if(lb.index<0)lb.index=items.length-1;
    if(lb.index>=items.length)lb.index=0;
    const item=items[lb.index];
    lb.img.src=item.src;
    lb.img.alt=item.alt;
    lb.cap.textContent=item.caption;
    lb.cap.hidden=!item.caption;
    const many=items.length>1;
    lb.prev.hidden=!many;lb.next.hidden=!many;
  }

  function openLightbox(g,index,trigger){
    ensureLightbox();
    lb.gallery=g;lb.index=index;lb.lastFocus=trigger||document.activeElement;
    show();
    lb.wrap.hidden=false;
    document.documentElement.classList.add('bwp-lightbox-open');
    lb.close.focus({preventScroll:true});
  }
  function closeLightbox(){
    if(!lb||lb.wrap.hidden)return;
    lb.wrap.hidden=true;
    lb.img.removeAttribute('src');
    document.documentElement.classList.remove('bwp-lightbox-open');
    if(lb.lastFocus&&typeof lb.lastFocus.focus==='function')lb.lastFocus.focus({preventScroll:true});
  }
  function step(delta){lb.index+=delta;show()}
  function trapFocus(e){
    const controls=Array.from(lb.wrap.querySelectorAll('button:not([hidden])'));
    if(!controls.length)return;
    const first=controls[0],last=controls[controls.length-1];
    if(e.shiftKey&&document.activeElement===first){e.preventDefault();last.focus()}
    else if(!e.shiftKey&&document.activeElement===last){e.preventDefault();first.focus()}
  }

  function init(g){
    const run=()=>layout(g);
    const items=Array.from(g.querySelectorAll(':scope > .bwp-gallery__item'));
    items.forEach((item,index)=>{
      const img=item.querySelector('img');
      item.tabIndex=0;
      item.setAttribute('role','button');
      item.setAttribute('aria-label',`Open image${img&&img.alt?': '+img.alt:''}`);
      item.addEventListener('click',()=>openLightbox(g,index,item));
      item.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();openLightbox(g,index,item)}});
      if(img&&!img.complete){img.addEventListener('load',run,{once:true});img.addEventListener('error',run,{once:true})}
    });
    run();
    if('ResizeObserver' in window)new ResizeObserver(run).observe(g);else window.addEventListener('resize',run,{passive:true});
    galleries.push(g);
  }

  document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-bwp-gallery]').forEach(init));
})();
