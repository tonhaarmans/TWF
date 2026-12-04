(() => {
  'use strict';
  const dialog=document.getElementById('websiteChangesDialog');
  const summary=document.getElementById('websiteChangesSummary');
  const list=document.getElementById('websiteChangesList');
  let projectId='',busy=false,fromBuild=false;
  async function request(action,data={}) {
    const response=await fetch('/api.php?action='+action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data)});
    const result=await response.json();
    if(!result.ok)throw new Error(result.error||'Request failed.');
    return result;
  }
  function render(w) {
    summary.textContent=(w.folder||'No website folder configured.')+' — '+w.tracked+' tracked files; '+w.counts.added+' added, '+w.counts.changed+' changed, '+w.counts.deleted+' deleted.';
    list.replaceChildren();
    const conflicts=Object.entries(w.conflicts||{});
    if(!conflicts.length) {
      const text=document.createElement('p');text.textContent=w.pending?'Changes are preserved. Run Build, Preview and Local Production Test, then Package.':'No unresolved file conflicts. Changes are checked before each Build and Package.';list.append(text);
      if(fromBuild){
        text.textContent='All file choices are saved. Build again to update Preview.';
        const retry=document.createElement('button');
        retry.type='button';
        retry.className='button';
        retry.textContent='Build again';
        retry.onclick=()=>{
          dialog.close();
          document.getElementById('buildBtn').click();
        };
        list.append(retry);
        retry.focus();
        return;
      }
      const changes=Object.entries(w.changes||{});
      if(changes.length){const ul=document.createElement('ul');for(const [path,edit]of changes){const li=document.createElement('li');li.textContent=(edit.local===null?'Deleted: ':edit.base===null?'Added: ':'Changed: ')+path;ul.append(li);}list.append(ul);}return;
    }
    const text=document.createElement('p');text.textContent='Choose what the next build should use for each file. Preview still shows the last successful build.';list.append(text);
    for(const [path,conflict] of conflicts) {
      const row=document.createElement('section');row.style.cssText='padding:1rem 0;border-bottom:1px solid #888';
      const title=document.createElement('strong');title.textContent=path;row.append(title);
      const detail=document.createElement('p');detail.textContent='Local: '+(conflict.local?'modified file':'deleted')+' · Generated: '+(conflict.generated?(conflict.base?'changed file':'file present; previous baseline unavailable'):'deleted');row.append(detail);
      if(conflict.preview){
        const compare=document.createElement('details');const caption=document.createElement('summary');caption.textContent='Compare content';compare.open=fromBuild&&conflicts.length===1;compare.append(caption);
        for(const [key,label]of [['base','Previous version'],['local','Your version'],['generated','Generated version']]){
          const heading=document.createElement('h4');heading.textContent=label;const pre=document.createElement('pre');pre.style.cssText='white-space:pre-wrap;max-height:18rem;overflow:auto';pre.textContent=conflict.preview[key]??'(deleted or previous version unavailable)';compare.append(heading,pre);
        }row.append(compare);
      }
      for(const [choice,label] of [
        ['local',conflict.scope==='content'?'Keep my content with the new layout':conflict.local?'Keep my file':'Keep my deletion'],
        ['generated',conflict.generated?'Use the file from the new build':'Remove from the new build']
      ]) {
        const button=document.createElement('button');button.type='button';button.className='button secondary';button.style.marginRight='.5rem';button.textContent=label;
        button.addEventListener('click',async()=> {
          if(busy)return;busy=true;button.disabled=true;
          try {render((await request('resolve-website-conflict',{projectId,path,choice})).workspace);}
          catch(error){summary.textContent=error.message;button.disabled=false;}
          finally{busy=false;}
        });row.append(button);
      }
      list.append(row);
    }
  }
  async function refresh() {
    if(busy)return;busy=true;summary.textContent='Checking website files…';
    try {
      const state=await(await fetch('/api.php?action=state')).json();
      projectId=state.selected?.id||'';
      if(!projectId)throw new Error('Select a project first.');
      render((await request('website-changes',{projectId})).workspace);
    }catch(error){summary.textContent=error.message;list.replaceChildren();}
    finally{busy=false;}
  }
  function open(reviewBuild) {
    fromBuild=reviewBuild;
    if(!dialog.open)dialog.showModal();
    refresh();
  }
  document.getElementById('websiteChangesReview')?.addEventListener('click',()=>open(false));
  window.addEventListener('tlf-build-file-conflict',()=>open(true));
  document.getElementById('websiteChangesRefresh').addEventListener('click',refresh);
  document.getElementById('websiteChangesClose').addEventListener('click',()=>dialog.close());
})();
