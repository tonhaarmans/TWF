(() => {
'use strict';
// Normalization and ranking adapted from the original WOW Search.
    function normalize(value) {
        return String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/[^\p{L}\p{N}]+/gu, ' ')
            .trim();
    }


    function getTerms(query) {
        return normalize(query)
            .split(/\s+/)
            .filter(Boolean);
    }


    function searchableText(item) {
        return normalize([
            item?.title,
            item?.description,
            item?.type,
            item?.series,
            ...(Array.isArray(item?.tags) ? item.tags : []),
            item?.text
        ].join(' '));
    }

    function scoreItem(item, terms, normalizedQuery) {
        const title = normalize(item?.title);
        const description = normalize(item?.description);
        const type = normalize(item?.type);
        const series = normalize(item?.series);
        const tags = (Array.isArray(item?.tags) ? item.tags : [])
            .map(normalize);
        const text = normalize(item?.text);
        const all = searchableText(item);

        if (!terms.every((term) => all.includes(term))) {
            return -1;
        }

        let score = 0;

        if (title === normalizedQuery) {
            score += 1400;
        } else if (title.startsWith(normalizedQuery)) {
            score += 800;
        } else if (title.includes(normalizedQuery)) {
            score += 500;
        }

        terms.forEach((term) => {
            if (title === term) {
                score += 500;
            } else if (title.startsWith(term)) {
                score += 260;
            } else if (title.includes(term)) {
                score += 180;
            }

            if (tags.some((tag) => tag === term)) {
                score += 220;
            } else if (tags.some((tag) => tag.includes(term))) {
                score += 110;
            }

            if (description.includes(term)) {
                score += 55;
            }

            if (series.includes(term)) {
                score += 45;
            }

            if (type.includes(term)) {
                score += 30;
            }

            if (text.includes(term)) {
                score += 8;
            }
        });

        return score;
    }


const root=document.querySelector('[data-twf-site-search]');
if(!root)return;
const launch=root.querySelector('.twf-search-launch'), dialog=root.querySelector('dialog'), input=root.querySelector('input'), list=root.querySelector('ul'), status=root.querySelector('[role=status]');
// Use the actual action group of each stock theme; never select article headers.
const groups=['.os-tools','.atlas-header-actions','.bj-tools','.sf-tools','.mb-header-actions','.paper-header-actions','.td-navbar-inner','.bf-navbar-inner','.shop-header'];
const header=groups.map(selector=>document.querySelector(selector)).find(Boolean);
if(header){
  const reading=Array.from(header.children).find(el=>el.matches('details, [data-rp-reading-tools]'));
  const menu=header.querySelector(':scope > .bf-menu-button');
  if(reading) reading.before(launch);
  else if(menu) menu.before(launch);
  else header.append(launch);
  header.classList.add('twf-search-actions');
}else{
  const fallback=document.querySelector('header[role="banner"],body > header,nav[aria-label="Main navigation"]');
  if(fallback) fallback.append(launch);
  else document.body.prepend(launch);
}
let records=null, loading=null, failed=false;
function safeHref(raw){
  if(typeof raw!=='string'||!raw.startsWith('/')||raw.startsWith('//')||raw.includes('\\'))return null;
  try {const base=root.dataset.base||'';const url=new URL(base+raw,location.origin);if(url.origin!==location.origin || (base && !url.pathname.startsWith(base+'/')))return null;return url.href;}catch{return null;}
}
function render(){
  list.replaceChildren();
  if(failed){status.textContent=root.dataset.error;return;}
  const terms=getTerms(input.value), query=normalize(input.value);
  if(!terms.length){status.textContent=root.dataset.prompt;return;}
  if(!records){status.textContent='…';return;}
  const matches=records.map(item=>({item,score:scoreItem(item,terms,query),href:safeHref(item.url)})).filter(x=>x.score>=0&&x.href).sort((a,b)=>b.score-a.score);
  status.textContent=matches.length?root.dataset.results+': '+matches.length:root.dataset.empty;
  for(const {item,href} of matches.slice(0,40)){
    const li=document.createElement('li'), a=document.createElement('a'), p=document.createElement('p');
    a.href=href;a.textContent=item.title||item.url;p.textContent=String(item.description||item.text||'').slice(0,220);li.append(a);if(p.textContent)li.append(p);list.append(li);
  }
}
async function load(){
  if(records||loading)return loading;
  failed=false;
  loading=fetch(root.dataset.index,{credentials:'same-origin'}).then(r=>{if(!r.ok)throw Error('index');return r.json();}).then(data=>{if(!Array.isArray(data.items))throw Error('index');records=data.items.filter(x=>x&&typeof x==='object');}).catch(()=>{failed=true;}).finally(()=>{loading=null;render();});
  return loading;
}
function closeHeaderPanels(){
  document.querySelectorAll('.os-tools>details[open],details[data-rp-reading-tools][open],.atlas-reading[open],.bj-reading[open],.bf-reading[open],.mb-reading[open],.paper-reading[open],.shop-reading[open],.sf-reading[open],.td-reading[open],header nav details[open]').forEach(d=>{d.open=false;});
  document.querySelectorAll('.os-menu[aria-expanded="true"],.twf-nav-button[aria-expanded="true"],.menu-toggle[aria-expanded="true"],.paper-menu-toggle[aria-expanded="true"],[data-td-toggle][aria-expanded="true"], [data-bf-toggle][aria-expanded="true"], [data-sf-toggle][aria-expanded="true"], [data-bj-toggle][aria-expanded="true"], .atlas-menu-toggle[aria-expanded="true"], .mb-menu-toggle[aria-expanded="true"]').forEach(b=>b.click());
  document.querySelectorAll('#os-nav .os-sub-toggle[aria-expanded="true"]').forEach(b=>b.click());
}
launch.addEventListener('click',()=>{if(!dialog.open){closeHeaderPanels();dialog.showModal();input.focus();render();load();}});
root.querySelector('.twf-search-close').addEventListener('click',()=>dialog.close());
dialog.addEventListener('close',()=>launch.focus());
input.addEventListener('input',render);
})();
