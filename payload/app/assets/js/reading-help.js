(function () {
  'use strict';
  const nl=()=>document.documentElement.lang.toLowerCase().startsWith('nl');
  const SCALE_KEY='rp-reading-scale', SPACING_KEY='rp-reading-spacing', MODE_KEY='rp-reading-mode';
  const standard=()=>document.body?.hasAttribute("data-twf-standard-reading");
  let activeSpacing=1;
  const scales=standard()?[0.8,0.9,1,1.1,1.2,1.3,1.4,1.5]:[0.9,1,1.1,1.2,1.3], spacings=[1.45,1.6,1.78,1.95];
  const get=(k,d)=>{try{return localStorage.getItem(k)||d}catch(e){return d}};
  const set=(k,v)=>{try{localStorage.setItem(k,String(v))}catch(e){}};
  const del=(k)=>{try{localStorage.removeItem(k)}catch(e){}};
  const content=()=>document.querySelector('[data-reading-content]')||document.querySelector('#main-content article')||document.querySelector('#main-content')||document.querySelector('main');
  function ensureContent(){const el=content(); if(el&&!el.hasAttribute('data-reading-content')) el.setAttribute('data-reading-content',''); return el;}
  function applyScale(v,remember=true){v=Number(v);if(!scales.includes(v))v=1;document.documentElement.style.setProperty('--rp-reading-scale',String(v));document.documentElement.style.setProperty('--wow-reading-scale',String(v));if(remember)set(SCALE_KEY,v);const i=scales.indexOf(v),a=document.getElementById('reading-font-smaller'),b=document.getElementById('reading-font-larger');if(a)a.disabled=i<=0;if(b)b.disabled=i>=scales.length-1;}
  function applySpacing(i,remember=true){i=Math.max(0,Math.min(spacings.length-1,Number(i)||0));activeSpacing=i;document.documentElement.style.setProperty('--rp-reading-line-height',String(spacings[i]));document.documentElement.style.setProperty('--wow-reading-line-height',String(spacings[i]));if(remember)set(SPACING_KEY,i);const b=document.getElementById('reading-spacing-btn');if(b)b.title=(nl()?'Regelafstand ':'Line spacing ')+(i+1)+(nl()?' van ':' of ')+spacings.length;}
  function applyMode(mode,remember=true){if(document.body?.dataset.tlfImmersiveHome==='true'){mode='dark';remember=false;}mode=(mode==='light'||mode==='dark')?mode:'theme';document.documentElement.dataset.rpReadingMode=mode;document.documentElement.classList.toggle('reading-paper',mode==='light');document.documentElement.setAttribute('data-reading-paper',mode==='light'?'on':'off');if(document.body)document.body.setAttribute('data-reading-paper',mode==='light'?'on':'off');if(remember)set(MODE_KEY,mode);const b=document.getElementById('reading-mode-btn');if(b){b.setAttribute('aria-pressed',mode!=='theme'?'true':'false');b.title=standard()?(nl()?'Licht/donker wisselen':'Toggle light/dark reading mode'):nl()?(mode==='theme'?'Lichte leesweergave':mode==='light'?'Donkere leesweergave':'Lichte leesweergave'):(mode==='theme'?'Light reading mode':mode==='light'?'Dark reading mode':'Theme reading mode');}}
  function cycleMode(){if(document.body?.dataset.tlfImmersiveHome==='true')return;const m=document.documentElement.dataset.rpReadingMode||'theme';if(standard()){const dark=m==='dark'||(m==='theme'&&document.body?.dataset.twfStandardReading==='default');applyMode(dark?'light':'dark');return;}applyMode(nl() ? (m==='light'?'dark':'light') : (m==='theme'?'light':m==='light'?'dark':'theme'));}
  function readingTime(){const el=ensureContent(),out=document.getElementById('reading-time');if(!el||!out)return;const words=(el.textContent||'').trim().split(/\s+/).filter(Boolean).length;if(!words){out.hidden=true;return;}out.textContent=(nl()?'Leestijd · ':'Reading time · ')+Math.max(1,Math.ceil(words/225))+' min';out.hidden=false;}
  function bind(id,fn){const b=document.getElementById(id);if(b&&!b.dataset.rpBound){b.dataset.rpBound='1';b.addEventListener('click',fn);}}
  function init(){ensureContent();applyScale(Number(get(SCALE_KEY,'1')),false);applySpacing(Number(get(SPACING_KEY,'1')),false);applyMode(document.body?.dataset.tlfImmersiveHome==='true'?'dark':get(MODE_KEY,'theme'),false);readingTime();bind('reading-mode-btn',cycleMode);bind('reading-font-smaller',()=>{const v=Number(getComputedStyle(document.documentElement).getPropertyValue('--rp-reading-scale'))||1;applyScale(scales[Math.max(0,scales.indexOf(v)-1)]);});bind('reading-font-larger',()=>{const v=Number(getComputedStyle(document.documentElement).getPropertyValue('--rp-reading-scale'))||1;applyScale(scales[Math.min(scales.length-1,scales.indexOf(v)+1)]);});bind('reading-spacing-btn',()=>applySpacing(((standard()?activeSpacing:Number(get(SPACING_KEY,'1')))+1)%spacings.length));bind('reading-reset-btn',()=>{[SCALE_KEY,SPACING_KEY,MODE_KEY].forEach(del);applyScale(1,false);applySpacing(1,false);applyMode('theme',false);});}
  document.addEventListener('DOMContentLoaded',init);document.addEventListener('rp:page-loaded',init);document.addEventListener('wow:page-loaded',init);window.RPReadingHelp={init,reset:()=>{[SCALE_KEY,SPACING_KEY,MODE_KEY].forEach(del);init();}};
})();

/* r27k */
(()=>{
 const reading='details[data-rp-reading-tools]';
 const menu='.twf-nav-button,.menu-toggle,.paper-menu-toggle,[data-td-toggle]';
 const init=()=>{
  document.querySelectorAll(reading+' > summary').forEach(s=>{if(!s.hasAttribute('aria-label'))s.setAttribute('aria-label',s.textContent.trim());});
 };
 if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
 // Close through existing handlers so internal state, inert and ARIA stay synchronized.
 // Native paper/docsy drawer handlers already manage their own reading interaction.
 document.addEventListener('click',e=>{
  const target=e.target;if(!(target instanceof Element))return;
  const summary=target.closest(reading+' > summary');
  if(summary&&!summary.parentElement.open){
   document.querySelectorAll('.twf-nav-button[aria-expanded="true"],.shop-header .menu-toggle[aria-expanded="true"]').forEach(b=>b.click());
  }
  const button=target.closest(menu);
  if(button&&button.getAttribute('aria-expanded')!=='true')document.querySelectorAll(reading+'[open]').forEach(d=>d.open=false);
 },true);
})();
