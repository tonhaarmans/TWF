<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/ProductionBuilder.php';
require_once __DIR__.'/../app/core/content/ContentSourceFactory.php';
function ml_assert(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
function ml_put(string $file,string $text):void {if(!is_dir(dirname($file)))mkdir(dirname($file),0775,true);file_put_contents($file,$text);}
function ml_rm(string $path):void {if(is_file($path)){unlink($path);return;}if(!is_dir($path))return;foreach(new DirectoryIterator($path)as$f)if(!$f->isDot())ml_rm($f->getPathname());rmdir($path);}
function ml_node(string $id,string $title,string $url,string $language,string $key='',array $meta=[]):array {
 return ['id'=>$id,'title'=>$title,'url'=>$url,'published'=>true,'home'=>$url==='/','content'=>'<p>Authored '.$id.' <a href="/contents/wat/">kept link</a></p>','contentFormat'=>'html','meta'=>array_merge(['language'=>$language,'translation_key'=>$key],$meta)];
}
function ml_render(Publisher $publisher,string $url):string {$_SERVER['REQUEST_URI']=$url;ob_start();try{$publisher->dispatch();return (string)ob_get_contents();}finally{ob_end_clean();}}
$root=sys_get_temp_dir().'/tlf-multilingual-'.bin2hex(random_bytes(5));$oldEnv=getenv('TLF_WORKSPACE_ROOT');
try{
 $engine=dirname(__DIR__);$project=$root.'/projects/WOW3';
 $nodes=[ml_node('nl-home','NL Home','/','nl','home'),ml_node('en-home','EN Home','/en/','en','home',['language-home'=>'yes']),ml_node('nl-what','Wat is Dioramics?','/contents/wat/','nl','what'),ml_node('en-what','What is Dioramics?','/en/what/','en','what'),ml_node('project','Project','/project/','nl'),ml_node('voices','Andere stemmen','/contents/stemmen/','nl'),ml_node('untranslated','Alleen Nederlands','/alleen/','nl'),ml_node('privacy-nl','Privacy','/contents/privacy/','nl','privacy',['navigation'=>'no']),ml_node('privacy-en','Privacy EN','/contents/en/privacy/','en','privacy',['navigation'=>'no'])];
 $graph=['schemaVersion'=>'1.0','nodes'=>$nodes,'relations'=>[['from'=>'nl-home','to'=>'nl-what','type'=>'child'],['from'=>'en-home','to'=>'en-what','type'=>'child'],['from'=>'nl-home','to'=>'en-home','type'=>'jump'],['from'=>'nl-home','to'=>'project','type'=>'jump'],['from'=>'nl-home','to'=>'voices','type'=>'jump'],['from'=>'nl-home','to'=>'untranslated','type'=>'child']]];
 ml_put($project.'/graph.json',json_encode($graph));
 $config=['schema_version'=>1,'project_id'=>'WOW3','name'=>'Fixture','site_title'=>'Fixture','theme'=>'default','content_mode'=>'graph','workflow'=>'brain-driven','website_language'=>'nl','multilingual'=>['enabled'=>true],'base_url'=>'https://example.test/demo','base_path'=>'/demo','features'=>['forms'=>false,'reader_reflections'=>false,'discover'=>false]];
 ml_put($project.'/project.json',json_encode($config));
 $site=ProjectConfig::siteArray($config);$repo=new BrainRepository($project,$site);$ml=new Multilingual($repo,$site);
 ml_assert(count($ml->translations($repo->pageById('nl-what')))===2,'Translation pair lost');
 ml_assert($ml->home('en')['id']==='en-home','English home missing');
 ml_assert($ml->localUrl('/','en')==='/en/','English home URL incorrect');
 ml_assert($ml->localUrl('/contents/privacy/','en')==='/contents/en/privacy/','Footer translation lost');
 ml_assert($ml->switchHtml($repo->pageById('untranslated'),fn($p)=>$p)==='','Missing translation produced switch');
 [$flat,$tree,$home]=$ml->navigation('en');
 ml_assert($home['id']==='en-home' && count($flat)===1 && $flat[0]['id']==='en-what','Language navigation leaked or lost pages');
 // Translation pages connected only by jumps inherit the source menu position.
 $originalRelations=$graph['relations'];
 $graph['relations']=array_values(array_filter($graph['relations'],fn($r)=>!($r['from']==='en-home' && $r['type']==='child')));
 $graph['relations'][]=['from'=>'nl-what','to'=>'en-what','type'=>'jump'];
 ml_put($project.'/graph.json',json_encode($graph));
 $jumpMl=new Multilingual(new BrainRepository($project,$site),$site);
 [$jumpFlat]=$jumpMl->navigation('en');
 ml_assert(count($jumpFlat)===1 && $jumpFlat[0]['id']==='en-what','Jump-only translation missing from menu');

 // Jump-only translated pages inherit translated parent context.
 $enPage=(new BrainRepository($project,$site))->pageById('en-what');
 $parents=$jumpMl->parentsForPage($enPage,'en');
 ml_assert(array_column($parents,'id')===['en-home'],'Jump-only translated parent missing');
 $graph['relations'][]=['from'=>'en-home','to'=>'en-what','type'=>'child'];
 ml_put($project.'/graph.json',json_encode($graph));
 $parentMl=new Multilingual(new BrainRepository($project,$site),$site);
 ml_assert(array_column($parentMl->parentsForPage($enPage,'en'),'id')===['en-home'],'Explicit parent duplicated or overridden');
 $graph['relations']=array_values(array_filter($graph['relations'],fn($r)=>!($r['from']==='en-home'&&$r['to']==='en-what'&&$r['type']==='child')));
 ml_put($project.'/graph.json',json_encode($graph));
 // Default theme renders its own navigation and footer; legacy WOW-only slots are not part of RC1.
 $site['footer']=['owner'=>'','show_home'=>true,'show_privacy'=>false];
 $publisher=new Publisher($project,$site,$engine);
 $nl=ml_render($publisher,'/demo/');$en=ml_render($publisher,'/demo/en/');$article=ml_render($publisher,'/demo/en/what/');$missing=ml_render($publisher,'/demo/alleen/');
 ml_assert(str_contains($en,'lang="en"')&&str_contains($nl,'lang="nl"'),'HTML lang incorrect');
 ml_assert(str_contains($en,'data-page-type="home"'),'Translated homepage uses ordinary page');
 ml_assert(str_contains($nl,'href="/demo/en/"')&&str_contains($en,'href="/demo/"'),'Home switch prefix incorrect');
 $nlJumps=(new BrainRepository($project,$site))->brainNavigationForPage($repo->pageById('nl-home'))['jumps'];
 ml_assert(in_array('/project/',array_column($nlJumps,'url'),true)&&in_array('/contents/stemmen/',array_column($nlJumps,'url'),true),'NL jump relations lost');
 ml_assert(!str_contains($en,'Andere stemmen')&&!str_contains($en,'href="/demo/project/"'),'NL jumps leaked into EN');
 ml_assert(str_contains($en,'href="/demo/en/what/"'),'Jump-only homepage main menu missing');
 ml_assert(str_contains($article,'href="/demo/en/what/"'),'Persistent main menu missing');
 ml_assert(str_contains($article,'href="/demo/en/"'),'EN home link incorrect');
 $privacy=ml_render($publisher,'/demo/contents/en/privacy/');
 ml_assert(str_contains($privacy,'lang="en"')&&str_contains($privacy,'href="/demo/contents/privacy/"'),'Privacy translation route or switch incorrect');
 ml_assert(str_contains($article,'href="/contents/wat/">kept link'),'Authored HTML rewritten');
 ml_assert(str_contains($article,'hreflang="nl" href="https://example.test/demo/contents/wat/"'),'hreflang URL incorrect');
 ml_assert(!str_contains($missing,'data-tlf-language-switch'),'Missing translation link rendered');
 ml_assert(substr_count($article,'data-tlf-language-switch')===1,'Duplicate language switch');
 // Disabled mode preserves the old navigation and emits no switch/alternates.
 $disabled=$site;$disabled['multilingual']['enabled']=false;
 $legacy=ml_render(new Publisher($project,$disabled,$engine),'/demo/en/what/');
 ml_assert(!str_contains($legacy,'data-tlf-language-switch')&&!str_contains($legacy,'hreflang='),'Opt-out changed');
 // Shared behavior also applies to a generic theme, without a WOW-specific slot.
 $generic=$site;$generic['publishing']['theme']='docsy';
 $genericHtml=ml_render(new Publisher($project,$generic,$engine),'/demo/en/what/');
 ml_assert(substr_count($genericHtml,'data-tlf-language-switch')===1 && str_contains($genericHtml,'lang="en"'),'Generic theme localization missing');
 // TheBrain imports preserve localization metadata and retain a single global home.
 require_once __DIR__.'/../app/core/TheBrainGraphAdapter.php';
 $raw=$root.'/raw';
 ml_put($raw.'/thoughts.json',json_encode(['Id'=>'h','Name'=>'Home','Kind'=>1])."\n".json_encode(['Id'=>'e','Name'=>'English','Kind'=>1])."\n");
 ml_put($raw.'/links.json',json_encode(['ThoughtIdA'=>'h','ThoughtIdB'=>'e','Relation'=>3])."\n");
 ml_put($raw.'/h/Notes.md',"---\nhome: yes\nlanguage: nl\ntranslation_key: home\nurl: /\n---\nWelkom");
 ml_put($raw.'/e/Notes.md',"---\nlanguage: en\ntranslation_key: home\nlanguage-home: yes\nurl: /en/\n---\nWelcome");
 $imported=TheBrainGraphAdapter::convert($raw,'Fixture');
 ml_assert(count(array_filter($imported['nodes'],fn($n)=>!empty($n['home'])))===1,'Import created competing homes');
 ml_assert(($imported['nodes'][1]['meta']['translation_key']??'')==='home','Import lost translation key');
 // Forgotten thoughts and attached relations must never become published nodes.
 file_put_contents($raw.'/thoughts.json',json_encode(['Id'=>'gone','Name'=>'Old Home','Kind'=>1,'ForgottenDateTime'=>'2026-11-03T07:08:13'])."\n",FILE_APPEND);
 file_put_contents($raw.'/links.json',json_encode(['ThoughtIdA'=>'h','ThoughtIdB'=>'gone','Relation'=>3])."\n",FILE_APPEND);
 ml_put($raw.'/gone/Notes.md',"---\nhome: yes\nurl: /en/\npublished: yes\n---\nOld");
 $withoutForgotten=TheBrainGraphAdapter::convert($raw,'Fixture');
 ml_assert(!in_array('gone',array_column($withoutForgotten['nodes'],'id'),true),'Forgotten thought imported');
 foreach($withoutForgotten['relations'] as $rel) ml_assert($rel['from']!=='gone' && $rel['to']!=='gone','Forgotten relation imported');
 // Publication filtering: an unpublished translation never becomes a link.
 $graph['nodes'][3]['published']=false;ml_put($project.'/graph.json',json_encode($graph));
 $fresh=new Multilingual(new BrainRepository($project,$site),$site);
 ml_assert(count($fresh->translations($repo->pageById('nl-what')))===1,'Unpublished translation leaked');
 $graph['nodes'][3]['published']=true;$graph['nodes'][3]['status']='private';ml_put($project.'/graph.json',json_encode($graph));
 $private=new Multilingual(new BrainRepository($project,$site),$site);
 ml_assert(count($private->translations($repo->pageById('nl-what')))===1,'Private translation leaked');
 unset($graph['nodes'][3]['status']);
 // Ambiguous pairs are omitted, rather than choosing an arbitrary translation.
 $graph['nodes'][3]['published']=true;$graph['nodes'][]=ml_node('duplicate','Duplicate','/en/duplicate/','en','what');ml_put($project.'/graph.json',json_encode($graph));
 $fresh=new Multilingual(new BrainRepository($project,$site),$site);
 ml_assert(count($fresh->translations($repo->pageById('nl-what')))===1,'Duplicate translation chosen');
 array_pop($graph['nodes']);ml_put($project.'/graph.json',json_encode($graph));
 // Exercise the real production builder and verify both languages on disk.
 putenv('TLF_WORKSPACE_ROOT='.$root);
 $result=(new ProductionBuilder($engine,'WOW3'))->build();
 $public=$project.'/dist/deploy/public';
 ml_assert(is_file($public.'/en/index.html')&&is_file($public.'/en/what/index.html'),'Bilingual static build incomplete');
 $built=file_get_contents($public.'/en/what/index.html');
 ml_assert(str_contains($built,'data-tlf-language-switch')&&str_contains($built,'lang="en"'),'Static build lost localization');
 // Unmarked pages still use the site's default language; regional/RTL codes are valid.
 ml_assert($ml->language([])==='nl','Default language changed');
 ml_assert(str_contains($ml->applyHtmlLanguage('<html lang="en" dir="ltr"><body></body></html>','ar'),'dir="rtl"'),'RTL attribute missing');
 echo "PASS: translation pairs, missing/private/duplicate translations, language menus, NL jumps, localized home/privacy routes, HTML/SEO, opt-out, static production build.\n";
}finally{
 if($oldEnv===false)putenv('TLF_WORKSPACE_ROOT');else putenv('TLF_WORKSPACE_ROOT='.$oldEnv);
 if(getenv('TLF_TEST_KEEP'))echo "Fixture: ".$root."\n";else ml_rm($root);
}
