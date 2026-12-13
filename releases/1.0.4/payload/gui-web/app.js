let state = null;
let previewRequestPending = false;
let openedLocalProductionFor = '';

const $ = (id) => document.getElementById(id);

async function api(path, options = {}) {
  const res = await fetch(path, {
    headers: {'Content-Type':'application/json'},
    cache: 'no-store',
    ...options
  });
  const data = await res.json();
  if (!res.ok || data.ok === false) {
    const err = new Error(data.error || 'RP request failed');
    err.output = data.output || data.details || '';
    err.exitCode = data.exitCode;
    throw err;
  }
  return data;
}

function showToast(text) {
  const t = $('toast');
  t.textContent = text;
  t.hidden = false;
  clearTimeout(showToast.timer);
  showToast.timer = setTimeout(() => t.hidden = true, 3600);
}

function setWorkflowStage(name, mode) {
  const el = document.querySelector(`.workflow-node[data-stage="${name}"]`);
  if (!el) return;
  el.classList.remove('done', 'current');
  if (mode) el.classList.add(mode);
}

function sourceWorkflowDone(p) {
  if (p.source === 'TheBrain') return p.sourceSyncStatus === 'success';
  if (p.source === 'Spreadsheet' || p.source === 'RP JSON' || p.source === 'Office document' || p.source === 'Markdown' || p.source === 'OPML') return !!p.sourceReady && p.sourceSyncStatus === 'success';
  return !!p.sourceReady;
}

function renderWorkflow(p) {
  const stages=['source','preflight','build','preview','local','publish'];
  stages.forEach(name => setWorkflowStage(name, ''));

  const sourceDone = sourceWorkflowDone(p);
  const preflightDone = p.preflightStatus === 'success';
  const buildDone = p.buildStatus === 'success';
  const previewDone = !!p.previewCurrent;
  const localDone = !!p.localProductionCurrent;
  const publishDone = !!p.publishCurrent;

  const done = {source:sourceDone, preflight:preflightDone, build:buildDone, preview:previewDone, local:localDone, publish:publishDone};
  for (const name of stages) {
    if (done[name]) setWorkflowStage(name, 'done');
  }

  const current =
    !sourceDone ? 'source' :
    !preflightDone ? 'preflight' :
    !buildDone ? 'build' :
    !previewDone ? 'preview' :
    !localDone ? 'local' :
    !publishDone ? 'publish' : '';

  if (current) setWorkflowStage(current, 'current');
}

function setPrimaryAction(p) {
  const sourceDone = sourceWorkflowDone(p);
  const preflightDone = p.preflightStatus === 'success';
  const buildDone = p.buildStatus === 'success';
  const previewDone = !!p.previewCurrent;
  const localDone = !!p.localProductionCurrent;

  const primaryById = {
    preflightBtn: sourceDone && !preflightDone,
    buildBtn: sourceDone && preflightDone && !buildDone,
    previewBtn: sourceDone && preflightDone && buildDone && !previewDone,
    localProductionBtn: sourceDone && preflightDone && buildDone && previewDone && !localDone
  };

  for (const [id, isPrimary] of Object.entries(primaryById)) {
    const btn = $(id);
    if (btn) btn.classList.toggle('primary', isPrimary);
  }
}

function setWorkflowVisibility(p) {
  // Progressive workflow: completed steps collapse; only one work card is active.
  const sourceDone = sourceWorkflowDone(p);
  const preflightDone = p.preflightStatus === 'success';
  const buildDone = p.buildStatus === 'success';
  const previewDone = !!p.previewCurrent;
  const localDone = !!p.localProductionCurrent;
  const publishDone = !!p.publishCurrent;

  const show = (id, visible) => {
    const el=$(id);
    if (el) el.hidden=!visible;
  };

  // Phase containers follow the current source state. Old successful build/preview
  // state must never make later phases look available after the source becomes dirty.
  const buildPhaseAvailable = sourceDone;
  const previewAvailable = sourceDone && preflightDone && buildDone;
  const publishPhaseAvailable = previewAvailable && previewDone;

  show('sourcePhase', true);
  show('buildPhase', buildPhaseAvailable);
  show('publishPhase', publishPhaseAvailable);

  // One active card at a time; completed cards remain visible only while their
  // prerequisite chain is still valid for the current source.
  show('preflightCard', sourceDone);
  show('buildCard', sourceDone && preflightDone);
  show('previewCard', previewAvailable);
  show('publishCard', publishPhaseAvailable);

  const states = [
    ['preflightCard', preflightDone],
    ['buildCard', buildDone],
    ['previewCard', previewDone],
    ['localCard', localDone],
    ['publishCard', publishDone]
  ];
  for (const [id, done] of states) {
    const el=$(id);
    if (el) el.classList.toggle('workflow-complete', done);
  }

  const sourcePhase=$('sourcePhase');
  if (sourcePhase) sourcePhase.classList.toggle('workflow-complete', sourceDone);

  // Once a phase has progressed, its large heading no longer needs to repeat
  // the workflow context. The compact completed cards provide that context.
  show('sourcePhaseHeading', !sourceDone);
  show('buildPhaseHeading', !(preflightDone || buildDone || previewDone));
  show('publishPhaseHeading', !(localDone || publishDone));
}


function installWorkflowReopeners(){
  for(const id of ['preflightCard','buildCard','previewCard','localCard','publishCard']){
    const el=$(id); if(!el||el.dataset.reopenerInstalled) continue;
    el.dataset.reopenerInstalled='1';
    el.addEventListener('click',e=>{
      if(!el.classList.contains('workflow-complete')||e.target.closest('button,a,input,select,textarea,summary')) return;
      el.classList.toggle('workflow-reopened');
    });
  }
  const el=$('sourcePhase');
  if(el&&!el.dataset.reopenerInstalled){
    el.dataset.reopenerInstalled='1';
    el.addEventListener('click',e=>{
      if(!el.classList.contains('workflow-complete')||e.target.closest('button,a,input,select,textarea,summary')) return;
      el.classList.toggle('workflow-reopened');
    });
  }
}

