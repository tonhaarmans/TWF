(() => {
 const publish=document.getElementById('publishCard');if(!publish)return;
 const box=document.createElement('section');box.className='tlf-files';box.hidden=true;
 box.innerHTML=`<div class="files-quick-publish"><div><h3>Publish your website</h3><p>Recommended: compare the website files with your hosting server before uploading. Only reviewed changes will be published, with a recovery record.</p></div><button type="button" class="files-review-publish">Review &amp; publish website →</button></div><div class="files-manager-intro"><h3>File manager <small>Advanced</small></h3><p>Transfer files using the buttons or drag and drop. Private @ folders cannot be uploaded. Manual transfers are not covered by Publish recovery.</p></div><div class="files-publish-route"><button type="button" class="button secondary files-open-publish">Open Publish</button><small>Prepare a package and review changes before publishing.</small></div><div class="files-panels"></div><div class="files-transfer" role="group" aria-label="Manual file transfers"><button type="button" data-transfer="upload">Upload selected →</button><button type="button" data-transfer="download">← Download selected</button><label><input id="filesOverwrite" type="checkbox"> Replace existing files</label></div><p class="files-status" role="status" aria-live="polite"></p><section class="files-transfer-progress" hidden><div class="files-progress-head"><strong></strong><button type="button" class="button secondary files-cancel-transfer">Cancel transfer</button><button type="button" class="button secondary files-dismiss-transfer" hidden>Close</button></div><progress max="100" aria-label="File transfer progress"></progress><p class="files-progress-detail"></p></section><dialog class="files-editor"><h3>Edit text file</h3><p></p><textarea spellcheck="false"></textarea><div><button data-edit="save">Save changes</button><button data-edit="cancel">Cancel</button></div></dialog>`;
 publish.after(box);let project='',locked=false,lastJob='',editing=null,localBusy=false,remoteIdentity='',lastPublish='',pendingRemote=null,autoAttempt='';
 window.TlfFiles={remotePath:()=>panes.remote.path};
 box.querySelector('.files-open-publish').onclick=()=>window.dispatchEvent(new CustomEvent('twf-request-publish'));
 const panes={};const status=msg=>box.querySelector('.files-status').textContent=msg;
 const transferProgress=box.querySelector('.files-transfer-progress'), cancelTransfer=transferProgress.querySelector('.files-cancel-transfer'), dismissTransfer=transferProgress.querySelector('.files-dismiss-transfer');
 box.querySelector('.files-panels').before(transferProgress);
 let manualRunning=false, cancelRequested=false, workerStarted=false, dismissedTransfer=null, transferKey=null;
 dismissTransfer.onclick=()=>{if(!manualRunning){dismissedTransfer=transferKey;transferProgress.hidden=true;}};
 cancelTransfer.onclick=async()=>{cancelRequested=true;cancelTransfer.disabled=true;status('Cancelling transfer…');if(!await window.TlfTransfer.cancel()){cancelRequested=false;controls();status('Cancellation was not confirmed. Retry or wait for the transfer to finish.');}};
 function drawTransfer(t){
  if(t.operation!=='files'||!['upload','download'].includes(t.fileOp)){if(t.status==='running'||t.operation==='files')transferProgress.hidden=true;manualRunning=false;cancelRequested=false;return;}
  const model=twfTransferProgress(t);manualRunning=t.status==='running';workerStarted=!!t.jobId;
  if(manualRunning)dismissedTransfer=null;
  else cancelRequested=false;
  transferKey=JSON.stringify([t.jobId||'',t.fileOp,t.status]);
  transferProgress.hidden=!manualRunning&&dismissedTransfer===transferKey;
  dismissTransfer.hidden=manualRunning||!['success','failed','cancelled'].includes(t.status);
  const label=t.fileOp==='upload'?'Upload':'Download';
  transferProgress.querySelector('strong').textContent=label+' · '+({running:cancelRequested?'Cancelling…':'In progress',success:'Completed',failed:'Failed',cancelled:'Cancelled'}[t.status]||'Preparing');
  const bar=transferProgress.querySelector('progress');bar.hidden=!manualRunning&&model.percent===null;if(model.percent===null)bar.removeAttribute('value');else bar.value=model.percent;
  transferProgress.querySelector('.files-progress-detail').textContent=model.text||t.message||'Preparing files…';
  cancelTransfer.hidden=!manualRunning;
 }
 for(const side of ['local','remote']){const pane=document.createElement('section');pane.className='files-pane';pane.innerHTML=`<h4>${side==='local'?'Local files':'Files on your hosting server'}</h4>${side==='local'?'<div class="files-shortcut-row"><select class="files-bookmarks"><option value="">Open a shortcut…</option></select></div>':'<div class="files-shortcut-row files-shortcut-spacer" aria-hidden="true"></div>'}<div class="files-full-path"></div><div class="files-navigation"><button data-op="up" title="Parent folder">↑</button><input class="files-path" aria-label="${side} folder"><button data-op="list">${side==='remote'?'Connect / Refresh':'Open / Refresh'}</button></div><div class="files-tools" role="toolbar" aria-label="${side} file actions"><button type="button" data-op="mkdir" title="Create a folder">+ Folder</button><button type="button" data-op="rename" title="Rename selected item (F2)">Rename</button><button type="button" data-op="read" title="Edit selected text file">Edit text</button><button type="button" data-op="delete" title="Delete selected items (Delete)">Delete</button></div><div class="files-scroll"><table><thead><tr><th><input type="checkbox" aria-label="Select all ${side} files"></th><th>Name</th><th>Size</th><th>Modified</th></tr></thead><tbody></tbody></table></div><small class="files-selection">No files selected</small>`;box.querySelector('.files-panels').append(pane);panes[side]={el:pane,path:'',parent:'',rows:[],selected:new Set()};
 pane.addEventListener('click',async e=>{const op=e.target.dataset.op;if(!op)return;const p=panes[side];if(op==='list'||op==='up'){await execute(side,{op:'list',path:op==='up'?p.parent:pane.querySelector('.files-path').value});return;}const names=[...p.selected];let c={op,path:p.path};if(op==='mkdir'){c.name=prompt('New folder name:');if(!c.name)return;}else if(op==='rename'){if(names.length!==1)return status('Select one item to rename.');c.name=names[0];c.newName=prompt('New name:',c.name);if(!c.newName||c.newName===c.name)return;}else if(op==='read'){if(names.length!==1)return status('Select one text file to edit.');c.name=names[0];}else{if(!names.length)return status('Select items to delete.');if(!confirm(`Permanently delete ${names.length} selected item(s) from ${side}? Selected folders and their contents will be deleted.`))return;c.names=names;}await execute(side,c);});
 pane.querySelector('thead input').onchange=e=>{p.selected=e.target.checked?new Set(p.rows.map(r=>r.name)):new Set();draw(side);};const p=panes[side];pane.querySelector('.files-path').onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();execute(side,{op:'list',path:e.target.value});}};if(side==='local')pane.querySelector('select').onchange=e=>{if(e.target.value)execute(side,{op:'list',path:e.target.value});};
 }
 const gate=document.createElement('div');gate.className='files-hosting-gate';gate.hidden=true;gate.innerHTML='<h4></h4><p></p><button type="button" class="button primary"></button>';panes.remote.el.append(gate);
 gate.querySelector('button').onclick=()=>window.dispatchEvent(new CustomEvent('twf-request-hosting'));
 function hostingGate(){const ctx=window.TlfTransfer?.context();const blocked=box.classList.contains('desktop-direct-files')&&(!ctx?.connectionVerified||ctx.projectId!==project);gate.hidden=!blocked;panes.remote.el.classList.toggle('hosting-blocked',blocked);box.classList.toggle('hosting-blocked',blocked);if(blocked){const configured=!!ctx?.hostingConfigured;gate.querySelector('h4').textContent=configured?'Hosting not verified':'Hosting not configured';gate.querySelector('p').textContent=configured?'Verify and save your hosting connection before accessing server files.':'Configure and verify your hosting connection before accessing files on your web server.';gate.querySelector('button').textContent=configured?'Verify hosting connection →':'Configure hosting →';}return blocked;}
 new MutationObserver(()=>controls()).observe(box,{attributes:true,attributeFilter:['class']});
 const folderMenu=document.createElement('div');
 folderMenu.className='folder-context';
 folderMenu.hidden=true;
 box.append(folderMenu);
 const closeMenu=()=>{folderMenu.hidden=true;};
 document.addEventListener('pointerdown',e=>{if(!folderMenu.contains(e.target))closeMenu();});
 document.addEventListener('scroll',closeMenu,true);
 document.addEventListener('keydown',e=>{if(e.key==='Escape')closeMenu();});
 function showFileMenu(e,side,row){
  e.preventDefault();
  if(locked||localBusy)return;
  const pane=panes[side];
  const useAction=op=>{
   pane.selected=new Set([row.name]);
   draw(side);
   pane.el.querySelector('[data-op="'+op+'"]').click();
  };
  folderMenu.replaceChildren();
  const options=[];
  if(row.type==='dir')options.push(['Open folder',()=>openFolder(side,row)]);
  if(row.type!=='dir'&&row.type!=='link')options.push(['Edit text',()=>useAction('read')]);
  options.push(['Rename',()=>useAction('rename')],['Delete',()=>useAction('delete')],['New folder',()=>useAction('mkdir')],['Refresh',()=>execute(side,{op:'list',path:pane.path})]);
  for(const [label,action] of options){
   const button=document.createElement('button');
   button.type='button';
   button.textContent=label;
   button.onclick=()=>{closeMenu();action();};
   folderMenu.append(button);
  }
  folderMenu.hidden=false;
  folderMenu.style.left=Math.max(0,Math.min(e.clientX,innerWidth-folderMenu.offsetWidth-8))+'px';
  folderMenu.style.top=Math.max(0,Math.min(e.clientY,innerHeight-folderMenu.offsetHeight-8))+'px';
  folderMenu.firstElementChild.focus();
 }
 function openFolder(side,row){
  if(row.type!=='dir')return;
  const p=panes[side];
  execute(side,{op:'list',path:p.path.replace(/[\\/]$/,'')+(side==='remote'?'/':p.path.includes('\\')?'\\':'/')+row.name});
 }
 function activateKeyboard(side,e){
  if(locked||localBusy||e.defaultPrevented||e.ctrlKey||e.altKey||e.metaKey)return;
  if(e.target.closest('input,textarea,select,button,dialog'))return;
  const pane=panes[side];
  if(e.key==='F2'&&pane.selected.size===1){e.preventDefault();pane.el.querySelector('[data-op="rename"]').click();}
  if(e.key==='Delete'&&pane.selected.size){e.preventDefault();pane.el.querySelector('[data-op="delete"]').click();}
 }
 function privatePath(path){return String(path).split(/[\\/]+/).some(part=>part.startsWith('@'));}
 function draw(side){closeMenu();const p=panes[side],body=p.el.querySelector('tbody');body.replaceChildren();p.el.querySelector('.files-path').value=p.path;
 p.el.querySelector('.files-path').title=p.path;
 const fullPath=p.el.querySelector('.files-full-path');fullPath.textContent=p.path;if(side==='local'&&privatePath(p.path)){const note=document.createElement('span');note.className='files-private-label';note.textContent='Private folder · not published';fullPath.append(document.createElement('br'),note);}for(const row of p.rows){const tr=document.createElement('tr');tr.dataset.filename=row.name;const td=document.createElement('td'),check=document.createElement('input');check.type='checkbox';check.checked=p.selected.has(row.name);check.setAttribute('aria-label','Select '+row.name);check.onchange=()=>{check.checked?p.selected.add(row.name):p.selected.delete(row.name);selection(side);};td.append(check);tr.append(td);for(const value of [(row.type==='dir'?'📁 ':row.type==='link'?'↗ ':'')+row.name,row.type==='dir'?'':format(row.size),row.mtime?new Date(row.mtime*1000).toLocaleString():'']){const cell=document.createElement('td');cell.textContent=value;tr.append(cell);}if(side==='local'&&(privatePath(p.path)||(row.type==='dir'&&row.name.startsWith('@')))){const note=document.createElement('span');note.className='files-private-label';note.textContent='Private';note.title='Not published or uploaded';tr.cells[1].append(document.createTextNode(' '),note);}tr.ondblclick=()=>openFolder(side,row);tr.draggable=row.type!=='link';tr.ondragstart=e=>{if(locked||localBusy||row.type==='link'){e.preventDefault();return;}const names=p.selected.has(row.name)?[...p.selected]:[row.name];if(side==='local'&&privateUpload(names)){e.preventDefault();status('Private @ folders cannot be uploaded.');return;}e.dataTransfer.effectAllowed='copy';e.dataTransfer.setData('application/x-twf-transfer',JSON.stringify({project,side,names}));};if(row.type==='dir')tr.classList.add('files-folder');
 tr.tabIndex=0;
 tr.oncontextmenu=e=>showFileMenu(e,side,row);
 tr.onclick=e=>{
  if(e.target.closest('input'))return;
  if(e.ctrlKey||e.metaKey){p.selected.has(row.name)?p.selected.delete(row.name):p.selected.add(row.name);}else{p.selected=new Set([row.name]);}
  p.el.querySelectorAll('tbody tr').forEach(item=>item.classList.toggle('is-selected',p.selected.has(item.dataset.filename)));
  p.el.querySelectorAll('tbody input[type=checkbox]').forEach(item=>{const itemRow=item.closest('tr');item.checked=p.selected.has(itemRow.dataset.filename);});
  selection(side);tr.focus();
 };
 tr.onkeydown=e=>{
  if(e.target!==tr)return;
  if(e.key==='Enter'){e.preventDefault();openFolder(side,row);}
  else if(e.key==='ContextMenu'||(e.shiftKey&&e.key==='F10'))showFileMenu(e,side,row);
  else activateKeyboard(side,e);
 };
 body.append(tr);}selection(side);controls();}
 function format(n){return n<1024?n+' B':n<1048576?(n/1024).toFixed(1)+' KB':(n/1048576).toFixed(1)+' MB';}
 function selection(side){const p=panes[side];p.el.querySelectorAll('tbody tr').forEach(tr=>tr.classList.toggle('is-selected',p.selected.has(tr.dataset.filename)));p.el.querySelector('.files-selection').textContent=`${p.rows.length} items · ${p.selected.size} selected`;p.el.querySelector('thead input').checked=!!p.rows.length&&p.selected.size===p.rows.length;controls();}
 function result(r){if(!r)return;if(r.side==='both'){result(r.local);result(r.remote);return;}if(Object.hasOwn(r,'text')){editing={...r,name:r.path.split(/[\\/]/).pop(),folder:panes[r.side].path};const d=box.querySelector('dialog');d.querySelector('p').textContent=r.path;d.querySelector('textarea').value=r.text;if(!d.open)d.showModal();return;}const p=panes[r.side];if(!p)return;p.path=r.path;p.parent=r.parent;p.rows=r.rows||[];p.selected.clear();if(r.bookmarks){const s=p.el.querySelector('select');s.replaceChildren(new Option('Open a shortcut…',''));for(const [name,path] of Object.entries(r.bookmarks))s.add(new Option(name,path));}draw(r.side);}
 function privateUpload(names){return privatePath(panes.local.path)||privatePath(panes.remote.path)||names.some(name=>panes.local.rows.some(row=>row.name===name&&row.type==='dir'&&privatePath(row.name)));}
 function controls(){const blocked=hostingGate();box.querySelector('.files-open-publish').textContent=typeof state!=='undefined'&&state.selected?.publishCurrent?'Open Publish':'Prepare publish package';for(const b of box.querySelectorAll('button,input,select'))b.disabled=locked||localBusy;for(const side of ['local','remote']){const p=panes[side];for(const op of ['rename','read','delete']){const b=p.el.querySelector('[data-op="'+op+'"]');if(b)b.disabled=locked||localBusy||(op==='delete'?p.selected.size===0:p.selected.size!==1);}}if(blocked){for(const b of panes.remote.el.querySelectorAll('button,input,select'))if(!gate.contains(b))b.disabled=true;for(const b of box.querySelectorAll('[data-transfer],#filesOverwrite'))b.disabled=true;}box.querySelector('[data-transfer=upload]').disabled=locked||localBusy||blocked||!panes.local.selected.size||!panes.local.path||!panes.remote.path||privateUpload([...panes.local.selected]);box.querySelector('[data-transfer=download]').disabled=locked||localBusy||blocked||!panes.remote.selected.size||!panes.local.path||!panes.remote.path;gate.querySelector('button').disabled=locked||localBusy;cancelTransfer.disabled=!manualRunning||!workerStarted||cancelRequested;dismissTransfer.disabled=manualRunning;}
 async function execute(side,command){if(locked){status('A hosting operation is still running. Please wait.');return;}if(localBusy){if(side==='remote'&&command.op==='list'){pendingRemote=command;status('Loading the local folder, then the hosting folder…');}return;}const captured=project;try{if(side==='remote'){if(box.classList.contains('desktop-direct-files')&&!window.TlfTransfer.context().connectionVerified)throw new Error('Open Publish → Hosting and verify the connection first.');const cfg=window.TlfTransfer.context().settings;if(command.op!=='list'&&remoteIdentity!==JSON.stringify([cfg.protocol,cfg.host,cfg.port,cfg.username,cfg.publicPath]))throw new Error('Hosting details changed. Refresh the remote folder before modifying files.');await window.TlfTransfer.run('files',command);return;}localBusy=true;controls();const response=await fetch('transfer-api.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'local-files',projectId:project,command})});const raw=await response.text();let r;try{r=JSON.parse(raw);}catch{throw new Error('The file service returned an invalid response. Restart TWF after applying the update.');}if(!response.ok||!r.ok)throw new Error(r.error||'File operation failed.');if(captured!==project)return;result(r.result);status('Local folder updated.');if(command.op==='write')box.querySelector('dialog').close();}catch(e){status(e.message);}finally{localBusy=false;controls();if(pendingRemote){const next=pendingRemote;pendingRemote=null;execute('remote',next);}}}
 function manualTransfer(op,names){
  if(locked||localBusy)return status('Another operation is in progress.');
  if(!names.length)return status('Select files or folders first.');
  if(!panes.local.path||!panes.remote.path)return status('Open the local folder and connect to the hosting folder first.');
  if(op==='upload'&&privateUpload(names))return status('Private @ folders cannot be uploaded.');
  const overwrite=box.querySelector('#filesOverwrite').checked;
  const dest=op==='upload'?panes.remote.path:panes.local.path;
  const warning=`${op==='upload'?'Upload to hosting':'Download to this computer'} ${names.length} selected item(s)?\n\nDestination: ${dest}\n${overwrite?'Existing files may be replaced.':'Existing files will NOT be replaced.'}\n\nManual file transfers are not included in Publish recovery.`;
  if(!confirm(warning))return;
  status('Transferring '+names.length+' selected item(s)…');
  execute('remote',{op,path:panes.remote.path,localPath:panes.local.path,names,overwrite});
 }
 box.querySelectorAll('[data-transfer]').forEach(b=>b.onclick=()=>{const op=b.dataset.transfer,source=panes[op==='upload'?'local':'remote'];manualTransfer(op,[...source.selected]);});
 for(const target of ['local','remote']){
  const el=panes[target].el;
  el.addEventListener('dragover',e=>{if(locked||localBusy||!Array.from(e.dataTransfer.types).includes('application/x-twf-transfer'))return;e.preventDefault();e.dataTransfer.dropEffect='copy';el.classList.add('files-drop-target');});
  el.addEventListener('dragleave',e=>{if(!el.contains(e.relatedTarget))el.classList.remove('files-drop-target');});
  el.addEventListener('drop',e=>{el.classList.remove('files-drop-target');const raw=e.dataTransfer.getData('application/x-twf-transfer');if(!raw)return;e.preventDefault();let d;try{d=JSON.parse(raw);}catch{return;}if(d.project!==project||d.side===target||!Array.isArray(d.names)||!d.names.every(n=>typeof n==='string'))return;manualTransfer(target==='remote'?'upload':'download',d.names);});
 }
 box.querySelector('.files-review-publish').onclick=()=>{
  const context=window.TlfTransfer.context();
  if(!context.connectionVerified)return status('First test your hosting connection. No files have been uploaded.');
  if(!context.publishCurrent)return status('Prepare your website package before publishing.');
  status('Comparing local website with the hosting server. No upload starts during review.');
  window.TlfTransfer.run('review');
 };
 box.querySelector('[data-edit="cancel"]').onclick=()=>box.querySelector('dialog').close();box.querySelector('[data-edit="save"]').onclick=()=>{if(editing)execute(editing.side,{op:'write',path:editing.folder,name:editing.name,sha256:editing.sha256,newline:editing.newline,text:box.querySelector('textarea').value});};
 window.addEventListener('tlf-transfer',e=>{const {projectId,transfer:t}=e.detail;box.hidden=!projectId;if(project!==projectId){project=projectId;pendingRemote=null;autoAttempt='';lastJob=t.jobId||'';lastPublish=t.jobId||'';locked=false;transferProgress.hidden=true;manualRunning=false;cancelRequested=false;dismissedTransfer=null;transferKey=null;status('Not connected. Click Connect / Refresh to open the hosting folder.');box.querySelector('dialog').close();for(const side of ['local','remote']){panes[side].path='';panes[side].rows=[];panes[side].selected.clear();draw(side);}panes.remote.el.querySelector('.files-path').value=window.TlfTransfer.context().settings.publicPath||'/';execute('local',{op:'list'});}const cfg=window.TlfTransfer.context().settings;const identity=JSON.stringify([cfg.protocol,cfg.host,cfg.port,cfg.username,cfg.publicPath]);if(remoteIdentity!==identity){remoteIdentity=identity;panes.remote.path='';panes.remote.rows=[];panes.remote.selected.clear();draw('remote');panes.remote.el.querySelector('.files-path').value=cfg.publicPath||'/';}locked=['running','awaiting-trust'].includes(t.status);drawTransfer(t);if(t.operation==='files'&&(t.jobId!==lastJob||t.status==='running'||t.status==='awaiting-trust')){status(t.message||'');if(t.status==='success'&&t.jobId!==lastJob){lastJob=t.jobId;result(t.result);if(t.fileOp==='list')status('Connected to hosting folder: '+panes.remote.path+(panes.remote.rows.length?' · '+panes.remote.rows.length+' items':' · empty folder')+'.');else if(t.fileOp==='upload'||t.fileOp==='download')status((t.fileOp==='upload'?'Upload':'Download')+' completed. Check the refreshed file lists.');if(t.fileOp==='write')box.querySelector('dialog').close();}}if(['upload','restore'].includes(t.operation)&&['success','failed','cancelled'].includes(t.status)&&t.jobId&&lastPublish!==t.jobId){lastPublish=t.jobId;if(t.folderResult){result(t.folderResult);status('Hosting folder refreshed after '+t.operation+'.');}else if(panes.remote.path){panes.remote.rows=[];panes.remote.selected.clear();draw('remote');status(t.folderRefreshError||'The folder may have changed. Click Connect / Refresh.');}}controls();});
 window.addEventListener('tlf-files-open',()=>{const ctx=window.TlfTransfer.context();if(!ctx.projectId||!ctx.connectionVerified)return;const key=JSON.stringify([ctx.projectId,ctx.settings.protocol,ctx.settings.host,ctx.settings.port,ctx.settings.username,ctx.settings.publicPath]);const site=typeof state!=='undefined'?state.selected:null;
 const openingKey=JSON.stringify([key,site?.publishPackageRoot]);
 if(autoAttempt===openingKey&&!box.classList.contains('desktop-direct-files'))return;
 autoAttempt=openingKey;
 if(site?.publishCurrent&&site.publishPackageRoot){
  const root=site.publishPackageRoot;
  const separator=root.includes(String.fromCharCode(92))?String.fromCharCode(92):'/';
  execute('local',{op:'list',path:root+separator+'UPLOAD-PUBLIC-CONTENTS'});
 }
 status('Loading hosting files…');execute('remote',{op:'list',path:ctx.settings.publicPath||'/'});});
})();
