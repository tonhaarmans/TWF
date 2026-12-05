<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/core/FactoryPages.php';
// The old editor may only regenerate HTML that it can reproduce losslessly.
function tlf_pages_plain_html(string $text):string {
 return $text===''?'':'<p>'.nl2br(htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')).'</p>';
}
function tlf_pages_plain_editable(array $node):bool {
 $content=$node['content']??'';
 if(!is_string($content))return false;
 if($content!==''&&!isset($node['contentFormat'])&&!isset($node['content_format']))return false;
 foreach(['contentFormat','content_format'] as $field){
  if(isset($node[$field])&&strtolower(trim((string)$node[$field]))!=='html')return false;
 }
 // A missing/stale factory_text must not be mistaken for an empty page.
 if(!array_key_exists('factory_text',$node))return $content==='';
 return is_string($node['factory_text'])&&tlf_pages_plain_html($node['factory_text'])===$content;
}
// Source editing is available only for managed HTML, never for imported or
// ambiguous/non-HTML formats. No parser or browser DOM rewrites the source.
function tlf_pages_html_editable(array $node):bool {
 if(!is_string($node['content']??''))return false;
 $format=$node['contentFormat']??$node['content_format']??null;
 if($format===null)return ($node['content']??'')===''&&tlf_pages_plain_editable($node);
 foreach(['contentFormat','content_format'] as $field){
  if(isset($node[$field])&&strtolower(trim((string)$node[$field]))!=='html')return false;
 }
 return true;
}
function tlf_pages_decode_html(array $data):string {
 $encoded=$data['bodyHtmlBase64']??null;
 if(!is_string($encoded)||strlen($encoded)>2796204)throw new RuntimeException('Missing HTML source or source exceeds 2 MiB.');
 $html=base64_decode($encoded,true);
 if($html===false||base64_encode($html)!==$encoded||strlen($html)>2097152||str_contains($html,"\0")||preg_match('//u',$html)!==1)throw new RuntimeException('Invalid HTML source encoding or source exceeds 2 MiB.');
 return $html;
}
function tlf_pages_content_token(array $node):string {
 return hash('sha256',json_encode(array_intersect_key($node,array_flip(['content','contentFormat','content_format','factory_text'])),JSON_THROW_ON_ERROR));
}
function tlf_pages_update_body(array &$node,array $data):void {
 $mode=$data['bodyMode']??null;
 // Old cached clients always submit bodyText, even on metadata-only saves.
 // Fail closed rather than guessing whether their empty field was intentional.
 if($mode===null&&!array_key_exists('bodyText',$data)&&!array_key_exists('bodyHtmlBase64',$data))return;
 if(!in_array($mode,['preserve','plain','html'],true))throw new RuntimeException('Reload the page editor before saving. Existing content has not been changed.');
 if(!is_string($data['contentToken']??null)||!hash_equals(tlf_pages_content_token($node),$data['contentToken']))throw new RuntimeException('Page content changed since it was opened. Reopen the page before saving.');
 if($mode==='preserve')return;
 if($mode==='html'){
  if(!tlf_pages_html_editable($node))throw new RuntimeException('Only managed HTML source can be edited here.');
  $html=tlf_pages_decode_html($data);
  if($html===($node['content']??''))return;
  if(trim($html)===''&&($node['content']??'')!==''&&($data['confirmClear']??'')!=='yes')throw new RuntimeException('Confirm clearing the existing HTML source before saving.');
  $node['content']=$html;$node['contentFormat']='html';$node['content_format']='html';
  unset($node['factory_text']); // Never allow a stale plain-text copy to win.
  return;
 }
 if(!tlf_pages_plain_editable($node))throw new RuntimeException('Existing source content is protected. Choose HTML source mode if available.');
 if(!is_string($data['bodyText']??null))throw new RuntimeException('Page text is missing.');
 $text=$data['bodyText'];if(strlen($text)>100000)throw new RuntimeException('Page text is too long.');
 if($text===(string)($node['factory_text']??''))return;
 if(trim($text)===''&&($node['content']??'')!==''&&($data['confirmClear']??'')!=='yes')throw new RuntimeException('Confirm clearing the existing page text before saving.');
 $node['factory_text']=$text;$node['content']=tlf_pages_plain_html($text);
 $node['contentFormat']='html';$node['content_format']='html';
}
// Use explicit node language metadata only. Do not infer it from URLs, page
// names, translation groups or the project default. This is display-only.
function tlf_pages_language(array $node):string {
 $meta=is_array($node['meta']??null)?$node['meta']:[];
 foreach([$meta['language']??null,$node['language']??null,$meta['lang']??null,$node['lang']??null] as $value){
  if(is_string($value)&&trim($value)!=='')return strtolower(str_replace('_','-',trim($value)));
 }
 return '';
}
function tlf_pages_options(array $p):array {
 $graph=FactoryPages::merge(read_json_file($p['root'].'/graph.json')?:['nodes'=>[],'relations'=>[]],$p['root']);$managed=read_json_file($p['root'].'/factory-pages.json')?:['nodes'=>[]];$own=array_column($managed['nodes'],'id');$parents=[];
 foreach($graph['relations']??[] as $r)if(($r['type']??'')==='child'&&!isset($parents[(string)$r['to']]))$parents[(string)$r['to']]=(string)$r['from'];
 $pages=[];foreach($graph['nodes']??[] as $n){$id=(string)$n['id'];$home=in_array(strtolower((string)($n['home']??$n['meta']['home']??false)),['1','yes','true'],true)||($n['url']??'')==='/';$managedPage=in_array($id,$own,true);$pages[]=['id'=>$id,'title'=>(string)($n['title']??$id),'url'=>(string)($n['url']??''),'bodyText'=>(string)($n['factory_text']??''),'bodySource'=>$managedPage?(string)($n['content']??''):'','bodyFormat'=>(string)($n['contentFormat']??$n['content_format']??'markdown'),'plainEditable'=>$managedPage&&tlf_pages_plain_editable($n),'htmlEditable'=>$managedPage&&tlf_pages_html_editable($n),'contentToken'=>$managedPage?tlf_pages_content_token($n):'','managed'=>$managedPage,'language'=>tlf_pages_language($n),'home'=>$home,'parent'=>$parents[$id]??'','order'=>(int)($n['order']??$n['meta']['order']??100),'navigation'=>(string)($n['navigation']??$n['meta']['navigation']??'yes')];}
 return ['htmlEditorVersion'=>1,'languageFilterVersion'=>1,'pages'=>$pages];
}
function tlf_pages_mutate(array $p,string $action,array $data):array {
 if($action==='pages-create'){
  $mode=$data['bodyMode']??'plain';
  if(!in_array($mode,['plain','html'],true))throw new RuntimeException('Choose a valid page content mode.');
  $html=$mode==='html'?tlf_pages_decode_html($data):null;
  tlf_gallery_new_page($p,$data,$html);return ['message'=>'Page created. Rebuild to update your website.']+tlf_pages_options($p);}
 $registry=read_json_file($p['root'].'/factory-pages.json')?:['nodes'=>[]];$id=(string)($data['pageId']??'');$idx=null;foreach($registry['nodes'] as $k=>$n)if((string)$n['id']===$id)$idx=$k;
 if($idx===null)throw new RuntimeException('Source pages are managed in their original source. Select a TLF-created page.');
 $graph=FactoryPages::merge(read_json_file($p['root'].'/graph.json')?:[],$p['root']);$gallery=read_json_file($p['root'].'/gallery.json')?:[];
 $isHome=!empty($registry['nodes'][$idx]['home'])||($registry['nodes'][$idx]['url']??'')==='/';
 if($action==='pages-delete'){
  if($isHome)throw new RuntimeException('The homepage cannot be deleted.');
  if(($gallery['page']??'')===$id)throw new RuntimeException('This page contains the gallery. Assign the gallery to another page and save it first.');
  foreach($graph['relations']??[] as $r)if(($r['type']??'')==='child'&&($r['from']??'')===$id)throw new RuntimeException('Move this page’s child pages elsewhere before deleting it.');
  array_splice($registry['nodes'],$idx,1);
 }else{
  $title=trim((string)($data['title']??''));if($title===''||strlen($title)>500)throw new RuntimeException('Enter a page name (maximum 500 bytes).');
  $parent=(string)($data['parent']??'@home');if($isHome&&$parent!=='@home')throw new RuntimeException('The homepage must stay at the root.');$known=array_column($graph['nodes'],'id');if($parent!=='@home'&&!in_array($parent,$known,true))throw new RuntimeException('Choose an existing menu parent.');
  $descendants=[$id=>true];do{$changed=false;foreach($graph['relations']??[] as $r)if(($r['type']??'')==='child'&&isset($descendants[(string)$r['from']])&&!isset($descendants[(string)$r['to']])){$descendants[(string)$r['to']]=true;$changed=true;}}while($changed);
  if(isset($descendants[$parent]))throw new RuntimeException('A page cannot be placed inside itself or its descendants.');
  $order=filter_var($data['order']??100,FILTER_VALIDATE_INT);if($order===false||$order<0||$order>9999)throw new RuntimeException('Menu order must be between 0 and 9999.');
  $nav=(string)($data['navigation']??'yes');if(!in_array($nav,['yes','no'],true))throw new RuntimeException('Invalid menu visibility.');
  tlf_pages_update_body($registry['nodes'][$idx],$data);
  $registry['nodes'][$idx]['title']=$title;$registry['nodes'][$idx]['factory_parent']=$parent;$registry['nodes'][$idx]['order']=$order;$registry['nodes'][$idx]['navigation']=$nav;$registry['nodes'][$idx]['meta']['navigation']=$nav;
 }
 // Remove the old canonical copy even when the registry entry has just been deleted.
 $graph['nodes']=array_values(array_filter($graph['nodes'],fn($n)=>(string)$n['id']!==$id));if($action==='pages-delete')$graph['relations']=array_values(array_filter($graph['relations']??[],fn($r)=>(string)($r['from']??'')!==$id&&(string)($r['to']??'')!==$id));
 $backup=$p['root'].'/storage/rp/page-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));if(!mkdir($backup,0775,true)||!copy($p['root'].'/graph.json',$backup.'/graph.json')||!copy($p['root'].'/factory-pages.json',$backup.'/factory-pages.json'))throw new RuntimeException('Could not preserve page recovery files.');
 try{tlf_document_write_json($p['root'].'/factory-pages.json',$registry);$graph=FactoryPages::merge($graph,$p['root']);tlf_document_write_json($p['root'].'/graph.json',$graph);}catch(Throwable $e){$ok=copy($backup.'/factory-pages.json',$p['root'].'/factory-pages.json')&&copy($backup.'/graph.json',$p['root'].'/graph.json');if(!$ok)throw new RuntimeException('Page recovery needs attention: '.$backup,0,$e);throw $e;}
 rp_invalidate_after_source_change($p);return ['message'=>$action==='pages-delete'?'Page deleted. Rebuild to remove it from your website.':'Page saved. Its URL stays unchanged. Rebuild to update the menu.']+tlf_pages_options($p);
}
