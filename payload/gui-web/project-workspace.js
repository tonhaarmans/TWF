(() => {
  'use strict';
  const modal=document.getElementById('projectSettingsModal');
  const form=document.getElementById('projectSettingsForm');
  const sections=[...form.querySelector('.settings-accordions').children];
  const nav=document.createElement('nav');nav.className='workspace-nav';nav.setAttribute('aria-label','Project sections');
  const content=document.createElement('div');content.className='workspace-content';
  const shell=document.createElement('div');shell.className='workspace-shell';shell.append(nav,content);
  form.querySelector('.settings-accordions').replaceWith(shell);
  const definitions=[
    ['overview','Overview','Your project at a glance. Choose what you want to work on.',[]],
    ['content','Pages & content','Manage your pages and menu, or update your original source.',[1]],
    ['media','Media','Choose a main image and create a gallery on the page you want.',[3,2]],
    ['website','Website settings','Manage your website identity, language and public footer.',[6]],
    ['appearance','Theme','Choose your theme and configure its visual appearance.',[4]],
    ['features','Website features','Configure optional website functionality and content protection.',[5]],
    ['settings','Settings','Manage source paths, project copies, reset or removal.',[8,9,10,11]]
  ];
  // Keep website title and Factory label together to avoid two identity screens.
  const identity=sections[0].querySelector('.settings-accordion-body');
  const publicIdentity=document.createElement('section');publicIdentity.className='workspace-section';
  publicIdentity.innerHTML='<h3>Website identity</h3><p>Set the title visitors see. The project label identifies this website in the Factory.</p>';
  const fields=document.createElement('div');fields.className='form-grid';
  [...identity.children].forEach(el=>fields.append(el));publicIdentity.append(fields);
  let active='overview';
  const panels=new Map();
  function select(id,focus=false){
    active=id;modal.dataset.workspaceSection=id;
    if(id==='appearance'){sections[4].open=true;syncWow();}
    for(const [key,panel] of panels)panel.hidden=key!==id;
    for(const button of nav.children){button.setAttribute('aria-current',button.dataset.section===id?'page':'false');}
    content.scrollTop=0;
    if(focus)panels.get(id).querySelector('h3').focus();
    updateFooter();
  }
  function shortcut(label,section){const b=document.createElement('button');b.type='button';b.className='workspace-task';b.textContent=label;b.onclick=()=>select(section,true);return b;}
  function action(label,target){const b=shortcut(label,'overview');b.onclick=()=>{closeProjectSettings();if(modal.hidden)document.getElementById(target)?.click();};return b;}
  for(const [id,label,description,indexes] of definitions){
    const button=document.createElement('button');button.type='button';button.textContent=label;button.dataset.section=id;button.onclick=()=>select(id,true);nav.append(button);
    const panel=document.createElement('section');panel.className='workspace-panel';panel.dataset.section=id;panel.innerHTML='<h3 tabindex="-1"></h3><p class="workspace-intro"></p>';panel.querySelector('h3').textContent=label;panel.querySelector('p').textContent=description;
    for(const index of indexes){const section=sections[index];section.open=!['Reset project','Delete project'].includes(section.querySelector('strong').textContent);panel.append(section);}
    if(id==='website')panel.insertBefore(publicIdentity,panel.children[2]);
    if(id==='overview'){
      const info=document.createElement('dl');info.id='workspaceProjectInfo';panel.append(info);
      const tasks=document.createElement('div');tasks.className='workspace-tasks';tasks.append(shortcut('Update your content','content'),shortcut('Manage images & gallery','media'),shortcut('Choose your theme','appearance'),shortcut('Website settings','website'),shortcut('Website features','features'));panel.append(tasks);
    }
    panels.set(id,panel);content.append(panel);
  }
  // Move the existing fields, not copies: one form and one save path remain.
  const website=panels.get('website'),features=panels.get('features'),appearance=panels.get('appearance');
  const language=document.createElement('section');language.className='workspace-section';
  language.innerHTML='<h3>Website language</h3><div class="form-grid"></div>';
  for(const id of ['projectSettingsWebsiteLanguage','projectSettingsMultilingual'])language.lastElementChild.append(document.getElementById(id).closest('.field'));
  publicIdentity.after(language);
  const featurePanel=document.getElementById('twfWebsiteFeatures');
  featurePanel.className='workspace-section';featurePanel.querySelector('h3').textContent='Site search';features.insertBefore(featurePanel,features.children[2]);
  const mediaLink=document.createElement('section');mediaLink.className='workspace-section';mediaLink.innerHTML='<h3>Reading and media</h3><p>Reading tools and reading time are provided by the selected theme and build engine. Gallery editing is available in Media.</p>';
  mediaLink.append(shortcut('Manage photo galleries','media'));features.append(mediaLink);
  const wow=document.getElementById('projectSettingsWowSimple').closest('.field');
  const wowPanel=document.createElement('section');wowPanel.className='workspace-section';wowPanel.append(wow);appearance.append(wowPanel);
  const syncWow=()=>{wowPanel.hidden=!['wow','wow3'].includes(document.getElementById('projectSettingsTheme').value);};
  document.getElementById('projectSettingsTheme').addEventListener('change',syncWow);
  const themeOptions=sections[4].querySelector('.theme-gallery-details');themeOptions.open=true;
  // Keep theme media controls in the existing Media workspace.
  const themeImages=document.getElementById('projectThemeMedia');
  panels.get('media').insertBefore(themeImages,document.getElementById('documentHeroPanel'));
  // Hide the unimplemented analytics placeholder rather than offering an empty destination.
  sections[7].remove();
  const save=document.getElementById('projectSettingsSave');save.textContent='Save changes';save.hidden=false;save.disabled=true;
  let dirty=false;
  function updateFooter(){save.disabled=!dirty;document.getElementById('projectSettingsMessage').textContent=dirty?'Unsaved settings — Save changes to apply them.':'';}
  form.addEventListener('input',e=>{
    if(e.target.id==='projectSettingsDocumentLanguage')return;
    if(e.target.closest('#projectPagesPanel, #projectMediaPanel, #photoGalleryPanel, #documentHeroPanel, #projectFaviconPanel, #resetProjectReviewPanel'))return;
    if(e.target.matches('input:not([readonly]),select,textarea')){dirty=true;updateFooter();}
  });
  form.addEventListener('change',e=>{if(e.target.closest('#projectThemeCapabilities')||e.target.id==='projectSettingsTheme'){dirty=true;updateFooter();}});
  window.addEventListener('project-settings-saved',()=>{dirty=false;save.disabled=true;});
  let heroDirty=false;
  form.addEventListener('change',e=>{if(e.target.closest('#documentHeroPanel'))heroDirty=true;});
  window.addEventListener('main-image-saved',()=>{heroDirty=false;});
  window.tlfWorkspaceSettingsDirty=()=>dirty;
  window.tlfWorkspaceHasUnsaved=()=>dirty||galleryDirty||heroDirty||!!window.tlfFaviconDirty?.()||!!window.tlfMediaDirty?.();
  window.tlfWorkspaceDiscard=()=>{dirty=false;galleryDirty=false;heroDirty=false;window.tlfFaviconDiscard?.();window.tlfMediaDiscard?.();};
  const observer=new MutationObserver(()=>{
    if(modal.hidden)return;
    dirty=false;updateFooter();select('overview');syncWow();
    const info=document.getElementById('workspaceProjectInfo');info.replaceChildren();
    for(const [label,value] of [['Project',state.selected?.name],['Source',state.selected?.source],['Theme',state.selected?.theme]]){const dt=document.createElement('dt');dt.textContent=label;const dd=document.createElement('dd');dd.textContent=value||'—';info.append(dt,dd);}
  });observer.observe(modal,{attributes:true,attributeFilter:['hidden']});
  window.addEventListener('project-workspace-section',e=>{if(panels.has(e.detail))select(e.detail,true);});
  select(active);
})();