function twfLocalBuildText(p) {
  const labels={cancelled:'Cancelled',success:'Successful',failed:'Failed',existing:'Existing build',stale:'Build again required'};
  const date=new Date(Number(p.buildStamp)*1000);
  return labels[p.buildStatus]&&Number(p.buildStamp)>0&&!Number.isNaN(date.getTime()) ? labels[p.buildStatus]+' - '+date.toLocaleString(undefined,{day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit',hour12:false}) : p.buildText;
}

function render(s) {
  installWorkflowReopeners();
  state = s;
  renderProjectList($('projects'), s);

  const p = s.selected;
  document.body.dataset.websiteState = p ? 'selected' : (s.projects.length ? 'unselected' : 'empty');
  if (!p) {
    $('projectName').textContent = '';
    $('projectMeta').textContent = '';
    $('lastBuild').textContent = '';
    $('buildStatus').textContent = '—';
    $('previewStatus').textContent = '—';
    $('previewBtn').disabled = true;
    return;
  }

  renderWorkflow(p);
  setWorkflowVisibility(p);
  setPrimaryAction(p);

  $('projectName').textContent = p.name;
  $('projectMeta').textContent = `Source: ${p.source} | Theme: ${p.theme} | Type: ${p.type}`;
  $('lastBuild').textContent = `Last build: ${twfLocalBuildText(p)}`;
  $('sourceStatus').textContent = p.sourceText || '—';
  const sr = $('sourceResult');
  const sm = $('sourceMeta');
  const isBrainSource = p.source === 'TheBrain';
  const isSpreadsheetSource = p.source === 'Spreadsheet';
  const isRpJsonSource = p.source === 'RP JSON';
  const isTextSource=['Markdown','OPML'].includes(p.source);
  const isDocumentSource = p.source === 'Office document' || isTextSource;
  $('textSourceFolderUpdateBtn').hidden=p.source!=='Markdown';
  $('documentWarnings').hidden = !(isDocumentSource || isSpreadsheetSource) || !(p.documentWarnings || []).length;
  $('documentWarnings').textContent = (p.documentWarnings || []).join(' · ');
  if (isDocumentSource) {
    sr.className=p.sourceReady?'result-banner ok source-result':'result-banner fail source-result';
    sr.textContent=p.sourceMessage || 'Choose a DOCX or ODT document.';
  }
  else if (isSpreadsheetSource) {
    sr.className = p.sourceReady ? 'result-banner ok source-result' : 'result-banner fail source-result';
    sr.textContent = p.sourceReady ? ('✓ ' + (p.sourceMessage || 'Spreadsheet imported into graph.json.')) : (p.sourceMessage || 'Spreadsheet Source is not ready.');
  }
  else if (isRpJsonSource) {
    sr.className = p.sourceReady ? 'result-banner ok source-result' : 'result-banner fail source-result';
    sr.textContent = p.sourceReady ? ('✓ ' + (p.sourceMessage || 'RP JSON validated and active.')) : (p.sourceMessage || 'Choose a canonical RP JSON file.');
  }
  else if (!isBrainSource) {
    sr.className = p.sourceReady ? 'result-banner neutral source-result' : 'result-banner fail source-result';
    sr.textContent = p.sourceReady ? (p.source==='Blank project' ? 'No external source. Use Pages & add content to create or edit pages.' : 'Website content is managed in this project. Use Pages & add content to manage editable pages.') : 'graph.json is missing';
  }
  else if (p.sourceSyncStatus === 'running') { sr.className='result-banner neutral source-result'; sr.textContent='Updating website content…'; }
  else if (p.sourceSyncStatus === 'success') { sr.className='result-banner ok source-result'; sr.textContent='✓ Source ready — website content updated'; }
  else if (p.sourceSyncStatus === 'failed') {
    sr.className='result-banner fail source-result';
    const detail=(p.sourceMessage || 'The website content update did not complete.').trim();
    sr.textContent='Website content update failed — ' + detail;
  }
  else if (p.sourceSyncStatus === 'awaiting-export' && p.sourceReady) { sr.className='result-banner neutral source-result'; sr.textContent='New TheBrain export found. Choose Import source content or Update source content.'; }
  else if (p.sourceSyncStatus === 'awaiting-export') { sr.className='result-banner neutral source-result'; sr.textContent='Export folder is ready. Export your Brain from TheBrain into this folder.'; }
  else if (p.sourceReady) { sr.className='result-banner neutral source-result'; sr.textContent='New source content is ready'; }
  else { sr.className='result-banner fail source-result'; sr.textContent='Export your Brain as JSON into the project export folder. Choose Open folder to locate it.'; }
  sm.textContent = p.sourcePath || ''; sm.hidden = !sm.textContent;

  const conflictCard=$('contentConflictCard');
  const conflicts=p.contentConflict?.conflicts || [];
  const conflict=conflicts[0] || null;
  if(conflictCard){
    conflictCard.hidden=!conflict;
    if(conflict){
      $('contentConflictTitle').textContent=conflict.title || conflict.url || 'page';
      const ready=!!conflict.detailsReady;
      $('keepEditableBtn').disabled=!ready || p.sourceSyncStatus==='running';
      $('useSourceBtn').disabled=!ready || p.sourceSyncStatus==='running';
      $('compareConflictBtn').disabled=!ready;
      $('contentConflictHint').textContent=ready
        ? (conflicts.length>1 ? `${conflicts.length} conflicts detected. Resolve this one first; RP will then check the remaining conflicts.` : 'Choose explicitly which content RP should keep. No choice is made automatically.')
        : 'Click Update website content once more to prepare safe comparison details for this existing conflict.';
    }
  }
  $('viewImportReportBtn').hidden = !(isBrainSource && p.sourceSyncStatus === 'success');
  $('spreadsheetMediaBtn').hidden = !isSpreadsheetSource;
  $('sourceSyncBtn').hidden = !(isBrainSource || isSpreadsheetSource || isRpJsonSource || isDocumentSource);
  $('sourceSyncBtn').textContent = isTextSource ? 'Choose updated source file / ZIP' : isSpreadsheetSource
    ? 'Choose new spreadsheet'
    : (isDocumentSource ? 'Choose updated document' : (isRpJsonSource ? 'Choose new JSON' : 'Update website content'));
  $('sourceSyncBtn').disabled = isBrainSource ? (!p.sourceReady || p.sourceSyncStatus === 'running') : false;
  $('sourceUpdateNotice').hidden = !(isBrainSource || isSpreadsheetSource || isRpJsonSource || isDocumentSource);
  $('openSourceFolderBtn').disabled = false;
  $('openSourceFolderBtn').textContent = (isBrainSource || isSpreadsheetSource || isRpJsonSource || isDocumentSource) ? 'Open source folder' : 'Open project folder';
  if($('qaBuildProblem').dataset.project!==p.id)$('qaBuildProblem').hidden=true;
  $('buildStatus').textContent = twfLocalBuildText(p);

  const rb = $('preflightResult');
  if (p.preflightStatus === 'success') {
    rb.className = 'result-banner ok';
    rb.textContent = p.preflightText?.replace(/preflight/gi, 'Website check') || 'Website check passed.';
  } else if (p.preflightStatus === 'failed') {
    rb.className = 'result-banner fail';
    rb.textContent = p.preflightText?.replace(/preflight/gi, 'Website check') || 'Website check failed.';
  } else {
    rb.className = 'result-banner neutral';
    rb.textContent = 'Website not checked yet.';
  }
  $('previewStatus').textContent = p.previewText;
  $('localProductionStatus').textContent = !p.publicUrl
    ? 'Save your website address to run the local test.'
    : p.localProductionRunStatus === 'failed'
    ? (p.localProductionRunMessage || 'Local Production Test failed')
    : (p.localProductionText || 'Current build has not passed Local Production Test yet');
  $('publishStatus').textContent = p.publishCurrent ? 'Package ready' : (p.publishStatus === 'running' ? 'Creating package…' : (p.publishStatus === 'failed' ? 'Failed' : (p.publishReady ? 'Ready' : 'Waiting')));
  const pr = $('publishResult');
  const pm = $('publishMeta');
  const of = $('openPublishFolderBtn');
  const oi = $('openPublishInstructionsBtn');
  const ug = $('uploadGuidance');
  if (p.publishStatus === 'running') {
    pr.className = 'result-banner neutral publish-result';
    pr.textContent = p.publishMessage || 'Creating publish package…';
    pm.hidden = true; of.hidden = true; oi.hidden = true; ug.hidden = true;
  } else if (p.publishCurrent) {
    pr.className = 'result-banner ok publish-result';
    pr.textContent = 'Publish package ready';
    const when = p.publishFinishedAt ? new Date(p.publishFinishedAt).toLocaleString() : '';
    const zip = p.publishZipPath ? p.publishZipPath.split(/[\\/]/).pop() : '';
    pm.textContent = [when, zip].filter(Boolean).join('  ·  ');
    pm.hidden = !pm.textContent; of.hidden = false; oi.hidden = false; ug.hidden = false;
  } else if (p.publishStatus === 'failed') {
    pr.className = 'result-banner fail publish-result';
    pr.textContent = p.publishMessage || 'Publish package creation failed';
    pm.hidden = true; of.hidden = true; oi.hidden = true; ug.hidden = true;
  } else {
    pr.className = 'result-banner neutral publish-result';
    pr.textContent = p.publishReady ? 'Ready to create publish package' : 'Waiting for validated build';
    pm.hidden = true; of.hidden = true; oi.hidden = true; ug.hidden = true;
  }

  const pd = $('preflightDetails');
  const po = $('preflightOutput');
  const preflightTechnicalOutput = p.preflightOutput || '';
  if (preflightTechnicalOutput.trim()) {
    po.textContent = preflightTechnicalOutput;
    pd.hidden = false;
  } else {
    po.textContent = '';
    pd.hidden = true;
  }

  const bd = $('buildDetails');
  const bo = $('buildOutput');
  const buildTechnicalOutput = p.buildOutput || '';
  // Keep the native <details> open state across refreshes. Successful builds
  // have technical output too; older builds may predate persisted build logs.
  const buildHasRun = ['success','failed','stale'].includes(p.buildStatus);
  bo.textContent = buildTechnicalOutput.trim() ||
    (buildHasRun ? 'No detailed output was saved for this build. Use Build again to record a new report.' : '');
  bd.hidden = !buildHasRun;
  if(p.buildStatus==='cancelled')bd.open=false;
  // Never force bd.open=false while rendering: it collapses the user control.

  $('preflightCard').classList.toggle('action-complete', p.preflightStatus === 'success');
  $('buildCard').classList.toggle('action-complete', p.buildStatus === 'success');
  $('previewCard').classList.toggle('action-complete', !!p.previewCurrent);
  $('preflightBtn').disabled = (p.buildStatus === 'building');
  $('buildBtn').disabled = buildRequestPending || (p.buildStatus === 'building');
  $('buildActivity').hidden = !(buildRequestPending || p.buildStatus === 'building');
  $('buildBtn').textContent = buildRequestPending ? 'Building…' : ['success','stale','existing','cancelled'].includes(p.buildStatus) ? 'Build again' : 'Build website';
  $('previewBtn').disabled = previewRequestPending || !!s.pendingPreview || (p.buildStatus !== 'success');
  $('localProductionBtn').disabled = !p.publicUrl || !p.previewCurrent || p.buildStatus !== 'success' || p.localProductionRunStatus === 'running';
  $('localProductionBtn').textContent = p.localProductionRunStatus === 'running' ? 'Testing…' : 'Run local test';
  $('publishPackageBtn').disabled = !p.publishReady;
  $('previewBtn').textContent = (previewRequestPending || s.pendingPreview) ? 'Starting Preview…' : p.previewCurrent ? 'Open preview again' : 'Preview Now';

  $('footerStatus').textContent = p.previewCurrent
    ? 'Current build previewed'
    : ((previewRequestPending || s.pendingPreview) ? 'Preview is starting…' : 'TransLucid Web Factory is ready');
}

let twfAddressEpoch = 0;
let twfRefreshIssued = 0, twfRefreshRendered = 0;
async function refresh(addressFinal = false) {
  if (window.twfAddressSavePending && addressFinal !== true) return;
  const epoch = twfAddressEpoch, sequence = ++twfRefreshIssued;
  try {
    const data = await api('/api.php?action=state');
    if ((window.twfAddressSavePending && addressFinal !== true) || epoch !== twfAddressEpoch || sequence < twfRefreshRendered) return;
    twfRefreshRendered = sequence;
    render(data);
    window.TwfWorkspace?.render();
  } catch (e) {
    $('footerStatus').textContent = e.message;
  }
}

let spreadsheetUpdateMediaFiles = [];

function appendSpreadsheetMedia(form, files) {
  if (!files || !files.length) return;
  const imageExt = /\.(png|jpe?g|gif|webp|svg)$/i;
  const imageFiles = Array.from(files).filter(file => imageExt.test(file.name || ''));
  if (!imageFiles.length) return;
  const paths = [];
  imageFiles.forEach(file => {
    form.append('spreadsheetMedia[]', file, file.name);
    paths.push(file.webkitRelativePath || file.name);
  });
  form.append('spreadsheetMediaPaths', JSON.stringify(paths));
}

$('spreadsheetMediaBtn').onclick = () => {
  if (!state?.selected || state.selected.source !== 'Spreadsheet') return;
  const input = $('spreadsheetMediaUpdateInput');
  input.value = '';
  input.click();
};

$('spreadsheetMediaUpdateInput').addEventListener('change', e => {
  const allFiles = Array.from(e.target.files || []);
  const imageExt = /\.(png|jpe?g|gif|webp|svg)$/i;
  spreadsheetUpdateMediaFiles = allFiles.filter(file => imageExt.test(file.name || ''));
  if (!spreadsheetUpdateMediaFiles.length) {
    $('spreadsheetMediaBtn').textContent = 'Choose media folder';
    showToast('No supported images found in that folder.');
    return;
  }
  const root = allFiles[0]?.webkitRelativePath
    ? allFiles[0].webkitRelativePath.split('/')[0]
    : 'selected folder';
  const n = spreadsheetUpdateMediaFiles.length;
  $('spreadsheetMediaBtn').textContent = `Media: ${root} (${n} ${n === 1 ? 'image' : 'images'})`;
  showToast(`${n} ${n === 1 ? 'image' : 'images'} selected. Now choose the spreadsheet to import.`);
});

function activeContentConflict(){
  return state?.selected?.contentConflict?.conflicts?.[0] || null;
}

function openContentConflictCompare(){
  const c=activeContentConflict(); if(!c || !c.detailsReady) return;
  $('contentConflictCompareTitle').textContent='Compare content — ' + (c.title || c.url || 'page');
  $('contentConflictCompareMeta').textContent=c.url || '';
  $('contentConflictSource').textContent=c.sourceContent || '';
  $('contentConflictEditable').textContent=c.editableContent || '';
  $('contentConflictModal').hidden=false;
}

function closeContentConflictCompare(){ $('contentConflictModal').hidden=true; }

async function resolveContentConflict(choice){
  const c=activeContentConflict(); if(!c || !c.detailsReady || !state?.selected) return;
  const label=choice==='source'?'Use text from source':'Keep existing HTML';
  const buttons=[$('keepEditableBtn'),$('useSourceBtn'),$('compareKeepEditableBtn'),$('compareUseSourceBtn')].filter(Boolean);
  buttons.forEach(b=>b.disabled=true);
  try{
    const r=await api('/api.php?action=content-conflict-resolve',{method:'POST',body:JSON.stringify({projectId:state.selected.id,nodeId:c.id,choice})});
    closeContentConflictCompare();showToast(r.message || `${label} selected.`);await refresh();
  }catch(e){showToast(e.message);await refresh();}
  finally{buttons.forEach(b=>b.disabled=false);}
}

$('keepEditableBtn').onclick=()=>resolveContentConflict('editable');
$('useSourceBtn').onclick=()=>resolveContentConflict('source');
$('compareConflictBtn').onclick=openContentConflictCompare;
$('contentConflictCompareClose').onclick=closeContentConflictCompare;
$('compareCancelBtn').onclick=closeContentConflictCompare;
$('compareKeepEditableBtn').onclick=()=>resolveContentConflict('editable');
$('compareUseSourceBtn').onclick=()=>resolveContentConflict('source');
$('contentConflictModal').addEventListener('click',e=>{if(e.target===$('contentConflictModal'))closeContentConflictCompare();});

$('sourceSyncBtn').onclick = async () => {
  if (!state?.selected) return;
  if(['Markdown','OPML'].includes(state.selected.source)){const input=$('textSourceUpdateInput');input.accept=state.selected.source==='OPML'?'.opml':'.md,.markdown,.zip';input.value='';input.click();return;}
  if (state.selected.source === 'Office document') {
    if(Object.keys(state.selected.documentLanguages||{}).length){await openProjectSettings();setTimeout(()=>window.dispatchEvent(new CustomEvent('project-workspace-section',{detail:'content'})),0);showToast('Choose the document language in Content, then choose the updated document.');return;}
    const input=$('documentUpdateInput');input.value='';input.click();return;
  }
  if (state.selected.source === 'Spreadsheet') {
    const input=$('spreadsheetUpdateInput');
    input.value='';
    input.click();
    return;
  }
  if (state.selected.source === 'RP JSON') {
    const input=$('rpJsonUpdateInput');
    input.value='';
    input.click();
    return;
  }
  const btn=$('sourceSyncBtn'), old=btn.textContent; btn.disabled=true; btn.textContent='Updating…';
  try { await api('/api.php?action=source-sync',{method:'POST',body:JSON.stringify({projectId:state.selected.id})}); showToast('Website content update started.'); await refresh(); }
  catch(e){ showToast(e.message); } finally { btn.textContent=old; await refresh(); }
};

$('documentUpdateInput').addEventListener('change', async e => {
  const file=e.target.files?.[0];if(!file || state?.selected?.source!=='Office document')return;
  const projectId=state.selected.id,btn=$('sourceSyncBtn');btn.disabled=true;
  const settingsButton=$('projectSettingsDocumentImport'),settingsResult=$('projectSettingsDocumentResult');
  settingsButton.disabled=true;
  settingsResult.hidden=false;settingsResult.className='result-banner neutral';settingsResult.textContent='Importing updated document…';
  $('sourceResult').className='result-banner neutral source-result';
  $('sourceResult').textContent='Importing updated document…';
  try {
    const form=new FormData();form.append('projectId',projectId);form.append('document',file);if(Object.keys(state.selected.documentLanguages||{}).length)form.append('language',$('projectSettingsDocumentLanguage').value);
    const response=await fetch('api.php?action=document-import',{method:'POST',body:form});
    const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.error||'Document import failed.');
    showToast(data.message);await refresh();
    if(!$('projectSettingsModal').hidden)await loadDocumentHero(projectId);
    settingsResult.className='result-banner ok';settingsResult.textContent=data.message + ((data.warnings || []).length ? ' '+data.warnings.join(' · ') : '') + ' Run Check website → Build → Preview.';
  } catch(err) {
    settingsResult.className='result-banner fail';settingsResult.textContent=err.message;
    if(state?.selected?.id===projectId){$('sourceResult').className='result-banner fail source-result';$('sourceResult').textContent=err.message;}
    showToast(err.message);
  } finally {btn.disabled=false;settingsButton.disabled=false;e.target.value='';}
});

$('rpJsonUpdateInput').addEventListener('change', async e => {
  const file=e.target.files && e.target.files[0];
  if(!file || !state?.selected || state.selected.source !== 'RP JSON') return;
  const btn=$('sourceSyncBtn'), old=btn.textContent;
  btn.disabled=true; btn.textContent='Validating…';
  try{
    const form=new FormData();
    form.append('projectId',state.selected.id);
    form.append('rpjson',file);
    const r=await fetch('api.php?action=rpjson-import',{method:'POST',body:form});
    const d=await r.json();
    if(!r.ok||!d.ok) throw new Error(d.error||d.message||'RP JSON could not be imported.');
    let message=d.message||'RP JSON validated.';
    if(Array.isArray(d.warnings) && d.warnings.length) message += ` ${d.warnings.length} warning${d.warnings.length===1?'':'s'}; see Check website or Graph Inspector.`;
    showToast(message);
    await refresh();
  }catch(err){
    showToast(err.message);
  }finally{
    btn.disabled=false;
    btn.textContent=old;
    e.target.value='';
  }
});

$('spreadsheetUpdateInput').addEventListener('change', async e => {
  const file=e.target.files && e.target.files[0];
  if(!file || !state?.selected || state.selected.source !== 'Spreadsheet') return;
  const btn=$('sourceSyncBtn'), old=btn.textContent;
  btn.disabled=true; btn.textContent='Importing…';
  try{
    const form=new FormData(); form.append('projectId',state.selected.id); form.append('spreadsheet',file); appendSpreadsheetMedia(form, spreadsheetUpdateMediaFiles);
    const r=await fetch('api.php?action=spreadsheet-import',{method:'POST',body:form});
    const d=await r.json(); if(!r.ok||!d.ok) throw new Error(d.error||d.message||'Spreadsheet could not be imported.');
    showToast(d.message||'Spreadsheet imported.'); spreadsheetUpdateMediaFiles=[]; $('spreadsheetMediaBtn').textContent='Choose media folder'; $('spreadsheetMediaUpdateInput').value=''; await refresh();
  }catch(err){showToast(err.message);}
  finally{btn.disabled=false; btn.textContent=old; e.target.value='';}
});

$('openSourceFolderBtn').onclick = async () => {
  if (!state?.selected) return;
  try { await api('/api.php?action=open-source-folder',{method:'POST',body:JSON.stringify({projectId:state.selected.id})}); } catch(e){ showToast(e.message); }
};

$('preflightBtn').onclick = async () => {
  if (!state?.selected) return;
  const btn = $('preflightBtn');
  const old = btn.textContent;
  btn.disabled = true;
  btn.textContent = 'Running…';
  $('footerStatus').textContent = 'Checking website…';
  try {
    const r = await api('/api.php?action=preflight', {
      method:'POST',
      body:JSON.stringify({projectId:state.selected.id})
    });
    showToast('Website check passed.');
    $('footerStatus').textContent = 'Website check passed';
    const rb = $('preflightResult');
    rb.className = 'result-banner ok';
    rb.textContent = 'Website check passed.';
    const task = rb.closest('.build-task');
    if (task) {
      task.classList.remove('flash');
      void task.offsetWidth;
      task.classList.add('flash');
    }
  } catch (e) {
    showToast(e.message);
    $('footerStatus').textContent = 'Website check failed';
    const rb = $('preflightResult');
    rb.className = 'result-banner fail';
    rb.textContent = 'Website check failed.';
    const task = rb.closest('.build-task');
    if (task) {
      task.classList.remove('flash');
      void task.offsetWidth;
      task.classList.add('flash');
    }
  } finally {
    btn.textContent = old;
    await refresh();
  }
};

async function qaBuild(projectId) {
  const box=document.createElement('dialog');
  box.style.cssText='max-width:min(420px,85vw);padding:24px;border:1px solid #87999d;border-radius:12px;background:Canvas;color:CanvasText;box-shadow:0 12px 48px #0003';
  box.innerHTML='<strong>Build website</strong><p role="status">Starting build…</p><progress style="width:100%;accent-color:#28788a"></progress><p><span></span></p><button class="button secondary">Cancel build</button>';
  document.body.append(box);
  const phase=box.querySelector('p'),clock=box.querySelector('span'),cancel=box.querySelector('button');
  let job,stopping=false;
  const start=Date.now();
  const post=action=>api('/api.php?action=build-'+action,{method:'POST',body:JSON.stringify({projectId,job})});
  cancel.disabled=true;
  cancel.onclick=async()=>{
    if(!job||stopping)return;
    cancel.disabled=stopping=true;
    phase.textContent='Cancellation requested. Waiting for the current step…';
    try{await post('cancel');}catch(e){cancel.disabled=stopping=false;phase.textContent=e.message;}
  };
  box.oncancel=e=>e.preventDefault();
  box.showModal();
  const timer=setInterval(()=>clock.textContent=Math.floor((Date.now()-start)/1000)+' s elapsed',500);
  try{
    job=(await post('start')).job;
    cancel.disabled=false;
    for(;;){
      await new Promise(resolve=>setTimeout(resolve,450));
      const r=await post('progress');
      if(r.result){
        if(!r.result.ok)throw Object.assign(new Error(r.result.error||'Build failed.'),{output:r.result.output,cancelled:!!r.result.cancelled});
        return r.result;
      }
      if(!stopping)phase.textContent=r.phase;
    }
  }finally{clearInterval(timer);box.close();box.remove();}
}

let buildRequestPending = false;
$('buildBtn').onclick = async () => {
  $('buildCard').classList.remove('rebuild-requested');
  if (!state?.selected || buildRequestPending) return;
  const projectId = state.selected.id;
  let completedToken = null;
  buildRequestPending = true;
  $('buildActivity').hidden = false;
  const btn = $('buildBtn');
  const old = btn.textContent;
  btn.disabled = true;
  btn.textContent = 'Building…';
  $('footerStatus').textContent = `Building ${state.selected.id}…`;
  try {
    $('qaBuildProblem').hidden=true;
    const r=await qaBuild(projectId);
    completedToken = r.buildToken || null;
    showToast(r.message || 'Build completed successfully.');
    $('footerStatus').textContent = 'Build completed successfully';
  } catch (e) {
    const warning=$('qaBuildProblem');
    warning.dataset.project=projectId;
    warning.textContent=e.cancelled?'Build again before publishing.':'Latest attempt · '+e.message;
    warning.hidden=false;
    $('footerStatus').textContent = 'Build stopped';
    if (/website file conflict\(s\)/i.test([e.output, e.message].join(' '))) {
      $('footerStatus').textContent = 'Build paused â€” choose which file version to use';
      window.dispatchEvent(new Event('tlf-build-file-conflict'));
    }
    const details = $('buildDetails');
    const output = $('buildOutput');
    if (!e.cancelled && details && output && e.output) {
      output.textContent = e.output;
      details.hidden = false;
      details.open = true;
    }
  } finally {
    buildRequestPending = false;
    $('buildActivity').hidden = true;
    btn.textContent = old;
    await refresh();
    if (completedToken && state?.selected?.id === projectId &&
        state.selected.buildStatus === 'success' && state.selected.buildToken === completedToken) {
      window.TwfWorkspace?.afterBuild(projectId);
    }
  }
};


$('openPublishFolderBtn').onclick = async () => {
  if (!state?.selected) return;
  try {
    await api('/api.php?action=open-publish-folder', {method:'POST', body:JSON.stringify({projectId:state.selected.id})});
  } catch (e) { showToast(e.message); }
};

$('openPublishInstructionsBtn').onclick = async () => {
  if (!state?.selected) return;
  try {
    await api('/api.php?action=open-publish-instructions', {method:'POST', body:JSON.stringify({projectId:state.selected.id})});
  } catch (e) { showToast(e.message); }
};

$('publishPackageBtn').onclick = async () => {
  if (!state?.selected) return;
  const btn = $('publishPackageBtn');
  const old = btn.textContent;
  btn.disabled = true;
  btn.textContent = 'Creating…';
  $('footerStatus').textContent = `Creating publish package for ${state.selected.id}…`;
  try {
    const r = await api('/api.php?action=publish-package', {
      method:'POST',
      body:JSON.stringify({projectId:state.selected.id})
    });
    showToast(r.message || 'Publish package creation started.');
    $('footerStatus').textContent = 'Publish package is being created in the background';
    await refresh();
  } catch (e) {
    showToast(e.message);
    $('footerStatus').textContent = 'Publish package creation failed';
  } finally {
    btn.textContent = old;
    await refresh();
  }
};

$('localProductionBtn').onclick = async () => {
  if (!state?.selected || $('localProductionBtn').disabled) return;
  const btn = $('localProductionBtn');
  btn.disabled = true;
  btn.textContent = 'Testing…';
  $('footerStatus').textContent = `Running Local Production Test for ${state.selected.id}…`;
  try {
    const r = await api('/api.php?action=local-production', {
      method:'POST',
      body:JSON.stringify({projectId:state.selected.id})
    });
    showToast(r.message || 'Local Production Test started.');
    $('footerStatus').textContent = 'Local Production Test is running in the background';
    await refresh();
  } catch (e) {
    showToast(e.message);
    $('footerStatus').textContent = 'Local Production Test failed';
    await refresh();
  }
};

$('previewBtn').onclick = async () => {
  if (!state?.selected || previewRequestPending || $('previewBtn').disabled) return;
  const projectId = state.selected.id;
  previewRequestPending = true;
  $('previewBtn').disabled = true;
  $('previewBtn').textContent = 'Starting Preview…';
  $('footerStatus').textContent = 'Preview is starting…';
  try {
    const r = await api('/api.php?action=preview', {
      method:'POST',
      body:JSON.stringify({projectId})
    });
    showToast(r.message || 'Preview is starting…');
    if (r.url && state?.selected?.id === projectId) window.open(r.url, '_blank');
  } catch (e) {
    showToast(e.message);
  } finally {
    previewRequestPending = false;
    await refresh();
  }
};



$('openFolder').onclick = async () => {
  if (!state?.selected) return;
  try {
    await api('/api.php?action=open-project-folder', {
      method:'POST',
      body:JSON.stringify({projectId:state.selected.id})
    });
  } catch (e) {
    showToast(e.message);
  }
};



let projectThemeContractRequest = 0;

function clearProjectThemeCapabilities(){
  const panel=$('projectThemeCapabilities');
  if(!panel) return;
  panel.hidden=true;
  $('projectThemeCapabilitiesGrid').innerHTML='';
  $('projectThemeCapabilitiesEmpty').hidden=true;
  $('projectThemeCapabilitiesEmpty').textContent='';
  $('projectThemeCapabilitiesBadge').textContent='0 available';
}

function capabilityLabel(value){
  return String(value || '')
    .replace(/[_-]+/g,' ')
    .replace(/\b\w/g, ch => ch.toUpperCase());
}

function renderProjectThemeCapabilities(contract){
  const panel=$('projectThemeCapabilities');
  const grid=$('projectThemeCapabilitiesGrid');
  const empty=$('projectThemeCapabilitiesEmpty');
  const badge=$('projectThemeCapabilitiesBadge');
  if(!panel || !grid || !empty || !badge) return;

  const summary=contract?.summary || {};
  const capabilities=Array.isArray(summary.capabilities) ? summary.capabilities : [];
  const configuration=(contract?.configuration && typeof contract.configuration==='object') ? contract.configuration : {};
  const values=(contract?.values && typeof contract.values==='object') ? contract.values : {};
  panel.hidden=false;
  grid.innerHTML='';
  badge.textContent=`${capabilities.length} available`;

  const configurable=Object.entries(configuration);
  if(configurable.length){
    const groups=new Map();
    for(const [key,def] of configurable){
      const group=def.group || 'General';
      if(!groups.has(group)) groups.set(group,[]);
      groups.get(group).push([key,def]);
    }

    let groupIndex=0;
    for(const [group,items] of groups){
      const section=document.createElement('details');
      section.className='theme-capability-config-group';
      // Keep the first group open for discoverability; subsequent groups are compact accordions.
      section.open=(groupIndex++===0);

      const groupSummary=document.createElement('summary');
      const groupTitle=document.createElement('strong'); groupTitle.textContent=group;
      const groupMeta=document.createElement('small');
      groupMeta.textContent=`${items.length} setting${items.length===1?'':'s'}`;
      groupSummary.append(groupTitle,groupMeta);
      section.appendChild(groupSummary);

      const body=document.createElement('div');
      body.className='theme-capability-config-body';

      const normal=[];
      const advanced=[];
      for(const item of items){
        const def=item[1] || {};
        // Future Theme Contract fields may explicitly mark advanced controls.
        // Prefix fallback keeps this renderer backward-compatible with early contracts.
        const isAdvanced=def.advanced===true || def.level==='advanced' || String(item[0]).startsWith('advanced_');
        (isAdvanced?advanced:normal).push(item);
      }

      const appendField=([key,def],container)=>{
        const field=document.createElement('label');
        field.className='field theme-capability-setting';
        const label=document.createElement('span'); label.textContent=def.label || capabilityLabel(key);
        const type=def.type || 'select';
        const select=document.createElement(type==='select'?'select':'input');
        select.dataset.themeCapability=key;
        if(type==='select'){
          for(const [value,text] of Object.entries(def.options || {})){
            const option=document.createElement('option'); option.value=value; option.textContent=text; select.appendChild(option);
          }
        }else{
          select.type=type==='number'?'number':'text';
          if(type==='number'){select.min=def.min;select.max=def.max;select.step='any';}
          if(type==='color'){select.placeholder='#f47721';select.title='Hex colour';}
        }
        select.value=values[key] ?? def.default ?? '';
        if(type==='select' && ['text_link_style','navigation_list_style','navigation_layout','typography_style','spacing_style','panel_style','product_columns','product_card_style'].includes(key) && (['text_link_style','navigation_list_style','navigation_layout'].includes(key) || ['docsy','paper'].includes(String(contract?.theme?.id||'')) || ['typography_style','spacing_style','panel_style','product_columns','product_card_style'].includes(key))){
          const group=document.createElement('div');group.className=field.className;
          const caption=document.createElement('span');caption.textContent=label.textContent;
          const choices=document.createElement('div');choices.className='twf-style-choices';choices.setAttribute('role','group');choices.setAttribute('aria-label',label.textContent);
          select.hidden=true;select.style.display='none';
          const buttons=[];
          const refresh=()=>buttons.forEach(([button,value])=>button.setAttribute('aria-pressed',String(select.value===value)));
          for(const [value,name] of Object.entries(def.options||{})){
            const button=document.createElement('button');button.type='button';button.className='twf-style-choice';
            const title=document.createElement('strong');title.textContent=key==='navigation_layout' && value==='drawer'?'Compact menu':name;button.append(title);
            const sample=document.createElement('span');sample.className='twf-style-sample';sample.dataset.style=value;
            if(value==='legacy'){sample.textContent='Use the theme’s original appearance';}
            else if(key==='text_link_style'){
              const link=document.createElement('span');link.className='twf-sample-text-link';link.textContent='Read more';sample.append('Example: ',link);
              if(value==='hover'){const hint=document.createElement('small');hint.textContent=' (hover to see underline)';sample.append(hint);}
            }else if(key==='typography_style'){const families={system:'system-ui',humanist:'Trebuchet MS, system-ui',technical:'Arial, Helvetica',classic:"Georgia, Times New Roman, serif",modern:"Cambria, Sitka Text, Constantia, serif",sans:'system-ui, Segoe UI, sans-serif'};sample.style.fontFamily=families[value]||'inherit';sample.textContent='';const glyph=document.createElement('span');glyph.textContent='Aa';glyph.style.cssText='display:block;font-size:34px;line-height:1.2;font-family:inherit';const head=document.createElement('span');head.textContent='The art of noticing';head.style.cssText='display:block;font-weight:600;font-size:16px;font-family:inherit';const para=document.createElement('span');para.textContent='A quiet moment in the ordinary world.';para.style.cssText='display:block;font-size:13px;font-family:inherit';const font=document.createElement('small');font.textContent=(families[value]||'System').split(',')[0].replace('system-ui','System font');font.style.cssText='display:block;margin-top:8px;opacity:.7';sample.append(glyph,head,para,font); }else if(key==='product_columns'||key==='product_card_style'){
              const n=key==='product_columns'?({two:2,three:3,four:4}[value]||3):2;const wrap=document.createElement('span');wrap.style.cssText='display:grid;grid-template-columns:repeat('+n+',minmax(0,1fr));gap:6px;min-height:85px';
              for(let j=0;j<(key==='product_columns'?n*2:2);j++){const tile=document.createElement('span');tile.style.cssText='display:block;padding:4px;border-radius:'+(value==='soft'?6:2)+'px;border:'+(value==='bordered'?'1px solid #9aaba3':'1px solid transparent')+';background:'+(value==='soft'?'#41574c':'transparent');const pic=document.createElement('span');pic.style.cssText='display:block;height:28px;background:#a0b3a5;border-radius:2px';const line=document.createElement('span');line.style.cssText='display:block;height:3px;width:80%;background:#c9d4ce;margin-top:5px';tile.append(pic,line);wrap.append(tile);}sample.append(wrap);
            }else if(key==='navigation_layout'){
              const side=['sidebar','top_sidebar','top-sidebar','full','both'].includes(value)||/sidebar/i.test(name);
              const compact=['drawer','compact','hamburger'].includes(value)||/drawer|hamburger|compact/i.test(name);
              const topNav=!compact&&(!side||/top/i.test(name));
              sample.innerHTML='<svg aria-hidden="true" viewBox="0 0 160 86" style="display:block;width:100%;height:90px"><rect x="1" y="1" width="158" height="84" rx="3" fill="#192125" stroke="#627078"/><rect x="2" y="2" width="156" height="14" fill="#4a5358"/><rect x="7" y="7" width="25" height="3" fill="#d5dfe3"/>'+ (topNav?[57,79,101,123].map(x=>'<rect x="'+x+'" y="7" width="15" height="3" fill="#d5dfe3"/>').join(''):'')+(side?'<rect x="5" y="20" width="38" height="61" fill="#344149"/>'+[28,38,48,58].map(y=>'<rect x="11" y="'+y+'" width="25" height="3" fill="#b9c5cb"/>').join(''):'')+[29,40,51,62,73].map(y=>'<rect x="'+(side?53:22)+'" y="'+y+'" width="'+(side?92:100)+'" height="3" fill="#74858e"/>').join('')+(compact?'<path d="M140 5h12m-12 4h12m-12 4h12" stroke="#fff"/><rect x="103" y="17" width="55" height="52" rx="2" fill="#40545e"/>'+[26,36,46,56].map(y=>'<rect x="110" y="'+y+'" width="40" height="3" fill="#d5dfe3"/>').join(''):'')+'</svg>';
            }else if(key==='spacing_style'||key==='panel_style'){sample.textContent='';for(let j=0;j<3;j++){const line=document.createElement('span');line.style.cssText='display:block;background:currentColor;opacity:.55;height:4px;width:'+(90-j*13)+'%;margin-block:'+(key==='spacing_style'?({compact:3,comfortable:7,spacious:12}[value]||7):6)+'px';sample.append(line);}if(key==='panel_style'){sample.style.border=value==='bordered'?'1px solid currentColor':'none';sample.style.background=value==='flat'?'transparent':value==='soft'?'#52636a44':'';}if(key==='navigation_layout'){sample.style.borderTop='5px solid currentColor';sample.style.borderInlineStart=value==='sidebar'?'15px solid currentColor':'none';sample.style.borderInlineEnd=value==='drawer'?'15px solid currentColor':'none';}}else{
              for(const text of ['Services','Projects','Contact']){
                const row=document.createElement('span');row.className='twf-sample-nav-row';const item=document.createElement('span');item.textContent=text;row.append(item);
                if(['arrows','chevrons','rows'].includes(value)){const arrow=document.createElement('span');arrow.textContent=value==='arrows'?' →':'›';arrow.className='twf-sample-arrow';row.append(arrow);}
                sample.append(row);
              }
            }
            button.append(sample);button.addEventListener('click',()=>{select.value=value;refresh();select.dispatchEvent(new Event('change',{bubbles:true}));});buttons.push([button,value]);choices.append(button);
          }
          group.append(caption,select,choices);if(def.description){const small=document.createElement('small');small.textContent=def.description;group.append(small);}refresh();container.append(group);return;
        }
        if(key==='website_width'&&type==='select'&&def.options?.p85){
          const group=document.createElement('div');group.className=field.className;
          const id='theme-relative-width';select.id=id;const caption=document.createElement('label');caption.htmlFor=id;caption.textContent=label.textContent;
          const range=document.createElement('input');range.type='range';range.min=60;range.max=100;range.step=5;range.setAttribute('aria-label','Website width percentage');range.style.cssText='width:100%;max-width:460px;cursor:pointer;accent-color:#5c9cac';
          const row=document.createElement('div');row.style.cssText='display:flex;align-items:center;gap:12px;flex-wrap:wrap';
          const readout=document.createElement('span');readout.style.minWidth='100px';
          const sync=()=>{const isRelative=/^p(60|65|70|75|80|85|90|95|100)$/.test(select.value);range.value=isRelative?select.value.slice(1):85;readout.textContent=isRelative?range.value+'%':'Legacy layout';};
          range.addEventListener('input',()=>{select.value='p'+range.value;sync();select.dispatchEvent(new Event('change',{bubbles:true}));});
          select.addEventListener('change',sync);row.append(range,readout);group.append(caption,select,row);
          if(def.description){const small=document.createElement('small');small.textContent=def.description;group.append(small);}
          sync();container.appendChild(group);return;
        }
        if(type==='color'){
          const group=document.createElement('div');
          group.className=field.className;
          const id='theme-colour-'+key;
          const caption=document.createElement('label'); caption.htmlFor=id; caption.textContent=label.textContent;
          const palette=document.createElement('div'); palette.style.cssText='display:flex;flex-wrap:wrap;gap:8px;align-items:center';
          const picker=document.createElement('input'); picker.type='color'; picker.id=id;
          picker.style.cssText='position:absolute;inset:0;width:100%;height:100%;opacity:0;pointer-events:none'; picker.tabIndex=-1;
          picker.title='Custom colour'; picker.setAttribute('aria-label','Custom colour');
          const customWrap=document.createElement('div'); customWrap.style.cssText='position:relative;display:inline-flex';
          const custom=document.createElement('button'); custom.type='button'; custom.style.cssText='display:inline-flex;align-items:center;gap:8px;cursor:pointer;padding:6px 10px';
          const swatch=document.createElement('span'); swatch.style.cssText='display:block;width:25px;height:25px;border:1px solid #888;border-radius:4px'; swatch.setAttribute('aria-hidden','true');
          custom.append(swatch,document.createTextNode('Custom colour…'));
          custom.addEventListener('click',()=>{try{if(typeof picker.showPicker==='function')picker.showPicker();else picker.click();}catch(e){picker.click();}});
          customWrap.append(custom,picker);
          const current=document.createElement('small');
          select.type='hidden';
          const buttons=[];
          const normalise=v=>/^#[0-9a-f]{6}$/i.test(v)?v.toLowerCase():/^#[0-9a-f]{3}$/i.test(v)?'#'+v.slice(1).split('').map(c=>c+c).join('').toLowerCase():null;
          const refresh=()=>{const v=normalise(select.value); if(v){picker.value=v;swatch.style.backgroundColor=v;} current.textContent=select.value; buttons.forEach(([b,c])=>{b.setAttribute('aria-pressed',String(v===c));b.style.outline=v===c?'2px solid currentColor':'none';b.style.outlineOffset='2px';b.textContent=v===c?'✓':'';});};
          const apply=v=>{select.value=v;refresh();select.dispatchEvent(new Event('change',{bubbles:true}));};
          for(const [name,c] of [['Orange','#f47721'],['Red','#c43c42'],['Purple','#7952b3'],['Blue','#2878c8'],['Teal','#168b91'],['Green','#39834d'],['Olive','#85813d'],['Gold','#bf9238'],['Slate','#64748b'],['Graphite','#343a40']]){
            const b=document.createElement('button');b.type='button';b.title=name;b.setAttribute('aria-label',name);b.style.cssText='width:32px;height:32px;border:1px solid #888;border-radius:5px;background:'+c+';color:white;cursor:pointer;padding:0';b.addEventListener('click',()=>apply(c));buttons.push([b,c]);palette.appendChild(b);
          }
          picker.addEventListener('input',()=>apply(picker.value));picker.addEventListener('change',()=>apply(picker.value));
          palette.append(customWrap,current);group.append(caption,select,palette);
          if(def.description){const small=document.createElement('small');small.textContent=def.description;group.appendChild(small);}
          refresh();container.appendChild(group);return;
        }
        if(type==='number' && Number.isFinite(Number(def.min)) && Number.isFinite(Number(def.max)) && Number(def.max)>Number(def.min)){
          const group=document.createElement('div');group.className=field.className;
          const id='theme-number-'+key;select.id=id;
          const caption=document.createElement('label');caption.htmlFor=id;caption.textContent=label.textContent;
          const row=document.createElement('div');row.style.cssText='display:flex;gap:16px;align-items:center;flex-wrap:wrap';
          const track=document.createElement('div');track.style.cssText='flex:1 1 220px;min-width:0;max-width:460px';
          const range=document.createElement('input');range.type='range';range.min=def.min;range.max=def.max;range.step='any';range.value=select.value;range.setAttribute('aria-label',label.textContent);range.style.cssText='width:100%;min-width:0;cursor:pointer;accent-color:#5c9cac';
          const limits=document.createElement('div');limits.style.cssText='display:flex;justify-content:space-between';
          for(const v of [def.min,def.max]){const t=document.createElement('small');t.textContent=String(v)+(key==='content_width'?' px':'');limits.appendChild(t);}
          track.append(range,limits);select.style.cssText='width:100px;min-width:0;flex:0 0 100px';
          range.addEventListener('input',()=>{select.value=String(Math.round(Number(range.value)));select.dispatchEvent(new Event('input',{bubbles:true}));});
          range.addEventListener('change',()=>{range.value=select.value;select.dispatchEvent(new Event('change',{bubbles:true}));});
          select.addEventListener('input',()=>{if(select.value!==''&&select.validity.valid)range.value=select.value;});
          select.addEventListener('change',()=>{if(select.value!==''&&select.validity.valid)range.value=select.value;});
          row.append(track,select);group.append(caption,row);
          if(def.description){const small=document.createElement('small');small.textContent=def.description;group.appendChild(small);}
          container.appendChild(group);return;
        }
        field.append(label,select);
        if(def.description){ const small=document.createElement('small'); small.textContent=def.description; field.appendChild(small); }
        container.appendChild(field);
      };

      normal.forEach(item=>appendField(item,body));

      if(advanced.length){
        const adv=document.createElement('details');
        adv.className='theme-capability-advanced';
        const advSummary=document.createElement('summary');
        advSummary.textContent='Advanced';
        adv.appendChild(advSummary);
        const advBody=document.createElement('div');
        advBody.className='theme-capability-advanced-body';
        advanced.forEach(item=>appendField(item,advBody));
        adv.appendChild(advBody);
        body.appendChild(adv);
      }

      section.appendChild(body);
      grid.appendChild(section);
    }
  }

  const relativeWidth=grid.querySelector('[data-theme-capability="website_width"]');
  const legacyWidth=grid.querySelector('[data-theme-capability="content_width_style"],[data-theme-capability="content_width"]')?.closest('.theme-capability-setting');
  if(relativeWidth && legacyWidth){
    const syncLegacy=()=>{legacyWidth.hidden=relativeWidth.value!=='legacy';legacyWidth.style.display=legacyWidth.hidden?'none':'';};
    relativeWidth.addEventListener('change',syncLegacy);syncLegacy();
  }
  const modernLink=grid.querySelector('[data-theme-capability="text_link_style"]');
  const legacyLink=grid.querySelector('[data-theme-capability="link_style"]')?.closest('.theme-capability-setting');
  if(modernLink&&legacyLink){const sync=()=>{legacyLink.hidden=modernLink.value!=='legacy';legacyLink.style.display=legacyLink.hidden?'none':'';};modernLink.addEventListener('change',sync);sync();}
  const accent=grid.querySelector('[data-theme-capability="accent_color"],[data-theme-capability="accent"]');
  if(accent){const sync=()=>{const v=accent.value;grid.style.setProperty('--twf-sample-accent',/^#[0-9a-f]{6}$/i.test(v)?v:({blue:'#84b9e7',teal:'#57c9bc',violet:'#c3a6ef',orange:'#f47721'}[v]||'#ff9c60'));};accent.addEventListener('change',sync);sync();}
  if(capabilities.length){
    const supported=document.createElement('details');
    supported.className='theme-capability-supported';
    const summaryEl=document.createElement('summary');
    summaryEl.textContent=`Supported features (${capabilities.length})`;
    const cards=document.createElement('div'); cards.className='theme-capabilities-supported-grid';
    for(const capability of capabilities){
      const card=document.createElement('div'); card.className='theme-capability';
      const title=document.createElement('b'); title.textContent=capabilityLabel(capability);
      const state=document.createElement('span'); state.textContent='Supported by this theme';
      card.append(title,state); cards.appendChild(card);
    }
    supported.append(summaryEl,cards); grid.appendChild(supported);
  }

  if(!capabilities.length && !configurable.length){
    empty.hidden=false;
    empty.textContent='This theme does not declare Theme Contract capabilities yet.';
  } else empty.hidden=true;
}

function collectProjectThemeCapabilities(){
  const values={};
  document.querySelectorAll('#projectThemeCapabilities [data-theme-capability]').forEach(el=>{ values[el.dataset.themeCapability]=el.value; });
  return values;
}


function clearProjectThemeContract(){
  const panel=$('projectThemeContract');
  if(!panel) return;
  panel.hidden=true;
  $('projectThemeContractState').textContent='';
  $('projectThemeContractSummary').textContent='';
  $('projectThemeContractIssues').innerHTML='';
  clearProjectThemeCapabilities();
}

async function loadProjectThemeContract(themeId){
  const requestId=++projectThemeContractRequest;
  if(!themeId){ clearProjectThemeContract(); return; }

  const panel=$('projectThemeContract');
  const stateEl=$('projectThemeContractState');
  const summaryEl=$('projectThemeContractSummary');
  const issues=$('projectThemeContractIssues');
  panel.hidden=false;
  stateEl.className='theme-contract-state checking';
  stateEl.textContent='Checking…';
  summaryEl.textContent='Validating the installed theme against the RP engine 2 contract.';
  issues.innerHTML='';

  try{
    const projectId=state?.selected?.id || '';
    const d=await api('/api.php?action=theme-contract&theme='+encodeURIComponent(themeId)+'&projectId='+encodeURIComponent(projectId));
    if(requestId!==projectThemeContractRequest) return;
    const c=d.contract||{};
    renderProjectThemeCapabilities(c);
    stateEl.className='theme-contract-state '+(c.valid?'valid':'invalid');
    stateEl.textContent=c.valid?'Compatible':'Needs attention';

    const s=c.summary||{};
    const bits=[];
    if(s.version) bits.push('Version '+s.version);
    if(s.engine) bits.push('Engine '+s.engine);
    if(Array.isArray(s.templates)) bits.push(`${s.templates.length} template${s.templates.length===1?'':'s'}`);
    if(Array.isArray(s.capabilities)) bits.push(`${s.capabilities.length} capabilities`);
    summaryEl.textContent=bits.join(' · ') || 'Theme manifest loaded.';

    const rows=[];
    for(const text of (c.errors||[])) rows.push({kind:'error',text});
    for(const text of (c.warnings||[])) rows.push({kind:'warning',text});
    if(!rows.length) rows.push({kind:'ok',text:'Theme manifest and declared files satisfy the current RP Theme Contract.'});

    for(const row of rows){
      const div=document.createElement('div');
      div.className='theme-contract-issue '+row.kind;
      div.textContent=(row.kind==='error'?'Error: ':row.kind==='warning'?'Note: ':'')+row.text;
      issues.appendChild(div);
    }
  }catch(e){
    if(requestId!==projectThemeContractRequest) return;
    stateEl.className='theme-contract-state invalid';
    stateEl.textContent='Unavailable';
    summaryEl.textContent='Theme contract information could not be loaded.';
    issues.innerHTML='';
    clearProjectThemeCapabilities();
  }
}

let projectThemeMediaRequest = 0;

function clearProjectThemeMedia(message=''){
  const panel = $('projectThemeMedia');
  const grid = $('projectThemeMediaGrid');
  const empty = $('projectThemeMediaEmpty');
  const details = $('projectThemeMediaGuidelines');
  const text = $('projectThemeMediaGuidelinesText');
  if (!panel || !grid || !empty || !details || !text) return;
  grid.innerHTML = '';
  details.hidden = true;
  details.open = false;
  text.textContent = '';
  if (message) {
    panel.hidden = false;
    empty.hidden = false;
    empty.textContent = message;
    $('projectThemeMediaBadge').textContent = 'No library';
  } else {
    panel.hidden = true;
    empty.hidden = true;
    empty.textContent = '';
  }
}

async function loadProjectThemeMedia(themeId){
  const requestId = ++projectThemeMediaRequest;
  if (!themeId) { clearProjectThemeMedia(); return; }

  const panel = $('projectThemeMedia');
  const grid = $('projectThemeMediaGrid');
  const empty = $('projectThemeMediaEmpty');
  const badge = $('projectThemeMediaBadge');
  const intro = $('projectThemeMediaIntro');
  const details = $('projectThemeMediaGuidelines');
  const guidelines = $('projectThemeMediaGuidelinesText');

  panel.hidden = false;
  grid.innerHTML = '';
  empty.hidden = false;
  empty.textContent = 'Loading theme images…';
  badge.textContent = 'Loading…';
  details.hidden = true;

  try {
    const data = await api('/api.php?action=theme-media-library&theme=' + encodeURIComponent(themeId));
    if (requestId !== projectThemeMediaRequest) return;

    const library = data.library || {};
    window.tlfThemeImageLibrary=library;
    const aliases = Array.isArray(library.aliases) ? library.aliases : [];
    const available = aliases.filter(a => a.exists).length;
    const choices=$('documentHeroTheme');choices.replaceChildren();const keep=document.createElement('option');keep.value='';keep.textContent='Keep saved hero, or choose a theme image…';choices.append(keep);
    for(const item of aliases.filter(a=>a.exists&&a.selectable)){const o=document.createElement('option');o.value=item.alias;o.textContent=item.label;o.dataset.preview=item.previewUrl;choices.append(o);}
    if(documentHeroData?.selection?.themeImage)choices.value=documentHeroData.selection.themeImage;

    intro.textContent = aliases.length
      ? 'Images supplied by the selected theme. Choose a main image below, or restore the theme fallback in Main image.'
      : 'This theme does not currently provide reusable theme images.';
    const defaultHero=aliases.find(a=>a.path===library.defaultHero);
    $('projectThemeHeroSummary').textContent=defaultHero?'Default hero: '+defaultHero.label:aliases.some(a=>a.role==='Hero image')?'This theme supplies hero or slideshow images. Choose an image below.':'This theme has no bundled hero image. You can add your own in Main image.';
    badge.textContent = aliases.length ? `${available} of ${aliases.length} available` : 'No library';

    grid.innerHTML = '';
    for (const item of aliases) {
      const card = document.createElement('div');
      card.className = 'theme-media-item';

      if (item.exists && item.previewUrl) {
        const img = document.createElement('img');
        img.className = 'theme-media-thumb';
        img.src = item.previewUrl;
        img.alt = item.label || item.alias || 'Theme image';
        img.loading = 'lazy';
        card.appendChild(img);
      } else {
        const ph = document.createElement('div');
        ph.className = 'theme-media-placeholder';
        ph.textContent = 'Image not supplied yet';
        card.appendChild(ph);
      }

      const copy = document.createElement('div');
      copy.className = 'theme-media-copy';

      const label = document.createElement('b');
      label.textContent = item.label || item.alias;
      copy.appendChild(label);

      const alias = document.createElement('span');
      alias.className = 'theme-media-alias';
      alias.textContent = item.reference || '';
      alias.title = 'Use this value in the Spreadsheet image column';
      copy.appendChild(alias);

      const state = document.createElement('span');
      state.className = 'theme-media-state';
      state.textContent = item.role || (item.exists ? 'Ready to use' : 'Declared by theme');
      copy.appendChild(state);

      if(item.exists&&item.selectable){const b=document.createElement('button');b.type='button';b.className='button secondary';b.textContent='Use as main image';b.onclick=()=>{window.dispatchEvent(new CustomEvent('project-workspace-section',{detail:'media'}));$('documentHeroMode').value='theme';$('documentHeroTheme').value=item.alias;$('documentHeroMode').dispatchEvent(new Event('change',{bubbles:true}));$('documentHeroPanel').open=true;$('documentHeroResult').textContent='Image selected. Click Save main image to apply it.';$('documentHeroPanel').scrollIntoView({block:'start'});};copy.append(b);}
      card.appendChild(copy);
      grid.appendChild(card);
    }

    updateDocumentHeroUi();
    empty.hidden = aliases.length > 0;
    empty.textContent = aliases.length ? '' : 'No images are supplied with this theme.';

    const guide = String(library.guidelines || '').trim();
    if (guide) {
      guidelines.textContent = guide;
      details.hidden = false;
    } else {
      guidelines.textContent = '';
      details.hidden = true;
    }
  } catch(e) {
    if (requestId !== projectThemeMediaRequest) return;
    grid.innerHTML = '';
    badge.textContent = 'Unavailable';
    empty.hidden = false;
    empty.textContent = 'Theme media information could not be loaded.';
    details.hidden = true;
  }
}

async function loadProjectSettingsThemes(selectedTheme){
  const select = $('projectSettingsTheme');
  select.innerHTML = '<option value="">Loading themes…</option>';
  select.disabled = true;
  try {
    const data = await api('/api.php?action=themes&projectId='+encodeURIComponent(state.selected.id));
    select.dataset.requiresShop = String(data.projectRequirements?.shop === true);
    select.innerHTML = '';
    for (const theme of (data.themes || [])) {
      const option = document.createElement('option');
      option.value = theme.id;
      option.dataset.supportsShop = String(theme.supportsShop === true);
      option.textContent = theme.name;
      if (theme.description) option.title = theme.description;
      if (theme.id === selectedTheme) option.selected = true;
      select.appendChild(option);
    }
    if (![...select.options].some(o => o.value === selectedTheme) && selectedTheme) {
      const option = document.createElement('option');
      option.value = selectedTheme;
      option.textContent = selectedTheme + ' (project-specific)';
      option.selected = true;
      select.insertBefore(option, select.firstChild);
    }
  } catch(e) {
    select.innerHTML = '<option value="">Could not load themes</option>';
    showToast(e.message);
  } finally {
    select.disabled = false;
  }
  const activeTheme=select.value || selectedTheme || '';
  await Promise.all([loadProjectThemeMedia(activeTheme), loadProjectThemeContract(activeTheme)]);
}

let documentHeroData=null;
let documentHeroObjectUrl='';
function updateDocumentHeroUi(){
  const mode=$('documentHeroMode').value;
  $('documentHeroImageField').hidden=mode!=='document';
  $('documentHeroLibraryField').hidden=mode!=='library';
  $('documentHeroUploadField').hidden=mode!=='upload';
  $('documentHeroThemeField').hidden=mode!=='theme';
  $('documentHeroScope').disabled=mode==='fallback';
  $('documentHeroAlt').disabled=mode==='fallback';
  if(documentHeroObjectUrl){URL.revokeObjectURL(documentHeroObjectUrl);documentHeroObjectUrl='';}
  let src='';
  if(mode==='theme')src=$('documentHeroTheme').selectedOptions[0]?.dataset.preview || documentHeroData?.selection?.preview || '';
  if(mode==='fallback'){const library=window.tlfThemeImageLibrary;src=library?.aliases?.find(a=>a.path===library.defaultHero)?.previewUrl||'';}
  if(mode==='document'){
    const id=$('documentHeroImage').value;
    src=documentHeroData?.images?.find(image=>image.id===id)?.preview || (documentHeroData?.selection?.mode==='document'?documentHeroData.selection.preview:'');
  }
  if(mode==='library'){src=$('documentHeroLibrary').selectedOptions[0]?.dataset.preview || (documentHeroData?.selection?.mode==='library'?documentHeroData.selection.preview:'');}
  if(mode==='upload'){
    const file=$('documentHeroUpload').files?.[0];
    if(file){documentHeroObjectUrl=URL.createObjectURL(file);src=documentHeroObjectUrl;}
    else if(documentHeroData?.selection?.mode==='upload')src=documentHeroData.selection.preview||'';
  }
  const preview=$('documentHeroPreview');preview.hidden=!src;
  if(src)preview.src=src+(src.startsWith('blob:')?'':(src.includes('?')?'&':'?')+'v='+Date.now());else preview.removeAttribute('src');
}
async function loadDocumentHero(projectId){
  $('documentHeroPanel').hidden=!state?.selected;
  if($('documentHeroPanel').hidden)return;
  $('documentHeroSave').disabled=true;
  documentHeroData=null;$('documentHeroResult').className='result-banner neutral';$('documentHeroResult').textContent='Loading main image options…';
  try{
    const data=await api('api.php?action=document-image-options&projectId='+encodeURIComponent(projectId));
    if(state?.selected?.id!==projectId)return;
    documentHeroData=data;const selection=data.selection||{};
    const embeddedOption=Array.from($('documentHeroMode').options).find(option=>option.value==='document');
    if(embeddedOption){embeddedOption.hidden=!(data.images||[]).length && selection.mode!=='document';embeddedOption.disabled=embeddedOption.hidden;}
    if(selection.themeImage)$('documentHeroTheme').value=selection.themeImage;
    $('documentHeroMode').value=selection.mode||'fallback';$('documentHeroScope').value=selection.scope||'home';$('documentHeroAlt').value=selection.alt||'';$('documentHeroUpload').value='';
    const select=$('documentHeroImage');select.replaceChildren();
    const keep=document.createElement('option');keep.value='';keep.textContent=selection.mode==='document'?'Keep saved main image':'Choose a document image…';select.appendChild(keep);
    for(const image of data.images||[]){const option=document.createElement('option');option.value=image.id;option.textContent=image.label;select.appendChild(option);}
    if(selection.sourceImage && (data.images||[]).some(image=>image.id===selection.sourceImage))select.value=selection.sourceImage;
    updateDocumentHeroUi();$('documentHeroResult').textContent='Choose an image, then click Save main image. The choice stays saved independently of source updates.';
  }catch(err){$('documentHeroResult').className='result-banner fail';$('documentHeroResult').textContent=err.message;}
  finally{if(state?.selected?.id===projectId)$('documentHeroSave').disabled=false;}
}
$('documentHeroMode').addEventListener('change',updateDocumentHeroUi);
$('documentHeroTheme').addEventListener('change',updateDocumentHeroUi);
$('documentHeroImage').addEventListener('change',()=>{
  if($('documentHeroImage').value)$('documentHeroMode').value='document';
  updateDocumentHeroUi();
});
$('documentHeroUpload').addEventListener('change',()=>{
  if($('documentHeroUpload').files?.[0])$('documentHeroMode').value='upload';
  updateDocumentHeroUi();
});
$('documentHeroSave').addEventListener('click',async()=>{
  if(!state?.selected)return;
  const projectId=state.selected.id,button=$('documentHeroSave'),result=$('documentHeroResult'),settingsSave=$('projectSettingsSave'),settingsWasDisabled=settingsSave.disabled;button.disabled=true;settingsSave.disabled=true;result.className='result-banner neutral';result.textContent='Saving main image…';
  try{
    const form=new FormData();form.append('projectId',projectId);form.append('mode',$('documentHeroMode').value);form.append('scope',$('documentHeroScope').value);form.append('alt',$('documentHeroAlt').value);form.append('image',$('documentHeroImage').value);form.append('media',$('documentHeroLibrary').value);form.append('themeImage',$('documentHeroTheme').value);form.append('theme',$('projectSettingsTheme').value);
    const file=$('documentHeroUpload').files?.[0];
    if($('documentHeroMode').value==='upload' && file){if(file.size>8*1024*1024)throw new Error('Choose an image smaller than 8 MB.');form.append('imageFile',file);}
    if($('documentHeroMode').value==='theme'){
      const image=window.tlfThemeImageLibrary?.aliases?.find(a=>a.alias===$('documentHeroTheme').value);
      if(image?.path?.toLowerCase().endsWith('.svg')){
        const img=new Image();await new Promise((resolve,reject)=>{img.onload=resolve;img.onerror=()=>reject(Error('Could not load the theme hero.'));img.src=image.previewUrl;});
        const canvas=document.createElement('canvas');const scale=Math.min(1,2400/Math.max(img.width,img.height));canvas.width=Math.max(1,Math.round(img.width*scale));canvas.height=Math.max(1,Math.round(img.height*scale));canvas.getContext('2d').drawImage(img,0,0,canvas.width,canvas.height);
        const blob=await new Promise(resolve=>canvas.toBlob(resolve,'image/png'));if(!blob)throw Error('Could not convert the theme hero.');form.append('imageFile',blob,'hero.png');
      }
    }
    const response=await fetch('api.php?action=document-main-image',{method:'POST',body:form});const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.error||'Could not save main image.');
    if(state?.selected?.id!==projectId)return;
    await refresh();await loadDocumentHero(projectId);result.className='result-banner ok';result.textContent=data.message;window.dispatchEvent(new Event('main-image-saved'));showToast(data.message);window.dispatchEvent(new Event('project-media-refresh'));
  }catch(err){result.className='result-banner fail';result.textContent=err.message;}
  finally{button.disabled=false;settingsSave.disabled=settingsWasDisabled;}
});

async function openProjectSettings(){
  if (!state?.selected) return;
  const p = state.selected;
  $('resetProjectReviewPanel').hidden=true;$('resetProjectConfirmName').value='';$('resetProjectResult').textContent='';
  delete $('projectSettingsForm').dataset.shopWarningChoice;
  $('projectSettingsName').value = p.name || '';
  $('projectSettingsSiteTitle').value = p.siteTitle || '';
  $('projectSettingsSiteSubtitle').value = p.siteSubtitle || '';
  $('projectSettingsAiCrawlPolicy').value = p.aiCrawlPolicy || 'open';
  $('projectSettingsSiteSearch').value = p.siteSearch ? 'on' : 'off';
  $('projectSettingsAuthoredSource').value=p.authoredSource||'';
  $('projectSettingsWebsiteFolder').value=p.websiteFolder||'';
  $('projectSettingsLocalOnlyPaths').value=(p.localOnlyPaths||[]).join('\n');
  $('projectSettingsWowSimple').checked=!!p.wowOptions?.simple_menu;
  $('projectSettingsWowBackgrounds').checked=!!p.wowOptions?.page_backgrounds;
  $('projectSettingsWowImmersive').checked=!!p.wowOptions?.immersive_home;
  $('projectSettingsHomepagePolicy').value=p.homepagePolicy||'automatic';
  $('projectSettingsNavigationLimit').value=p.navigationLimit||0;
  $('projectSettingsWebsiteLanguage').value=p.websiteLanguage||'en';
  $('projectSettingsMultilingual').checked=!!p.multilingualEnabled;
  $('projectSettingsAuthoredHtml').checked=!!p.authoredHtml;
  $('projectSettingsPublicationGate').hidden=!p.publicationConfirmationRequired;
  $('projectSettingsConfirmPublication').checked=false;
  $('projectSettingsPublicationDestination').value='';
  $('duplicateProjectName').value=(p.name||p.id)+' copy';
  $('duplicateProjectId').value=p.id+'-copy';
  $('duplicateProjectResult').textContent='';

  const fi=p.footerInfo||{};
  $('projectSettingsFooterOwner').value=fi.owner||'';
  $('projectSettingsFooterCopyright').value=fi.copyright||'';
  $('projectSettingsFooterEmail').value=fi.contactEmail||'';
  $('projectSettingsPrivacyUrl').value=fi.privacyUrl||'';
  $('projectSettingsCookieUrl').value=fi.cookieUrl||'';
  $('projectSettingsFooterHome').checked=fi.showHome!==false;
  $('projectSettingsFooterContact').checked=!!fi.showContact;
  $('projectSettingsFooterPrivacy').checked=!!fi.showPrivacy;
  $('projectSettingsFooterCookies').checked=!!fi.showCookies;
  $('projectSettingsFooterRss').checked=!!fi.showRss;
  $('projectSettingsSource').value = p.source === 'graph.json' ? 'Internal website content' : (p.source || '');
  $('projectSettingsDocumentActions').hidden = p.source !== 'Office document';
  $('projectSettingsTextActions').hidden=!['Markdown','OPML'].includes(p.source);
  $('projectSettingsTextFolderImport').hidden=p.source!=='Markdown';
  $('projectSettingsDocumentResult').hidden = true;
  const languages=p.documentLanguages||{};const langSelect=$('projectSettingsDocumentLanguage'),previousLanguage=langSelect.value;langSelect.replaceChildren();
  for(const [code,lang] of Object.entries(languages)){const option=document.createElement('option');option.value=code;option.textContent=lang.label||code;langSelect.appendChild(option);}
  if(languages[previousLanguage])langSelect.value=previousLanguage;
  $('projectSettingsDocumentLanguageField').hidden=!Object.keys(languages).length;
  $('projectSettingsFolder').value = p.projectFolder || '';
  $('projectSettingsMessage').className = 'result-banner neutral';
  $('projectSettingsMessage').textContent = 'Changes are saved to this TLF project.';
  $('projectSettingsModal').hidden = false;
  await Promise.all([loadProjectSettingsThemes(p.theme || 'default'),loadDocumentHero(p.id),loadPhotoGallery(p.id)]);
  window.dispatchEvent(new Event('project-media-ready'));
  setTimeout(()=>document.querySelector('.workspace-nav button[aria-current=page]')?.focus(),0);
}
$('projectSettingsTheme').addEventListener('change', e => {
  const theme=e.target.value || '';
  loadProjectThemeMedia(theme);
  loadProjectThemeContract(theme);
});
function closeProjectSettings(){ if($('projectSettingsSave').textContent==='Saving…')return; if(window.tlfWorkspaceHasUnsaved?.()&&!confirm('Discard unsaved settings, page or gallery changes?'))return;window.tlfWorkspaceDiscard?.(); if(documentHeroObjectUrl){URL.revokeObjectURL(documentHeroObjectUrl);documentHeroObjectUrl='';} $('projectSettingsModal').hidden = true; clearProjectThemeMedia(); clearProjectThemeContract(); }
$('projectSettingsDocumentImport').addEventListener('click', () => {
  if (state?.selected?.source !== 'Office document') return;
  const input=$('documentUpdateInput');input.value='';input.click();
});
$('projectSettingsOpenFolder').addEventListener('click', async () => {
  if (!state?.selected) return;
  try {
    await api('/api.php?action=open-project-folder', {method:'POST', body:JSON.stringify({projectId:state.selected.id})});
  } catch (e) { showToast(e.message); }
});
$('projectSettingsBtn').addEventListener('click', openProjectSettings);
$('projectSettingsClose').addEventListener('click', closeProjectSettings);
$('projectSettingsCancel').addEventListener('click', closeProjectSettings);
$('projectSettingsModal').addEventListener('click',e=>{if(e.target===$('projectSettingsModal'))closeProjectSettings();});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!$('projectSettingsModal').hidden)closeProjectSettings();});
$('themePreviewBtn').onclick = async () => {
  if (!state?.selected) return;
  const themeId=$('projectSettingsTheme')?.value||state.selected.theme;
  const btn=$('themePreviewBtn'), old=btn.textContent;
  btn.disabled=true; btn.textContent='Preparing preview…';
  try {
    const r=await api('/api.php?action=theme-preview',{method:'POST',body:JSON.stringify({projectId:state.selected.id,theme:themeId})});
    showToast(r.message||'Theme preview is ready.'); if(r.url) window.open(r.url,'_blank');
  } catch(e){showToast(e.message);} finally{btn.disabled=false;btn.textContent=old;}
};

