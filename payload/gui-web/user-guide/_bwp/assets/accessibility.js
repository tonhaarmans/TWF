(() => {
  'use strict';

  const KEY='bwp-accessibility-v1';
  const defaults={font:1,line:1.55,reading:false,contrast:false};
  let state={...defaults};

  try{
    const saved=JSON.parse(localStorage.getItem(KEY)||'{}');
    state={...state,...saved};
  }catch(_){}

  const clamp=(n,min,max)=>Math.min(max,Math.max(min,n));

  function apply(){
    const root=document.documentElement;
    state.font=clamp(Number(state.font)||1,.9,1.4);
    state.line=clamp(Number(state.line)||1.55,1.35,2);
    root.style.setProperty('--bwp-a11y-font-scale',String(state.font));
    root.style.setProperty('--bwp-a11y-line-height',String(state.line));
    root.classList.toggle('bwp-a11y-reading',!!state.reading);
    root.classList.toggle('bwp-a11y-contrast',!!state.contrast);

    document.querySelectorAll('[data-bwp-a11y="reading"]').forEach(b=>{
      b.setAttribute('aria-pressed',state.reading?'true':'false');
    });
    document.querySelectorAll('[data-bwp-a11y="contrast"]').forEach(b=>{
      b.setAttribute('aria-pressed',state.contrast?'true':'false');
    });

    try{localStorage.setItem(KEY,JSON.stringify(state));}catch(_){}
  }

  document.addEventListener('click',e=>{
    const b=e.target.closest('[data-bwp-a11y]');
    if(!b)return;
    const action=b.dataset.bwpA11y;
    if(action==='font-down') state.font=clamp(state.font-.1,.9,1.4);
    if(action==='font-up') state.font=clamp(state.font+.1,.9,1.4);
    if(action==='line') state.line=state.line>=1.9?1.55:state.line>=1.7?1.9:1.75;
    if(action==='reading') state.reading=!state.reading;
    if(action==='contrast') state.contrast=!state.contrast;
    if(action==='reset') state={...defaults};
    apply();
  });

  apply();
})();
