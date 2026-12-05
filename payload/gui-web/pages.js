(() => {
 'use strict';
 const quick=$('standardSiteBtn');quick.onclick=async()=>{quick.disabled=true;try{showToast('Creating your Default Light website…');const out=await api('api.php?action=create-project',{method:'POST',body:JSON.stringify({preset:'standard'})});await refresh();await openProjectSettings();showToast('Standard website created with Default Light. Edit About and Contact under Content → Pages.');}catch(e){showToast(e.message);}finally{quick.disabled=false;}};
 const source=document.getElementById('projectSettingsSource').closest('details');
 const panel=document.createElement('section');panel.id='projectPagesPanel';panel.className='workspace-section';
 panel.innerHTML='<div class="pages-header"><div><h3>Pages and menu</h3><p>Create or edit website pages. You can also add a plain text (.txt) file as a new page. Imported source pages and structural nodes are read-only here.</p></div></div><div class="pages-toolbar"><button id="pageNew" type="button" class="button primary" disabled>New page</button><button id="pageImportText" type="button" class="button secondary" disabled>Add text file</button><input id="pageImportTextInput" type="file" accept=".txt,text/plain" hidden></div><div class="pages-toolbar" role="group" aria-label="Filter pages by language"><span>Language:</span><button id="pageLanguageAll" type="button" class="button primary" aria-pressed="true" disabled>All</button><button id="pageLanguageEn" type="button" class="button secondary" aria-pressed="false" disabled>EN</button><button id="pageLanguageNl" type="button" class="button secondary" aria-pressed="false" disabled>NL</button></div><p id="pageLanguageSummary" role="status" aria-live="polite"></p><p id="pageResult" role="status" aria-live="polite"></p><div class="pages-workspace"><div id="pageTree" class="page-tree"></div><div id="pageEditor" hidden><h4 id="pageEditorTitle">Edit page</h4><label class="field"><span>Page name</span><input id="pageName" maxlength="200"></label><section id="pageTranslations" aria-label="Language and translations" hidden><div class="translation-summary"><strong id="pageCurrentLanguage"></strong><span id="pageTranslationInfo"></span></div><div id="pageTranslationPeers" class="translation-peers"></div><details id="pageTranslationManage"><summary>Manage translations</summary><div class="translation-controls"><div id="pageLanguageControls" class="translation-action-row"><label class="field"><span>Change page language</span><input id="pageTranslationLanguage" maxlength="40" placeholder="en, nl"></label><button id="pageApplyLanguage" type="button" class="button secondary">Set language</button></div><div id="pageLinkControls" class="translation-action-row"><label class="field"><span>Link an existing page</span><select id="pageTranslationTarget"></select></label><button id="pageLinkTranslation" type="button" class="button secondary">Link translation</button></div><div id="pageNoLinkOptions" hidden>No other eligible pages to link.</div><button id="pageUnlinkTranslation" type="button" class="button secondary">Unlink this page</button><p id="pageTranslationWarning"></p></div></details><p id="pageTranslationStatus" role="status" aria-live="polite"></p></section><label class="field" id="pageBodyModeField"><span>Content mode</span><select id="pageBodyMode"></select></label><div id="pageHtmlTabs" class="pages-toolbar" hidden><button id="pageVisualTab" type="button" class="button secondary" aria-pressed="false">Visual</button><button id="pageHtmlTab" type="button" class="button primary" aria-pressed="true">HTML</button><button id="pageDiscardVisual" type="button" class="button secondary" hidden>Discard Visual edits</button></div><div id="pageVisualEditor" hidden></div><label class="field" id="pageSourceField"><span id="pageBodyLabel">Page text</span><textarea id="pageBodyText" rows="7" maxlength="100000" placeholder="Optional plain text"></textarea><small id="pageBodyHelp">Plain text with line breaks. Use Rich text / HTML to edit formatted content.</small></label><label class="field"><span>Menu location</span><select id="pageParent"></select></label><label class="field"><span>Menu order (lower numbers first)</span><input id="pageOrder" type="number" min="0" max="9999" value="100"></label><label class="field"><span>Menu visibility</span><select id="pageVisibility"><option value="yes">Show in menu</option><option value="no">Hide from menu</option></select><small>Hidden pages stay published at their URL. Visible children can still appear in the menu.</small></label><p id="pageUrl"></p><div class="pages-actions"><button id="pageSave" type="button" class="button primary">Save page</button><button id="pageCancel" type="button" class="button secondary">Cancel</button><button id="pageDelete" type="button" class="button danger">Delete page</button></div></div></div>';
 source.before(panel);source.open=false;
 let pages=[],selected=null,dirty=false,busy=false,loadedId=null,loadEpoch=0,initialBody="",bodyMode="plain",rawSource="",draftRaw="",draftText="",visual=false,languageFilter="all",filterProjectId=null;
 const rich=window.TwfRichText?.create($('pageVisualEditor'),()=>{dirty=true;});
 const result=$('pageResult');
 const languageButtons={all:$('pageLanguageAll'),en:$('pageLanguageEn'),nl:$('pageLanguageNl')};
 function matchesLanguage(p){return languageFilter==='all'||(typeof p.language==='string'&&p.language.split('-')[0]===languageFilter);}
 function syncLanguageButtons(enabled){for(const [value,button] of Object.entries(languageButtons)){const active=value===languageFilter;button.className='button '+(active?'primary':'secondary');button.setAttribute?.('aria-pressed',String(active));button.disabled=!enabled;}}
 function languageSummary(){const count=pages.filter(matchesLanguage).length;const filter=languageFilter==='all'?'All':languageFilter.toUpperCase();$('pageLanguageSummary').textContent=filter+' · '+count+' of '+pages.length+' entries'+(selected&&!matchesLanguage(selected)?' · Open page is outside the filter; your draft is kept.':'');}
 for(const [value,button] of Object.entries(languageButtons))button.onclick=()=>{if(!loadedId||busy)return;languageFilter=value;syncLanguageButtons(true);render();};

 let translationToken='',translationPageId=null;
 function groupOf(p){return p?.translationKey?pages.filter(x=>x.translationKey===p.translationKey):p?[p]:[];}
 function labelPage(p){return (p.translationLanguage||'?').toUpperCase()+' · '+p.title+' ('+p.url+')';}
 function mayLink(a,b){
  if(!a?.managed||!b.managed||a.id===b.id||!a.translationLanguage||!b.translationLanguage||a.translationLanguage===b.translationLanguage||(a.translationKey&&a.translationKey===b.translationKey))return false;
  const x=groupOf(a),y=groupOf(b),langs=[...x,...y].map(p=>p.translationLanguage);
  return !(x.length>1&&y.length>1)&&langs.every(Boolean)&&new Set(langs).size===langs.length;
 }
 function showTranslations(){
  const box=$('pageTranslations');box.hidden=!selected;
  const current=selected?.id??null;
  if(current!==translationPageId){$('pageTranslationManage').open=false;$('pageTranslationStatus').textContent='';translationPageId=current;}
  if(!selected)return;
  const langCode=selected.translationLanguage||selected.language||'';
  const langName=({en:'English',nl:'Nederlands'})[langCode]||(langCode?langCode.toUpperCase():'Not assigned');
  $('pageCurrentLanguage').textContent='Language: '+langName+(!selected.translationLanguage&&langCode?' (inherited)':'');
  const group=groupOf(selected),peers=group.filter(p=>p.id!==selected.id);
  $('pageTranslationInfo').textContent=peers.length===1?'1 linked translation':peers.length?peers.length+' linked translations':'No linked translation';
  const list=$('pageTranslationPeers');list.replaceChildren();
  for(const peer of peers){
   const button=document.createElement('button');button.type='button';button.className='button secondary';button.textContent=labelPage(peer)+(peer.managed?'':' — source');button.title='Open linked translation';button.disabled=!peer.managed;button.onclick=()=>choose(peer);list.append(button);
  }
  const lang=$('pageTranslationLanguage');lang.value=selected.translationLanguage||'';lang.disabled=group.length>1;$('pageApplyLanguage').disabled=group.length>1;
  $('pageUnlinkTranslation').disabled=!selected.translationKey;$('pageUnlinkTranslation').hidden=!selected.translationKey;$('pageLanguageControls').hidden=group.length>1;
  const select=$('pageTranslationTarget');select.replaceChildren();
  const empty=document.createElement('option');empty.value='';empty.textContent='Choose a page';select.append(empty);
  for(const p of pages.filter(p=>mayLink(selected,p)).sort((a,b)=>labelPage(a).localeCompare(labelPage(b)))){
   const option=document.createElement('option');option.value=p.id;option.textContent=labelPage(p);select.append(option);
  }
  select.value='';select.disabled=select.options.length<2;$('pageLinkTranslation').disabled=true;$('pageLinkControls').hidden=select.disabled;$('pageNoLinkOptions').hidden=!select.disabled;
  $('pageTranslationWarning').textContent=group.length>1?'Unlink this page before changing its language. Existing navigation jumps are retained.':'Assign a language before linking. Only distinct languages can share a translation group.';
 }
 async function changeTranslation(operation){
  if(busy||!selected||!translationToken||loadedId!==state.selected?.id)return;
  const status=$('pageTranslationStatus');
  const report=message=>{status.textContent=message;result.textContent=message;};
  if(dirty){report('Save or cancel your page edits before changing translation links. Your draft is kept.');return;}
  const page=selected,id=loadedId,lang=$('pageTranslationLanguage').value.trim().toLowerCase(),target=pages.find(p=>p.id===$('pageTranslationTarget').value);
  if(operation==='link'&&(!target||!mayLink(page,target)))return;
  if(operation==='language'&&!/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/.test(lang)){report('Enter a language code, e.g. en or nl.');return;}
  const message=operation==='link'?'Link “'+page.title+'” and “'+target.title+'” as translations?':operation==='unlink'?'Unlink “'+page.title+'” from its translation group? Page content and navigation relations are kept.':'Set the language of “'+page.title+'” to '+lang.toUpperCase()+'?';
  if(!confirm(message))return;
  busy=true;window.twfPageSavePending=true;panel.inert=true;report('Saving translation metadata…');
  try{
   const data=new FormData();data.append('projectId',id);data.append('pageId',page.id);data.append('translationToken',translationToken);data.append('translationOperation',operation);data.append('confirmTranslation','yes');
   if(operation==='link')data.append('targetPageId',target.id);
   if(operation==='language')data.append('language',lang);
   const response=await fetch('api.php?action=pages-translation',{method:'POST',body:data});const out=await galleryResponse(response);
   if(!response.ok||!out.ok)throw Error(out.error||'Could not save translation metadata.');
   if(id!==state.selected?.id)return;
   pages=out.pages;translationToken=out.translationToken;render();choose(pages.find(p=>p.id===page.id));report(out.message);await refresh();
  }catch(e){report(e.message);}finally{busy=false;window.twfPageSavePending=false;panel.inert=false;}
 }
 $('pageTranslationTarget').onchange=()=>{$('pageLinkTranslation').disabled=!$('pageTranslationTarget').value;};
 $('pageApplyLanguage').onclick=()=>changeTranslation('language');
 $('pageLinkTranslation').onclick=()=>changeTranslation('link');
 $('pageUnlinkTranslation').onclick=()=>changeTranslation('unlink');

 function desc(id){const set=new Set([id]);let changed=true;while(changed){changed=false;for(const p of pages)if(set.has(p.parent)&&!set.has(p.id)){set.add(p.id);changed=true;}}return set;}
 function setBodyMode(mode){
  rich?.close();visual=false;bodyMode=mode;
  $('pageHtmlTabs').hidden=mode!=='html'||!rich;$('pageVisualEditor').hidden=true;$('pageSourceField').hidden=false;updateTabs();
  const body=$('pageBodyText'),html=mode==='html',protectedSource=mode==='protected';
  rawSource=html||protectedSource?(selected?.bodySource??''):(selected?.bodyText??'');
  body.readOnly=protectedSource;body.style.width='100%';body.style.minWidth='0';body.style.boxSizing='border-box';body.style.resize='vertical';
  if(html||protectedSource){body.removeAttribute('maxlength');body.rows=16;body.wrap='off';body.style.fontFamily='Consolas, monospace';body.style.whiteSpace='pre';}
  else{body.maxLength=100000;body.rows=7;body.wrap='soft';body.style.fontFamily='';body.style.whiteSpace='';}
  body.value=rawSource.replace(/\r\n?|\n/g,'\n');initialBody=body.value;draftRaw=rawSource;draftText=initialBody;
  $('pageBodyMode').value=mode;
  $('pageBodyLabel').textContent=html?'HTML source':protectedSource?'Existing source (protected)':'Page text';
  $('pageBodyHelp').textContent=html?'Edit the HTML fragment directly. Tags, CSS classes, links and comments are saved as written. Source is not executed here. Maximum 2 MiB per page.':protectedSource?'This format is read-only. Saving page settings retains the original source.':'Plain text with line breaks. Use HTML source to edit markup.';
 }
 function setupBody(page){
  const mode=$('pageBodyMode');mode.replaceChildren();
  const choices=page?[[page.plainEditable,'plain','Plain text'],[page.htmlEditable,'html','Rich text / HTML']]:[[true,'plain','Plain text'],[true,'html','Rich text / HTML']];
  const available=choices.filter(x=>x[0]);if(!available.length)available.push([true,'protected','Protected source']);
  for(const [,value,label] of available){const opt=document.createElement('option');opt.value=value;opt.textContent=label;mode.append(opt);}
  $('pageBodyModeField').hidden=available.length===1;setBodyMode(available[0][1]);
 }
 // A textarea uses LF internally. Preserve original newline bytes outside the
 // edited range, and use the original convention for newly entered lines.
 function editedSource(value){
  if(value===draftText)return draftRaw;
  let prefix=0,suffix=0;
  while(prefix<draftText.length&&prefix<value.length&&draftText[prefix]===value[prefix])prefix++;
  while(suffix<draftText.length-prefix&&suffix<value.length-prefix&&draftText[draftText.length-1-suffix]===value[value.length-1-suffix])suffix++;
  const offsets=[0];let i=0;while(i<draftRaw.length){i+=draftRaw[i]==='\r'&&draftRaw[i+1]==='\n'?2:1;offsets.push(i);}
  const eols=draftRaw.match(/\r\n|\r|\n/g)||[];const eol=eols.length&&eols.every(x=>x===eols[0])?eols[0]:'\n';
  return draftRaw.slice(0,offsets[prefix])+value.slice(prefix,value.length-suffix).replace(/\n/g,eol)+draftRaw.slice(offsets[draftText.length-suffix]);
 }
 function updateTabs(){
  $('pageDiscardVisual').hidden=!visual;
  $('pageVisualTab').className='button '+(visual?'primary':'secondary');$('pageHtmlTab').className='button '+(visual?'secondary':'primary');
  $('pageVisualTab').setAttribute?.('aria-pressed',String(visual));$('pageHtmlTab').setAttribute?.('aria-pressed',String(!visual));
 }
 function commitVisual(){
  if(!visual)return;
  const html=rich.flush();draftRaw=html;const body=$('pageBodyText');body.value=html.replace(/\r\n?|\n/g,'\n');draftText=body.value;
 }
 function showVisual(){
  if(visual||bodyMode!=='html'||!rich)return;
  try{rich.open(editedSource($('pageBodyText').value));visual=true;$('pageVisualEditor').hidden=false;$('pageSourceField').hidden=true;updateTabs();}
  catch(e){result.textContent=e.message;}
 }
 function showHtml(){
  if(!visual)return true;
  try{commitVisual();rich.close();visual=false;$('pageVisualEditor').hidden=true;$('pageSourceField').hidden=false;updateTabs();return true;}
  catch(e){result.textContent=e.message;return false;}
 }
 $('pageVisualTab').onclick=showVisual;$('pageHtmlTab').onclick=showHtml;
 $('pageDiscardVisual').onclick=()=>{if(!visual||!confirm('Discard edits made since entering Visual mode? Your previous HTML draft will be kept.'))return;rich.close();visual=false;$('pageVisualEditor').hidden=true;$('pageSourceField').hidden=false;updateTabs();};
 function htmlPayload(value){
  const bytes=new TextEncoder().encode(value);
  if(bytes.length>2097152)throw Error('HTML source exceeds 2 MiB.');
  let binary='';for(let i=0;i<bytes.length;i+=16384)binary+=String.fromCharCode(...bytes.subarray(i,i+16384));
  return btoa(binary);
 }
 function choose(page){if(dirty&&!confirm('Discard unsaved page changes?'))return false;selected=page;dirty=false;$('pageEditor').hidden=false;$('pageEditorTitle').textContent=page?'Edit page':'New page';$('pageName').value=page?.title||'';setupBody(page);$('pageOrder').value=page?.order??100;$('pageVisibility').value=page?.navigation==='no'?'no':'yes';$('pageDelete').hidden=!page||page.home;$('pageSave').textContent=page?'Save page':'Create page';$('pageUrl').textContent=page?'URL: '+page.url+' — stays unchanged when renamed.':'A unique URL is created from the page name.';
 const parents=$('pageParent');parents.disabled=!!page?.home;parents.replaceChildren();const home=document.createElement('option');home.value='@home';home.textContent='Homepage — main menu';parents.append(home);const forbidden=page?desc(page.id):new Set();for(const p of pages){if(page?.home||p.home||forbidden.has(p.id))continue;const o=document.createElement('option');o.value=p.id;o.textContent=p.title+(p.managed?' — TWF':' — source');parents.append(o);}const parent=pages.find(p=>p.id===page?.parent);parents.value=parent&&!parent.home?parent.id:'@home';$('pageName').focus();languageSummary();showTranslations();return true;}
 function render(){const tree=$('pageTree');tree.replaceChildren();const seen=new Set();const sorted=[...pages].sort((a,b)=>a.order-b.order||a.title.localeCompare(b.title));
 // Traverse the complete tree, even when an ancestor is filtered out.
 // Matching descendants remain visible at the nearest visible level.
 const children=new Map(),ids=new Set(sorted.map(p=>p.id));
 for(const p of sorted){if(!children.has(p.parent))children.set(p.parent,[]);children.get(p.parent).push(p);}
 function branch(p,depth){if(seen.has(p.id))return;seen.add(p.id);const visible=matchesLanguage(p);if(visible){const row=document.createElement('div');row.className='page-tree-row';row.style.paddingInlineStart=(10+Math.min(depth,12)*15)+'px';const b=document.createElement('button');b.type='button';b.className='page-tree-name';b.textContent=p.title;b.disabled=!p.managed;b.onclick=()=>choose(p);row.append(b);const badge=document.createElement('small');badge.textContent=(p.language?p.language.toUpperCase()+' · ':'')+(p.home?(p.managed?'Home · TWF':'Home · source'):(p.managed?'TWF page':'Source')+(p.navigation==='no'?' · hidden':''));row.append(badge);tree.append(row);}for(const child of children.get(p.id)||[])if(!child.home)branch(child,depth+(visible?1:0));}
 for(const p of sorted.filter(p=>p.home||!p.parent||!ids.has(p.parent)))branch(p,0);for(const p of sorted)branch(p,0);
 if(!pages.length)tree.textContent='No pages available. Import a source or create a blank project first.';
 else if(!pages.some(matchesLanguage))tree.textContent='No '+languageFilter.toUpperCase()+' pages. Choose All to see unassigned and other languages.';
 languageSummary();
 }
 function updateGalleryChoices(){for(const id of ['galleryPage','galleryNewPageParent']){const s=$(id),current=s.value;s.replaceChildren();for(const p of [{id:'@home',title:'Homepage'},...pages]){const o=document.createElement('option');o.value=p.id;o.textContent=p.title;s.append(o);}s.value=[...s.options].some(o=>o.value===current)?current:'@home';if(id==='galleryPage'&&galleryDraft&&galleryDraft.page!==s.value){galleryDraft.page=s.value;markGalleryDirty();}}}
 async function load(){if(!state.selected)return;const id=state.selected.id;if(dirty&&loadedId===id)return;if(filterProjectId!==id){languageFilter='all';filterProjectId=id;}syncLanguageButtons(false);$('pageLanguageSummary').textContent='';const epoch=++loadEpoch;loadedId=null;pages=[];$('pageTree').replaceChildren();$('pageNew').disabled=true;$('pageImportText').disabled=true;selected=null;dirty=false;translationToken='';showTranslations();rich?.close();visual=false;$('pageEditor').hidden=true;result.textContent='Loading pages…';try{const out=await api('api.php?action=pages-list&projectId='+encodeURIComponent(id));if(id!==state.selected?.id||epoch!==loadEpoch)return;if(out.htmlEditorVersion!==1||out.languageFilterVersion!==1||out.translationManagerVersion!==1||typeof out.translationToken!=='string'||!out.translationToken||!Array.isArray(out.pages)||out.pages.some(p=>typeof p.language!=='string'||typeof p.translationKey!=='string'||typeof p.translationLanguage!=='string')||out.pages.some(p=>p.managed&&(typeof p.plainEditable!=='boolean'||typeof p.htmlEditable!=='boolean'||typeof p.contentToken!=='string'||!p.contentToken||typeof p.bodySource!=='string')))throw Error('The page editor and server versions do not match. Restart TWF before saving.');pages=out.pages;translationToken=out.translationToken;render();loadedId=id;syncLanguageButtons(true);$('pageNew').disabled=false;$('pageImportText').disabled=false;result.textContent=pages.length+' page and source entries. Rebuild after changing pages.';}catch(e){result.textContent=e.message;}}
 async function save(action){if(busy||!state.selected||loadedId!==state.selected.id)return;const body=$('pageBodyText');let htmlDraft;try{if(action!=='pages-delete'&&bodyMode==='html')htmlDraft=visual?rich.flush():editedSource(body.value);}catch(e){result.textContent=e.message;return;}const changeBody=!!selected&&!body.readOnly&&(bodyMode==='html'?htmlDraft!==rawSource:body.value!==initialBody);const clearBody=changeBody&&(bodyMode==='html'?(htmlDraft??'').trim()==='':body.value.trim()==='')&&initialBody!=='';if(action==='pages-update'&&clearBody&&!confirm('Clear all existing page content? A recovery copy will be saved.'))return;if(action==='pages-delete'&&!confirm('Delete “'+selected.title+'”? Its generated page disappears after the next build.'))return;busy=true;window.twfPageSavePending=true;panel.inert=true;result.textContent='Saving page changes…';const id=state.selected.id;
 try{const data=new FormData();data.append('projectId',id);data.append('pageId',selected?.id||'');data.append('title',$('pageName').value);if(action==='pages-create'||action==='pages-update'){const mode=action==='pages-create'||changeBody?bodyMode:'preserve';data.append('bodyMode',mode);if(action==='pages-update')data.append('contentToken',selected.contentToken??'');if(mode==='plain')data.append('bodyText',body.value);if(mode==='html')data.append('bodyHtmlBase64',htmlPayload(htmlDraft));if(clearBody)data.append('confirmClear','yes');}data.append('parent',$('pageParent').value);data.append('order',$('pageOrder').value);data.append('navigation',$('pageVisibility').value);const response=await fetch('api.php?action='+action,{method:'POST',body:data});const out=await galleryResponse(response);if(!response.ok||!out.ok)throw Error(out.error||'Could not save page.');if(id!==state.selected?.id)return;pages=out.pages;translationToken=out.translationToken;dirty=false;selected=null;showTranslations();rich?.close();visual=false;$('pageEditor').hidden=true;if(action==='pages-create'){languageFilter='all';syncLanguageButtons(true);}render();updateGalleryChoices();result.textContent=out.message;await refresh();}catch(e){result.textContent=e.message;}finally{busy=false;window.twfPageSavePending=false;panel.inert=false;}}
 $('pageBodyMode').onchange=()=>{const next=$('pageBodyMode').value;if(next===bodyMode)return;let changed;try{changed=bodyMode==='html'?(visual?rich.flush():editedSource($('pageBodyText').value))!==rawSource:$('pageBodyText').value!==initialBody;}catch(e){result.textContent=e.message;$('pageBodyMode').value=bodyMode;return;}if(changed&&!confirm('Switching content mode discards unsaved content changes. Continue?')){$('pageBodyMode').value=bodyMode;return;}setBodyMode(next);};
 $('pageImportText').onclick=()=>{const input=$('pageImportTextInput');input.value='';input.click();};
 $('pageImportTextInput').addEventListener('change',async e=>{
  const file=e.target.files?.[0],id=state.selected?.id,epoch=loadEpoch;e.target.value='';
  if(!file||!id||loadedId!==id||busy)return;
  try{
   if(!/\.txt$/i.test(file.name))throw Error('Choose a .txt file.');
   if(file.size>100000)throw Error('Choose a text file of at most 100 KB.');
   const text=new TextDecoder('utf-8',{fatal:true}).decode(await file.arrayBuffer());
   if(text.includes('\0'))throw Error('Choose a plain text (.txt) file.');
   if(id!==state.selected?.id||epoch!==loadEpoch||$('projectSettingsModal').hidden||busy)return;
   if(!choose(null))return;
   $('pageName').value=file.name.replace(/\.txt$/i,'').slice(0,200);
   $('pageBodyText').value=text;dirty=true;
   result.textContent='Text loaded into a new page draft. Review the title, content and menu location, then click Create page. Nothing has been saved yet.';
  }catch(err){result.textContent=err.message;}
 });
 $('pageNew').onclick=()=>choose(null);$('pageSave').onclick=()=>save(selected?'pages-update':'pages-create');$('pageDelete').onclick=()=>save('pages-delete');$('pageCancel').onclick=()=>{dirty=false;selected=null;showTranslations();rich?.close();visual=false;$('pageEditor').hidden=true;languageSummary();};const markPageDirty=e=>{if(!e?.target?.closest?.('#pageTranslations'))dirty=true;};$('pageEditor').addEventListener('input',markPageDirty);$('pageEditor').addEventListener('change',markPageDirty);
 const previous=window.tlfWorkspaceHasUnsaved;window.tlfWorkspaceHasUnsaved=()=>dirty||previous?.();const discard=window.tlfWorkspaceDiscard;window.tlfWorkspaceDiscard=()=>{dirty=false;discard?.();};
 window.addEventListener('project-media-ready',load);
 document.querySelector('.workspace-nav button[data-section=content]').addEventListener('click',()=>{if(!dirty)load();});
})();