$('deleteProjectBtn').addEventListener('click', async () => {
  if (!state?.selected) return;
  const p = state.selected;
  const warning = `Delete “${p.name}” from TransLucid Web Factory?\n\nThis permanently deletes its Factory project folder and all generated/build/cache files stored there. Managed source copies inside that project folder are also deleted.\n\nSource files elsewhere on your computer are NOT deleted.\n\nThis cannot be undone.`;
  if (!window.confirm(warning)) return;
  const btn = $('deleteProjectBtn');
  const msg = $('projectSettingsMessage');
  btn.disabled = true;
  btn.textContent = 'Removing…';
  msg.className = 'result-banner neutral';
  msg.textContent = 'Removing project from the Factory and starting disk cleanup…';
  try {
    const r = await api('/api.php?action=delete-project', {
      method:'POST', body:JSON.stringify({projectId:p.id})
    });
    closeProjectSettings();
    showToast(r.message || 'Project removed. Disk cleanup started.');
    await refresh();
    // Cleanup is intentionally a separate fire-and-forget request. The project
    // is already gone from the Factory, so Windows file locks cannot freeze UI.
    if (r.cleanupProjectId) {
      fetch('/api.php?action=cleanup-project', {
        method:'POST',
        headers:{'Content-Type':'application/json'},
        cache:'no-store',
        keepalive:true,
        body:JSON.stringify({projectId:r.cleanupProjectId})
      }).catch(()=>{});
    }
  } catch (err) {
    msg.className = 'result-banner fail';
    msg.textContent = err.message;
    btn.disabled = false;
    btn.textContent = 'Delete Project…';
  }
});

