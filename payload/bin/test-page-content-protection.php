<?php
declare(strict_types=1);
require_once __DIR__.'/../gui-web/document-lib.php';
require_once __DIR__.'/../gui-web/gallery-lib.php';
require_once __DIR__.'/../gui-web/pages-lib.php';

// Exercise the actual page mutation functions without booting the GUI API or
// accessing the user's original project. The build invalidation is isolated.
function read_json_file(string $file): ?array {
 if(!is_file($file))return null;
 return json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
}
function rp_invalidate_after_source_change(array $p): void {
 file_put_contents($p['root'].'/storage/rp/build-state.txt','source-changed');
}
function pc_ok(bool $ok,string $message):void {
 if(!$ok)throw new RuntimeException($message);
}
function pc_reject(callable $fn,string $reason):void {
 try{$fn();}catch(RuntimeException $e){pc_ok(str_contains($e->getMessage(),$reason),'Wrong rejection: '.$e->getMessage());return;}
 throw new RuntimeException('Unexpected acceptance: '.$reason);
}
function pc_rm(string $p):void {
 if(is_dir($p)){foreach(new DirectoryIterator($p)as $f)if(!$f->isDot())pc_rm($f->getPathname());rmdir($p);}else unlink($p);
}
function pc_nodes(string $file):array {
 return array_column(read_json_file($file)['nodes'],null,'id');
}
function pc_body(array $node):array {
 return array_intersect_key($node,array_flip(['content','contentFormat','content_format','factory_text','url']));
}
function pc_node(string $id,string $html,array $extra=[]):array {
 return array_merge(['id'=>$id,'title'=>$id,'url'=>'/'.$id,'content'=>$html,'contentFormat'=>'html','content_format'=>'html','type'=>'page','published'=>true,'factory_parent'=>'@home','order'=>100,'navigation'=>'yes','meta'=>['language'=>'en','translation_key'=>'key-'.$id]],$extra);
}
function pc_save(array $p,string $id,array $extra=[]):void {
 $node=pc_nodes($p['root'].'/factory-pages.json')[$id];
 $data=['pageId'=>$id,'title'=>$node['title'],'parent'=>$node['factory_parent']??'@home','order'=>$node['order']??100,'navigation'=>$node['navigation']??'yes','bodyMode'=>'preserve','contentToken'=>tlf_pages_content_token($node)];
 tlf_pages_mutate($p,'pages-update',array_replace($data,$extra));
}
function pc_nonchild(array $graph):array {
 $rels=array_values(array_filter($graph['relations'],fn($r)=>($r['type']??'')!=='child'));
 $keys=array_map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR),$rels);sort($keys);return $keys;
}
$root=sys_get_temp_dir().'/twf-page-protection-'.bin2hex(random_bytes(8));
mkdir($root);
try{
 $p=['root'=>$root,'name'=>'Protection QA'];
 $html="<!-- original -->\r\n<section class=\"intro\" data-x=\"1\"><a href=\"/nl/\">Nederlands &amp; English</a><img src=\"/images/hero.webp\" alt=\"Hero\"><script>/* authored source */</script></section>\n";
 $native=pc_node('native',$html);
 $stale=pc_node('stale',$html,['factory_text'=>'Old text']);
 $plain=pc_node('plain',tlf_pages_plain_html("Old & text\r\nsecond line"),['factory_text'=>"Old & text\r\nsecond line"]);
 $blank=pc_node('blank','');
 $markdown=pc_node('markdown','# Original',['contentFormat'=>'markdown','content_format'=>'markdown']);
 $home=pc_node('home','<p>Home</p>',['home'=>true,'url'=>'/']);
 $source=pc_node('source','<p>Imported source</p>');
 $registry=['nodes'=>[$home,$native,$stale,$plain,$blank,$markdown]];
 $graph=['nodes'=>array_merge($registry['nodes'],[$source]),'relations'=>[['from'=>'home','to'=>'native','type'=>'child'],['from'=>'native','to'=>'source','type'=>'child'],['from'=>'native','to'=>'stale','type'=>'jump'],['from'=>'plain','to'=>'native','type'=>'jump']]];
 tlf_document_write_json($root.'/factory-pages.json',$registry);tlf_document_write_json($root.'/graph.json',$graph);
 $languageList=tlf_pages_options($p);
 pc_ok($languageList['languageFilterVersion']===1,'Language filter API version missing');
 $options=array_column($languageList['pages'],null,'id');
 pc_ok($options['native']['language']==='en'&&$options['source']['language']==='en','Managed/imported language metadata was not exposed');
 pc_ok(tlf_pages_language(['meta'=>['language'=>' NL_be ']])==='nl-be','Regional language normalization failed');
 pc_ok(tlf_pages_language(['title'=>'English','url'=>'/en/'])==='','Unassigned language inferred from title/URL');
 pc_ok(tlf_pages_language(['language'=>'fr'])==='fr','Other language lost');
 pc_ok(tlf_pages_language(['meta'=>['language'=>'nl'],'language'=>'en'])==='nl','Explicit metadata priority failed');
 pc_ok(!$options['native']['plainEditable']&&$options['native']['bodySource']===$html,'Native HTML not read intact');
 pc_ok(!$options['stale']['plainEditable']&&!$options['markdown']['plainEditable'],'Complex source incorrectly editable');
 pc_ok($options['plain']['plainEditable']&&$options['blank']['plainEditable'],'Legacy text or blank page incorrectly protected');
 pc_ok(!$options['source']['managed'],'Imported source editable');
 $before=pc_nodes($root.'/factory-pages.json');
 $rawBefore=file_get_contents($root.'/factory-pages.json');
 $graphBefore=file_get_contents($root.'/graph.json');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>'plain','bodyText'=>'']),'protected');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>null,'bodyText'=>'']),'Reload');
 pc_reject(fn()=>pc_save($p,'native',['contentToken'=>'stale']),'changed since');
 pc_ok(file_get_contents($root.'/factory-pages.json')===$rawBefore&&file_get_contents($root.'/graph.json')===$graphBefore,'Rejected save changed files');
 pc_save($p,'native',['title'=>'Renamed','order'=>42,'navigation'=>'no']);
 pc_save($p,'stale');
 pc_save($p,'markdown');
 pc_save($p,'plain');
 $after=pc_nodes($root.'/factory-pages.json');
 foreach($before as $id=>$node)pc_ok(pc_body($after[$id])===pc_body($node),'Metadata-only save altered content: '.$id);
 pc_ok($after['native']['title']==='Renamed'&&$after['native']['order']===42&&$after['native']['navigation']==='no','Metadata save failed');
 $merged=read_json_file($root.'/graph.json');pc_ok(pc_nonchild($merged)===pc_nonchild($graph),'Jump relations lost');
 pc_ok(in_array(['from'=>'native','to'=>'source','type'=>'child'],$merged['relations'],true),'Managed parent to imported child lost');
 pc_ok(pc_body(pc_nodes($root.'/graph.json')['native'])===pc_body($native),'Merged graph HTML changed');
 pc_ok(count(glob($root.'/storage/rp/page-backups/*/graph.json'))===4,'Recovery copies missing');
 pc_reject(fn()=>pc_save($p,'plain',['bodyMode'=>'plain','bodyText'=>'']),'Confirm clearing');
 pc_save($p,'plain',['bodyMode'=>'plain','bodyText'=>"New <text>\nLine"]);
 $updated=pc_nodes($root.'/factory-pages.json')['plain'];
 pc_ok($updated['content']===tlf_pages_plain_html("New <text>\nLine"),'Plain text update failed');
 pc_save($p,'plain',['bodyMode'=>'plain','bodyText'=>'','confirmClear'=>'yes']);
 pc_ok(pc_nodes($root.'/factory-pages.json')['plain']['content']==='','Confirmed clear failed');
 tlf_pages_mutate($p,'pages-create',['title'=>'New page','bodyText'=>'New & text','parent'=>'@home','order'=>100,'navigation'=>'yes']);
 $pages=array_column(tlf_pages_options($p)['pages'],null,'title');
 pc_ok($pages['New page']['plainEditable']&&$pages['New page']['bodyText']==='New & text','Page creation failed');
 echo "PASS: native HTML, stale text, Markdown, read-only imported sources, metadata-only save, stale/cached clients, recovery copies, jumps, source children, plain editing, explicit clear and new pages.\n";
 $options=array_column(tlf_pages_options($p)['pages'],null,'id');
 pc_ok($options['native']['htmlEditable']&&!$options['native']['plainEditable'],'Native HTML editor not available');
 pc_ok(!$options['markdown']['htmlEditable']&&!$options['source']['htmlEditable'],'Non-HTML or imported source editable');
 $newHtml=$html."<!-- wijziging: café, 漢字, 😀 -->\n";
 $previous=pc_nodes($root.'/factory-pages.json')['native'];
 $registryBefore=file_get_contents($root.'/factory-pages.json');
 $graphBefore=file_get_contents($root.'/graph.json');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>'html','bodyHtmlBase64'=>'%%%']),'Invalid HTML');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>'html']),'Missing HTML');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>'html','bodyHtmlBase64'=>base64_encode("\xff")]),'Invalid HTML');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>'html','bodyHtmlBase64'=>base64_encode("\0")]),'Invalid HTML');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>'html','bodyHtmlBase64'=>base64_encode(str_repeat('x',2097153))]),'2 MiB');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>'html','bodyHtmlBase64'=>'']),'Confirm clearing');
 pc_reject(fn()=>pc_save($p,'native',['bodyMode'=>'html','bodyHtmlBase64'=>base64_encode($newHtml),'contentToken'=>'stale']),'changed since');
 pc_reject(fn()=>pc_save($p,'markdown',['bodyMode'=>'html','bodyHtmlBase64'=>base64_encode($newHtml)]),'Only managed HTML');
 pc_ok(file_get_contents($root.'/factory-pages.json')===$registryBefore&&file_get_contents($root.'/graph.json')===$graphBefore,'Rejected HTML change touched files');
 pc_save($p,'native',['bodyMode'=>'html','bodyHtmlBase64'=>base64_encode($newHtml)]);
 $edited=pc_nodes($root.'/factory-pages.json')['native'];$editedGraph=pc_nodes($root.'/graph.json')['native'];
 pc_ok($edited['content']===$newHtml&&$editedGraph['content']===$newHtml,'HTML edit did not retain exact source');
 pc_ok($edited['url']===$previous['url']&&$edited['meta']===$previous['meta']&&pc_nonchild(read_json_file($root.'/graph.json'))===pc_nonchild($graph),'HTML edit altered page metadata or relations');
 pc_save($p,'stale',['bodyMode'=>'html','bodyHtmlBase64'=>base64_encode($newHtml)]);
 pc_ok(!array_key_exists('factory_text',pc_nodes($root.'/factory-pages.json')['stale']),'Stale plain text remains after HTML change');
 pc_save($p,'native',['bodyMode'=>'html','bodyHtmlBase64'=>'','confirmClear'=>'yes']);
 pc_ok(pc_nodes($root.'/factory-pages.json')['native']['content']==='','Explicit HTML clear failed');
 tlf_pages_mutate($p,'pages-create',['title'=>'New HTML page','bodyMode'=>'html','bodyHtmlBase64'=>base64_encode($html),'parent'=>'@home','order'=>100,'navigation'=>'yes']);
 $newPage=array_column(tlf_pages_options($p)['pages'],null,'title')['New HTML page'];
 pc_ok($newPage['htmlEditable']&&!$newPage['plainEditable']&&$newPage['bodySource']===$html,'HTML creation failed');
 $galleryPage=tlf_gallery_new_page($p,['title'=>'Gallery compatibility','bodyText'=>'Plain gallery page']);
 pc_ok(pc_nodes($root.'/factory-pages.json')[$galleryPage['page']['id']]['content']==='<p>Plain gallery page</p>','Gallery page creation regressed');
 echo "PASS: lossless HTML source edit and creation, Unicode, mixed newlines, source format, stale token, invalid/oversized payloads, clear confirmation, gallery compatibility.\n";


 // Test new language assignments without relying on an existing group.
 $opts=tlf_pages_options($p);$nativeOptions=array_column($opts['pages'],null,'id');
 $nativeId=$newPage['id'];$newLang=['pageId'=>$nativeId,'translationOperation'=>'language','language'=>'nl','confirmTranslation'=>'yes','translationToken'=>$opts['translationToken']];
 $old=pc_nodes($root.'/factory-pages.json')[$nativeId];
 $out=tlf_pages_mutate($p,'pages-translation',$newLang);
 $changed=pc_nodes($root.'/factory-pages.json')[$nativeId];
 pc_ok($changed['meta']['language']==='nl'&&pc_body($old)===pc_body($changed),'Language assignment altered content');
 $request=['pageId'=>$nativeId,'translationOperation'=>'link','targetPageId'=>'source','confirmTranslation'=>'yes','translationToken'=>$out['translationToken']];
 pc_reject(fn()=>tlf_pages_mutate($p,'pages-translation',$request),'different managed');
 $request['targetPageId']='native';$out=tlf_pages_mutate($p,'pages-translation',$request);
 $pairs=array_column($out['pages'],null,'id');pc_ok($pairs[$nativeId]['translationKey']===$pairs['native']['translationKey']&&$pairs[$nativeId]['translationKey']!=='','Native translation link failed');
 echo "PASS: explicit language assignment, new translation link and imported source protection.\n";

 // Optional: test every real TWF Official Website page on an isolated copy.
 if(isset($argv[1])){
  $fixture=$root.'/official';mkdir($fixture);
  foreach(['graph.json','factory-pages.json'] as $file){
   if(!is_file($argv[1].'/'.$file)||!copy($argv[1].'/'.$file,$fixture.'/'.$file))throw new RuntimeException('Missing fixture file: '.$file);
  }
  $official=['root'=>$fixture,'name'=>'TWF Official Website QA copy'];
  $orig=pc_nodes($fixture.'/factory-pages.json');$origGraph=read_json_file($fixture.'/graph.json');
  $beforeLanguageFiles=[file_get_contents($fixture.'/graph.json'),file_get_contents($fixture.'/factory-pages.json')];
  $languageItems=tlf_pages_options($official)['pages'];
  $items=array_column($languageItems,null,'id');
  foreach($orig as $id=>$node)pc_ok($items[$id]['language']===tlf_pages_language($node),'Official language mismatch: '.$id);
  pc_ok([file_get_contents($fixture.'/graph.json'),file_get_contents($fixture.'/factory-pages.json')]===$beforeLanguageFiles,'Reading language metadata changed project files');
  $counts=array_count_values(array_column($languageItems,'language'));
  echo 'PASS: read-only language metadata; '.($counts['en']??0).' EN, '.($counts['nl']??0).' NL, '.count($languageItems)." total entries.\n";
  foreach($orig as $id=>$node){
   $items=array_column(tlf_pages_options($official)['pages'],null,'id');
   pc_ok($items[$id]['bodySource']===($node['content']??''),'Official source mismatch: '.$id);
   pc_save($official,(string)$id,['title'=>$node['title'].' QA']);
  }
  $final=pc_nodes($fixture.'/factory-pages.json');$finalGraph=pc_nodes($fixture.'/graph.json');
  foreach($orig as $id=>$node){
   pc_ok(pc_body($final[$id])===pc_body($node)&&pc_body($finalGraph[$id])===pc_body($node),'Official HTML/URL changed: '.$id);
   pc_ok(($final[$id]['meta']['translation_key']??null)===($node['meta']['translation_key']??null),'Translation metadata changed: '.$id);
  }
  pc_ok(pc_nonchild(read_json_file($fixture.'/graph.json'))===pc_nonchild($origGraph),'Official jump relations lost');
  echo 'PASS: '.count($orig)." official website pages retained their exact content/format/URL, translation keys and all non-child relations. Original project untouched.\n";
  foreach($orig as $id=>$node){
   // Modify source on a temp copy; the published site and original project are never opened for writing.
   $changed=$node['content']."\n<!-- QA source edit: é, 😀 -->";
   pc_save($official,(string)$id,['bodyMode'=>'html','bodyHtmlBase64'=>base64_encode($changed)]);
   $a=pc_nodes($fixture.'/factory-pages.json')[$id];$b=pc_nodes($fixture.'/graph.json')[$id];
   pc_ok($a['content']===$changed&&$b['content']===$changed,'Official HTML edit mismatch: '.$id);
   pc_ok($a['url']===$node['url']&&($a['meta']['translation_key']??null)===($node['meta']['translation_key']??null),'Official metadata changed: '.$id);
  }
  pc_ok(pc_nonchild(read_json_file($fixture.'/graph.json'))===pc_nonchild($origGraph),'Official jump relations lost after HTML edits');
  echo 'PASS: '.count($orig)." official HTML sources edited and saved byte-for-byte on a temporary copy.\n";

  // All 17 real groups can be detached and restored on a temporary project.
  // No generic Jump is treated as a translation or removed.
  $baselineRegistry=pc_nodes($fixture.'/factory-pages.json');$baselineGraph=read_json_file($fixture.'/graph.json');
  $lists=tlf_pages_options($official);$groups=[];
  pc_ok($lists['translationManagerVersion']===1,'Translation manager API missing');
  foreach($lists['pages'] as $n)$groups[$n['translationKey']][]=$n;
  pc_ok(count($groups)===17&&!isset($groups['']),'Expected 17 explicit translation groups');
  $mutate=function(string $id,string $op,array $extra=[])use($official){
   return tlf_pages_mutate($official,'pages-translation',array_replace(['pageId'=>$id,'translationOperation'=>$op,'translationToken'=>tlf_pages_options($official)['translationToken'],'confirmTranslation'=>'yes'],$extra));
  };
  foreach($groups as $key=>$pair){
   pc_ok(count($pair)===2&&count(array_unique(array_column($pair,'translationLanguage')))===2,'Ambiguous fixture group: '.$key);
   [$a,$b]=$pair;$id=$a['id'];$target=$b['id'];
   $rawRegistry=file_get_contents($fixture.'/factory-pages.json');$rawGraph=file_get_contents($fixture.'/graph.json');
   pc_reject(fn()=>$mutate($id,'language',['language'=>'fr']),'Unlink');
   pc_reject(fn()=>$mutate($id,'unlink',['confirmTranslation'=>'no']),'Confirm');
   pc_reject(fn()=>$mutate($id,'unlink',['translationToken'=>'stale']),'changed since');
   pc_ok(file_get_contents($fixture.'/factory-pages.json')===$rawRegistry&&file_get_contents($fixture.'/graph.json')===$rawGraph,'Rejected mutation wrote project files');
   $out=$mutate($id,'unlink');$items=array_column($out['pages'],null,'id');
   pc_ok($items[$id]['translationKey']===''&&$items[$target]['translationKey']===$key,'Unlink affected the other page');
   pc_reject(fn()=>$mutate($id,'link',['targetPageId'=>$id]),'different managed');
   $same=null;foreach($lists['pages'] as $candidate)if($candidate['id']!==$id&&$candidate['translationLanguage']===$a['translationLanguage']){$same=$candidate;break;}
   pc_reject(fn()=>$mutate($id,'link',['targetPageId'=>$same['id']]),'different explicit languages');
   $out=$mutate($id,'link',['targetPageId'=>$target]);$items=array_column($out['pages'],null,'id');
   pc_ok($items[$id]['translationKey']===$key&&$items[$target]['translationKey']===$key,'Original group key not restored');
   pc_ok(read_json_file($fixture.'/graph.json')['relations']===$baselineGraph['relations'],'Translation operation rewrote relations');
  }
  $afterRegistry=pc_nodes($fixture.'/factory-pages.json');$afterGraph=read_json_file($fixture.'/graph.json');
  pc_ok($afterRegistry==$baselineRegistry&&$afterGraph==$baselineGraph,'Translation round trip changed non-translation data');
  $groupList=array_values($groups);$a=$groupList[0][0];$b=$groupList[1][0];if($a['translationLanguage']===$b['translationLanguage'])$b=$groupList[1][1];
  pc_reject(fn()=>$mutate($a['id'],'link',['targetPageId'=>$b['id']]),'Unlink');
  echo "PASS: 17 official translation pairs unlinked and relinked; stale/duplicate/group conflicts rejected; original HTML, URLs, metadata and relations retained.\n";

 }
}finally{pc_rm($root);}
