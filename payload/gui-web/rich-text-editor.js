/* TWF Visual editor: source remains authoritative, only edited regions are replaced. */
(function (global) {
 'use strict';
 const inline=new Set('a b strong i em u s strike del ins span br code mark small sub sup'.split(' '));
 const blocks=new Set('p h1 h2 h3 h4 h5 h6 li blockquote div dt dd td th figcaption'.split(' '));
 const rich=new Set([...inline,...blocks,'ul','ol','pre','hr']);
 const voids=new Set('area base br col embed hr img input link meta param source track wbr'.split(' '));
 const excluded=new Set('script style textarea title xmp iframe noembed noframes plaintext template svg math noscript select button dialog object embed'.split(' '));
 const raw=new Set('script style textarea title xmp iframe noembed noframes noscript'.split(' '));
 // Strict, conservative scanner. Malformed or ambiguous HTML stays in Source mode.
 function scan(source) {
  const root={tag:'',start:0,end:source.length,innerStart:0,innerEnd:source.length,children:[]}, stack=[root];
  let i=0;
  while(i<source.length){
   const at=source.indexOf('<',i);if(at<0)break;i=at;
   if(source.startsWith('<!--',i)){
    const end=source.indexOf('-->',i+4);if(end<0)return null;
    stack.at(-1).children.push({tag:'#comment',start:i,end:end+3,children:[]});i=end+3;continue;
   }
   if(!/^<\/?[a-zA-Z]/.test(source.slice(i,i+3))){
    if(/^<(?:!|\?)/.test(source.slice(i,i+2)))return null;
    i++;continue;
   }
   const match=/^<(\/?)([A-Za-z][A-Za-z0-9:_-]*)(?=[\s/>])/.exec(source.slice(i));if(!match)return null;
   const closing=!!match[1],tag=match[2].toLowerCase();let end=i+match[0].length,quote='';
   for(;end<source.length;end++){
    const c=source[end];if(quote){if(c===quote)quote='';}
    else if(c==='"'||c==="'")quote=c;else if(c==='>')break;else if(c==='<')return null;
   }
   if(end===source.length||quote)return null;
   const suffix=source.slice(i+match[0].length,end);
   if(closing){const node=stack.pop();if(!node||node.tag!==tag||suffix.trim())return null;node.innerEnd=i;node.end=end+1;i=end+1;continue;}
   const node={tag,start:i,innerStart:end+1,innerEnd:end+1,end:end+1,children:[]};stack.at(-1).children.push(node);i=end+1;
   if(voids.has(tag))continue;
   if(/\/\s*$/.test(suffix))return null; // SVG/XML shorthand or ambiguous non-void HTML.
   if(tag==='plaintext')return null;
   if(raw.has(tag)){
    const re=new RegExp('</'+tag+'\\s*>','ig');re.lastIndex=i;const close=re.exec(source);if(!close)return null;
    node.innerEnd=close.index;node.end=re.lastIndex;i=node.end;continue;
   }
   stack.push(node);
  }
  return stack.length===1?root:null;
 }
 function plan(source){
  const tree=scan(source);if(!tree)return {full:false,regions:[]};
  const only=(n,set)=>set.has(n.tag)&&n.children.every(c=>only(c,set));
  const regions=[];
  const visit=n=>{
   if(excluded.has(n.tag))return;
   if(blocks.has(n.tag)&&n.children.every(c=>only(c,inline))){
    const inner=source.slice(n.innerStart,n.innerEnd);
    if(inner.trim()||n.tag==='p'||/^h[1-6]$/.test(n.tag))regions.push({start:n.innerStart,end:n.innerEnd,tag:n.tag,original:inner,full:false});
    return;
   }
   n.children.forEach(visit);
  };
  tree.children.forEach(visit);
  return {full:tree.children.every(n=>only(n,rich)),regions};
 }
 function splice(source,changes){
  let end=source.length,out='';
  for(const r of [...changes].sort((a,b)=>b.start-a.start)){
   if(r.start<0||r.end> end||r.start>r.end||source.slice(r.start,r.end)!==r.original)throw Error('Visual editor source changed. Reopen Visual mode.');
   out=r.value+source.slice(r.end,end)+out;end=r.start;
  }
  return source.slice(0,end)+out;
 }
 // Whitelist checked on the inert, parsed DOM (entities and browser repairs included).
 function valid(fragment,full) {
  for(const el of fragment.querySelectorAll('*')){
   const tag=el.localName;if(el.namespaceURI!=='http://www.w3.org/1999/xhtml'||!(full?rich:inline).has(tag))return false;
   for(const attr of el.attributes){
    const k=attr.name,v=attr.value;
    if(k==='href'&&tag==='a'){
     const cleaned=v.replace(/[\u0000-\u0020\u007f]/g,'');
     if(/^[a-z][a-z0-9+.-]*:/i.test(cleaned)&&! /^(https?|mailto|tel):/i.test(cleaned))return false;
    }else if(!/^(class|id|title|lang|dir|rel|target|scope|aria-[a-z-]+|data-[a-z0-9_-]+)$/.test(k))return false;
   }
  }
  const walk=fragment.ownerDocument.createTreeWalker(fragment,128);return !walk.nextNode(); // no comments
 }
 function create(host,onDirty){
  let source='',entries=[],active=null,frame=null,ready=false,generation=0,appearanceObserver=null;
  const toolbar=document.createElement('div');toolbar.className='pages-toolbar';toolbar.style.cssText='display:flex;flex-wrap:wrap;';toolbar.setAttribute('role','toolbar');toolbar.setAttribute('aria-label','Rich text formatting');
  const note=document.createElement('p');note.setAttribute('role','status');note.style.fontSize='0.9em';
  const buttons=[];
  const icons={
   createLink:['M10 13a4 4 0 0 0 6 0l4-4a4 4 0 0 0-6-6l-2 2','M14 11a4 4 0 0 0-6 0l-4 4a4 4 0 0 0 6 6l2-2'],
   unlink:['M12 5l2-2a4 4 0 0 1 6 6l-2 2','M12 19l-2 2a4 4 0 0 1-6-6l2-2','M3 3l18 18'],
   insertUnorderedList:['M9 6h12M9 12h12M9 18h12','M3 6h.01M3 12h.01M3 18h.01'],
   insertOrderedList:['M10 6h11M10 12h11M10 18h11','M3 3h1v6M3 9h3','M3 12h3v2l-3 4h3'],
   undo:['M9 5l-5 5 5 5','M4 10h10a6 6 0 0 1 6 6v3'],
   redo:['M15 5l5 5-5 5','M20 10H10a6 6 0 0 0-6 6v3']
  };
  function addIcon(button,paths){
   const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg');
   svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('width','17');svg.setAttribute('height','17');
   svg.setAttribute('fill','none');svg.setAttribute('stroke','currentColor');svg.setAttribute('stroke-width','1.8');
   svg.setAttribute('stroke-linecap','round');svg.setAttribute('stroke-linejoin','round');svg.setAttribute('aria-hidden','true');
   for(const d of paths){const path=document.createElementNS(ns,'path');path.setAttribute('d',d);svg.append(path);}
   button.replaceChildren(svg);
  }
  function command(cmd,value,fullOnly=false){
   const b=document.createElement('button');b.type='button';b.className='button secondary';b.textContent=value.label;b.title=value.title||value.label;b.setAttribute('aria-label',b.title);if(icons[cmd])addIcon(b,icons[cmd]);
   b.addEventListener('mousedown',e=>e.preventDefault());
   b.onclick=()=>{
    if(!ready||!active||!frame||fullOnly&&!active.full)return;
    const doc=frame.contentDocument;active.el.focus();
    try{doc.execCommand('styleWithCSS',false,false);}catch(_){/* Validation on flush remains authoritative. */}
    if(cmd==='createLink'){
     const url=global.prompt('Link URL (https://, mailto:, or relative path):','https://');
     if(!url)return;const cleaned=url.replace(/[\u0000-\u0020\u007f]/g,'');
     if(/^[a-z][a-z0-9+.-]*:/i.test(cleaned)&&! /^(https?|mailto|tel):/i.test(cleaned)){note.textContent='Unsupported link protocol.';return;}
     doc.execCommand(cmd,false,url);
    }else doc.execCommand(cmd,false,value.arg??null);
    onDirty();
   };buttons.push({b,fullOnly});toolbar.append(b);
  }
  command('bold',{label:'B',title:'Bold'});command('italic',{label:'I',title:'Italic'});command('underline',{label:'U',title:'Underline'});command('strikeThrough',{label:'S',title:'Strikethrough'});
  command('createLink',{label:'Link'});command('unlink',{label:'Unlink'});command('removeFormat',{label:'T×',title:'Clear format'});
  command('formatBlock',{label:'¶',title:'Paragraph',arg:'p'},true);command('formatBlock',{label:'H2',arg:'h2'},true);command('formatBlock',{label:'H3',arg:'h3'},true);
  command('insertUnorderedList',{label:'• List',title:'Bulleted list'},true);command('insertOrderedList',{label:'1. List',title:'Numbered list'},true);command('undo',{label:'↶',title:'Undo'});command('redo',{label:'↷',title:'Redo'});
  function updateButtons(){for(const {b,fullOnly} of buttons)b.disabled=!ready||!active||fullOnly&&!active.full;}
  function stopAppearance(){if(appearanceObserver){appearanceObserver.disconnect();appearanceObserver=null;}}
  function open(html){
   stopAppearance();
   source=html;entries=[];active=null;ready=false;generation++;const epoch=generation;host.replaceChildren(toolbar,note);updateButtons();note.textContent='Loading Visual editor…';
   frame=document.createElement('iframe');frame.title='Visual rich text editor';frame.setAttribute('sandbox','allow-same-origin');frame.style.cssText='display:block;width:100%;height:420px;border:1px solid var(--line,#888);border-radius:8px;background:var(--paper,#fff);';
   frame.onload=()=>{
    if(epoch!==generation||!frame)return;
    try{
     const doc=frame.contentDocument;const main=doc.getElementById('editor');if(!main)throw Error('Visual editor unavailable.');
     const root=document.documentElement;
     const syncAppearance=()=>doc.documentElement.setAttribute('data-twf-appearance',root.getAttribute('data-twf-appearance')==='dark'?'dark':'light');
     syncAppearance();stopAppearance();
     appearanceObserver=new MutationObserver(syncAppearance);
     appearanceObserver.observe(root,{attributes:true,attributeFilter:['data-twf-appearance']});

     const p=plan(source);let full=false;
     function parsed(html,whole){const t=doc.createElement('template');t.innerHTML=html;return valid(t.content,whole)?t:null;}
     // Full editing only when parsed serialization is already identical to source.
     const whole=p.full?parsed(source,true):null;
     if(whole&&whole.innerHTML===source)full=true;
     const candidates=full?[{start:0,end:source.length,tag:'page',original:source,full:true}]:p.regions;
     for(const r of candidates){
      const t=parsed(r.original,r.full);if(!t)continue;
      const section=doc.createElement('section'),label=doc.createElement('div'),el=doc.createElement('div');
      label.className='label';label.textContent=r.full?'Rich text':r.tag.toUpperCase()+' · text block';section.append(label,el);
      el.className='editable';el.dataset.tag=r.tag;el.contentEditable='true';el.setAttribute('role','textbox');el.setAttribute('aria-multiline','true');el.append(t.content.cloneNode(true));main.append(section);
      const ent={...r,el,baseline:el.innerHTML};entries.push(ent);
      el.addEventListener('focus',()=>{active=ent;updateButtons();});
      el.addEventListener('input',onDirty);
      el.addEventListener('keydown',e=>{if(!r.full&&e.key==='Enter'){e.preventDefault();doc.execCommand('insertLineBreak',false,null);onDirty();}});
      el.addEventListener('paste',e=>{
       e.preventDefault();const text=e.clipboardData.getData('text/plain');
       if(r.full)doc.execCommand('insertText',false,text);
       else {const escaped=text.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/\r\n?|\n/g,'<br>');doc.execCommand('insertHTML',false,escaped);}
       onDirty();
      });
      el.addEventListener('drop',e=>e.preventDefault());
     }
     doc.addEventListener('click',e=>{if(e.target.closest('a'))e.preventDefault();});
     doc.addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target.closest('a'))e.preventDefault();});
     doc.addEventListener('auxclick',e=>e.preventDefault());
     doc.addEventListener('dragstart',e=>e.preventDefault());
     ready=true;updateButtons();
     note.textContent=full?'Click the text to format. HTML mode preserves the draft.':entries.length?entries.length+' editable blocks. Click a block to format. Use HTML mode for protected layout.':'No safely editable text blocks. Use HTML mode to edit the original source.';
    }catch(e){stopAppearance();ready=false;entries=[];active=null;frame.remove();frame=null;updateButtons();note.textContent='Visual editor unavailable: '+e.message+'. HTML source is unchanged.';}
   };
   frame.srcdoc='<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'"><style>body{font:15px/1.55 system-ui;color:#222;background:#e3e8eb;margin:12px}section{margin:0 0 12px}.label{font:11px system-ui;color:#47545b;margin-bottom:4px}.editable{min-height:1.5em;padding:8px;border:1px solid #a4adb2;background:#fff;border-radius:6px;overflow-wrap:anywhere}.editable[data-tag=h1]{font-size:1.5em;font-weight:700}.editable[data-tag=h2]{font-size:1.25em;font-weight:700}.editable[data-tag=h3]{font-size:1.1em;font-weight:700}.editable:focus{outline:2px solid #1769aa}a{color:#1769aa}p{margin:.4em 0}:root{color-scheme:light;background:#e3e8eb}:root[data-twf-appearance=dark]{color-scheme:dark;background:#333a3e}:root[data-twf-appearance=dark] body{color:#ededed;background:#333a3e}:root[data-twf-appearance=dark] .label{color:#aeb5b8}:root[data-twf-appearance=dark] .editable{background:#454e53;border-color:#828c92}:root[data-twf-appearance=dark] .editable:focus{outline-color:#9ed4df}:root[data-twf-appearance=dark] a{color:#9ed4df}</style></head><body><main id="editor"></main></body></html>';
   host.append(frame);
  }
  function flush(){
   if(!ready)return source;
   const changes=[];
   for(const r of entries){
    let value=r.el.innerHTML;if(value===r.baseline)continue;
    // Browsers use a lone BR as the contenteditable empty placeholder.
    if(value==='<br>')value='';
    const t=r.el.ownerDocument.createElement('template');t.innerHTML=value;
    if(!valid(t.content,r.full))throw Error('Visual edit contains unsupported formatting. Undo the unsupported edit before switching to HTML or saving.');
    changes.push({...r,value});
   }
   return splice(source,changes);
  }
  function close(){stopAppearance();generation++;ready=false;source='';entries=[];active=null;frame=null;host.replaceChildren();}
  return {open,flush,close};
 }
 const api={plan,splice,create};
 if(typeof module!=='undefined'&&module.exports)module.exports=api;
 else global.TwfRichText=api;
})(typeof window!=='undefined'?window:globalThis);