$('projectSettingsForm').addEventListener('submit', async e=>{
  e.preventDefault();
  if (!state?.selected) return;
  const savedProjectId = state.selected.id;
  const recheck = state.selected.preflightStatus === 'success' && sourceWorkflowDone(state.selected);
  const save = $('projectSettingsSave');
  const msg = $('projectSettingsMessage');
  save.disabled = true;
  save.textContent = 'Saving…';
  msg.className = 'result-banner neutral';
  msg.textContent = 'Saving project settings…';
  try {
    const r = await api('/api.php?action=update-project-settings', {
      method:'POST',
      body:JSON.stringify({
        projectId: state.selected.id,
        name: $('projectSettingsName').value.trim(),
        authoredSource:$('projectSettingsAuthoredSource').value.trim(),
        websiteFolder:$('projectSettingsWebsiteFolder').value.trim(),
        localOnlyPaths:$('projectSettingsLocalOnlyPaths').value,
        wowOptions:{simple_menu:$('projectSettingsWowSimple').checked,page_backgrounds:$('projectSettingsWowBackgrounds').checked,immersive_home:$('projectSettingsWowImmersive').checked},
        homepagePolicy:$('projectSettingsHomepagePolicy').value,
        navigationLimit:Number($('projectSettingsNavigationLimit').value),
        websiteLanguage:$('projectSettingsWebsiteLanguage').value,
        multilingualEnabled:$('projectSettingsMultilingual').checked,
        authoredHtml:$('projectSettingsAuthoredHtml').checked,
        confirmPublicationDestination:$('projectSettingsConfirmPublication').checked,
        publicationDestination:$('projectSettingsPublicationDestination').value.trim(),
        siteTitle: $('projectSettingsSiteTitle').value.trim(),
        siteSubtitle: $('projectSettingsSiteSubtitle').value.trim(),
        aiCrawlPolicy: $('projectSettingsAiCrawlPolicy').value,
        siteSearch: $('projectSettingsSiteSearch').value === 'on',
        footerInfo:{owner:$('projectSettingsFooterOwner').value.trim(),copyright:$('projectSettingsFooterCopyright').value.trim(),
          contactEmail:$('projectSettingsFooterEmail').value.trim(),privacyUrl:$('projectSettingsPrivacyUrl').value.trim(),
          cookieUrl:$('projectSettingsCookieUrl').value.trim(),showHome:$('projectSettingsFooterHome').checked,
          showContact:$('projectSettingsFooterContact').checked,showPrivacy:$('projectSettingsFooterPrivacy').checked,
          showCookies:$('projectSettingsFooterCookies').checked,showRss:$('projectSettingsFooterRss').checked},
        theme: $('projectSettingsTheme').value,
        themeCapabilities: collectProjectThemeCapabilities(),
        missingShopAcknowledged: $('projectSettingsForm').dataset.shopWarningChoice === state.selected.id+'|'+$('projectSettingsTheme').value
      })
    });
    msg.className = 'result-banner ok';
    msg.textContent = r.message || 'Project settings saved.';
    await refresh();
    window.dispatchEvent(new Event('project-settings-saved'));
    if (recheck && state?.selected?.id === savedProjectId && state.selected.preflightStatus !== 'success') {
      msg.textContent = 'Settings saved. Checking website…';
      try {
        await api('/api.php?action=preflight', {method:'POST',body:JSON.stringify({projectId:savedProjectId})});
        await refresh();
        msg.textContent = 'Settings saved. Website check passed.';
      } catch (checkError) {
        await refresh();
        msg.textContent = 'Settings saved. Website check failed: ' + checkError.message;
        msg.className = 'result-banner fail';
      }
    }

  } catch(err) {
    msg.className = 'result-banner fail';
    msg.textContent = err.message;
  } finally {
    save.disabled = !window.tlfWorkspaceSettingsDirty?.();
    save.textContent = 'Save changes';
  }
});

