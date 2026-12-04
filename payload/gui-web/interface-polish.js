(() => {
 'use strict';
 const el=id=>document.getElementById(id);const source=el('sourcePhase');if(!source)return;
 const detail=document.createElement('details');detail.className='source-details';const heading=document.createElement('summary');heading.textContent='Source details';detail.append(heading);el('sourceMeta').before(detail);detail.append(el('sourceMeta'));
 const status=el('sourceStatus').closest('.status-line');detail.append(status);
 const hint=document.createElement('p');hint.className='source-update-hint';hint.textContent='Your content is ready. You can customize the theme or build your website.';source.querySelector('.source-actions').before(hint);
 const labels=['Source','Check website','Build website','Preview','Publish'];document.querySelectorAll('.workflow-node b').forEach((b,i)=>b.textContent=labels[i]);
 const tools=document.createElement('div');tools.className='rail-section-label';tools.textContent='Tools';el('projectSettingsBtn').before(tools);
 // Both creation routes remain available through one entry point.
 const launcher=document.createElement('button');launcher.type='button';launcher.className='rail-link';launcher.textContent='+ New website';el('standardSiteBtn').before(launcher);
 const choices=document.createElement('div');choices.className='project-create-choices';choices.hidden=true;launcher.after(choices);el('standardSiteBtn').hidden=true;el('newProjectBtn').hidden=true; for(const [label,description,source] of [['Start with a ready-made website','Example pages to customise.','native'],['Start with an empty website','Create your own pages.','blank'],['Import existing content','Choose TheBrain, Markdown, spreadsheet, Word, OPML or JSON.','thebrain']]){const b=document.createElement('button');b.type='button';b.className='rail-link';const title=document.createElement('span');title.textContent=label;const help=document.createElement('span');help.className='creation-choice-help';help.textContent=description;b.append(title,help);b.onclick=()=>openNewProject(source);choices.append(b);}launcher.setAttribute('aria-expanded','false');launcher.onclick=()=>{choices.hidden=!choices.hidden;launcher.setAttribute('aria-expanded',String(!choices.hidden));};
 for(const b of choices.querySelectorAll('button'))b.addEventListener('click',()=>{choices.hidden=true;launcher.setAttribute('aria-expanded','false');});
 function text(id,value){const b=el(id);if(b&&b.textContent!==value)b.textContent=value;}
 function draw(){if(typeof state==='undefined'||!state.selected)return;const p=state.selected;let ready=false;try{ready=sourceWorkflowDone(p);}catch{ready=!!p.sourceReady;}const pendingExport=p.source==='TheBrain' && !!p.sourceReady;
 const fileSource=['Spreadsheet','RP JSON','Markdown','OPML','Office document'].includes(p.source);
 const needsUpdate=pendingExport || !ready;
 source.classList.toggle('source-ready',ready && !pendingExport);hint.hidden=!ready || pendingExport;
 hint.textContent=fileSource?'Changed your source? Choose Update source content to import the updated file.':'Your content is ready. You can customize the theme or build your website.';
 text('openSourceFolderBtn','Open folder');text('textSourceFolderUpdateBtn','Update from Markdown folder');
 if(fileSource || p.source==='TheBrain')text('sourceSyncBtn',p.source==='TheBrain'&&!p.brainHasImported&&p.sourceSyncStatus!=='success'?'Import source content':'Update source content');
 text('preflightBtn','Check website');
 if(!needsUpdate){const b=el('sourceSyncBtn');b.classList.remove('primary');b.classList.add('secondary');}else{el('sourceSyncBtn').classList.remove('secondary');el('sourceSyncBtn').classList.add('primary');}
 }
 if(typeof render==='function'){const previousRender=render;render=function(s){previousRender(s);draw();};}
 setInterval(draw,300);draw();
})();
