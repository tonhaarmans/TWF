/* TLF Theme Gallery 1.2.0 — selection stays in the existing settings draft. */
(() => {
  'use strict';
  const select = document.getElementById('projectSettingsTheme');
  const launch = document.getElementById('themeGalleryOpen');
  const current = document.getElementById('themeGalleryCurrent');
  if (!select || !launch || !current) return;
  const dialog = document.createElement('dialog');
  dialog.className = 'tlf-theme-gallery';
  dialog.setAttribute('aria-labelledby', 'themeGalleryTitle');
  dialog.innerHTML = `<header><div><h2 id="themeGalleryTitle">Theme gallery</h2><p>Compare installed themes. Your choice is saved when you save Project Settings.</p><p class="theme-gallery-status" role="status" aria-live="polite" style="color:var(--ink);margin:0"></p></div><button type="button" class="button secondary" data-close aria-label="Close theme gallery">Close</button></header>
    <label class="theme-gallery-search">Find a theme<input type="search" placeholder="Name or description…" aria-label="Find a theme"></label>
    <p class="theme-gallery-help">Screenshots show fixed demo content. Your content and settings may differ. Preview opens your current project in that theme.</p>
    <div class="theme-gallery-grid"></div>`;
  document.body.appendChild(dialog);
  const grid = dialog.querySelector('.theme-gallery-grid');
  const status = dialog.querySelector('[role="status"]');
  const search = dialog.querySelector('input');
  let themes = [], generation = 0, previewBusy = false, previewTheme = null, requiresShop = false;
  const spinnerStyle=document.createElement('style');
  spinnerStyle.textContent=`.theme-preview-spinner{display:inline-block;width:12px;height:12px;border:2px solid currentColor;border-inline-end-color:transparent;border-radius:50%;vertical-align:-2px;margin-inline-end:6px;animation:twf-preview-spin .8s linear infinite}@keyframes twf-preview-spin{to{transform:rotate(360deg)}}@media(prefers-reduced-motion:reduce){.theme-preview-spinner{animation:none}}`;
  document.head.append(spinnerStyle);
  const form = document.getElementById('projectSettingsForm');
  const warning = elWarning();
  function elWarning(){const p=document.createElement('p');p.className='theme-shop-warning';p.hidden=true;p.setAttribute('role','status');launch.parentElement.appendChild(p);return p;}
  const choiceKey = theme => (state?.selected?.id||'')+'|'+theme;
  const confirmMissingShop = name => window.confirm(`This project is a webshop. ${name} does not provide product prices, product filters or buy buttons. Your product data will remain in the project. Choose this theme anyway?`);
  const sync = () => {
    current.textContent = select.selectedOptions[0]?.textContent || 'No theme selected';
    launch.disabled = select.disabled || !select.value;
    const missing=select.dataset.requiresShop==='true' && select.selectedOptions[0]?.dataset.supportsShop!=='true';
    warning.hidden=!missing;warning.textContent=missing?'This theme does not provide shop functions. Choose a shop theme to show prices, filters and buy buttons.':'';
  };
  new MutationObserver(sync).observe(select, {childList:true,subtree:true,attributes:true});
  select.addEventListener('change', sync);
  form.addEventListener('submit', e=>{
    if(select.dataset.requiresShop==='true' && select.selectedOptions[0]?.dataset.supportsShop!=='true' && form.dataset.shopWarningChoice!==choiceKey(select.value)){
      if(!confirmMissingShop(current.textContent)){e.preventDefault();e.stopImmediatePropagation();return;}
      form.dataset.shopWarningChoice=choiceKey(select.value);
    }
  },true);
  sync();
  function close() { generation++; dialog.close(); launch.focus(); }
  dialog.querySelector('[data-close]').addEventListener('click', close);
  dialog.addEventListener('cancel', e => {e.preventDefault(); close();});
  // The existing settings dialog listens for Escape on document: protect it.
  dialog.addEventListener('keydown', e => {
    if (e.key === 'Escape') {e.preventDefault();e.stopImmediatePropagation();close();}
  });
  dialog.addEventListener('click', e => {if(e.target===dialog){const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)close();}});
  const el = (tag, text, cls) => {const node=document.createElement(tag);if(text)node.textContent=text;if(cls)node.className=cls;return node;};
  async function preview(theme) {
    if (previewBusy || !state?.selected) return;
    const projectId = state.selected.id;
    previewBusy = true;
    previewTheme = theme.id;
    render();
    status.textContent = `Preparing ${theme.name} preview…`;
    try {
      const r = await api('/api.php?action=theme-preview', {method:'POST',body:JSON.stringify({projectId,theme:theme.id})});
      if (!r.url) throw new Error('Preview did not return a URL.');
      const url = new URL(r.url);
      if (url.protocol !== 'http:' || url.hostname !== '127.0.0.1' || url.port !== '8797') throw new Error('Unexpected preview address.');
      // WebView2 opens HTTP(S) URLs in the external browser, but rejects about:blank.
      // Open the actual URL and always retain a manually clickable fallback.
      const link=el('a','Open preview'); link.href=url.href;link.target='_blank';link.rel='noopener';
      status.replaceChildren(el('span','Preview ready. Your saved theme is unchanged. '),link);
      window.open(url.href,'_blank');
    } catch (e) {
      status.textContent = `Preview unavailable: ${e.message}`;
    } finally {previewBusy=false;previewTheme=null;render();}
  }
  function render() {
    const query=search.value.trim().toLocaleLowerCase();
    grid.replaceChildren();
    const visible=themes.filter(t=>`${t.name} ${t.description||''}`.toLocaleLowerCase().includes(query));
    for(const theme of visible){
      const chosen=theme.id===select.value;
      const card=el('article',null,'theme-gallery-card'+(chosen?' is-selected':''));
      let screenshot=null;
      try { const url=new URL(theme.thumbnail?.url,window.location.href);
        if(theme.thumbnail?.url && url.origin===window.location.origin && url.pathname==='/theme-gallery/image.php')screenshot=url.href;
      }catch{}
      const localPreview=['atlas','beautiful-jekyll','blowfish','default','docsy','modern-business','paper','shop'].includes(theme.id) ? `theme-thumbnails/${theme.id}.webp?v=r25ab` : '';
      if(screenshot || localPreview){
        const img=el('img');img.src=screenshot || localPreview;img.alt=theme.thumbnail?.alt||`${theme.name} — demo screenshot`;img.loading='lazy';
        img.addEventListener('error',()=>{if(localPreview && img.src!==new URL(localPreview,location.href).href){img.src=localPreview;link.href=img.src;}else link.replaceWith(el('div','Preview image unavailable','theme-gallery-placeholder'));});
        const link=el('a',null,'theme-gallery-screenshot');link.href=img.src;link.target='_blank';link.rel='noopener';link.title='Open screenshot at full size';link.setAttribute('aria-label',`Open ${theme.name} screenshot at full size`);link.appendChild(img);card.appendChild(link);
      }else card.appendChild(el('div','No screenshot supplied','theme-gallery-placeholder'));
      const body=el('div',null,'theme-gallery-card-body');
      body.append(el('h3',theme.name),el('p',({"default": "Versatile websites, personal projects and general-purpose publishing.", "atlas": "Essays, magazines and editorial websites.", "beautiful-jekyll": "Personal blogs, travel stories and portfolios.", "blowfish": "Creative projects, visually rich websites and multimedia.", "modern-business": "Businesses, professional services and corporate websites.", "docsy": "Documentation, knowledge bases and complex information structures.", "paper": "Books, essays and minimalist long-form reading.", "shop": "Product catalogues and collections."})[theme.id]||theme.description||'Installed theme. Open Preview to see it with your content.'));
      if(requiresShop){
        body.appendChild(el('span',theme.supportsShop===true?'Suitable for this webshop':'No shop functions',theme.supportsShop===true?'theme-shop-compatible':'theme-shop-warning'));
      }
      if(chosen)body.appendChild(el('span','Selected in settings','theme-gallery-badge'));
      const actions=el('div',null,'theme-gallery-actions');
      const preparing=previewBusy&&previewTheme===theme.id;
      const view=el('button',preparing?'Preparing…':'Preview','button secondary');view.type='button';view.disabled=previewBusy;
      if(preparing){const spinner=el('span',null,'theme-preview-spinner');spinner.setAttribute('aria-hidden','true');view.prepend(spinner);view.setAttribute('aria-busy','true');}
      view.setAttribute('aria-label',`${preparing?"Preparing preview for":"Preview"} ${theme.name}`);view.addEventListener('click',()=>preview(theme));
      const pick=el('button',chosen?'Selected':'Choose','button');pick.type='button';pick.disabled=chosen||previewBusy;
      pick.setAttribute('aria-label',`Choose ${theme.name}`);
      pick.addEventListener('click',()=>{
        // Only existing installed options may enter the settings form.
        if(![...select.options].some(o=>o.value===theme.id))return;
        if(requiresShop && theme.supportsShop!==true){
          if(!confirmMissingShop(theme.name)){status.textContent='Theme choice cancelled. Your current choice is kept.';return;}
          form.dataset.shopWarningChoice=choiceKey(theme.id);
        }else delete form.dataset.shopWarningChoice;
        select.value=theme.id;select.dispatchEvent(new Event('change',{bubbles:true}));sync();close();
      });
      actions.append(view,pick);body.appendChild(actions);card.appendChild(body);grid.appendChild(card);
    }
    if(!visible.length)grid.appendChild(el('p',themes.length?'No themes match your search.':'No installed themes found.'));
  }
  search.addEventListener('input',render);
  launch.addEventListener('click',async()=>{
    const request=++generation;
    search.value='';themes=[];grid.replaceChildren();status.textContent='Loading installed themes…';
    dialog.showModal();search.focus();
    try{
      const data=await api('/api.php?action=themes&projectId='+encodeURIComponent(state?.selected?.id||''));
      if(request!==generation)return;
      requiresShop=data.projectRequirements?.shop===true;
      themes=Array.isArray(data.themes)?data.themes.filter(t=>t&&typeof t.id==='string'&&typeof t.name==='string'):[];
      // A project-specific current theme remains visible for that project only.
      if(select.value&&!themes.some(t=>t.id===select.value))themes.unshift({id:select.value,name:current.textContent,description:'Current project-specific theme.'});
      status.textContent='';render();
    }catch(e){if(request===generation)status.textContent=`Could not load themes: ${e.message}. Close and try again.`;}
  });
})();