refresh();
setInterval(refresh, 1200);


function slugProjectName(value) {
  return String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[^A-Za-z0-9]+/g,'-').replace(/^-+|-+$/g,'').replace(/-+/g,'-');
}
async function loadProjectThemes() {
  const cards = $('newProjectThemeCards');
  const status = $('newProjectThemeStatus');
  const create = $('newProjectCreate');
  cards.replaceChildren();
  status.textContent = 'Loading themes…';
  create.disabled = true;
  try {
    const data = await api('/api.php?action=themes');
    for (const theme of [...(data.themes || [])].sort((a,b)=>Number(b.id==='default')-Number(a.id==='default'))) {
      const card = document.createElement('label');
      card.className = 'new-theme-card';
      const fallback = document.createElement('span');
      fallback.className = 'new-theme-preview';
      fallback.textContent = 'Preview unavailable';
      let preview = fallback;
      const builtInThemes = ['atlas', 'beautiful-jekyll', 'blowfish', 'default',
        'docsy', 'modern-business', 'paper', 'shop'];
      const url = new URL(theme.thumbnail?.url || '', window.location.href);
      const galleryUrl = !!theme.thumbnail?.url && url.origin === window.location.origin && url.pathname === '/theme-gallery/image.php';
      if (builtInThemes.includes(theme.id) || galleryUrl) {
        preview = document.createElement('img');
        preview.className = 'new-theme-preview';
        const localPreview = builtInThemes.includes(theme.id) ? `theme-thumbnails/${theme.id}.webp?v=r25ab` : '';
        preview.src = galleryUrl ? url.href : localPreview;
        preview.alt = '';
        preview.loading = 'lazy';
        preview.addEventListener('error', () => {
          if (localPreview && preview.src !== new URL(localPreview, location.href).href) preview.src = localPreview;
          else preview.replaceWith(fallback);
        });
      }
      const radio = document.createElement('input');
      radio.type = 'radio';
      radio.name = 'websiteTheme';
      radio.value = theme.id;
      radio.checked = cards.childElementCount === 0;
      const name = document.createElement('span');
      name.textContent = theme.name;
      const desc = document.createElement('small'); desc.className = 'twf-theme-description'; desc.textContent = ({"default": "Versatile websites, personal projects and general-purpose publishing.", "atlas": "Essays, magazines and editorial websites.", "beautiful-jekyll": "Personal blogs, travel stories and portfolios.", "blowfish": "Creative projects, visually rich websites and multimedia.", "modern-business": "Businesses, professional services and corporate websites.", "docsy": "Documentation, knowledge bases and complex information structures.", "paper": "Books, essays and minimalist long-form reading.", "shop": "Product catalogues and collections."})[theme.id] || theme.description || ""; card.append(preview, radio, name, desc);
      cards.append(card);
    }
    status.textContent = cards.childElementCount ? '' : 'No Web Factory themes available.';
    create.disabled = !cards.childElementCount;
  } catch (e) {
    cards.replaceChildren();
    status.textContent = 'Could not load themes. Close this dialog and try again.';
    showToast(e.message);
  }
}


