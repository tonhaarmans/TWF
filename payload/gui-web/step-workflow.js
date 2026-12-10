function twfPublishProgress(t={}) {
 const running=t.status==='running',success=t.status==='success';
 const describe=(done,total,word)=>total>0?` · ${done||0} / ${total} ${word}`:'';
 if(running&&t.phase==='verify')return {percent:t.checkTotal?Math.min(99,100*(t.checked||0)/t.checkTotal):null,detail:describe(t.checked,t.checkTotal,'files checked')};
 if(running&&t.phase==='cleanup')return {percent:t.foldersTotal?Math.min(99,100*(t.foldersDone||0)/t.foldersTotal):null,detail:describe(t.foldersDone,t.foldersTotal,'folders checked')};
 if(running&&['finalize','refresh'].includes(t.phase))return {percent:null,detail:' · Final checks in progress'};
 if(running&&t.phase==='transfer'&&Number(t.bytesTotal)>0){const bytes=Math.min(Number(t.bytesTotal),Math.max(0,Number(t.bytesDone)||0));return {percent:Math.min(99,100*bytes/Number(t.bytesTotal)),detail:describe(t.done,t.total,'files')+' · '+(bytes/1048576).toFixed(1)+' / '+(Number(t.bytesTotal)/1048576).toFixed(1)+' MiB'};}
 return {percent:success?100:t.total?Math.min(running?99:100,100*(t.done||0)/t.total):null,detail:describe(t.done,t.total,'files')};
}
// Review status is independent of the last completed upload or restore.
function twfReviewPresentation(t={},review=null) {
 if(t.operation!=='review')return {visible:false,running:false,percent:null,text:''};
 const progress=twfPublishProgress(t);
 if(t.status==='running')return {visible:true,running:true,percent:progress.percent,text:'Comparing files and saving local backups. No files are being uploaded.'+progress.detail};
 if(t.status==='success'){
  const c=review?.status==='reviewed'?review.counts:null;
  const text=c&&Number(c.add)===0&&Number(c.replace)===0?'Website is up to date. No upload is needed.':(t.message||'Review completed. Check the reviewed changes before uploading.');
  return {visible:true,running:false,percent:100,text};
 }
 return {visible:true,running:false,percent:null,text:t.message||'File comparison did not complete.'};
}
(() => {
 'use strict';
 const main=document.querySelector('main.workspace'),overview=document.querySelector('.workflow-overview');if(!main||!overview)return;
 const ids=['sourcePhase','preflightCard','buildCard','previewCard','publishCard'];
 let packageReady=false, packageIdentity='';
 let selected=0,project='',publishView='package',locked=false,lastTransfer={},lastEvent='',publishOutcome={},filesVisible=false,savedReview=null,hostingVerified=false;
 const buildButton=document.getElementById('buildBtn');
 const nextPreview=document.createElement('button');nextPreview.type='button';nextPreview.className='button primary';nextPreview.textContent='Next: Preview ▸';nextPreview.hidden=true;nextPreview.style.display='none';buildButton.before(nextPreview);nextPreview.onclick=()=>{if(nextPreview.disabled||!current()||current().buildStatus!=='success')return;go(3);document.getElementById('previewBtn').click();};
 const tabs=document.createElement('nav');tabs.className='publish-tabs';tabs.setAttribute('aria-label','Publish screens');
 for(const [key,label] of [['package','1 · Package'],['hosting','2 · Hosting'],['review','3 · Review before upload'],['result','4 · Result'],['recovery','Undo a publication']]){const b=document.createElement('button');b.type='button';b.className='button secondary';b.dataset.view=key;b.textContent=label;b.onclick=()=>{if(locked)return;publishView=key;draw();main.scrollTop=0;};tabs.append(b);}
 document.getElementById('publishCard').prepend(tabs);
 const nextHosting=document.createElement('button');nextHosting.type='button';nextHosting.className='button secondary';nextHosting.textContent='Next: Hosting ';
 const hostingArrow=document.createElement('span');hostingArrow.className='step-arrow';hostingArrow.setAttribute('aria-hidden','true');hostingArrow.textContent='▶';nextHosting.append(hostingArrow);nextHosting.onclick=()=>{if(window.TlfTransfer?.context().connectionVerified){nextReview.click();return;}publishView='hosting';draw();main.scrollTop=0;};document.getElementById('publishPackageBtn').parentElement.append(nextHosting);
 const publishResult=document.getElementById('publishResult');
 const localCard=document.getElementById('localCard');
 const publishCard=document.getElementById('publishCard');
 tabs.after(localCard);
 const publishAddress=document.createElement('div');publishAddress.className='publish-address-link';publishAddress.innerHTML='<div><strong>Public website URL</strong><p></p></div><button type="button" class="button secondary">Edit website URL</button>';document.getElementById('publicUrlForm').after(publishAddress);publishAddress.querySelector('button').onclick=()=>window.dispatchEvent(new CustomEvent('twf-request-address'));


 const nextReview=document.createElement('button');
 nextReview.type='button';
 nextReview.className='button primary';
 nextReview.textContent='Next: Review before upload ▸';
 document.getElementById('transferUpload').after(nextReview);
 nextReview.onclick=()=>{publishView='review';draw();main.scrollTop=0;window.TlfTransfer.run('review');};
 const summary=document.createElement('div');summary.className='step-transfer-summary result-banner neutral';summary.setAttribute('role','status');summary.setAttribute('aria-live','polite');document.querySelector('.transfer-recovery').prepend(summary);
 const reviewProgress=document.createElement('progress');reviewProgress.max=100;reviewProgress.hidden=true;reviewProgress.style.width='100%';reviewProgress.setAttribute('aria-label','File comparison progress');summary.after(reviewProgress);
 const reviewAction=document.createElement('button');reviewAction.type='button';reviewAction.className='button accent step-review-action';reviewAction.textContent='Compare files';reviewAction.onclick=()=>window.TlfTransfer.run('review');document.querySelector('.transfer-recovery').prepend(reviewAction);
 const emptyRecovery=document.createElement('p');emptyRecovery.className='empty-recovery';emptyRecovery.textContent='No Publish recovery is available for this project yet. A confirmed upload creates a recovery record on this computer.';document.querySelector('.transfer-recovery').append(emptyRecovery);
 const guide=document.createElement('section');guide.className='step-guide';guide.innerHTML='<h2></h2><p></p>';overview.after(guide);
 const instructions=[['Content source','Manage or update the original source for your website.'],['Check your website','Check for missing content, invalid links and settings that need attention. Fix reported problems before continuing.'],['Build your website','Build your website locally. After a successful build, you can use Build again at any time, including after a TWF generator update. Nothing is uploaded until Publish.'],['Preview your website','Open the local preview and check the pages, menu and images. This preview runs on your computer.']];
 const publishInstructions={package:['Prepare your website files','TWF gathers your pages, images and stylesheets on this computer. Once the files are ready, you can continue to Hosting or upload them yourself.'],hosting:['Connect to your hosting','Enter the details supplied by your hosting provider. The public web folder is the remote folder where your website belongs. Test the connection, save any changed settings, then review website changes.'],review:['Review before uploading','Check the server destination and the files below. Review only reads the server and saves local backups. Upload starts only after you choose Upload reviewed changes and confirm.'],result:['Transfer result','Wait for the completion message below. You can return to Review to retry after an error, or open File manager to inspect the files.'],files:['Inspect your files','Local files are on the left and hosting files on the right. Connect / Refresh reads the remote folder. Selected uploads and manual edits happen immediately and are not covered by Publish recovery.'],recovery:['Undo a publication','Choose a recorded Publish below. Restore puts replaced files back and removes added files. Empty folders created by this Publish are removed when safe. Files changed afterwards are protected.']};
 const result=document.createElement('section');result.className='step-publish-result';result.innerHTML='<h3>Publish result</h3><p role="status" aria-live="polite"></p><progress max="100" value="0" hidden></progress><a class="button primary published-website" target="_blank" rel="noopener" hidden>Open published website ↗</a><p class="result-next" hidden>Use File manager to inspect hosting files, or Restore to undo a Publish.</p>';document.getElementById('publishCard').append(result);const resultActions=document.createElement('div');resultActions.className='transfer-actions publish-result-actions';resultActions.append(result.querySelector('.published-website'));result.append(resultActions);
 const viewServerFiles=document.createElement('button');
 viewServerFiles.type='button';
 viewServerFiles.className='button secondary';
 viewServerFiles.textContent='View files on server';
 resultActions.append(viewServerFiles);
 function openHostingFiles(){
  if(locked)return;
  window.dispatchEvent(new CustomEvent('twf-show-files'));
 }
 viewServerFiles.onclick=openHostingFiles;

 function current(){return typeof state!=='undefined'?state.selected:null;}
 const approvedPreviews = {
 get(id){try{return localStorage.getItem('twf.preview.approved.'+id)||undefined;}catch{return undefined;}},
 set(id,token){if(id&&token)try{localStorage.setItem('twf.preview.approved.'+id,token);}catch{}},
 delete(id){if(id)try{localStorage.removeItem('twf.preview.approved.'+id);}catch{}}
 };
 window.TwfAddressPreview = {
  settled(id) { if (current()?.id === id) draw(); },
  carry(id, oldToken, newToken) {
   if (!newToken || approvedPreviews.get(id) !== oldToken) return false;
   approvedPreviews.set(id, newToken);
   return true;
  }
 };

 const previewReview = document.getElementById('previewReview');
 const previewApprove = document.getElementById('previewApprove');
 const previewBackToBuild = document.getElementById('previewBackToBuild');
 const previewButton = document.getElementById('previewBtn');

 previewApprove.onclick = () => {
  const p = current();
  if (!p?.previewCurrent) return;
  approvedPreviews.set(p.id, p.buildToken);
  go(4);
 };
 previewBackToBuild.onclick = () => {go(2);buildButton.click();};
 previewBackToBuild.textContent='Build again';
 const nextPublish=document.createElement('button');
 nextPublish.type='button';nextPublish.className='button primary';nextPublish.textContent='Next: Publish ▸';
 nextPublish.onclick=()=>{if(!locked&&completion(current())[3])go(4);};
 previewButton.parentElement.append(nextPublish);
 document.getElementById('buildBtn').addEventListener('click', () => {
  approvedPreviews.delete(current()?.id);
 }, true);

 function completion(p){let source=false;try{source=sourceWorkflowDone(p);}catch{source=!!p.sourceReady;}return [source,p.preflightStatus==='success',p.buildStatus==='success',(!!p.previewCurrent && (approvedPreviews.get(p.id) === p.buildToken || !!p.localProductionCurrent)),!!p.publishCurrent];}
 function readStep(id) {
  try {
   const step = localStorage.getItem('twf.workflow.step.' + id);
   return step === 'localCard' ? ids.indexOf('publishCard') : ids.indexOf(step);
  } catch { return -1; }
 }

 function rememberStep() {
  if (!project) return;
  try { localStorage.setItem('twf.workflow.step.' + project, ids[selected]); } catch {}
 }


 function draw(){const p=current();if(!p||window.twfAddressSavePending)return;
 document.getElementById('publishCard').classList.toggle('package-created',!!p.publishCurrent);
 publishResult.hidden=p.publishCurrent||!!p.publishReady&&!['running','failed'].includes(p.publishStatus);
 localCard.classList.toggle('local-test-passed',!!p.localProductionCurrent);document.getElementById('publishPackageBtn').hidden=!!p.publishCurrent;nextHosting.disabled=locked;if(!p.previewCurrent)approvedPreviews.delete(p.id);
 const done=completion(p);
 const canPreview=done[2]&&done[1]&&done[0]&&!buildButton.disabled;
 nextPreview.hidden=!canPreview;nextPreview.style.display=canPreview?'':'none';nextPreview.disabled=locked||document.getElementById('previewBtn').disabled;buildButton.classList.toggle('secondary',canPreview);buildButton.classList.toggle('primary',!canPreview);
 previewReview.hidden=!p.previewCurrent||done[3];
 nextPublish.hidden=!done[3];nextPublish.disabled=locked;
 nextPublish.style.display=done[3]?'':'none';
 previewButton.classList.toggle('primary',!p.previewCurrent);
 previewButton.classList.toggle('secondary',!!p.previewCurrent);if(project!==p.id){project=p.id;document.getElementById('buildCard').classList.remove('rebuild-requested');packageReady=!!p.publishCurrent;selected=readStep(project);
 if(p.buildStatus==='stale'&&done[0]&&done[1])selected=2;
 if(selected<0){
  selected=done.findIndex(x=>!x);
  if(selected<0)selected=4;
 }publishView=p.publishCurrent?'hosting':'package';lastTransfer={};hostingVerified=false;publishOutcome={};savedReview=null;lastEvent='';locked=false;}

 const identity=p.publishCurrent?JSON.stringify([p.id,p.buildToken,p.publishPackageRoot]):'';
 if(identity!==packageIdentity){packageIdentity=identity;publishOutcome={};savedReview=null;lastEvent='';lastTransfer={};publishView='package';}
 const justCreated=!!p.publishCurrent&&!packageReady;packageReady=!!p.publishCurrent;
 if(justCreated){selected=4;publishView='package';requestAnimationFrame(()=>{guide.scrollIntoView({block:'start'});nextHosting.focus({preventScroll:true});});}
 let available=0;while(available<4&&done[available])available++;if(selected>available){selected=available;rememberStep();}
 publishAddress.querySelector('p').textContent=p.publicUrl||'Not configured. Set the final website address in Hosting.';
 localCard.hidden=selected!==4||publishView!=='package'||!!p.publishCurrent;
 publishCard.classList.toggle('awaiting-local-test',!p.localProductionCurrent);
 const buildCard = document.getElementById('buildCard');
 const info=selected===4?publishInstructions[publishView]:instructions[selected];guide.querySelector('h2').textContent=info[0];guide.querySelector('p').textContent=info[1];guide.querySelector('p').hidden=(selected===1&&done[selected])||(selected===3&&p.previewCurrent);if(selected===4&&publishView==='package'&&p.publishCurrent){guide.querySelector('h2').textContent='Your website files are ready';guide.querySelector('p').textContent='Continue to review your website changes if hosting is verified, or connect to hosting first. You can also use Manual upload.';}if(selected===4&&publishView==='package'&&!p.localProductionCurrent){guide.querySelector('h2').textContent=p.publicUrl?'Test your website locally':'Set your website address';guide.querySelector('p').textContent=p.publicUrl?'TWF tests the website files on this computer before preparing the upload package.':'Set the public HTTPS address in Hosting, then check, build and preview your website.';}if(selected===4&&publishView==='hosting'){guide.querySelector('p').textContent=p.publishCurrent?'Your website package is ready on this computer. Saved hosting details may already be filled in. Enter your password if needed, then click Test connection. No upload starts here.':info[1];}if(selected===4&&publishView==='review'){guide.querySelector('p').textContent='This screen may show a review saved earlier. Check its date below. Click Compare files for a fresh content review, then Upload reviewed changes to publish. During upload, unchanged files with matching size and modification time are not downloaded again.';}if(selected===4&&publishView==='hosting'&&lastTransfer.operation==='test'&&lastTransfer.status==='success'){guide.querySelector('p').textContent=window.TlfTransfer?.context().connectionVerified?'Connection verified. Continue to Review before upload.':'Connection verified. Save the hosting settings to continue. No files have been uploaded.';}if(selected===4&&publishView==='review'&&lastTransfer.status!=='running'&&savedReview?.status==='reviewed'){guide.querySelector('p').textContent=Number(savedReview.counts.add)+Number(savedReview.counts.replace)>0?'Review ready. Next: click Upload reviewed changes and confirm to publish your website. No upload has started yet.':'Your website is already up to date. No upload is needed. You can inspect it in File manager.';}if(selected===4&&publishView==='result'&&publishOutcome.status==='success'){guide.querySelector('p').textContent=publishOutcome.operation==='restore'?'Restoration is complete. Inspect the restored files in File manager.':'Website published and verified. Open the published website to check it online. ';}
 if(selected===2&&canPreview){guide.querySelector('p').textContent='Build completed successfully. Choose Next: Preview to inspect the generated website before publishing. Build again is only needed if you want to regenerate the files.';}
 if(selected===2&&p.buildStatus==='stale'){guide.querySelector('p').textContent='The generator or selected theme has changed, or this build predates update tracking. Choose Build again to refresh your website. Nothing is built automatically.';}
 nextHosting.firstChild.textContent=window.TlfTransfer?.context().connectionVerified?'Next: Review before upload ':'Next: Hosting ';
 nextHosting.hidden=selected!==4||publishView!=='package'||!p.publishCurrent;
 const directHosting=!!document.querySelector('.desktop-direct-hosting');
 // Keep verified session across panels; explicit disconnect, idle timeout and project change remain.
 nextReview.hidden=directHosting||publishView!=='hosting'||!p.publishCurrent||!window.TlfTransfer?.context().connectionVerified;
 nextReview.disabled=locked||!!window.TlfTransfer?.context().locked;
 document.querySelector('.tlf-transfer').classList.toggle('show-review-status',!directHosting&&['review','upload','files'].includes(lastTransfer.operation));
 reviewAction.hidden=false;
 main.classList.add('step-mode');main.dataset.publishView=publishView;
 for(let i=0;i<ids.length;i++){const el=document.getElementById(ids[i]);el.classList.toggle('step-active',i===selected);if(i===selected)el.classList.add('workflow-reopened');}
 document.getElementById('buildPhase').classList.toggle('step-container-active',selected>=1&&selected<=3);
 document.getElementById('publishPhase').classList.toggle('step-container-active',selected>=4);
 if(selected===4&&publishView==='hosting'&&window.TlfTransfer?.context().connectionVerified){
  guide.querySelector('h2').textContent='Check your hosting destination';
  guide.querySelector('p').textContent='Confirm the hosting destination, then continue to Review before upload.';
 }
 if(selected===4&&publishView==='review'&&lastTransfer.status!=='running'&&savedReview?.status==='reviewed'){
  const counts=savedReview.counts;
  const items=[Number(counts.add)||0,Number(counts.replace)||0];
  const overview=(items[0]+items[1])+' files ready to upload. '+items[0]+' to add · '+items[1]+' to replace'+(counts.unchanged==null?'':' · '+counts.unchanged+' unchanged');
  guide.querySelector('p').textContent=overview+'. '+guide.querySelector('p').textContent;
 }
 viewServerFiles.hidden=publishOutcome.status!=='success';
 viewServerFiles.disabled=locked;
 const showFiles=false;document.querySelector('.tlf-files').classList.toggle('step-active',showFiles);if(showFiles&&!filesVisible){filesVisible=true;queueMicrotask(()=>{if(filesVisible)window.dispatchEvent(new CustomEvent('tlf-files-open'));});}else if(!showFiles)filesVisible=false;
 overview.querySelectorAll('[data-stage]').forEach((n,i)=>{n.setAttribute('role','button');n.tabIndex=i<=available&&!locked?0:-1;n.setAttribute('aria-disabled',String(i>available||locked));n.setAttribute('aria-current',i===selected?'step':'false');});
 const canUndo=!document.getElementById('publishRecovery').hidden;
 for(const b of tabs.children){
  if(b.dataset.view==='recovery')b.hidden=publishView==='package'||(!canUndo&&publishView!=='recovery');
  b.disabled=locked||(!['package','files','recovery'].includes(b.dataset.view)&&!p.publishCurrent);b.setAttribute('aria-current',b.dataset.view===publishView?'page':'false');}
 const online=result.querySelector('.published-website');online.hidden=!(publishOutcome.operation==='upload'&&publishOutcome.status==='success'&&/^https:\/\//i.test(p.publicUrl||''));if(!online.hidden)online.href=p.publicUrl;result.querySelector('h3').textContent=publishOutcome.operation==='upload'&&publishOutcome.status==='success'?'Publication completed':publishOutcome.operation==='restore'?'Restore result':'Publish result';result.querySelector('.result-next').textContent=publishOutcome.operation==='restore'?'Restoration complete. Open File manager to inspect the restored files.':'You can inspect the hosting files in File manager, or choose Undo a publication if available.';result.querySelector('.result-next').hidden=!(['upload','restore'].includes(publishOutcome.operation)&&publishOutcome.status==='success');
 const reviewModel=twfReviewPresentation(lastTransfer,savedReview);summary.hidden=publishView!=='review'||!reviewModel.visible;reviewProgress.hidden=publishView!=='review'||!reviewModel.running;if(reviewModel.percent===null)reviewProgress.removeAttribute('value');else reviewProgress.value=reviewModel.percent;if(summary.textContent!==reviewModel.text)summary.textContent=reviewModel.text;
 if(selected===4&&publishView==='review'&&reviewModel.running)guide.querySelector('p').textContent='Comparing the current website package with the hosting files. Please wait until the comparison is complete.';
 const outcome=Object.keys(publishOutcome).length?publishOutcome:lastTransfer;const progress=result.querySelector('progress');const model=twfPublishProgress(outcome);progress.hidden=!outcome.total&&outcome.status!=='running';if(model.percent===null)progress.removeAttribute('value');else progress.value=model.percent;emptyRecovery.hidden=!document.getElementById('publishRecovery').hidden;reviewAction.disabled=locked||!p.publishCurrent||!window.TlfTransfer?.context().connectionVerified;const text=(outcome.message||'No hosting operation has started yet.')+model.detail;const resultText=publishOutcome.operation==='upload'&&publishOutcome.status==='success'&&Number.isInteger(publishOutcome.done)
 ? publishOutcome.done+' files uploaded. '+(publishOutcome.message||'')
 : text;
 if(result.querySelector('[role=status]').textContent!==resultText)result.querySelector('[role=status]').textContent=resultText;
 }
 window.TwfWorkspace={select(key){const n=['source','preflight','build','preview','publish'].indexOf(key);if(n>=0)go(n);},render:draw,afterBuild(id){if(current()?.id===id && current()?.buildStatus==='success' && selected===2 && !main.classList.contains('desktop-custom')){draw();rememberStep();}}};
 function go(n){document.getElementById('buildCard').classList.toggle('rebuild-requested',n===2&&selected>2);selected=n;draw();rememberStep();main.scrollTop=0;}
 overview.querySelectorAll('[data-stage]').forEach((n,i)=>{const activate=()=>{if(n.getAttribute('aria-disabled')==='false')go(i);};n.onclick=activate;n.onkeydown=e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();activate();}};});
 window.addEventListener('tlf-transfer',e=>{if(e.detail.projectId!==current()?.id)return;const t=e.detail.transfer||{};if(e.detail.review!==undefined)savedReview=e.detail.review;lastTransfer=t;if(!t.operation)publishOutcome={};if(t.operation==='test')hostingVerified=t.status==='success';locked=['running','awaiting-trust'].includes(t.status);const key=JSON.stringify([e.detail.projectId,t.jobId,t.operation,t.status]);if(['upload','restore'].includes(t.operation))publishOutcome=t;if(key!==lastEvent){lastEvent=key;const oldView=publishView;if(t.status==='awaiting-trust'||t.status==='host-key-changed')publishView='hosting';if(t.operation==='test'&&t.status==='success')publishView='hosting';if(t.operation==='review'&&['running','success'].includes(t.status))publishView='review';if(['upload','restore'].includes(t.operation)&&['running','success','failed'].includes(t.status))publishView='result';if(oldView!==publishView&&selected===4&&!main.classList.contains('desktop-custom'))main.scrollTop=0;}draw();});
 window.addEventListener('tlf-open-file-manager',openHostingFiles);
 window.addEventListener('twf-edit-hosting',()=>{if(selected===4&&!locked){publishView='hosting';draw();main.scrollTop=0;}});
 window.addEventListener('twf-hosting-ready',()=>{if(selected===4&&publishView==='hosting'&&!main.classList.contains('desktop-custom')&&current()?.publishCurrent&&window.TlfTransfer?.context().connectionVerified&&!window.TlfTransfer.context().locked)nextReview.click();});
 window.addEventListener('twf-open-publish-settings',e=>{const p=current();if(!p||locked)return;const node=overview.querySelector('[data-stage="publish"]');if(node?.getAttribute('aria-disabled')!=='false')return;publishView=e.detail==='hosting'&&p.publishCurrent?'hosting':'package';go(4);if(publishView==='hosting')document.querySelector('#transferForm input[name=host]')?.focus();else document.getElementById('publicUrlInput')?.focus();});
 // Existing renderers own the actions; this layer only controls which screen is shown.
 setInterval(draw,300);draw();
})();
