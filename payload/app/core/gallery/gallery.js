(()=>{document.querySelectorAll('.tlf-photo-gallery:not(.tlf-ready)').forEach(g=>{
 g.classList.add('tlf-ready');const figures=[...g.querySelectorAll('figure')],links=figures.map(f=>f.querySelector('a')),controls=g.querySelector('.tlf-gallery-controls'),status=g.querySelector('.tlf-gallery-status'),play=g.querySelector('.tlf-gallery-play');if(!figures.length)return;
 let index=0,timer=null;const slideshow=g.dataset.layout==='slideshow';
 function show(n){index=(n+figures.length)%figures.length;if(slideshow)figures.forEach((f,i)=>f.hidden=i!==index);status.textContent=(index+1)+' / '+figures.length;}

 function stop(){clearInterval(timer);timer=null;play.textContent='Play';play.setAttribute('aria-pressed','false');}
 if(slideshow){controls.hidden=false;show(0);controls.querySelectorAll('[data-step]').forEach(b=>b.addEventListener('click',()=>{stop();show(index+Number(b.dataset.step));}));play.setAttribute('aria-pressed','false');play.addEventListener('click',()=>{if(timer)stop();else {timer=setInterval(()=>show(index+1),5000);play.textContent='Pause';play.setAttribute('aria-pressed','true');}});g.addEventListener('focusout',e=>{if(!g.contains(e.relatedTarget))stop();});document.addEventListener('visibilitychange',()=>{if(document.hidden)stop();});}
 links.forEach(a=>a?.addEventListener('click',stop));
});})();