async function openNewProject(initialSource){
  $('newProjectForm').reset(); if(typeof initialSource==='string') $('newProjectSource').value=initialSource; $('newProjectMessage').className='result-banner neutral';
  $('newProjectMessage').textContent='Choose the settings, then create the website.';
  $('newProjectModal').hidden=false;
  updateNewProjectSourceUi();
  await loadProjectThemes();
  setTimeout(()=>$('newProjectName').focus(),0);
}
function closeNewProject(){ $('newProjectModal').hidden=true; }
$('newProjectBtn').addEventListener('click',openNewProject);
$('firstWebsiteBtn').addEventListener('click',openNewProject);
$('newProjectClose').addEventListener('click',closeNewProject);
$('newProjectCancel').addEventListener('click',closeNewProject);
$('newProjectModal').addEventListener('click',e=>{if(e.target===$('newProjectModal'))closeNewProject();});
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!$('newProjectModal').hidden)closeNewProject();});


function updateNewProjectSourceUi(){
  const source=$('newProjectSource').value;
  const spreadsheet=source === 'spreadsheet';
  const textSource=['markdown','opml'].includes(source);
  $('newProjectTextField').hidden=!textSource;
  $('newProjectTextFolderField').hidden=source!=='markdown';
  $('newProjectText').accept=source==='opml'?'.opml':'.md,.markdown,.zip';
  $('newProjectTextLabel').textContent=source==='opml'?'OPML outline':'Markdown file or ZIP';
  $('newProjectTextHelp').textContent=source==='opml'?'Outlines become pages and parent/child navigation. Notes and website/feed links are retained. RSS feeds are not downloaded.':'A single file splits at headings; a folder or ZIP uses one page per Markdown file. Include local images with folder/ZIP. Reimport replaces imported pages and images.';
  const rpjson=source === 'rpjson';
  $('newProjectDocumentField').hidden=source!=='document';
  $('newProjectDocument').required=source==='document';
  $('newProjectSpreadsheetField').hidden=!spreadsheet;
  $('newProjectSpreadsheetMediaField').hidden=!spreadsheet;
  $('newProjectSpreadsheet').required=spreadsheet;
  $('newProjectRpJsonField').hidden=!rpjson;
  $('newProjectRpJson').required=rpjson;

  $('newProjectMessage').className='result-banner neutral';
  if(source==='blank'){
    $('newProjectMessage').textContent='';
  } else if(textSource){
    $('newProjectMessage').textContent='Choose the source, then create the website. Imported content remains available for updates.';
  } else if(source==='document'){
    $('newProjectMessage').textContent='Choose a DOCX or ODT file. Headings become pages. Embedded raster images, lists and merged table cells are imported; custom formatting may require review.';
  } else if(spreadsheet){
    $('newProjectMessage').textContent='Choose an Excel (.xlsx), LibreOffice Calc (.ods) or CSV (.csv) file containing your website content.';
  } else if(rpjson){
    $('newProjectMessage').textContent='Choose a TWF JSON file containing website pages and their relationships.';
  } else {
    $('newProjectMessage').textContent='';
  }
}
$('newProjectSource').addEventListener('change',updateNewProjectSourceUi);

$('newProjectForm').addEventListener('submit',async e=>{
  e.preventDefault();
  const theme = e.currentTarget.elements.websiteTheme?.value
    || e.currentTarget.querySelector('input[name="websiteTheme"]:checked')?.value;
  const b = $('newProjectCreate'), m = $('newProjectMessage');
  if (!theme || b.disabled) return;
  b.disabled=true;b.textContent='Creating…';m.className='result-banner neutral';
  const source=$('newProjectSource').value;
  m.textContent=source==='spreadsheet'
    ? 'Creating the project and importing the spreadsheet…'
    : (source==='rpjson' ? 'Creating the project and validating TWF JSON…' : 'Creating the project structure…');
  try{
    const form=new FormData();
    form.append('name',$('newProjectName').value.trim());
    form.append('type',source === 'blank' ? 'empty' : 'default');
    form.append('source',source);
    form.append('theme',theme);
    if(['markdown','opml'].includes(source)){
      const files=source==='markdown'&&$('newProjectTextFolder').files.length?Array.from($('newProjectTextFolder').files):Array.from($('newProjectText').files);
      if(!files.length)throw new Error('Choose a source file or Markdown folder.');appendTextSource(form,files);
    } else if(source==='document'){
      const file=$('newProjectDocument').files?.[0];if(!file)throw new Error('Choose a DOCX or ODT file first.');form.append('document',file);
    } else if(source==='spreadsheet'){
      const file=$('newProjectSpreadsheet').files && $('newProjectSpreadsheet').files[0];
      if(!file) throw new Error('Choose a Spreadsheet Source first.');
      form.append('spreadsheet',file);
      appendSpreadsheetMedia(form, Array.from($('newProjectSpreadsheetMedia').files || []));
    } else if(source==='rpjson'){
      const file=$('newProjectRpJson').files && $('newProjectRpJson').files[0];
      if(!file) throw new Error('Choose an RP JSON Source first.');
      form.append('rpjson',file);
    }
    const r=await fetch('api.php?action=create-project',{method:'POST',body:form});
    const d=await r.json(); if(!r.ok||!d.ok)throw new Error(d.error||d.message||'Project could not be created.');
    m.className='result-banner ok';m.textContent=d.message||'Project created.';showToast(m.textContent);await refresh();setTimeout(closeNewProject,900);
  }catch(err){m.className='result-banner fail';m.textContent=err.message;}
  finally{b.disabled=false;b.textContent='Create website';}
});


let currentImportReport = null;

function closeImportReport(){
  $('importReportModal').hidden = true;
}

function reportItem(container, text, level='neutral'){
  const item=document.createElement('div');
  item.className='graph-warning' + (level === 'ok' ? ' ok' : '');
  if (level === 'neutral') item.classList.add('neutral-report-note');
  item.textContent=text;
  container.appendChild(item);
}

async function openImportReport(){
  if (!state?.selected) return;

  $('importReportModal').hidden=false;
  $('importReportContent').hidden=true;
  $('importReportSave').disabled=true;
  $('importReportMessage').className='result-banner neutral';
  $('importReportMessage').textContent='Loading import report…';

  try{
    const d=await api('/api.php?action=import-report',{
      method:'POST',
      body:JSON.stringify({projectId:state.selected.id})
    });
    const r=d.report;
    currentImportReport=r;

    $('importReportSubtitle').textContent=`${r.projectName} · TheBrain`;
    $('importReportNodes').textContent=r.nodes;
    $('importReportRelations').textContent=r.relations;
    $('importReportMedia').textContent=r.mediaFiles;
    $('importReportMode').textContent=r.mode || '—';
    $('importReportHome').textContent=r.homepage?.title ? `${r.homepage.title}  (/)` : 'Not identified';
    $('importReportReadOnly').textContent=r.sourceReadOnly ? 'Yes — source Brain unchanged' : 'Not confirmed';
    $('importReportSyncedAt').textContent=r.syncedAt ? new Date(r.syncedAt).toLocaleString() : '—';

    const changes=$('importReportChanges');
    changes.innerHTML='';
    reportItem(changes,`${r.updated} updated · ${r.added} added · ${r.removed} removed`, r.removed ? 'neutral' : 'ok');

    const recs=$('importReportRecommendations');
    recs.innerHTML='';
    for (const rec of (r.recommendations || [])) {
      const prefix=rec.title ? `${rec.title}: ` : '';
      reportItem(recs,prefix + (rec.text || ''),rec.level === 'ok' ? 'ok' : 'neutral');
    }
    if (!(r.recommendations || []).length) reportItem(recs,'No recommendations for this import.','ok');

    const notes=$('importReportNotes');
    notes.innerHTML='';
    for (const n of (r.notes || [])) reportItem(notes,n.text,n.level || 'neutral');
    if (!(r.notes || []).length) reportItem(notes,'No attention points reported.','ok');

    $('importReportOutput').textContent=r.technicalOutput || 'No technical output was stored for this synchronization.';
    $('importReportMessage').className='result-banner ok';
    $('importReportMessage').textContent='Import report ready.';
    $('importReportContent').hidden=false;
    $('importReportSave').disabled=false;
  }catch(err){
    currentImportReport=null;
    $('importReportMessage').className='result-banner fail';
    $('importReportMessage').textContent=err.message;
  }
}

