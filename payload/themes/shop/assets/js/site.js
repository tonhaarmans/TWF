(()=>{const space=document.querySelector('.nav-space'),nav=space?.querySelector('nav'),button=space?.querySelector('.menu-toggle'),close=space?.querySelector('.shop-menu-close'),header=space?.closest('header');if(!nav||!button||!header)return;const setOpen=open=>{space.classList.toggle('open',open);button.setAttribute('aria-expanded',String(open));if(close)close.hidden=!open;};const measure=()=>{const wasOpen=space.classList.contains('open');space.classList.remove('collapsed','open');button.hidden=true;if(close)close.hidden=true;const collapse=document.body.classList.contains('shop-navigation-layout-drawer')||nav.scrollWidth>space.clientWidth||innerWidth<700;space.classList.toggle('collapsed',collapse);button.hidden=!collapse;button.textContent='☰';button.setAttribute('aria-label','Open menu');setOpen(collapse&&wasOpen);};new ResizeObserver(measure).observe(header);document.fonts.ready.then(measure);button.addEventListener('click',()=>setOpen(!space.classList.contains('open')));close?.addEventListener('click',()=>{setOpen(false);button.focus();});document.addEventListener('keydown',e=>{if(e.key==='Escape'&&space.classList.contains('open')){setOpen(false);button.focus();}});document.addEventListener('click',e=>{if(!space.contains(e.target))setOpen(false);});measure();})();

(()=>{
 const grid=document.getElementById('product-catalog'),tools=document.querySelector('.catalog-tools');
 if(!grid||!tools)return;
 const cards=Array.from(grid.querySelectorAll('.shop-card')),search=document.getElementById('product-search'),type=document.getElementById('product-type'),sort=document.getElementById('product-sort'),status=document.getElementById('catalog-status'),empty=document.getElementById('empty-results');
 cards.forEach((c,i)=>c.dataset.order=String(i));tools.hidden=false;
 const update=()=>{
  const q=search.value.trim().toLocaleLowerCase();
  let visible=0;
  const sorted=[...cards].sort((a,b)=>{
   if(sort.value==='name')return a.dataset.name.localeCompare(b.dataset.name);
   if(sort.value==='low'||sort.value==='high'){const diff=Number(a.dataset.price)-Number(b.dataset.price);return sort.value==='low'?diff:-diff;}
   return Number(a.dataset.order)-Number(b.dataset.order);
  });
  for(const card of sorted){card.hidden=!(card.dataset.name.toLocaleLowerCase().includes(q)&&(!type.value||card.dataset.type===type.value));if(!card.hidden)visible++;grid.append(card);}
  status.textContent=visible+' of '+cards.length+' products';empty.hidden=visible!==0;
 };
 search.addEventListener('input',update);type.addEventListener('change',update);sort.addEventListener('change',update);update();
})();


(()=>{'use strict';const sel=".shop-card-image img,.hero-art.shop-photo img";const init=()=>document.querySelectorAll(sel).forEach(img=>{
 const fail=()=>{img.hidden=true;img.classList.add('twf-missing-media');const wrapper=img.closest(".shop-card-image,.hero-art.shop-photo");if(wrapper){wrapper.hidden=true;wrapper.classList.add('twf-missing-media');}const hero=img.closest('.bj-split,.sf-hero,.mb-hero,.atlas-home-hero');if(hero){hero.classList.remove('has-image');hero.classList.add('twf-no-image');}};
 img.addEventListener('error',fail,{once:true});if(img.complete&&!img.naturalWidth)fail();});if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();})();

