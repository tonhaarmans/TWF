(()=>{
  'use strict';
  const collator=new Intl.Collator(undefined,{numeric:true,sensitivity:'base'});
  const value=cell=>(cell?.textContent||'').trim();
  const compare=(a,b)=>{
    const av=value(a), bv=value(b);
    const an=Number(av.replace(',','.')), bn=Number(bv.replace(',','.'));
    if(av!==''&&bv!==''&&Number.isFinite(an)&&Number.isFinite(bn)) return an-bn;
    return collator.compare(av,bv);
  };
  function init(wrap){
    const table=wrap.querySelector('table'); if(!table||!table.tHead||!table.tBodies.length)return;
    table.classList.add('bwp-table','bwp-table--sortable');
    const heads=Array.from(table.tHead.rows[0]?.cells||[]);
    heads.forEach((th,index)=>{
      const label=th.textContent.trim();
      const button=document.createElement('button');
      button.type='button'; button.className='bwp-sort-button'; button.innerHTML=th.innerHTML;
      button.setAttribute('aria-label',`Sort by ${label}`); th.replaceChildren(button);
      button.addEventListener('click',()=>{
        const body=table.tBodies[0], rows=Array.from(body.rows);
        const next=th.dataset.sort==='asc'?'desc':'asc';
        heads.forEach(h=>{delete h.dataset.sort;h.removeAttribute('aria-sort')});
        th.dataset.sort=next; th.setAttribute('aria-sort',next==='asc'?'ascending':'descending');
        rows.sort((ra,rb)=>compare(ra.cells[index],rb.cells[index])*(next==='asc'?1:-1));
        rows.forEach(r=>body.appendChild(r));
      });
    });
  }
  document.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-bwp-sortable]').forEach(init));
})();