$('viewImportReportBtn').addEventListener('click',openImportReport);
$('importReportClose').addEventListener('click',closeImportReport);
$('importReportDone').addEventListener('click',closeImportReport);
$('importReportModal').addEventListener('click',e=>{if(e.target===$('importReportModal'))closeImportReport();});
$('importReportSave').addEventListener('click',()=>{
  if (!state?.selected || !currentImportReport) return;
  window.location.href=`/api.php?action=import-report-download&projectId=${encodeURIComponent(state.selected.id)}`;
});



let graphInspectorNodes = [];

function closeGraphInspector() {
  $('graphInspectorModal').hidden = true;
}

function renderGraphNodeRows(nodes) {
  const tbody = $('graphNodeRows');
  tbody.innerHTML = '';
  for (const n of nodes) {
    const tr = document.createElement('tr');
    tr.dataset.search = `${n.title || ''} ${n.id || ''} ${n.status || ''} ${n.type || ''}`.toLowerCase();
    for (const value of [n.title || '(untitled)', n.id || '—', n.status || '—', n.type || '—']) {
      const td = document.createElement('td');
      td.textContent = value;
      tr.appendChild(td);
    }
    tbody.appendChild(tr);
  }
}

function filterGraphNodes() {
  const q = $('graphSearch').value.trim().toLowerCase();
  for (const row of $('graphNodeRows').querySelectorAll('tr')) {
    row.hidden = q !== '' && !row.dataset.search.includes(q);
  }
}

async function openGraphInspector() {
  $('graphInspectorModal').hidden = false;
  $('graphInspectorMessage').className = 'result-banner neutral';
  $('graphInspectorMessage').textContent = 'Loading graph…';
  $('graphInspectorContent').hidden = true;
  $('graphSearch').value = '';
  $('navigationContractPanel').hidden = true;
  $('navigationContractIssues').innerHTML = '';
  $('metadataSeoContractPanel').hidden = true;
  $('metadataSeoContractIssues').innerHTML = '';

  try {
    const r = await fetch('api.php?action=graph-inspector', {cache:'no-store'});
    const d = await r.json();
    if (!r.ok || !d.ok) throw new Error(d.error || 'Graph could not be read.');

    $('graphInspectorSubtitle').textContent = `${d.projectName} · ${d.graphPath}`;
    $('graphNodeCount').textContent = d.nodeCount;
    $('graphRelationCount').textContent = d.relationCount;
    $('graphWarningCount').textContent = d.warnings.length;

    graphInspectorNodes = d.nodes || [];
    renderGraphNodeRows(graphInspectorNodes);

    const warnings = $('graphWarnings');
    warnings.innerHTML = '';
    if (!d.warnings.length) {
      const item = document.createElement('div');
      item.className = 'graph-warning ok';
      item.textContent = 'No structural warnings found in these basic checks.';
      warnings.appendChild(item);
    } else {
      for (const text of d.warnings) {
        const item = document.createElement('div');
        item.className = 'graph-warning';
        item.textContent = text;
        warnings.appendChild(item);
      }
    }

    $('graphInspectorMessage').className = 'result-banner ok';
    $('graphInspectorMessage').textContent = 'graph.json loaded. Inspector is read-only.';
    $('graphInspectorContent').hidden = false;

    try {
      const nav=await api('/api.php?action=navigation-contract&projectId='+encodeURIComponent(state?.selected?.id || ''));
      const c=nav.contract || {};
      $('navigationContractState').className='theme-contract-state '+(c.valid?'valid':'invalid');
      $('navigationContractState').textContent=c.valid?'Compatible':'Needs attention';
      const s=c.summary || {};
      $('navigationContractSummary').textContent = c.valid
        ? `${s.childRelations || 0} child · ${s.jumpRelations || 0} jump · ${s.explicitlyOrdered || 0} explicitly ordered`
        : 'Navigation structure has contract errors.';
      const box=$('navigationContractIssues');
      box.innerHTML='';
      const rows=[];
      for(const text of (c.errors||[])) rows.push({kind:'error',text});
      for(const text of (c.warnings||[])) rows.push({kind:'warning',text});
      if(!rows.length) rows.push({kind:'ok',text:'Navigation structure satisfies the current RP Navigation Contract.'});
      for(const row of rows){
        const div=document.createElement('div');
        div.className='theme-contract-issue '+row.kind;
        div.textContent=(row.kind==='error'?'Error: ':row.kind==='warning'?'Note: ':'')+row.text;
        box.appendChild(div);
      }
      $('navigationContractPanel').hidden=false;
    } catch(navErr) {
      $('navigationContractPanel').hidden=true;
    }

    try {
      const seo=await api('/api.php?action=metadata-seo-contract&projectId='+encodeURIComponent(state?.selected?.id || ''));
      const c=seo.contract || {};
      $('metadataSeoContractState').className='theme-contract-state '+(c.valid?'valid':'invalid');
      $('metadataSeoContractState').textContent=c.valid?'Compatible':'Needs attention';
      const s=c.summary || {};
      const described=s.publishedPages ? `${s.describedPages || 0}/${s.publishedPages} described` : '0 published pages';
      $('metadataSeoContractSummary').textContent =
        `${s.publishedPages || 0} published · ${described} · ${s.feedItems || 0} feed`;
      const box=$('metadataSeoContractIssues');
      box.innerHTML='';
      const rows=[];
      for(const text of (c.errors||[])) rows.push({kind:'error',text});
      for(const text of (c.warnings||[])) rows.push({kind:'warning',text});
      for(const text of (c.notes||[])) rows.push({kind:'note',text});
      if(!rows.length) rows.push({kind:'ok',text:'Metadata and SEO structure satisfies the current RP contract.'});
      for(const row of rows){
        const div=document.createElement('div');
        div.className='theme-contract-issue '+(row.kind==='note'?'warning':row.kind);
        div.textContent=(row.kind==='error'?'Error: ':row.kind==='warning'?'Note: ':row.kind==='note'?'Info: ':'')+row.text;
        box.appendChild(div);
      }
      $('metadataSeoContractPanel').hidden=false;
    } catch(seoErr) {
      $('metadataSeoContractPanel').hidden=true;
    }
  } catch (err) {
    $('graphInspectorMessage').className = 'result-banner fail';
    $('graphInspectorMessage').textContent = err.message;
  }
}

$('graphInspectorBtn').addEventListener('click', openGraphInspector);
$('graphInspectorClose').addEventListener('click', closeGraphInspector);
$('graphInspectorDone').addEventListener('click', closeGraphInspector);
$('graphInspectorModal').addEventListener('click', e => {
  if (e.target === $('graphInspectorModal')) closeGraphInspector();
});
$('graphSearch').addEventListener('input', filterGraphNodes);


function closeMigrator(){ $('migratorModal').hidden = true; }

function openMigrator(){
  $('migratorForm').reset();
  $('migratorMessage').className='result-banner neutral';
  $('migratorMessage').textContent='Choose a website folder to analyse.';
  $('migratorResults').hidden=true;
  $('migratorModal').hidden=false;
  setTimeout(()=>$('migratorPath').focus(),0);
}

$('migratorBtn').addEventListener('click',openMigrator);
$('migratorClose').addEventListener('click',closeMigrator);
$('migratorCancel').addEventListener('click',closeMigrator);
$('migratorModal').addEventListener('click',e=>{if(e.target===$('migratorModal'))closeMigrator();});

$('migratorForm').addEventListener('submit',async e=>{
  e.preventDefault();
  const b=$('migratorAnalyse'),m=$('migratorMessage');
  b.disabled=true;b.textContent='Analysing…';
  m.className='result-banner neutral';m.textContent='Inspecting the website copy…';
  $('migratorResults').hidden=true;
  try{
    const r=await fetch('api.php?action=migrator-analyse',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({path:$('migratorPath').value.trim()})});
    const d=await r.json();
    if(!r.ok||!d.ok)throw new Error(d.error||'Website could not be analysed.');
    $('migratorHtmlCount').textContent=d.counts.html;
    $('migratorCssCount').textContent=d.counts.css;
    $('migratorMediaCount').textContent=d.counts.media;
    $('migratorAssetCount').textContent=d.counts.other;
    const box=$('migratorFindings');box.innerHTML='';
    for(const text of d.findings){
      const item=document.createElement('div');
      item.className='graph-warning'+(text.startsWith('Found ') ? ' ok' : '');
      item.textContent=text;box.appendChild(item);
    }
    m.className='result-banner ok';
    m.textContent=`Analysis complete: ${d.totalFiles} files inspected. Nothing was changed.`;
    $('migratorResults').hidden=false;
  }catch(err){
    m.className='result-banner fail';m.textContent=err.message;
  }finally{
    b.disabled=false;b.textContent='Analyse Website';
  }
});


// RP 0.9 Forms — project-scoped local management.
function closeForms(){
  const modal=$('formsModal');
  if(modal){
    modal.hidden=true;
    modal.style.display='none';
  }
  const btn=$('formsBtn');
  if(btn){
    try{ btn.focus({preventScroll:true}); }catch(e){ btn.focus(); }
  }
}

function formsStatusLabel(value){
  const s=String(value||'pending').toLowerCase();
  if(s==='new') return 'pending';
  if(s==='approved') return 'publish';
  if(s==='rejected') return 'private';
  return s;
}

function formsDisplayValue(record, keys){
  for(const k of keys){
    const v=record?.[k] ?? record?.data?.[k] ?? record?.fields?.[k];
    if(v!==undefined && v!==null && String(v).trim()!=='') return String(v);
  }
  return '';
}

async function loadFormsSubmissions(){
  if(!state?.selected) return;
  const box=$('formsSubmissions');
  box.innerHTML='<div class="forms-empty">Loading submissions…</div>';
  try{
    const d=await api('/api.php?action=forms-submissions&projectId='+encodeURIComponent(state.selected.id));
    const rows=d.submissions||[];
    if(!rows.length){ box.innerHTML='<div class="forms-empty">No form submissions yet.</div>'; return; }
    box.innerHTML='';
    for(const r of rows){
      const id=String(r.registration_id||'');
      const status=formsStatusLabel(r.status);
      const name=formsDisplayValue(r,['name','author']);
      const email=formsDisplayValue(r,['email']);
      const message=formsDisplayValue(r,['message','reflection','comment','text']);
      const form=String(r.form||'form');
      const when=String(r.submitted_at||'');
      const card=document.createElement('article');
      card.className='forms-submission';
      const head=document.createElement('div'); head.className='forms-submission-head';
      const title=document.createElement('div');
      title.innerHTML='<strong></strong><span></span>';
      title.querySelector('strong').textContent=name||email||form;
      title.querySelector('span').textContent=[form,when].filter(Boolean).join(' · ');
      const badge=document.createElement('span'); badge.className='forms-status '+status; badge.textContent=status;
      head.append(title,badge); card.appendChild(head);
      if(email){const x=document.createElement('div');x.className='forms-meta';x.textContent=email;card.appendChild(x);}
      if(message){const x=document.createElement('div');x.className='forms-message';x.textContent=message;card.appendChild(x);}
      const actions=document.createElement('div'); actions.className='forms-moderation';
      for(const [value,label] of [['pending','Pending'],['publish','Publish'],['private','Private'],['delete','Delete']]){
        const b=document.createElement('button'); b.type='button'; b.className='button secondary compact';
        b.textContent=label; if(value===status) b.disabled=true;
        b.addEventListener('click',async()=>{
          if(value==='delete' && !confirm('Delete this submission? RP will create a backup before rewriting the submissions file.')) return;
          b.disabled=true;
          try{
            await api('/api.php?action=forms-moderate',{method:'POST',body:JSON.stringify({projectId:state.selected.id,registrationId:id,status:value})});
            await loadFormsPanel(false);
          }catch(err){ $('formsMessage').className='result-banner fail'; $('formsMessage').textContent=err.message; b.disabled=false; }
        });
        actions.appendChild(b);
      }
      card.appendChild(actions); box.appendChild(card);
    }
  }catch(err){ box.innerHTML=''; $('formsMessage').className='result-banner fail'; $('formsMessage').textContent=err.message; }
}

async function loadFormsPanel(loadRows=true){
  if(!state?.selected) return;
  const msg=$('formsMessage');
  try{
    const d=await api('/api.php?action=forms-state&projectId='+encodeURIComponent(state.selected.id));
    const f=d.forms||{};
    if(!f.configured){
      $('formsContent').hidden=true; msg.className='result-banner neutral'; msg.textContent=f.message||'Forms are not configured for this project yet.'; return;
    }
    $('formsContent').hidden=false;
    msg.className='result-banner ok';
    msg.textContent='Forms active: '+((f.forms||[]).join(', ')||'configuration loaded')+'.';
    const c=f.counts||{};
    $('formsAllCount').textContent=c.all||0; $('formsPendingCount').textContent=c.pending||0;
    $('formsPublishCount').textContent=c.publish||0; $('formsPrivateCount').textContent=c.private||0;
    const m=f.mail||{};
    $('formsTransport').value=m.transport||'mail'; $('formsRecipient').value=m.recipient||''; $('formsSubject').value=m.subject||'';
    $('formsFrom').value=m.from||''; $('formsFromName').value=m.fromName||'';
    $('formsHost').value=m.host||''; $('formsPort').value=m.port||587; $('formsSecurity').value=m.security||'starttls';
    $('formsUsername').value=m.username||''; $('formsPassword').value='';
    $('formsPassword').dataset.stored=m.passwordPresent?'1':'0';
    $('formsPasswordHint').textContent=m.passwordPresent?'A password is already stored. Leave this blank to keep it unchanged.':'No SMTP password is stored yet.';
    $('formsSaveMailStatus').className='forms-local-status'; $('formsSaveMailStatus').textContent='';
    $('formsTestMailStatus').className='forms-local-status'; $('formsTestMailStatus').textContent='';
    if(loadRows) await loadFormsSubmissions();
  }catch(err){ $('formsContent').hidden=true; msg.className='result-banner fail'; msg.textContent=err.message; }
}

async function openForms(){
  if(!state?.selected) return;
  $('formsTitle').textContent='Forms — '+(state.selected.name||state.selected.id);
  $('formsMessage').className='result-banner neutral'; $('formsMessage').textContent='Loading Forms…';
  const modal=$('formsModal');
  modal.style.display='';
  modal.hidden=false;
  await loadFormsPanel(true);
}

$('formsBtn').addEventListener('click',openForms);

function bindFormsCloseControls(){
  const closeBtn=$('formsClose');
  const doneBtn=$('formsDone');
  const modal=$('formsModal');

  if(closeBtn){
    closeBtn.addEventListener('click',e=>{
      e.preventDefault();
      e.stopPropagation();
      closeForms();
    });
  }

  if(doneBtn){
    doneBtn.addEventListener('click',e=>{
      e.preventDefault();
      e.stopPropagation();
      closeForms();
    });
  }

  if(modal){
    modal.addEventListener('click',e=>{
      if(e.target===modal) closeForms();
    });
  }

  document.addEventListener('keydown',e=>{
    if(e.key==='Escape' && modal && !modal.hidden){
      e.preventDefault();
      closeForms();
    }
  });
}

bindFormsCloseControls();
$('formsRefreshSubmissions').addEventListener('click',()=>loadFormsPanel(true));

