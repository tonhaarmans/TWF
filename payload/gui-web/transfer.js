// Progress is measured from worker counters, never inferred from a file name.
function twfTransferProgress(t, now=Date.now()) {
 const running=t.status==='running', total=Math.max(0,Number(t.total)||0), done=Math.min(total,Math.max(0,Number(t.done)||0));
 const bytes=Math.max(0,Number(t.bytesTotal)||0), completed=Math.min(bytes,Math.max(0,Number(t.bytesDone)||0));
 const transfer=t.phase==='transfer'||t.phase==='refresh';
 const review=t.operation==='review';
 const determinate=total>0&&(transfer||review);
 const percent=determinate?Math.min(100,100*(transfer&&bytes?completed/bytes:done/total)):null;
 const duration=(now-Date.parse(t.transferStartedAt||''))/1000;
 const end=Date.parse(t.finishedAt||'');
 const elapsed=Number.isFinite(end)?(end-Date.parse(t.transferStartedAt||''))/1000:duration;
 const rate=transfer&&elapsed>=2&&completed>0?completed/elapsed:0;
 const fmt=n=>n>=1048576?(n/1048576).toFixed(1)+' MiB':n>=1024?(n/1024).toFixed(1)+' KiB':Math.round(n)+' B';
 const time=n=>Math.ceil(n)<60?Math.ceil(n)+' s':Math.floor(n/60)+' min '+Math.ceil(n%60)+' s';
 const details=[];
 if(total&&(review||transfer))details.push(done+' / '+total+' files '+(review?'checked':'completed'));
 if(transfer&&bytes)details.push(fmt(completed)+' / '+fmt(bytes));
 if(transfer&&rate>0){details.push(fmt(rate)+'/s average');if(running&&bytes>completed)details.push('Estimated '+time((bytes-completed)/rate)+' remaining');}
 if(transfer&&Number(t.fileBytesTotal)>0)details.push('Current file: '+fmt(Math.min(t.fileBytesTotal,t.fileBytesDone||0))+' / '+fmt(t.fileBytesTotal));
 if(t.file)details.push(t.file);
 if(percent!==null)details.unshift(Math.round(percent)+'%');
 return {visible:running||transfer||review, running, percent, text:details.join(' · ')};
}
async function twfReadTransferStatus(url, timeout=10000) {
 const controller=new AbortController();
 const timer=setTimeout(()=>controller.abort(),timeout);
 try {
  const res=await fetch(url,{cache:'no-store',signal:controller.signal});
  const body=await res.text();
  if(!res.ok||!body.trim())throw new Error('Status unavailable (HTTP '+res.status+').');
  return JSON.parse(body);
 }finally{clearTimeout(timer);}
}
function twfHostingTransferMessage(t, verified) {
 if(t.operation!=='files'||['awaiting-trust','host-key-changed'].includes(t.status))return null;
 return verified?'Hosting connection verified.':'Enter your session password and test the connection.';
}
(() => {
  const card=document.getElementById('publishCard');if(!card)return;
  const panel=document.createElement('section');panel.className='tlf-transfer';
  panel.innerHTML=`<h3>Hosting settings</h3><p>Configure and verify your hosting connection. This does not publish your website.</p>
  <div class="hosting-connected" hidden><strong>Connected</strong><span id="hostingTarget"></span><button type="button" class="button secondary" id="disconnectHosting">Disconnect</button><button type="button" class="button secondary" id="editHosting">Edit settings</button></div>
  <form id="transferForm" autocomplete="off"><div class="hosting-fields"><div class="transfer-grid">
  <label>Protocol<select name="protocol"><option value="ftps">FTPS · explicit TLS</option><option value="ftps-implicit">FTPS · implicit TLS</option><option value="sftp">SFTP · SSH</option></select></label>
  <label>Server<input name="host" placeholder="ftp.example.com" required></label><label>Port<input name="port" type="number" min="1" max="65535" value="21" required></label>
  <label>Username<input name="username" required></label><label>Password<input name="password" type="password" autocomplete="new-password"><small>Used for this session; not stored in hosting settings.</small></label>
  <label>Public web folder<input name="publicPath" placeholder="/website" required></label>  </div><details class="transfer-advanced sftp-field"><summary>Advanced SSH key authentication (optional)</summary><p>For normal password login, leave this empty. If your SSH key needs a passphrase, enter it in Password.</p><label>SSH private key file<input name="keyPath" placeholder="Path to your SSH private key"></label></details><details class="transfer-forms"><summary>Optional settings for websites with forms</summary><p>Leave these fields blank if your website has no forms. Form code must be stored outside the public web folder.</p><div class="transfer-grid"><label>Private folder for form files<input name="privatePath" placeholder="/site-runtime/private"><small>The destination visible in FTPS/SFTP, outside the public web folder.</small></label><label>Forms runtime folder on the server<input name="deploymentRoot" placeholder="/home/account/site-runtime"><small>The absolute hosting filesystem path before /private. Your host can provide this path; it may differ from the FTPS/SFTP folder.</small></label></div></details><div class="transfer-destination" id="transferDestination"></div>
  
  </div><div class="transfer-actions"><button type="button" class="button secondary" id="transferTest">Test connection</button><button type="button" class="button secondary" id="transferSave">Save hosting settings</button><button type="button" class="button primary" id="transferOpenFiles" hidden>Open File Manager</button><button type="button" class="button accent" id="transferUpload">Review website changes</button><button type="button" class="button secondary" id="transferCancel" hidden>Cancel transfer</button></div>
  </form><section class="transfer-trust" id="transferTrustPanel" hidden aria-labelledby="transferTrustTitle"><h4 id="transferTrustTitle">Trust this server?</h4><p id="transferTrustExplanation"></p><p><strong id="transferTrustServer"></strong></p><details><summary>Server identity details</summary><code id="transferTrustFingerprint"></code></details><div class="transfer-actions"><button type="button" class="button secondary" id="transferDecline">Cancel connection</button><button type="button" class="button accent" id="transferTrust">Trust this server and connect</button></div></section><div id="transferMessage" class="result-banner neutral" role="status" aria-live="polite">Set your hosting details to begin.</div><progress id="transferProgress" max="100" value="0" hidden></progress><div id="transferDetails" class="transfer-details"></div>`;
  card.append(panel);const form=panel.querySelector('form');const el=id=>document.getElementById(id);
  let project='',loading=false,busy=false,lastSettings={},lastLoaded='',polling=false,challenge=null,confirming=false,requestPending=false,localNotice=null,lastJob='', tested=null, pendingTest=null, editingSettings=false,lastSnapshot=null;
  const current=()=>typeof state!=='undefined'&&state?.selected?state.selected:null;
  const val=n=>form.elements[n].value;
  const settings=()=>Object.fromEntries(['protocol','host','port','username','publicPath','privatePath','deploymentRoot','keyPath'].map(n=>[n,val(n)]));
  const savedSettings=()=>!!lastSettings.host&&Object.entries(settings()).every(([name,value])=>value===String(lastSettings[name]??''));
  const connectionKey=()=>JSON.stringify([settings(),val('password')]);
  let sessionLocked=false, lastActivity=Date.now(), requestEpoch=0;
  const credentials=new Map();
  const credentialKey=()=>JSON.stringify(['protocol','host','port','username','keyPath'].map(n=>val(n)));
  let credentialIdentity=credentialKey();
  function syncCredential(){const key=credentialKey();if(key!==credentialIdentity){credentialIdentity=key;form.elements.password.value=credentials.get(key)||'';tested=null;pendingTest=null;}}
  form.elements.password.addEventListener('input',()=>{credentials.set(credentialKey(),val('password'));});
  function disconnect(){
   if(busy||confirming||requestPending)return;
   tested=null;
   pendingTest=null;
   challenge=null;
   sessionLocked=true;
   el('transferTrustPanel').hidden=true;
   localNotice={jobId:lastJob,text:'Disconnected. Test the connection again. Your session password is retained.',kind:'neutral'};
   message(localNotice.text);
   controls();
   window.dispatchEvent(new CustomEvent('tlf-transfer',{detail:{projectId:project,transfer:lastSnapshot||{}}}));
  }
  el('disconnectHosting').onclick=disconnect;
  function controls(){const s=current();panel.hidden=!s;const ready=!!s?.publishCurrent;const waiting=!!challenge;const locked=busy||loading||waiting||confirming||requestPending;el('transferUpload').disabled=locked||!ready;el('transferSave').disabled=locked;el('transferTest').disabled=locked;const saved=savedSettings();
  const verified=!sessionLocked&&tested===connectionKey();
  const compact=verified&&saved&&!editingSettings&&!waiting;
  el('transferSave').hidden=saved||!verified;el('transferSave').disabled=locked||!verified;el('transferTest').hidden=verified&&!saved;
  panel.classList.toggle('hosting-compact',compact);
  panel.querySelector('.hosting-connected').hidden=!compact;
  el('transferOpenFiles').hidden=!compact;el('transferOpenFiles').disabled=locked;
  el('hostingTarget').textContent=settings().host+' → '+settings().publicPath;
  el('editHosting').disabled=locked;el('disconnectHosting').disabled=locked;
  const primary=locked?'':verified&&!saved?'transferSave':'transferTest';
  for(const id of ['transferSave','transferTest','transferUpload']){
    el(id).classList.remove('accent');el(id).classList.toggle('primary',id===primary);
    el(id).classList.toggle('secondary',id!==primary);
  }
  el('transferCancel').hidden=!busy;el('transferCancel').disabled=requestPending;el('transferTrust').disabled=confirming;el('transferDecline').disabled=confirming;for(const input of form.querySelectorAll('input,select'))input.disabled=locked;panel.querySelectorAll('.sftp-field').forEach(n=>n.hidden=val('protocol')!=='sftp');el('transferDestination').textContent=val('host')?`${val('username')} @ ${val('host')}:${val('port')} → ${val('publicPath')||'choose public folder'}`:'Enter your hosting details to test the connection.';}
  function message(text,kind='neutral'){el('transferMessage').textContent=text;el('transferMessage').className='result-banner '+kind;}
  async function responseData(res){const text=await res.text();if(!text.trim())throw new Error(`Publish service returned an empty response (HTTP ${res.status}). Close TWF, apply the latest Publish update and restart.`);try{return JSON.parse(text);}catch{throw new Error(`Publish service returned an invalid response (HTTP ${res.status}). Check the Publish update and restart TWF.`);}}
  async function call(action,body={}){const res=await fetch('transfer-api.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action,projectId:project,...body}),cache:'no-store'});const r=await responseData(res);if(!res.ok||!r.ok)throw new Error(r.error||'Transfer request failed.');return r;}
  function render(t={},data={}){if(requestPending)return;lastSnapshot=t;if(t.status==='failed'&&/authentication failed|password rejected|login failed|access denied/i.test(t.message||'')){tested=null;sessionLocked=true;}const completedTest=t.operation==='test'&&t.status==='success'&&pendingTest!==null;if(t.operation==='test'&&['failed','host-key-changed','cancelled'].includes(t.status))pendingTest=null;if(t.status==='host-key-changed'){tested=null;sessionLocked=true;}if(t.operation==='test'&&t.status==='success'&&pendingTest!==null){tested=pendingTest;pendingTest=null;sessionLocked=false;lastActivity=Date.now();editingSettings=false;if(val('password'))call('session-store',{settings:settings(),password:val('password'),jobId:t.jobId}).catch(()=>{});}if(localNotice&&t.jobId===localNotice.jobId&&tested!==connectionKey()){message(localNotice.text,localNotice.kind);if(t.operation==='files'&&t.status!=='running'){el('transferProgress').hidden=true;el('transferDetails').textContent='';}controls();window.dispatchEvent(new CustomEvent('tlf-transfer',{detail:{projectId:project,transfer:t,review:savedSettings()?data.review:null,recoveries:data.recoveries}}));return;}localNotice=null;lastJob=t.jobId;busy=t.status==='running';challenge=t.status==='awaiting-trust'&&t.challengeId?{id:t.challengeId,server:t.server}:null;const changed=t.status==='host-key-changed';el('transferTrustPanel').hidden=!(challenge||changed);el('transferTrust').hidden=!challenge;el('transferDecline').hidden=!challenge;if(challenge||changed){el('transferTrustTitle').textContent=changed?'Server identity changed':'Trust this server?';el('transferTrustExplanation').textContent=changed?'TWF has blocked the connection because this server now uses a different identity. Contact your hosting provider before reconnecting.':'This is your first connection to this server. If this is the hosting server you intended to use, trust it to continue. TWF will remember its identity and check it on future connections.';el('transferTrustServer').textContent=`${t.server.host}:${t.server.port}`;el('transferTrustFingerprint').textContent=t.server.fingerprint;}const hostingMessage=twfHostingTransferMessage(t,tested===connectionKey()&&savedSettings()&&!editingSettings);if(hostingMessage!==null)message(hostingMessage,tested===connectionKey()?'ok':'neutral');else if(t.message)message(t.message+(t.operation==='test'&&t.status==='success'?(savedSettings()?(panel.classList.contains('desktop-direct-hosting')?'':' Next: review before upload.'):' Save the verified hosting settings to continue.'):t.operation==='review'&&t.status==='success'?' Next: check the review, then click Upload reviewed changes.':''),t.status==='success'?'ok':(t.status==='failed'||t.status==='host-key-changed')?'fail':'neutral');if(tested===connectionKey()&&!busy&&!challenge&&/^Disconnected\./.test(el('transferMessage').textContent))message('Connected. You can compare website changes now.','ok');const model=twfTransferProgress(t);const progress=el('transferProgress');progress.hidden=hostingMessage!==null||!model.running;if(model.percent===null)progress.removeAttribute('value');else progress.value=model.percent;progress.setAttribute('aria-label','Transfer progress');el('transferDetails').textContent=hostingMessage===null&&model.visible?model.text:'';if(hostingMessage===null&&t.retainedFolders?.length)el('transferDetails').textContent+=' · Retained folders: '+t.retainedFolders.join(', ');controls();window.dispatchEvent(new CustomEvent('tlf-transfer',{detail:{projectId:project,transfer:t,review:savedSettings()?data.review:null,recoveries:data.recoveries}}));if(completedTest&&window.TlfTransfer.context().connectionVerified)window.dispatchEvent(new CustomEvent('twf-hosting-ready',{detail:{projectId:project}}));}
  async function poll(){if(polling)return;const s=current();if(!s){panel.hidden=true;return;}const changed=project!==s.id;if(changed){lastSnapshot=null;editingSettings=false;tested=null;pendingTest=null;sessionLocked=false;project=s.id;localNotice=null;requestPending=false;lastJob='';lastLoaded='';lastSettings={};challenge=null;confirming=false;el('transferTrustPanel').hidden=true;form.reset();message('Loading hosting settings…');el('transferProgress').hidden=true;el('transferDetails').textContent='';loading=true;busy=false;controls();}const requestProject=project, epoch=requestEpoch;polling=true;
    try{const r=await twfReadTransferStatus('transfer-api.php?action=status&projectId='+encodeURIComponent(requestProject));if(project!==requestProject||current()?.id!==requestProject||epoch!==requestEpoch)return;if(!r.ok)throw new Error(r.error);if(lastLoaded!==project){lastSettings=r.settings||{};for(const [n,v] of Object.entries(lastSettings))if(form.elements[n])form.elements[n].value=v;credentialIdentity=credentialKey();form.elements.password.value=credentials.get(credentialIdentity)||'';lastLoaded=project;if(lastSettings.host){try{const cached=await call('session-read',{settings:settings()});if(project!==requestProject||current()?.id!==requestProject||epoch!==requestEpoch)return;if(cached.password&&!form.elements.password.value){form.elements.password.value=cached.password;credentials.set(credentialIdentity,cached.password);}if(cached.verified&&cached.password===val('password')){tested=connectionKey();sessionLocked=false;}}catch{}}message(tested===connectionKey()?'Hosting verified. Your session password is retained.':lastSettings.host?'Hosting settings loaded. Enter your session password, then click Test connection.':'Set your hosting details to begin.');}loading=false;render(r.transfer,r);}
    catch(e){if(project===requestProject&&current()?.id===requestProject){
     loading=false;message('Waiting for transfer status. Retrying automatically…','neutral');
     if(busy&&!requestPending&&lastSnapshot?.status==='running')window.dispatchEvent(new CustomEvent('tlf-transfer',{detail:{projectId:project,transfer:{...lastSnapshot,message:'Waiting for transfer status. Retrying automatically…'}}}));
     controls();
    }}finally{polling=false;}
  }
  form.addEventListener('submit',e=>e.preventDefault());form.addEventListener('input',()=>{syncCredential();controls();});form.elements.protocol.addEventListener('change',()=>{form.elements.port.value=val('protocol')==='sftp'?'22':val('protocol')==='ftps-implicit'?'990':'21';syncCredential();controls();});
  async function act(action,command){
   if(action==='save'&&tested!==connectionKey()){message('Test the connection before saving settings.','fail');return;}
   if(!['save','test'].includes(action)&&(sessionLocked||tested!==connectionKey()||!savedSettings()||editingSettings)){
    const text='Disconnected. Test the connection again in Hosting.';
    message(text,'fail');
    if(action==='files')throw new Error(text);
    return;
   }
if(!form.checkValidity()){const invalid=[...form.elements].find(n=>n.validity&&!n.validity.valid);const text='Complete the hosting field: '+(invalid?.name||'hosting settings')+'. Open Hosting to correct it.';message(text,'fail');if(action==='files')throw new Error(text);form.reportValidity();return;}const captured=project;if(action==='test'){tested=null;pendingTest=connectionKey();}localNotice=null;lastSnapshot=null;requestEpoch++;requestPending=true;busy=true;controls();window.dispatchEvent(new CustomEvent('tlf-transfer',{detail:{projectId:project,transfer:{status:'running',operation:action,fileOp:action==='files'?command?.op:'',message:'Starting file operation…'}}}));message(action==='upload'?'Starting reviewed upload…':action==='review'?'Checking changes and saving backups…':action==='restore'?'Checking recovery files…':action==='test'?'Starting connection test…':action==='files'?'Starting file operation…':'Saving hosting settings…');try{const r=await call(action,{settings:settings(),password:val('password'),command,refreshPath:window.TlfFiles?.remotePath()||'',releaseId:command?.releaseId});if(project!==captured)return;if(action==='save'){lastSettings=settings();editingSettings=false;}requestPending=false;message(r.message);if(action==='save'){busy=false;localNotice={jobId:lastJob,text:r.message,kind:'ok'};}await poll();if(action==='save'&&project===captured&&window.TlfTransfer.context().connectionVerified)window.dispatchEvent(new CustomEvent('twf-hosting-ready',{detail:{projectId:captured}}));}catch(e){if(project!==captured)return;if(action==='test')pendingTest=null;requestPending=false;localNotice={jobId:lastJob,text:e.message,kind:'fail'};message(e.message,'fail');busy=false;window.dispatchEvent(new CustomEvent('tlf-transfer',{detail:{projectId:project,transfer:{status:'failed',operation:action,fileOp:action==='files'?command?.op:'',message:e.message}}}));}controls();}
  el('transferTrust').onclick=async()=>{if(!challenge||confirming)return;const captured=project;const id=challenge.id;confirming=true;controls();try{const r=await call('trust',{settings:settings(),password:val('password'),challengeId:id});if(project!==captured)return;challenge=null;message(r.message);await poll();}catch(e){if(project===captured)message(e.message,'fail');}finally{if(project===captured){confirming=false;controls();}}};
  el('transferDecline').onclick=async()=>{try{await call('cancel');challenge=null;message('Server was not trusted. No password or files were sent.');await poll();}catch(e){message(e.message,'fail');}controls();};
  el('editHosting').onclick=()=>{editingSettings=true;controls();window.dispatchEvent(new CustomEvent('twf-edit-hosting'));form.elements.protocol.focus();};
  el('transferOpenFiles').onclick=()=>window.dispatchEvent(new CustomEvent('twf-show-files'));el('transferSave').onclick=()=>act('save');el('transferTest').onclick=()=>act('test');el('transferUpload').onclick=()=>act('review');async function cancel(){if(!busy||requestPending)return false;try{await call('cancel');message('Cancelling transfer…');return true;}catch(e){message(e.message,'fail');return false;}}
  el('transferCancel').onclick=cancel;
  window.TlfTransfer={run:act,disconnect,cancel,context:()=>({projectId:project,hostingConfigured:!!lastSettings.host&&lastLoaded===project,connectionVerified:project===current()?.id&&!sessionLocked&&tested===connectionKey()&&savedSettings()&&!editingSettings,settings:settings(),publishCurrent:!!current()?.publishCurrent,locked:project!==current()?.id||busy||loading||!!challenge||confirming||requestPending})};setInterval(poll,1000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll();});window.addEventListener('focus',poll);poll();
})();
