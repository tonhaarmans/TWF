(()=>{
'use strict';
const bar=document.querySelector('.tlf-mb-navbar');
const container=bar?.querySelector('.tlf-mb-nav-container');
const brand=bar?.querySelector('.navbar-brand');
const desktop=bar?.querySelector('[data-tlf-mb-desktop]');
const mobile=bar?.querySelector('[data-tlf-mb-mobile]');
const button=bar?.querySelector('[data-tlf-mb-toggle]');
if(!bar||!container||!brand||!desktop||!mobile||!button)return;
const close=()=>{mobile.classList.remove('show');button.setAttribute('aria-expanded','false');};
const open=()=>{mobile.classList.add('show');button.setAttribute('aria-expanded','true');};
button.addEventListener('click',e=>{e.stopPropagation();mobile.classList.contains('show')?close():open();});
mobile.addEventListener('click',e=>{if(e.target.closest('a[href]'))close();});
document.addEventListener('click',e=>{if(mobile.classList.contains('show')&&!mobile.contains(e.target)&&!button.contains(e.target))close();});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&mobile.classList.contains('show')){close();button.focus();}});
const fit=()=>{
  close();
  bar.classList.remove('tlf-mb-use-mobile');
  const cs=getComputedStyle(container);
  const available=container.clientWidth-parseFloat(cs.paddingLeft||0)-parseFloat(cs.paddingRight||0);
  const needed=brand.getBoundingClientRect().width+desktop.scrollWidth+48;
  if(window.innerWidth<576 || needed>available) bar.classList.add('tlf-mb-use-mobile');
};
let timer; window.addEventListener('resize',()=>{clearTimeout(timer);timer=setTimeout(fit,60)});
if(document.fonts?.ready) document.fonts.ready.then(fit); else window.addEventListener('load',fit,{once:true});
fit();
})();