$('formsSmtpForm').addEventListener('submit',async e=>{
  e.preventDefault(); if(!state?.selected)return;
  const b=$('formsSaveMail'), local=$('formsSaveMailStatus');
  const transport=$('formsTransport').value;
  if(transport==='smtp' && !$('formsPassword').value && $('formsPassword').dataset.stored!=='1'){
    local.className='forms-local-status fail';
    local.textContent='Enter the SMTP password before saving.';
    return;
  }
  local.className='forms-local-status neutral'; local.textContent='Saving…';
  b.disabled=true;b.textContent='Saving…';
  try{
    const settings={
      transport,
      recipient:$('formsRecipient').value.trim(), subject:$('formsSubject').value.trim(), from:$('formsFrom').value.trim(),
      from_name:$('formsFromName').value.trim(), host:$('formsHost').value.trim(),
      port:Number($('formsPort').value||587), security:$('formsSecurity').value,
      username:$('formsUsername').value.trim(), password:$('formsPassword').value, timeout:20
    };
    const d=await api('/api.php?action=forms-smtp-save',{method:'POST',body:JSON.stringify({projectId:state.selected.id,settings})});
    local.className='forms-local-status ok';local.textContent=d.message||'Email settings saved.';
    $('formsPassword').value=''; $('formsPassword').dataset.stored='1';
  }catch(err){local.className='forms-local-status fail';local.textContent=err.message;}
  finally{b.disabled=false;b.textContent='Save Email Settings';}
});

$('formsTestMail').addEventListener('click',async()=>{
  if(!state?.selected)return;
  const b=$('formsTestMail'),local=$('formsTestMailStatus'); local.className='forms-local-status neutral';local.textContent='Sending…';b.disabled=true;b.textContent='Sending…';
  try{
    const d=await api('/api.php?action=forms-smtp-test',{method:'POST',body:JSON.stringify({projectId:state.selected.id})});
    local.className='forms-local-status ok';local.textContent='Sent successfully to '+(d.result?.recipient||'the configured recipient')+'.';
  }catch(err){local.className='forms-local-status fail';local.textContent='Test failed: '+err.message;}
  finally{b.disabled=false;b.textContent='Send Test Email';}
});


// RP 0.9 Forms close fallbacks — capture phase.
// These deliberately sit on window/document so other GUI handlers cannot swallow them.
window.addEventListener('keydown', function(e){
  const modal=document.getElementById('formsModal');
  if(!modal || modal.hidden || modal.style.display==='none') return;
  if(e.key==='Escape' || e.key==='Esc' || e.keyCode===27){
    e.preventDefault();
    e.stopPropagation();
    if(typeof e.stopImmediatePropagation==='function') e.stopImmediatePropagation();
    closeForms();
  }
}, true);

document.addEventListener('pointerdown', function(e){
  const modal=document.getElementById('formsModal');
  if(!modal || modal.hidden || modal.style.display==='none') return;
  const card=modal.querySelector('.forms-card');
  if(card && !card.contains(e.target)){
    e.preventDefault();
    e.stopPropagation();
    if(typeof e.stopImmediatePropagation==='function') e.stopImmediatePropagation();
    closeForms();
  }
}, true);

// Project Settings accordion: keep one section open at a time.
document.querySelectorAll('#projectSettingsForm .settings-accordion').forEach((section)=>{
  section.addEventListener('toggle',()=>{
    if(!section.open) return;
    (section.closest('.workspace-panel') || $('projectSettingsForm')).querySelectorAll('.settings-accordion').forEach((other)=>{
      if(other!==section) other.open=false;
    });
  });
});

let galleryDraft=null,galleryPending=[],galleryUrls=[],galleryDirty=false;
function markGalleryDirty(){galleryDirty=true;$('gallerySaveToolbar').hidden=false;$('gallerySave').hidden=false;}
async function loadPhotoGallery(id){
 for(const u of galleryUrls)URL.revokeObjectURL(u);galleryUrls=[];galleryPending=[];galleryDirty=false;$('gallerySaveToolbar').hidden=true;$('galleryNewPageFields').hidden=true;
 try{const data=await api('api.php?action=gallery-options&projectId='+encodeURIComponent(id));if(state?.selected?.id!==id)return;galleryDraft=data.gallery;
 const pages=$('galleryPage');pages.replaceChildren();for(const p of data.pages){const o=document.createElement('option');o.value=p.id;o.textContent=p.title;pages.appendChild(o);}if(!data.pages.some(p=>p.id===galleryDraft.page)){const o=document.createElement('option');o.value=galleryDraft.page;o.textContent='Previously selected page (check after source update)';pages.appendChild(o);}pages.value=galleryDraft.page;
 const parent=$('galleryNewPageParent');parent.replaceChildren();for(const page of data.pages){const option=document.createElement('option');option.value=page.id;option.textContent=page.id==='@home'?'Homepage — main menu':page.title;parent.appendChild(option);}parent.value='@home';
 $('galleryLayout').value=galleryDraft.layout;$('galleryTitle').value=galleryDraft.title||'';
 const d=$('galleryDocument');d.replaceChildren();const blank=document.createElement('option');blank.value='';blank.textContent='Choose an imported document image…';d.appendChild(blank);for(const im of data.images){const o=document.createElement('option');o.value=im.id;o.textContent=im.label;o.dataset.preview=im.preview;d.appendChild(o);}d.parentElement.hidden=!data.images.length;
 $('galleryResult').textContent='Add photos, edit descriptions and order, then Save gallery.';renderGalleryDraft();
 }catch(e){$('galleryResult').textContent=e.message;}
}
function renderGalleryDraft(){
 const list=$('galleryItems');list.replaceChildren();if(!galleryDraft)return;
 galleryDraft.items.forEach((item,index)=>{const row=document.createElement('div');row.className='gallery-edit-row';const img=document.createElement('img');img.src=item.preview;img.alt=item.alt||'';row.appendChild(img);const fields=document.createElement('div');
 for(const [key,label] of [['alt','Image description (alt text)'],['caption','Caption']]){const input=document.createElement('input');input.value=item[key]||'';input.placeholder=label;input.setAttribute('aria-label',label);input.addEventListener('input',()=>{item[key]=input.value;markGalleryDirty();});fields.appendChild(input);}
 for(const [label,delta] of [['Move up',-1],['Move down',1],['Remove',0]]){const b=document.createElement('button');b.type='button';b.className='button secondary';b.textContent=label;b.disabled=delta!==0&&(index+delta<0||index+delta>=galleryDraft.items.length);b.addEventListener('click',()=>{markGalleryDirty();if(delta===0)galleryDraft.items.splice(index,1);else [galleryDraft.items[index],galleryDraft.items[index+delta]]=[galleryDraft.items[index+delta],galleryDraft.items[index]];renderGalleryDraft();});fields.appendChild(b);}row.appendChild(fields);list.appendChild(row);});
}
$('galleryUploads').addEventListener('change',()=>{if(!galleryDraft)return;for(const file of $('galleryUploads').files){if(file.size>8*1024*1024){$('galleryResult').textContent='Each photo must be under 8 MB.';continue;}const preview=URL.createObjectURL(file);galleryUrls.push(preview);galleryDraft.items.push({upload:galleryPending.length,alt:file.name.replace(/\.[^.]+$/,''),caption:'',preview});galleryPending.push(file);}$('galleryUploads').value='';if(galleryDraft.items.length)markGalleryDirty();renderGalleryDraft();});
$('galleryAddDocument').addEventListener('click',()=>{const select=$('galleryDocument'),o=select.selectedOptions[0];if(!galleryDraft||!o?.value)return;galleryDraft.items.push({document:o.value,alt:'',caption:'',preview:o.dataset.preview});markGalleryDirty();renderGalleryDraft();});
$('gallerySave').addEventListener('click',async()=>{if(!galleryDraft||!state?.selected)return;const id=state.selected.id,button=$('gallerySave'),galleryBody=$('photoGalleryPanel').querySelector('.settings-accordion-body');button.disabled=true;galleryBody.inert=true;$('galleryResult').textContent='Saving gallery…';try{
 galleryDraft.page=$('galleryPage').value;galleryDraft.layout=$('galleryLayout').value;galleryDraft.title=$('galleryTitle').value;
 if(galleryDraft.items.length>200)throw new Error('A gallery can contain up to 200 photos.');
 for(let n=0;n<galleryDraft.items.length;n++){
  const item=galleryDraft.items[n];if(item.upload===undefined||item.uploadToken)continue;
  const file=galleryPending[item.upload];if(!file)throw new Error('Choose the missing photo again.');
  let token='';for(let offset=0;offset<file.size;){
   $('galleryResult').textContent='Uploading photo '+(n+1)+' / '+galleryDraft.items.length+' — '+Math.round(offset/file.size*100)+'%';
   const part=new FormData();part.append('projectId',id);part.append('token',token);part.append('offset',String(offset));part.append('chunk',file.slice(offset,offset+512*1024),'chunk.bin');
   const res=await fetch('api.php?action=gallery-upload-chunk',{method:'POST',body:part});const data=await galleryResponse(res);if(!res.ok||!data.ok)throw new Error(data.error||'Photo upload failed.');token=data.token;offset=data.offset;
  }
  item.uploadToken=token;
 }
 $('galleryResult').textContent='Saving gallery…';
 const payload={...galleryDraft,items:galleryDraft.items.map(({preview,upload,...i})=>i)},form=new FormData();form.append('projectId',id);form.append('gallery',JSON.stringify(payload));
 const response=await fetch('api.php?action=gallery-save',{method:'POST',body:form});const data=await galleryResponse(response);if(!response.ok||!data.ok)throw new Error(data.error||'Gallery save failed.');await refresh();await loadPhotoGallery(id);$('gallerySaveToolbar').hidden=false;$('gallerySave').hidden=true;$('galleryResult').textContent=data.message;showToast(data.message);window.dispatchEvent(new Event('project-media-refresh'));
 }catch(e){$('galleryResult').textContent=e.message;}finally{button.disabled=false;galleryBody.inert=false;}});

async function galleryResponse(response){
 const body=await response.text();try{return JSON.parse(body);}catch(e){
  const plain=body.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ').trim();
  throw new Error('The server could not process the photo upload. '+(plain?plain.slice(0,350):'Check PHP upload settings and try again.'));
 }
}

for(const id of ['galleryPage','galleryLayout','galleryTitle'])$(id).addEventListener('change',markGalleryDirty);
$('galleryTitle').addEventListener('input',markGalleryDirty);
$('galleryNewPageOpen').addEventListener('click',()=>{$('galleryNewPageFields').hidden=false;$('galleryNewPageResult').textContent='';$('galleryNewPageTitle').value=$('galleryTitle').value.trim()||'Photo gallery';$('galleryNewPageTitle').focus();$('galleryNewPageTitle').select();});
$('galleryNewPageCancel').addEventListener('click',()=>{$('galleryNewPageFields').hidden=true;});
$('galleryNewPageCreate').addEventListener('click',async()=>{
 if(!state?.selected)return;const button=$('galleryNewPageCreate');button.disabled=true;
 try{const form=new FormData();form.append('projectId',state.selected.id);form.append('title',$('galleryNewPageTitle').value);form.append('parent',$('galleryNewPageParent').value);form.append('order',$('galleryNewPageOrder').value);const response=await fetch('api.php?action=gallery-new-page',{method:'POST',body:form});const data=await galleryResponse(response);if(!response.ok||!data.ok)throw new Error(data.error||'Could not create page.');const option=document.createElement('option');option.value=data.page.id;option.textContent=data.page.title;$('galleryPage').appendChild(option);$('galleryPage').value=data.page.id;galleryDraft.page=data.page.id;$('galleryNewPageFields').hidden=true;$('galleryNewPageTitle').value='';markGalleryDirty();$('galleryResult').textContent=data.message;
 }catch(e){$('galleryNewPageResult').textContent=e.message;}finally{button.disabled=false;}
});

$('resetProjectReview').addEventListener('click',async()=>{
 if(!state?.selected)return;try{const data=await api('api.php?action=reset-project-preview&projectId='+encodeURIComponent(state.selected.id));$('resetProjectSummary').textContent=data.message+' Project: '+data.name;$('resetProjectPaths').replaceChildren();for(const path of data.remove){const li=document.createElement('li');li.textContent=path;$('resetProjectPaths').appendChild(li);}$('resetProjectConfirmName').value='';$('resetProjectConfirmName').placeholder=data.name;$('resetProjectReviewPanel').hidden=false;}catch(e){$('resetProjectResult').textContent=e.message;}
});
$('resetProjectRun').addEventListener('click',async()=>{
 if(!state?.selected)return;const button=$('resetProjectRun');button.disabled=true;$('resetProjectResult').textContent='Creating recovery copy and resetting project…';
 try{const response=await fetch('api.php?action=reset-project',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({projectId:state.selected.id,confirmName:$('resetProjectConfirmName').value})});const data=await galleryResponse(response);if(!response.ok||!data.ok)throw new Error(data.error||'Reset failed.');await refresh();await openProjectSettings();$('resetProjectResult').textContent=data.message+' Recovery copy: '+data.recovery;showToast(data.message);}catch(e){$('resetProjectResult').textContent=e.message;}finally{button.disabled=false;}
});

// Text source import 0.1.0 — share upload feedback between Factory and Workspace.
function appendTextSource(form,files){
 form.append('textSourceCount',String(files.length));
 for(const file of files)form.append('textSource[]',file,file.webkitRelativePath||file.name);
}
async function updateTextSource(input){
 const files=Array.from(input.files||[]);if(!files.length||!['Markdown','OPML'].includes(state?.selected?.source))return;
 const id=state.selected.id,btn=$('sourceSyncBtn'),result=$('projectSettingsTextResult');btn.disabled=true;$('projectSettingsTextImport').disabled=true;$('textSourceFolderUpdateBtn').disabled=true;$('projectSettingsTextFolderImport').disabled=true;
 result.hidden=false;result.className='result-banner neutral';result.textContent='Importing source…';
 $('sourceResult').className='result-banner neutral source-result';$('sourceResult').textContent='Importing source…';
 try{const form=new FormData();form.append('projectId',id);appendTextSource(form,files);const response=await fetch('api.php?action=text-source-import',{method:'POST',body:form});const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.error||'Source import failed.');await refresh();result.className='result-banner ok';result.textContent=data.message+' '+(data.warnings||[]).join(' · ')+' Run Check website → Build → Preview.';showToast(data.message);}
 catch(e){result.className='result-banner fail';result.textContent=e.message;$('sourceResult').className='result-banner fail source-result';$('sourceResult').textContent=e.message;showToast(e.message);}
 finally{input.value='';btn.disabled=false;$('projectSettingsTextImport').disabled=false;$('textSourceFolderUpdateBtn').disabled=false;$('projectSettingsTextFolderImport').disabled=false;}
}
$('textSourceUpdateInput').addEventListener('change',e=>updateTextSource(e.target));
$('textSourceFolderUpdateInput').addEventListener('change',e=>updateTextSource(e.target));
$('textSourceFolderUpdateBtn').onclick=$('projectSettingsTextFolderImport').onclick=()=>{const input=$('textSourceFolderUpdateInput');input.value='';input.click();};
$('projectSettingsTextImport').onclick=()=>{$('sourceSyncBtn').click();};
$('newProjectText').addEventListener('change',()=>{$('newProjectTextFolder').value='';});
$('newProjectTextFolder').addEventListener('change',()=>{$('newProjectText').value='';});

$('duplicateProjectRun').addEventListener('click',async()=>{
 if(!state?.selected)return;
 const button=$('duplicateProjectRun'),result=$('duplicateProjectResult');button.disabled=true;result.textContent='Copying project…';
 try{
  const r=await api('/api.php?action=duplicate-project',{method:'POST',body:JSON.stringify({projectId:state.selected.id,newId:$('duplicateProjectId').value.trim(),name:$('duplicateProjectName').value.trim()})});
  result.textContent=r.message;
  await refresh();showToast('Project copy created. Select it in the project list.');
 }catch(e){result.textContent=e.message;}finally{button.disabled=false;}
});
