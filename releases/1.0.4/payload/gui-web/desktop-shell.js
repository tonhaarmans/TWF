(() => {
'use strict';
const $id=id=>document.getElementById(id);
const shell=document.querySelector('.app-shell'), rail=shell.querySelector('.rail'), main=shell.querySelector('.workspace');
const original=main.querySelector('.workflow-overview');
const top=document.createElement('header');top.className='desktop-top';top.innerHTML='<div class="desktop-brand"><span class="desktop-mark">TWF</span><strong>TransLucid Web Factory</strong><span id="desktopProjectTitle"></span></div>';
top.append($id('twfAppearanceToggle'));shell.prepend(top);
const menus=document.createElement('nav');menus.className='desktop-menus';menus.setAttribute('aria-label','Application menu');top.after(menus);
const sidebar=document.createElement('nav');sidebar.className='desktop-workflow';sidebar.setAttribute('aria-label','Workspace');sidebar.innerHTML='<div class="rail-section-label">Workspace</div>';rail.querySelector('.rail-nav').before(sidebar);
const hostingPanel=document.querySelector('.tlf-transfer'), hostingHome=document.createComment('hosting home');hostingPanel.before(hostingHome);
const modal=$id('projectSettingsModal'), files=document.querySelector('.tlf-files'); const fileHome=document.createComment('file manager home');files.before(fileHome);let custom='', owner='', busy=false; const currentId=()=>state?.selected?.id||'';
function leave(){if($id('projectSettingsSave')?.textContent==='Saving…'||busy||window.twfPageSavePending||window.TlfTransfer?.context().locked)return false;if(addressOwner===currentId()&&addressInput.value.trim()!==addressSaved&& !confirm('Discard the unsaved website address?'))return false;if(custom==='hosting'){hostingPanel.classList.remove('desktop-direct-hosting');addressPanel.hidden=true;modal.before(addressPanel);hostingHome.after(hostingPanel);}if(!modal.hidden){closeProjectSettings();if(!modal.hidden)return false;}if(custom==='files'){files.classList.remove('desktop-direct-files');fileHome.after(files);}custom='';addressPanel.hidden=true;addressOwner='';main.classList.remove('desktop-custom','desktop-files');return true;}
function enter(name){custom=name;owner=currentId();main.classList.add('desktop-custom');main.classList.toggle('desktop-files',name==='files');main.scrollTop=0;}
main.append(modal);modal.classList.add('desktop-inline');modal.querySelector('[role=dialog]')?.removeAttribute('aria-modal');
new MutationObserver(()=>{if(modal.hidden&&custom&&custom!=='files'&&custom!=='hosting'){custom='';addressOwner='';main.classList.remove('desktop-custom');}else if(!modal.hidden&&!custom){enter('overview');}}).observe(modal,{attributes:true,attributeFilter:['hidden']});
window.addEventListener('project-workspace-section',e=>{if(!modal.hidden){custom=e.detail;}});
files.querySelector('.files-review-publish').addEventListener('click',()=>{if(window.TlfTransfer?.context().connectionVerified&&window.TlfTransfer?.context().publishCurrent)stage('publish');},true);
const addressPanel=document.createElement('section');addressPanel.className='hosting-address-panel';addressPanel.hidden=true;addressPanel.innerHTML='<h3>Public website address</h3><p>Optional for local development. Set the final HTTPS address before building to avoid repeating Preview.</p><form><label for="hostingPublicUrl">Public website URL</label><div class="hosting-address-row"><input id="hostingPublicUrl" type="url" required placeholder="https://example.com/"><button class="button primary" type="submit">Save address</button></div><p role="status"></p></form>';hostingPanel.prepend(addressPanel);
const addressInput=addressPanel.querySelector('input'),addressStatus=addressPanel.querySelector('[role=status]');
let addressOwner='',addressSaved='';
function syncAddress(p){
 const visible=!!p&&(custom==='hosting'||(custom==='website'&&!modal.hidden));
 addressPanel.hidden=!visible;
 if(!visible)return;
 const saved=p.publicUrl||'';
 if(addressOwner!==p.id||(!busy&&addressInput.value.trim()===addressSaved&&saved!==addressSaved)){
  addressOwner=p.id;addressSaved=saved;addressInput.value=saved;addressStatus.textContent='';showAddressNext(false);
 }
 const locked=busy||!!window.TlfTransfer?.context().locked||p.buildStatus==='building'||!!window.twfPageSavePending;
 addressInput.disabled=locked;
 const unsaved=!!window.tlfWorkspaceHasUnsaved?.();
 addressPanel.querySelector('form button').disabled=locked||addressInput.value.trim()===addressSaved||unsaved;
 addressPanel.querySelector('form button').title=unsaved?'Save or discard the other website settings first.':'';
}
addressInput.addEventListener('input',()=>syncAddress(state?.selected));
modal.before(addressPanel);
const addressNext=document.createElement('button');addressNext.type='button';addressNext.className='button primary';addressNext.textContent='Next: Check website ▸';addressNext.hidden=true;addressNext.style.display='none';addressStatus.after(addressNext);addressNext.onclick=()=>stage('preflight');
function showAddressNext(show){addressNext.hidden=!show;addressNext.style.display=show?'':'none';}
addressPanel.querySelector('form').onsubmit=async e=>{e.preventDefault();const p=state?.selected;if(!p||busy||window.TlfTransfer?.context().locked||window.tlfWorkspaceHasUnsaved?.()||p.buildStatus==='building')return;const button=addressPanel.querySelector('button');busy=true;button.disabled=true;showAddressNext(false);window.twfAddressSavePending=true;++twfAddressEpoch;try{const result=await api('/api.php?action=save-public-url',{method:'POST',body:JSON.stringify({projectId:p.id,publicUrl:addressInput.value.trim()})});await refresh(true);if(currentId()!==p.id)return;addressSaved=result.publicUrl;addressInput.value=addressSaved;addressStatus.textContent='Address saved. Check, build and preview before publishing.';showAddressNext(true);}catch(err){addressStatus.textContent=err.message;}finally{++twfAddressEpoch;window.twfAddressSavePending=false;busy=false;button.disabled=false;window.TwfAddressPreview?.settled(p.id);}};
function showHosting(){if(!currentId()||!leave())return;enter('hosting');main.append(hostingPanel);hostingPanel.prepend(addressPanel);hostingPanel.classList.add('desktop-direct-hosting');syncAddress(state.selected);main.scrollTop=0;}
window.addEventListener('twf-hosting-ready',e=>{if(custom==='hosting'&&e.detail.projectId===currentId()&&window.TlfTransfer?.context().connectionVerified&&addressInput.value.trim()===addressSaved)showFiles();});
window.addEventListener('twf-show-files',showFiles);
function showFiles(){if(!currentId()||!leave())return;enter('files');main.append(files);files.classList.add('desktop-direct-files');main.scrollTop=0;if(window.TlfTransfer?.context().connectionVerified)window.dispatchEvent(new CustomEvent('tlf-files-open'));}
const choices=rail.querySelector('.project-create-choices'),launcher=choices?.previousElementSibling;if(choices&&launcher)rail.querySelector('#projects').after(launcher,choices);else rail.querySelector('#projects').after($id('newProjectBtn'));
rail.addEventListener('click',e=>{if(e.target.closest('.project-item,#newProjectBtn,.project-create-choices button')&&!leave()){e.preventDefault();e.stopImmediatePropagation();}},true);
const click=id=>{const el=$id(id);if(el&&!el.disabled)el.click();};
function stage(key){const n=original.querySelector(`[data-stage="${key}"]`);if(n?.getAttribute('aria-disabled')!=='false'||!leave())return;window.TwfWorkspace.select(key);main.scrollTop=0;}
function runStage(key,id){const n=original.querySelector(`[data-stage="${key}"]`);if(n?.getAttribute('aria-disabled')!=='false'||$id(id)?.disabled||!leave())return;window.TwfWorkspace.select(key);main.scrollTop=0;click(id);}
async function settings(section){if(!state?.selected||!leave())return;enter(section);busy=true;try{await openProjectSettings();if(!modal.hidden)window.dispatchEvent(new CustomEvent('project-workspace-section',{detail:section}));}finally{busy=false;main.scrollTop=0;if(modal.hidden){custom='';main.classList.remove('desktop-custom');}}}
async function runBuild(){
 const p=state?.selected;
 if(!p||busy||window.TlfTransfer?.context().locked||!sourceWorkflowDone(p)||$id('buildBtn').disabled||window.tlfWorkspaceHasUnsaved?.()||window.twfPageSavePending||!leave())return;
 const id=p.id;busy=true;
 try{
  if(p.preflightStatus!=='success'){
   window.TwfWorkspace.select('preflight');main.scrollTop=0;
   await $id('preflightBtn').onclick();
   if(state?.selected?.id!==id||state.selected.preflightStatus!=='success')return;
  }
  if(state?.selected?.id!==id||$id('buildBtn').disabled)return;
  window.TwfWorkspace.select('build');main.scrollTop=0;
  await $id('buildBtn').onclick();
 }finally{busy=false;update();}
}
const importNext=[];
for(const target of [$id('sourcePhase').querySelector('.source-card')||$id('sourcePhase'),$id('preflightCard')]){
 const actions=document.createElement('div');actions.className='actions twf-source-next';actions.hidden=true;
 const theme=document.createElement('button');theme.type='button';theme.className='button secondary';theme.textContent='Theme settings';theme.onclick=()=>settings('appearance');
 const build=document.createElement('button');build.type='button';build.className='button primary';build.textContent='Build website';build.onclick=runBuild;
 actions.append(theme,build);target.append(actions);importNext.push({actions,build,theme});
}
const settingsBuild=document.createElement('button');settingsBuild.type='button';settingsBuild.id='settingsBuild';settingsBuild.className='button primary';settingsBuild.textContent='Build';settingsBuild.disabled=true;$id('projectSettingsSave').after(settingsBuild);settingsBuild.onclick=runBuild;
$id('desktopEditPages').onclick=()=>focusSetting('content','pageNew');
const entries=[['Overview','⌂',()=>settings('overview')],['Website settings','⚙',()=>settings('website')],['Content source','▤',()=>stage('source'),'source'],['Pages & content','▤',()=>settings('content')],['Check website','✓',()=>runStage('preflight','preflightBtn'),'preflight'],['Theme','◇',()=>settings('appearance')],['Website features','⊞',()=>settings('features')],['Build','⚒',runBuild,'build'],['Preview','▷',()=>runStage('preview','previewBtn'),'preview'],['Publish','↗',()=>stage('publish'),'publish'],['Media','▧',()=>settings('media')],['File Manager','▤',showFiles],['Hosting','◇',showHosting],['Settings','⚙',()=>settings('settings')]];
for(const [label,icon,action,key] of entries){const b=document.createElement('button');b.type='button';b.className='rail-link desktop-nav-item';b.textContent=icon+'  '+label;if(key)b.dataset.desktopStage=key;else b.dataset.customSection=({'Overview':'overview','Website settings':'website','Pages & content':'content','Website features':'features','Theme':'appearance','Media':'media','File Manager':'files','Hosting':'hosting','Settings':'settings'})[label];b.onclick=action;sidebar.append(b);}
// Preview shortcuts reuse the same guarded navigation as the Workspace rail.
const previewContinue=document.createElement('section');
previewContinue.className='preview-continue stage-card';
previewContinue.setAttribute('aria-labelledby','previewContinueTitle');
previewContinue.innerHTML='<h3 id="previewContinueTitle">Continue working on your website</h3><p class="preview-continue-intro">Your website is built. You can now add content and refine its appearance and features.</p>';
for(const [label,description,action] of [
 ['Website content','Add or edit pages, articles, text and images.',()=>stage('source')],
 ['Theme settings','Customize the layout, typography, colours and features of your website.',()=>settings('appearance')],
 ['Media','Manage images, galleries and other media.',()=>settings('media')]
]){
 const button=document.createElement('button');button.type='button';button.className='preview-continue-link';
 const text=document.createElement('span'),title=document.createElement('strong'),detail=document.createElement('span'),arrow=document.createElement('span');
 title.textContent=label;detail.textContent=description;detail.className='preview-continue-detail';text.append(title,detail);
 arrow.textContent='›';arrow.setAttribute('aria-hidden','true');button.append(text,arrow);button.onclick=action;previewContinue.append(button);
}
$id('previewCard').after(previewContinue);
let demoBusy=false;
function openDemoWebsite(){
 if(demoBusy||window.twfPageSavePending||window.tlfWorkspaceHasUnsaved?.()||window.TlfTransfer?.context().locked||!leave())return;
 const dialog=document.createElement('dialog');dialog.className='modal-card';dialog.style.cssText='width:min(480px,90vw);max-height:85vh;overflow:auto;background:var(--panel,#303234);color:inherit;border:1px solid #777;border-radius:8px;padding:24px';
 const heading=document.createElement('h2');heading.textContent='Open demo website';dialog.setAttribute('aria-label',heading.textContent);
 const intro=document.createElement('p');intro.textContent='Choose an editable demo. A new copy is created; existing websites are never replaced.';
 const select=document.createElement('select');select.setAttribute('aria-label','Demo website');select.style.width='100%';
 for(const [id,name] of [['open-space','Default — Open Space'],['field-notes-magazine','Atlas — Field Notes Magazine'],['wanderlust','Beautiful Jekyll — Wanderlust'],['studio-forma','Blowfish — Studio Forma'],['field-guide','Docsy — Field Guide'],['arqvista','Modern Business — ArqVista'],['the-quiet-observer','Paper — The Quiet Observer'],['forma-and-field','Shop — Forma & Field']]){const opt=document.createElement('option');opt.value=id;opt.textContent=name;select.append(opt);}
 const msg=document.createElement('p');msg.setAttribute('role','status');
 const actions=document.createElement('div');actions.className='modal-actions';const cancel=document.createElement('button');cancel.className='button secondary';cancel.textContent='Cancel';cancel.onclick=()=>dialog.close();const go=document.createElement('button');go.className='button primary';go.textContent='Open demo';actions.append(cancel,go);
 go.onclick=async()=>{if(demoBusy)return;demoBusy=true;go.disabled=cancel.disabled=select.disabled=true;msg.textContent='Creating demo…';try{await api('/api.php?action=open-demo-website',{method:'POST',body:JSON.stringify({demo:select.value})});await refresh();dialog.close();showToast('Demo website created.');}catch(e){msg.textContent=e.message;}finally{demoBusy=false;go.disabled=cancel.disabled=select.disabled=false;}};
 dialog.addEventListener('cancel',e=>{if(demoBusy)e.preventDefault();});dialog.addEventListener('close',()=>dialog.remove());dialog.append(heading,intro,select,msg,actions);document.body.append(dialog);dialog.showModal();
}
const menuDefs=[['File',[['New website',()=>click('firstWebsiteBtn'),false],['Open demo website…',openDemoWebsite,false],['Open project folder',()=>click('openFolder'),true]]],['Project',[['Overview',()=>settings('overview'),true],['Website settings',()=>settings('website'),true],['Content source',()=>stage('source'),true],['Pages & content',()=>settings('content'),true],['Theme',()=>settings('appearance'),true],['Website features',()=>settings('features'),true],['Media',()=>settings('media'),true],['File Manager',showFiles,true],['Hosting',showHosting,true],['Settings',()=>settings('settings'),true]]],['View',[['Toggle Light / Dark',()=>click('twfAppearanceToggle'),false],['Toggle Project Inspector',()=>shell.classList.toggle('desktop-inspector-hidden'),false]]],['Tools',[['Graph Inspector',()=>click('graphInspectorBtn'),true],['Forms',()=>click('formsBtn'),true],['Migrator',()=>click('migratorBtn'),false]]],['Help',[['Documentation',()=>click('userGuideLink'),false],['Check for Updates',()=>click('checkTlfUpdates'),false],['Acknowledgements',()=>click('acknowledgementsLink'),false],['What’s new',()=>window.open('release-notes.html','_blank'),false],['About',()=>click('aboutTlfLink'),false]]]];
// Use the existing new-project dialog for the menu, regardless of current project.
menuDefs[0][1][0][1]=()=>{if(leave())openNewProject('blank');};
for(const [label,items] of menuDefs){const d=document.createElement('details');const s=document.createElement('summary');s.textContent=label;d.append(s);const panel=document.createElement('div');panel.className='desktop-menu-panel';for(const [name,fn,needsProject] of items){const b=document.createElement('button');b.type='button';b.textContent=name;if(needsProject)b.dataset.needsProject='true';b.onclick=()=>{d.open=false;fn();};panel.append(b);}d.append(panel);menus.append(d);d.addEventListener('toggle',()=>{if(d.open)for(const other of menus.children)if(other!==d)other.open=false;});}
document.addEventListener('click',e=>{if(!menus.contains(e.target))for(const d of menus.children)d.open=false;});document.addEventListener('keydown',e=>{if(e.key==='Escape')for(const d of menus.children)d.open=false;});
const inspector=document.createElement('aside');inspector.className='desktop-inspector';inspector.innerHTML='<div class="rail-section-label">Project Inspector</div><dl></dl><div class="rail-section-label">Status</div><p id="desktopHosting"></p>';main.after(inspector);
const previewTile=document.createElement('button');previewTile.type='button';previewTile.className='inspector-preview-tile';previewTile.setAttribute('aria-label','Open website preview');
const previewFrame=document.createElement('iframe');previewFrame.title='Website preview';previewFrame.setAttribute('sandbox','');previewFrame.tabIndex=-1;previewFrame.hidden=true;
const previewImage=document.createElement('img');previewImage.alt='Theme example';previewImage.hidden=true;
const previewLabel=document.createElement('span');previewLabel.textContent='Build your website to preview';previewTile.append(previewFrame,previewImage,previewLabel);inspector.querySelector('dl').before(previewTile);
const previewPlaceholder=document.createElement('div');previewPlaceholder.className='inspector-preview-placeholder';previewPlaceholder.setAttribute('aria-hidden','true');previewPlaceholder.innerHTML='<svg viewBox="0 0 240 150" xmlns="http://www.w3.org/2000/svg"><rect width="240" height="150" fill="#eae8df"/><g fill="#777" opacity=".55"><rect x="12" y="14" width="85" height="9" rx="2"/><rect x="12" y="31" width="27" height="4"/><rect x="47" y="31" width="27" height="4"/><rect x="82" y="31" width="27" height="4"/><rect x="12" y="49" width="216" height="47" rx="2"/><rect x="12" y="107" width="102" height="27" rx="2"/><rect x="126" y="107" width="102" height="27" rx="2"/></g></svg>';previewTile.insertBefore(previewPlaceholder,previewLabel);
let inspectorKey=null, inspectorLast=0, inspectorRequest=0, inspectorUrl='', inspectorPending=false;
new ResizeObserver(()=>{const w=previewTile.clientWidth;if(w){const scale=w/1200;previewFrame.style.transform='scale('+scale+')';previewFrame.style.marginBottom=(750*scale-750)+'px';}}).observe(previewTile);
// Opening the saved website is not approval of the current build.
previewTile.onclick=()=>{if(inspectorUrl)window.open(inspectorUrl,'_blank');};
function inspectorLocalTime(date){
 return date&&!Number.isNaN(date.getTime())?date.toLocaleString(undefined,{year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false}):'';
}
function inspectorBuildText(p){
 const labels={cancelled:'Cancelled',success:'Successful',failed:'Failed',existing:'Existing build',stale:'Build again required'};
 const label=labels[p.buildStatus];
 const stamp=p.buildStamp?inspectorLocalTime(new Date(Number(p.buildStamp)*1000)):'';
 return label&&stamp?label+' - '+stamp:p.buildText;
}
function updateInspectorPreview(p){
 const key=p?JSON.stringify([p.id,p.theme,p.buildStatus,p.buildToken,p.buildStamp,p.previewCurrent,p.savedPreviewAvailable]):'';
 const now=Date.now();if(key===inspectorKey&&(inspectorPending||now-inspectorLast<3000))return;
 const changed=key!==inspectorKey;inspectorKey=key;inspectorLast=now;const request=++inspectorRequest;inspectorPending=false;
 previewImage.hidden=true;
 const fallback=(message)=>{previewFrame.hidden=true;previewFrame.removeAttribute('src');inspectorUrl='';previewPlaceholder.hidden=false;previewTile.disabled=true;previewLabel.textContent=message;};
 if(changed)fallback(p?.savedPreviewAvailable?'Restoring last website…':p?'No preview available':'No website selected');
 if(!p||!p.savedPreviewAvailable){fallback(p?'No preview available':'No website selected');return;}
 if(p.buildStatus==='building'){fallback('Build in progress · Restoring preview afterwards');return;}
 inspectorPending=true;
 fetch('api.php?action=inspector-preview&projectId='+encodeURIComponent(p.id),{cache:'no-store'}).then(r=>r.json()).then(r=>{
  if(request!==inspectorRequest||currentId()!==p.id)return;
  const date=r.builtAt?new Date(r.builtAt):null;
  const local=inspectorLocalTime(date);
  const when=local?' · '+local:'';
  const status=r.status==='current'?'Current preview':'Preview may be outdated';
  previewTile.classList.toggle('inspector-preview-dim',false);
  if(r.url&&/^http:\/\/127\.0\.0\.1:\d+\/$/.test(r.url)){
   const url=r.url+'?inspector='+encodeURIComponent(r.key||p.buildToken||p.buildStatus);
   if(inspectorUrl!==url){previewFrame.src=url;inspectorUrl=url;}
   previewFrame.hidden=false;previewPlaceholder.hidden=true;previewTile.disabled=false;
   previewLabel.textContent=status+when;
  }else fallback(r.available?'Saved preview unavailable · Retrying'+when:'No preview available');
 }).catch(()=>{if(request===inspectorRequest)fallback('Saved preview unavailable · Retrying');}).finally(()=>{if(request===inspectorRequest)inspectorPending=false;});
}

function publishSettings(kind){if(kind==='hosting'){showHosting();return;}if(!leave())return;const n=original.querySelector('[data-stage="publish"]');if(n?.getAttribute('aria-disabled')!=='false'){const first=[...original.querySelectorAll('[data-stage]')].filter(x=>x.getAttribute('aria-disabled')==='false').pop();first?.click();main.scrollTop=0;const notice=document.createElement('p');notice.className='desktop-route-notice';notice.setAttribute('role','status');notice.textContent='Complete the required website checks, build and preview before publishing.';crumb.after(notice);setTimeout(()=>notice.remove(),9000);return;}window.dispatchEvent(new CustomEvent('twf-open-publish-settings',{detail:kind}));}
window.addEventListener('twf-request-hosting',()=>publishSettings('hosting'));
window.addEventListener('twf-request-publish',()=>publishSettings('package'));
async function showAddress(){await settings('website');syncAddress(state?.selected);if(!addressPanel.hidden)addressInput.focus();}
window.addEventListener('twf-request-address',showAddress);
const fields=['Project name' ,'Content source','Theme','Website language','Website URL','Last build'];const values=fields.map(label=>{const dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=label;inspector.querySelector('dl').append(dt,dd);const b=document.createElement('button');b.type='button';b.className='inspector-value';b.setAttribute('aria-label','Open '+label+' settings');dd.append(b);return b;});
async function focusSetting(section,id){await settings(section);if(modal.hidden)return;const el=$id(id);if(!el)return;el.closest('details')?.setAttribute('open','');el.scrollIntoView({block:'nearest'});el.focus({preventScroll:true});}
const inspectorActions=[()=>focusSetting('website','projectSettingsName'),()=>stage('source'),()=>settings('appearance'),()=>focusSetting('website','projectSettingsWebsiteLanguage'),showAddress,()=>runStage('build','buildBtn')];
values.forEach((b,i)=>{b.onclick=inspectorActions[i];b.title='Open '+fields[i];});
const hostingButton=document.createElement('button');hostingButton.type='button';hostingButton.className='inspector-value';hostingButton.onclick=()=>publishSettings('hosting');$id('desktopHosting').append(hostingButton);
const toggle=document.createElement('button');toggle.type='button';toggle.className='button secondary inspector-toggle';toggle.textContent='Inspector';toggle.onclick=()=>{shell.classList.toggle('desktop-inspector-hidden');toggle.setAttribute('aria-pressed',String(!shell.classList.contains('desktop-inspector-hidden')));};toggle.setAttribute('aria-pressed','true');
const crumb=document.createElement('div');crumb.className='desktop-crumb';crumb.innerHTML='<span></span><div></div>';main.prepend(crumb);for(const [label,key] of [['▷ Preview','preview'],['Publish ↗','publish']]){const b=document.createElement('button');b.type='button';b.className='button secondary';b.textContent=label;b.dataset.desktopStage=key;b.onclick=()=>key==='preview'?runStage('preview','previewBtn'):stage(key);crumb.lastElementChild.append(b);}
crumb.lastElementChild.append(toggle);
function put(el,value){value=String(value??'—');if(el.textContent!==value)el.textContent=value;}
function update(){const p=typeof state!=='undefined'?state?.selected:null;put($id('desktopProjectTitle'),p?' / '+p.name:'');menus.querySelectorAll('[data-needs-project]').forEach(b=>b.disabled=!p);if(custom&&custom!=='files'&&custom!=='hosting'&&!modal.hidden&&modal.dataset.workspaceSection)custom=modal.dataset.workspaceSection;if(custom&&owner!==currentId()&&!busy)leave();syncAddress(p);updateInspectorPreview(p);settingsBuild.disabled=!p||busy||!!window.tlfWorkspaceHasUnsaved?.()||$id('projectSettingsSave').textContent==='Saving…'||!sourceWorkflowDone(p)||window.twfPageSavePending||!!window.TlfTransfer?.context().locked||$id('buildBtn').disabled||p.buildStatus==='success'; for(const [i,n] of importNext.entries()){n.actions.hidden=!p||!sourceWorkflowDone(p)||(i===1&&p.preflightStatus!=='success');n.build.disabled=busy||!p||$id('buildBtn').disabled;n.theme.disabled=busy;} if(!p){values.forEach(b=>{put(b,'—');b.disabled=true;});put(hostingButton,'No website selected');hostingButton.disabled=true;return;}values.forEach(b=>b.disabled=false);hostingButton.disabled=false;
const lang=p.websiteLanguage==='nl'?'Nederlands':p.websiteLanguage==='en'?'English':p.websiteLanguage||'—';[p.name,p.source==='graph.json'?'Internal website content':p.source,p.theme,lang+(p.multilingualEnabled?' · Multilingual':''),p.publicUrl||'Not set',inspectorBuildText(p)].forEach((v,i)=>put(values[i],v));
const active=original.querySelector('[aria-current=step]');put(crumb.firstElementChild,p.name+' / '+(custom?({overview:'Overview',content:'Pages & content',website:'Website settings',features:'Website features',appearance:'Theme',media:'Media',settings:'Settings',files:'File Manager',hosting:'Hosting'}[custom]||custom):active?.dataset.stage==='source'?'Content source':(active?.querySelector('b')?.textContent||'Workspace')));const ctx=window.TlfTransfer?.context();put(hostingButton,ctx?.projectId===p.id&&ctx?.connectionVerified?'● Hosting connection verified':ctx?.projectId===p.id&&ctx?.hostingConfigured?'○ Hosting not verified':'○ Hosting not configured');
shell.querySelectorAll('[data-desktop-stage]').forEach(b=>{const node=original.querySelector(`[data-stage="${b.dataset.desktopStage}"]`);b.disabled=busy|| (b.dataset.desktopStage==='build'?(!sourceWorkflowDone(p)||$id('buildBtn').disabled||!!window.twfPageSavePending||!!window.TlfTransfer?.context().locked):node?.getAttribute('aria-disabled')!=='false')||(b.dataset.desktopStage==='preview'&&$id('previewBtn').disabled);b.classList.toggle('desktop-active',!custom&&node===active);if(!custom&&node===active)b.setAttribute('aria-current','step');else b.removeAttribute('aria-current');});sidebar.querySelectorAll('[data-custom-section]').forEach(b=>b.classList.toggle('desktop-active',b.dataset.customSection===custom));}
update();setInterval(update,250);
if(window.chrome?.webview){const notify=()=>window.chrome.webview.postMessage('twf-appearance:'+document.documentElement.dataset.twfAppearance);new MutationObserver(notify).observe(document.documentElement,{attributes:true,attributeFilter:['data-twf-appearance']});notify();window.chrome.webview.addEventListener('message',e=>{if(e.data==='twf-native-caption')document.documentElement.classList.add('twf-native-caption');});}
})();
