<?php
declare(strict_types=1);
require_once __DIR__.'/../gui-web/document-lib.php';
require_once __DIR__.'/../app/core/Markdown.php';
require_once __DIR__.'/../gui-web/text-source-lib.php';
require_once __DIR__.'/../gui-web/spreadsheet-lib.php';
require_once __DIR__.'/../app/core/BrainRepository.php';
require_once __DIR__.'/../app/core/Multilingual.php';
function source_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$tmp=sys_get_temp_dir().'/tlf-source-language-'.bin2hex(random_bytes(6));mkdir($tmp);
try{
 $md=tlf_markdown_graph(['index.md'=>"---\nlanguage: nl\ntranslation_key: home\n---\n# Welkom\n",'en/index.md'=>"---\nlanguage: en\ntranslation-key: home\nurl: /en/\n---\n# Welcome\n"],'Fixture',false);
 source_assert(count($md['graph']['nodes'])===2,'Markdown generated unexpected pages');
 $csv=$tmp.'/pages.csv';file_put_contents($csv,"id,title,url,home,language,translation_key,content\nnl,Welkom,/,yes,nl,home,Welkom\nen,Welcome,/en/,no,en,home,Welcome\n");
 $sheet=rp_spreadsheet_to_graph($csv,'Fixture');
 $opml=tlf_opml_graph('<opml version="2.0"><body><outline text="Welkom" language="nl" translation_key="intro" page-url="/intro/"/><outline text="Welcome" language="en" translation-key="intro" page-url="/en/intro/"/></body></opml>','Fixture');
 foreach(['Markdown'=>$md['graph'],'CSV'=>$sheet['graph']??$sheet,'OPML'=>$opml['graph']] as $kind=>$g){
  source_assert(isset($g['nodes']),$kind.' graph missing');
  file_put_contents($tmp.'/graph.json',json_encode($g));
  $ml=new Multilingual(new BrainRepository($tmp,['website_language'=>'nl']),['website_language'=>'nl']);
  $key=$kind==='OPML'?'intro':'home';$nl=null;
  foreach($g['nodes'] as $n)if(($n['meta']['language']??'')==='nl')$nl=$n;
  source_assert($nl!==null,$kind.' lost Dutch metadata');
  $repo=new BrainRepository($tmp,['website_language'=>'nl']);
  $pair=$ml->translations($repo->pageById($nl['id']));
  source_assert(isset($pair['en'],$pair['nl']),$kind.' lost translation pair');
  source_assert(str_starts_with($pair['en']['url'],'/en/'),$kind.' lost explicit English URL');
 }
 $failed=false;try{tlf_source_language_metadata([],['language'=>'not a language']);}catch(RuntimeException){$failed=true;}
 source_assert($failed,'Invalid source language accepted');
 $failed=false;try{tlf_source_language_metadata([],['url'=>'//example.com']);}catch(RuntimeException){$failed=true;}
 source_assert($failed,'External route accepted');
 echo "PASS: Markdown, CSV and OPML import preserve language, translation keys and explicit routes; invalid values rejected.\n";
}finally{foreach(glob($tmp.'/*')?:[] as $p)unlink($p);rmdir($tmp);}
