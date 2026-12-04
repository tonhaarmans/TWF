(() => {
 'use strict';
 const panel=document.createElement('section');panel.id='projectMediaPanel';panel.className='workspace-section';
 panel.innerHTML='<h3>Project Media Library</h3><p>Keep images here and reuse them in your main image or gallery.</p><div class="media-library-tools"><label class="field"><span>Find images</span><input id="mediaSearch" type="search" placeholder="Search names, descriptions or credits"></label><label class="field"><span>Upload images</span><input id="mediaUploads" type="file" multiple accept=".png,.jpg,.jpeg,.gif,.webp"><small>PNG, JPEG, GIF or WebP, up to 8 MB each.</small></label><button id="mediaCollect" type="button" class="button secondary">Collect existing project images</button></div><p id="mediaStatus" role="status" aria-live="polite"></p><div id="mediaGrid" class="project-media-grid"></div>';
 document.getElementById('documentHeroPanel').before(panel);
 const archive=document.createElement('div');archive.className='media-library-tools';
 const archiveButton=document.createElement('button');archiveButton.type='button';archiveButton.className='button secondary';archiveButton.textContent='Open @materials in File Explorer';
 const archiveNote=document.createElement('p');archiveNote.textContent='Materials archive — original files and private working materials. Never published.';
 archive.append(archiveNote,archiveButton);panel.prepend(archive);
 archiveButton.onclick=async()=>{const id=state.selected?.id;if(!id)return;archiveButton.disabled=true;try{await api('/api.php?action=open-materials-folder',{method:'POST',body:JSON.stringify({projectId:id})});}catch(e){showToast(e.message);}finally{archiveButton.disabled=false;}};

 const nativeUpload=document.getElementById('mediaUploads');const choose=document.createElement('button');choose.type='button';choose.className='button secondary media-choose';choose.textContent='Choose images…';choose.onclick=()=>nativeUpload.click();nativeUpload.classList.add('media-native-upload');nativeUpload.after(choose);
 let items=[],projectId='',busy=false;
 const drafts=new Map();window.tlfMediaDirty=()=>drafts.size>0;window.tlfMediaDiscard=()=>drafts.clear();
 const status=$('mediaStatus');
 async function request(action,data={},id=projectId){const form=new FormData();form.append('projectId',id);for(const [k,v] of Object.entries(data))form.append(k,v);const response=await fetch('api.php?action='+action,{method:'POST',body:form});const out=await galleryResponse(response);if(!response.ok||!out.ok)throw Error(out.error||'Could not update media library.');return out;}
 function render(){
  const grid=$('mediaGrid');grid.replaceChildren();const q=$('mediaSearch').value.toLowerCase();
  for(const item of items.filter(i=>[i.name,i.alt,i.credits].join(' ').toLowerCase().includes(q))){
   const card=document.createElement('article');card.className='project-media-card';const img=document.createElement('img');img.src=item.preview;img.alt=item.alt||item.name;img.loading='lazy';card.append(img);
   const details=document.createElement('div');details.className='project-media-fields';
   const inputFields={};for(const [key,label] of [['name','Name'],['alt','Image description'],['credits','Credits']]){const l=document.createElement('label');l.className='field';const span=document.createElement('span');span.textContent=label;const input=document.createElement('input');input.value=(drafts.get(item.id)||item)[key]||'';input.maxLength=key==='alt'?500:200;inputFields[key]=input;l.append(span,input);details.append(l);}
   for(const input of Object.values(inputFields))input.addEventListener('input',()=>{const draft=Object.fromEntries(Object.entries(inputFields).map(([key,field])=>[key,field.value]));if(Object.keys(draft).every(key=>draft[key]===(item[key]||'')))drafts.delete(item.id);else drafts.set(item.id,draft);status.textContent=drafts.size?'Unsaved image details — click Save details on each changed image.':'Image details unchanged.';});
   const usage=document.createElement('small');usage.textContent=item.width+' × '+item.height+' · '+Math.round(item.bytes/1024)+' KB · '+(item.usage.length?'Used in: '+item.usage.join(', '):'Unused');details.append(usage);
   function button(label,handler){const b=document.createElement('button');b.type='button';b.className='button secondary';b.textContent=label;b.onclick=handler;details.append(b);return b;}
   button('Save details',()=>mutate('media-update',{image:item.id,...Object.fromEntries(Object.entries(inputFields).map(([k,i])=>[k,i.value]))}));
   button('Use as main image',()=>{if(busy)return;$('documentHeroMode').value='library';$('documentHeroMode').dispatchEvent(new Event('change',{bubbles:true}));$('documentHeroLibrary').value=item.id;$('documentHeroAlt').value=item.alt||'';updateDocumentHeroUi();$('documentHeroPanel').open=true;$('documentHeroPanel').scrollIntoView({block:'start',behavior:'smooth'});$('documentHeroResult').textContent='Image selected. Click Save main image to apply it.';});
   button('Add to gallery',()=>{if(busy||!galleryDraft)return;if(galleryDraft.items.length>=200){status.textContent='A gallery can contain up to 200 photos.';return;}galleryDraft.items.push({media:item.id,alt:item.alt||'',caption:'',preview:item.preview});markGalleryDirty();renderGalleryDraft();$('photoGalleryPanel').open=true;$('photoGalleryPanel').scrollIntoView({block:'start',behavior:'smooth'});$('galleryResult').textContent='Image added. Click Save gallery to apply it.';});
   const remove=button('Delete unused image',()=>{if(confirm('Delete this image from the project media library?'))mutate('media-delete',{image:item.id});});remove.disabled=item.usage.length>0;remove.title=remove.disabled?'This image is in use.':'';
   card.append(details);grid.append(card);
  }
  if(!grid.children.length){const p=document.createElement('p');p.textContent=items.length?'No matching images.':'No images yet. Upload photos or collect existing project images.';grid.append(p);}
 }
 function updateChoices(){const select=$('documentHeroLibrary'),current=select.value||documentHeroData?.selection?.sourceMedia||'';select.replaceChildren();const blank=document.createElement('option');blank.value='';blank.textContent='Choose a library image…';select.append(blank);for(const i of items){const o=document.createElement('option');o.value=i.id;o.textContent=i.name||i.id;o.dataset.preview=i.preview;select.append(o);}select.value=current;updateDocumentHeroUi();}
 async function mutate(action,data={}){if(busy||!projectId)return;busy=true;panel.inert=true;status.textContent='Updating media library…';const id=projectId;try{const out=await request(action,data,id);if(id!==state.selected?.id)return;if(action==='media-update'||action==='media-delete')drafts.delete(data.image);items=out.items||[];render();updateChoices();status.textContent=drafts.size?'Other image details still need Save details.':items.length+' images · Library updated.';}catch(e){status.textContent=e.message;}finally{busy=false;panel.inert=false;}}
 async function load(sync=false){if(!state.selected)return;if(projectId!==state.selected.id)drafts.clear();projectId=state.selected.id;items=[];render();status.textContent='Loading images…';if(sync){await mutate('media-sync');return;}try{const id=projectId;const out=await api('api.php?action=media-list&projectId='+encodeURIComponent(id));if(id!==state.selected?.id)return;items=out.items||[];render();updateChoices();status.textContent=items.length+' images';}catch(e){status.textContent=e.message;}}
 $('mediaSearch').oninput=render;$('mediaCollect').onclick=()=>mutate('media-sync');
 $('documentHeroLibrary').onchange=()=>{$('documentHeroMode').value='library';$('documentHeroMode').dispatchEvent(new Event('change',{bubbles:true}));updateDocumentHeroUi();};
 $('mediaUploads').onchange=async()=>{
  if(busy||!projectId)return;busy=true;panel.inert=true;const id=projectId;const files=[...$('mediaUploads').files];
  try{for(let n=0;n<files.length;n++){const file=files[n];if(!file.size||file.size>8*1024*1024)throw Error(file.name+': choose an image under 8 MB.');let token='',offset=0;
   while(offset<file.size){if(id!==state.selected?.id)throw Error('Project changed. Open the media library again.');status.textContent='Uploading '+(n+1)+' / '+files.length+' — '+file.name;const form=new FormData();form.append('projectId',id);form.append('token',token);form.append('offset',String(offset));form.append('chunk',file.slice(offset,offset+512*1024),'chunk.bin');const response=await fetch('api.php?action=gallery-upload-chunk',{method:'POST',body:form});const out=await galleryResponse(response);if(!response.ok||!out.ok)throw Error(out.error||'Upload failed.');token=out.token;offset=out.offset;}
   const out=await request('media-import',{token,name:file.name},id);items=out.items;render();updateChoices();
  }status.textContent=files.length+' images uploaded.';}catch(e){status.textContent=e.message;}finally{busy=false;panel.inert=false;$('mediaUploads').value='';}
 };
 window.addEventListener('project-media-ready',()=>load(true));
 window.addEventListener('project-media-refresh',()=>load(true));

})();
