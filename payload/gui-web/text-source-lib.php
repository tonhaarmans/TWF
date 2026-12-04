<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/core/SourceLanguageMetadata.php';
require_once __DIR__.'/document-lib.php';
require_once dirname(__DIR__).'/app/core/Markdown.php';

function tlf_text_path(string $path): string {
    $path=str_replace('\\','/',$path);
    if($path==='' || strlen($path)>500 || preg_match('~[\x00-\x1f:<>"|?*]~',$path) || str_starts_with($path,'/'))throw new RuntimeException('Unsafe source file path.');
    $parts=explode('/',$path);foreach($parts as $part)if($part==='' || $part==='.' || $part==='..' || str_ends_with($part,'.') || str_ends_with($part,' ') || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i',$part))throw new RuntimeException('Unsafe source file path: '.$path);
    return $path;
}
function tlf_text_utf8(string $raw): string {
    if(strlen($raw)>2*1024*1024 || !preg_match('//u',$raw) || str_contains($raw,"\0"))throw new RuntimeException('Text sources must be UTF-8 and at most 2 MB per file.');
    return str_replace(["\r\n","\r"],"\n",preg_replace('/^\xEF\xBB\xBF/','',$raw));
}
function tlf_text_slug(string $s): string {
    $s=strtolower(trim(strip_tags($s)));$s=preg_replace('/[^\pL\pN_-]+/u','-',$s);return trim($s,'-')?:'section';
}
function tlf_text_node(string $key,string $title,bool $home=false): array {
    $id='source-'.substr(hash('sha256',$key),0,24);
    return ['id'=>$id,'title'=>$title,'url'=>$home?'/':'/page-'.substr($id,7),'home'=>$home,'pageDefined'=>true,'published'=>true,'status'=>'published','type'=>'page','content'=>'','content_format'=>'html','contentFormat'=>'html'];
}
function tlf_text_metadata(string $raw,array &$warnings): array {
    $meta=[];
    if(str_starts_with($raw,"---\n")){
        if(!preg_match('/\A---\n(.*?)\n---(?:\n|$)/s',$raw,$m))throw new RuntimeException('Markdown front matter has no closing --- line.');
        foreach(explode("\n",$m[1]) as $line){if(trim($line)==='' || str_starts_with(trim($line),'#'))continue;
            if(!preg_match('/^([a-z_-]+):\s*(.*?)\s*$/i',$line,$v))throw new RuntimeException('Only flat key: value front matter is supported.');
            $key=strtolower($v[1]);if(!in_array($key,['title','description','status','navigation','published','language','translation_key','translation-key','url'],true)){$warnings[]='Ignored front matter field: '.$key;continue;}
            $value=trim($v[2]);if(strlen($value)>1 && (($value[0]==='"' && str_ends_with($value,'"')) || ($value[0]==="'" && str_ends_with($value,"'"))))$value=substr($value,1,-1);$meta[$key]=$value;
        }
        $raw=substr($raw,strlen($m[0]));
    }return [$raw,$meta];
}
function tlf_text_headings(string $raw): array {
    $lines=explode("\n",$raw);$out=[];$fence='';
    foreach($lines as $i=>$line){
        if(preg_match('/^ {0,3}(`{3,}|~{3,})/',$line,$m)){if($fence==='')$fence=$m[1];elseif($m[1][0]===$fence[0] && strlen($m[1])>=strlen($fence))$fence='';continue;}
        if($fence!=='')continue;
        if(preg_match('/^ {0,3}(#{1,6})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/u',$line,$m))$out[$i]=['level'=>strlen($m[1]),'title'=>trim($m[2]),'skip'=>1];
        elseif(trim($line)!=='' && isset($lines[$i+1]) && preg_match('/^ {0,3}(=+|-+)\s*$/',$lines[$i+1],$m))$out[$i]=['level'=>$m[1][0]==='='?1:2,'title'=>trim($line),'skip'=>2];
    }return $out;
}
function tlf_text_image(string $raw,array &$assets): string {
    $size=@getimagesizefromstring($raw);$ext=['image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp'][$size['mime']??'']??null;
    if(!$size || !$ext)throw new RuntimeException('A referenced image is not a supported PNG, JPEG, GIF or WebP file.');
    if(strlen($raw)>8*1024*1024 || $size[0]>20000 || $size[1]>20000 || $size[0]*$size[1]>100000000)throw new RuntimeException('A referenced image exceeds the import limits.');
    $name=hash('sha256',$raw).'.'.$ext;$assets[$name]=$raw;return '/images/source-import/'.$name;
}
function tlf_text_resolve(string $file,string $ref): ?string {
    $ref=rawurldecode($ref);if(str_contains($ref,'\\') || str_contains($ref,':') || str_starts_with($ref,'/'))return null;
    $parts=dirname($file)==='.'?[]:explode('/',dirname($file));
    foreach(explode('/',$ref) as $part){if($part===''||$part==='.')continue;if($part==='..'){if(!$parts)return null;array_pop($parts);}else $parts[]=$part;}
    return implode('/',$parts);
}
function tlf_markdown_graph(array $files,string $title,bool $single): array {
    $warnings=[];$assets=[];$nodes=[];$relations=[];$documents=[];$targets=[];$anchors=[];$sections=[];$headingAnchors=[];
    ksort($files,SORT_NATURAL|SORT_FLAG_CASE);
    foreach($files as $file=>$raw){if(!preg_match('/\.(md|markdown)$/i',$file))continue;
        [$raw,$meta]=tlf_text_metadata(tlf_text_utf8($raw),$warnings);$heads=tlf_text_headings($raw);$lines=explode("\n",$raw);
        $first=array_key_first($heads);$headingTitle=$first!==null && $heads[$first]['level']===1?$heads[$first]['title']:null;
        $documents[$file]=['raw'=>$raw,'meta'=>$meta,'title'=>$meta['title']??$headingTitle??pathinfo($file,PATHINFO_FILENAME),'heads'=>$heads,'lines'=>$lines,'titleLine'=>$headingTitle!==null?$first:null];
    }
    if(!$documents)throw new RuntimeException('No Markdown files were found.');
    if(!array_filter($documents,fn($d)=>trim($d['raw'])!==''))throw new RuntimeException('The Markdown source is empty.');
    if(count($documents)>1000)throw new RuntimeException('At most 1000 Markdown files are supported.');
    $homeFile=null;foreach(array_keys($documents) as $file)if(preg_match('/^(index|readme)\.(md|markdown)$/i',$file)){$homeFile=$file;break;}
    if($single)$homeFile=array_key_first($documents);
    if($homeFile===null){$nodes[]=tlf_text_node('markdown-root',$title,true);$targets['@root']=0;}
    foreach($documents as $file=>$d){$index=count($nodes);$node=tlf_text_node('markdown/'.$file,$d['title'],$file===$homeFile);$node['description']=$d['meta']['description']??'';
        $status=strtolower($d['meta']['status']??'published');if(!in_array($status,['published','draft','private','unpublished'],true))throw new RuntimeException('Unsupported Markdown status: '.$status);
        $node['status']=$status;$node['published']=$status==='published'&&!in_array(strtolower($d['meta']['published']??'true'),['false','no','0'],true);$node['navigation']=$d['meta']['navigation']??'yes';
        $node=tlf_source_language_metadata($node,$d['meta']);
        $nodes[]=$node;$targets[$file]=$index;$sections[$index]=['file'=>$file,'raw'=>$d['raw']];
    }
    $rootIndex=$homeFile!==null?$targets[$homeFile]:0;
    // A folder's index.md is its parent page; missing folder indices get an overview page.
    $dirs=[];foreach(array_keys($documents) as $file){$dir=dirname($file);while($dir!=='.'){$dirs[$dir]=true;$dir=dirname($dir);}}
    uksort($dirs,fn($a,$b)=>substr_count($a,'/')<=>substr_count($b,'/') ?: strcmp($a,$b));$dirTargets=['.'=>$rootIndex];
    foreach(array_keys($dirs) as $dir){$found=null;foreach(['index.md','README.md','readme.md','index.markdown'] as $base)if(isset($targets[$dir.'/'.$base])){$found=$targets[$dir.'/'.$base];break;}
        if($found===null){$found=count($nodes);$nodes[]=tlf_text_node('folder/'.$dir,basename($dir));}
        $dirTargets[$dir]=$found;$parent=$dirTargets[dirname($dir)]??$rootIndex;$relations[]=['from'=>$nodes[$parent]['id'],'to'=>$nodes[$found]['id'],'type'=>'child'];
    }
    foreach($documents as $file=>$d){$idx=$targets[$file];$dir=dirname($file);if($idx!==$rootIndex && $idx!==($dirTargets[$dir]??null))$relations[]=['from'=>$nodes[$dirTargets[$dir]??$rootIndex]['id'],'to'=>$nodes[$idx]['id'],'type'=>'child'];
        $counts=[];$stack=[['level'=>0,'index'=>$idx,'key'=>$file]];$current=$idx;$buffer=[];
        foreach($d['lines'] as $lineNo=>$line){$head=$d['heads'][$lineNo]??null;
            if(!$head){if($lineNo>0 && isset($d['heads'][$lineNo-1]) && $d['heads'][$lineNo-1]['skip']===2)continue;$buffer[]=$line;continue;}
            $slug=tlf_text_slug($head['title']);$counts[$slug]=($counts[$slug]??0)+1;$anchor=$slug.($counts[$slug]>1?'-'.($counts[$slug]-1):'');
            if($lineNo===$d['titleLine']){$anchors[$file.'#'.$anchor]=$nodes[$idx]['url'];continue;}
            if(!$single){$headingAnchors[$idx][]=$anchor;$buffer[]=$line;if($head['skip']===2)$buffer[]=$d['lines'][$lineNo+1];$anchors[$file.'#'.$anchor]=$nodes[$idx]['url'].'#'.$anchor;continue;}
            $sections[$current]=['file'=>$file,'raw'=>implode("\n",$buffer)];$buffer=[];
            while(count($stack)>1 && end($stack)['level']>=$head['level'])array_pop($stack);$parent=end($stack);$key=$parent['key'].'/'.$head['title'].'#'.$counts[$slug];$current=count($nodes);$node=tlf_text_node('section/'.$key,$head['title']);
            $node['published']=$nodes[$idx]['published'];$node['status']=$nodes[$idx]['status'];$node['navigation']=$nodes[$idx]['navigation'];$nodes[]=$node;
            $relations[]=['from'=>$nodes[$parent['index']]['id'],'to'=>$node['id'],'type'=>'child'];$stack[]=['level'=>$head['level'],'index'=>$current,'key'=>$key];$anchors[$file.'#'.$anchor]=$node['url'];
        }
        $sections[$current]=['file'=>$file,'raw'=>implode("\n",$buffer)];
    }
    foreach($sections as $idx=>$section){$file=$section['file'];
        $link=function(string $ref)use($file,$files,$targets,$anchors,$nodes,&$warnings):string{
            if(preg_match('~^(https?://|mailto:|tel:)~i',$ref))return $ref;
            if(preg_match('~^[a-z][a-z0-9+.-]*:|^//~i',$ref)){$warnings[]='Unsupported link was disabled: '.$ref;return '#';}
            $parts=explode('#',$ref,2);$path=$parts[0]===''?$file:tlf_text_resolve($file,$parts[0]);$fragment=isset($parts[1])?rawurldecode($parts[1]):null;
            if($path!==null && $fragment!==null && isset($anchors[$path.'#'.$fragment]))return $anchors[$path.'#'.$fragment];
            if($path!==null && isset($targets[$path]) && $fragment===null)return $nodes[$targets[$path]]['url'];
            $warnings[]='Unresolved local link: '.$ref;return '#';
        };
        $media=function(string $ref)use($file,$files,&$assets,&$warnings):string{
            if(preg_match('~^https?://~i',$ref))return $ref;
            $path=tlf_text_resolve($file,$ref);if($path===null || !isset($files[$path])){$warnings[]='Missing or unsupported image: '.$ref;return '';}
            return tlf_text_image($files[$path],$assets);
        };
        $nodes[$idx]['content']=Markdown::toHtml($section['raw'],$media,$link);
        $headingIndex=0;$localAnchors=$headingAnchors[$idx]??[];
        $nodes[$idx]['content']=preg_replace_callback('~<h([1-6])>~',function($m)use(&$headingIndex,$localAnchors){$id=$localAnchors[$headingIndex++]??null;return $id===null?$m[0]:'<h'.$m[1].' id="'.tlf_document_escape($id).'">';},$nodes[$idx]['content']);
    }
    foreach($nodes as $idx=>$node)if(!isset($sections[$idx])){$html='<ul>';foreach($relations as $r)if($r['from']===$node['id'])foreach($nodes as $child)if($child['id']===$r['to'] && $child['published'])$html.='<li><a href="'.tlf_document_escape($child['url']).'">'.tlf_document_escape($child['title']).'</a></li>';$nodes[$idx]['content']=$html.'</ul>';}
    if(!$nodes[$rootIndex]['published'])throw new RuntimeException('The Markdown homepage must be published.');
    return tlf_text_result($nodes,$relations,$assets,$warnings);
}
function tlf_opml_graph(string $raw,string $title): array {
    if(strlen($raw)>2*1024*1024)throw new RuntimeException('OPML exceeds the 2 MB limit.');
    $doc=tlf_document_xml($raw);if($doc->documentElement?->localName!=='opml')throw new RuntimeException('Expected an OPML document.');
    $body=null;$head=null;foreach(tlf_document_children($doc->documentElement) as $e){if($e->localName==='body')$body=$e;elseif($e->localName==='head')$head=$e;}
    if(!$body)throw new RuntimeException('OPML body is missing.');
    if($head)foreach(tlf_document_children($head) as $e)if($e->localName==='title' && trim($e->textContent)!=='')$title=trim($e->textContent);
    $nodes=[tlf_text_node('opml-home',$title,true)];$relations=[];$warnings=[];$counts=[];
    $walk=function(DOMElement $parent,int $parentIndex,string $key,int $depth)use(&$walk,&$nodes,&$relations,&$warnings,&$counts):void{
        if($depth>50)throw new RuntimeException('OPML nesting exceeds 50 levels.');
        foreach(tlf_document_children($parent) as $e){if($e->localName!=='outline')continue;if(count($nodes)>=2000)throw new RuntimeException('OPML exceeds 2000 pages.');
            $title=trim($e->getAttribute('text')?:$e->getAttribute('title'));if($title===''){$title='Untitled';$warnings[]='An outline without text was named Untitled.';}
            $path=$key.'/'.$title;$counts[$path]=($counts[$path]??0)+1;$path.='#'.$counts[$path];$node=tlf_text_node('opml/'.$path,$title);
            $node=tlf_source_language_metadata($node,['language'=>$e->getAttribute('language')?:($nodes[$parentIndex]['meta']['language']??''),'translation_key'=>$e->getAttribute('translation_key')?:$e->getAttribute('translation-key'),'page-url'=>$e->getAttribute('page-url')]);
            $note=$e->getAttribute('_note')?:($e->getAttribute('note')?:$e->getAttribute('description'));$node['description']=$e->getAttribute('description');$node['content']=$note!==''?'<p>'.nl2br(tlf_document_escape($note)).'</p>':'';
            foreach(['htmlUrl','url','xmlUrl'] as $attr){$url=$e->getAttribute($attr);if($url==='')continue;if(preg_match('~^https?://~i',$url))$node['content'].='<p><a href="'.tlf_document_escape($url).'">'.tlf_document_escape($attr==='xmlUrl'?'Feed':$url).'</a></p>';else $warnings[]='Unsupported OPML URL was skipped.';}
            if($e->getAttribute('type')==='rss')$warnings[]='RSS outlines become link pages; feeds are not downloaded.';
            $index=count($nodes);$nodes[]=$node;$relations[]=['from'=>$nodes[$parentIndex]['id'],'to'=>$node['id'],'type'=>'child'];$walk($e,$index,$path,$depth+1);
        }
    };$walk($body,0,'',0);if(count($nodes)===1)throw new RuntimeException('No outlines were found in the OPML file.');
    $nodes[0]['content']='';foreach($nodes as &$node){$links='';foreach($relations as $relation)if($relation['from']===$node['id'])foreach($nodes as $child)if($child['id']===$relation['to'])$links.='<li><a href="'.tlf_document_escape($child['url']).'">'.tlf_document_escape($child['title']).'</a></li>';if($links!=='')$node['content'].='<ul>'.$links.'</ul>';}unset($node);return tlf_text_result($nodes,$relations,[],$warnings);
}
function tlf_text_result(array $nodes,array $relations,array $assets,array $warnings):array {
    if(count($nodes)>5000 || strlen(json_encode($nodes,JSON_THROW_ON_ERROR))>30*1024*1024 || array_sum(array_map('strlen',$assets))>30*1024*1024)throw new RuntimeException('Text source exceeds the import limits.');
    return ['graph'=>['schemaVersion'=>'1.0','nodes'=>$nodes,'relations'=>$relations],'assets'=>$assets,'warnings'=>array_values(array_unique($warnings)),'summary'=>['pages'=>count($nodes),'relations'=>count($relations),'images'=>count($assets)]];
}
function tlf_text_zip(string $file):array {
    $files=[];$total=0;$seen=[];
    if(class_exists('ZipArchive')){$zip=new ZipArchive();if($zip->open($file)!==true)throw new RuntimeException('The source ZIP is invalid.');try{if($zip->numFiles>1500)throw new RuntimeException('ZIP exceeds 1500 entries.');for($i=0;$i<$zip->numFiles;$i++){$stat=$zip->statIndex($i);$name=$stat['name'];tlf_text_path(rtrim($name,'/'));if(str_ends_with($name,'/'))continue;$ops=0;$attrs=0;if($zip->getExternalAttributesIndex($i,$ops,$attrs) && (($attrs>>16)&0170000)===0120000)throw new RuntimeException('Source ZIP may not contain symbolic links.');$lower=strtolower($name);if(isset($seen[$lower]))throw new RuntimeException('Duplicate source file paths.');$seen[$lower]=true;$total+=$stat['size'];if($stat['size']>8*1024*1024 || $total>40*1024*1024)throw new RuntimeException('ZIP exceeds the expanded size limit.');$raw=$zip->getFromIndex($i);if($raw===false)throw new RuntimeException('Could not read ZIP entry.');$files[$name]=$raw;}}finally{$zip->close();}}
    else {$temp=tempnam(sys_get_temp_dir(),'tlf-zip-');if($temp===false)throw new RuntimeException('Could not stage ZIP.');$zipFile=$temp.'.zip';if(!rename($temp,$zipFile) || !copy($file,$zipFile)){@unlink($temp);@unlink($zipFile);throw new RuntimeException('Could not stage ZIP.');}try{$archive=new PharData($zipFile);foreach(new RecursiveIteratorIterator($archive) as $entry){$name=substr($entry->getPathname(),strlen('phar://'.$zipFile.'/'));$name=tlf_text_path($name);if($entry->isLink())throw new RuntimeException('Source ZIP may not contain symbolic links.');$lower=strtolower($name);if(isset($seen[$lower]))throw new RuntimeException('Duplicate source file paths.');$seen[$lower]=true;$total+=$entry->getSize();if(count($files)>=1500 || $entry->getSize()>8*1024*1024 || $total>40*1024*1024)throw new RuntimeException('ZIP exceeds the expanded size limit.');$files[$name]=$entry->getContent();}}catch(Throwable $e){throw new RuntimeException('Could not read source ZIP: '.$e->getMessage(),0,$e);}finally{unset($archive);@unlink($zipFile);}}
    return $files;
}
function tlf_text_upload(string $kind,array $uploads,string $directory,string $title):array {
    if(!in_array($kind,['markdown','opml'],true))throw new RuntimeException('Unknown text source.');
    $names=$uploads['name']??[];if(!is_array($names))throw new RuntimeException('Choose a source file.');$files=[];$seen=[];$total=0;
    foreach($names as $i=>$name){if(($uploads['error'][$i]??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($uploads['tmp_name'][$i]??''))throw new RuntimeException('Source upload failed; check the PHP upload limits.');$name=tlf_text_path((string)($uploads['full_path'][$i]??$name));$lower=strtolower($name);if(isset($seen[$lower]))throw new RuntimeException('Duplicate source paths.');$seen[$lower]=true;$raw=file_get_contents($uploads['tmp_name'][$i]);$total+=strlen($raw);if(strlen($raw)>25*1024*1024 || $total>40*1024*1024 || count($files)>=1500)throw new RuntimeException('Source upload exceeds the import limits.');$files[$name]=$raw;}
    if(!$files)throw new RuntimeException('Choose a source file.');$sourceName=count($files)===1?array_key_first($files):'Markdown folder';$container=count($files)>1;foreach(array_keys($files) as $name)if(str_contains($name,'/'))$container=true;
    if(count($files)===1 && preg_match('/\.zip$/i',array_key_first($files))){if($kind!=='markdown')throw new RuntimeException('OPML requires an .opml file.');$container=true;$files=tlf_text_zip($uploads['tmp_name'][array_key_first($names)]);}
    $ignored=[];foreach($files as $name=>$raw)if(!preg_match($kind==='opml'?'/\.opml$/i':'/\.(md|markdown|png|jpe?g|gif|webp)$/i',$name)){$ignored[]='Ignored unsupported source file: '.$name;unset($files[$name]);}
    if(!$files)throw new RuntimeException('No supported source files were found.');
    // Remove the one enclosing folder supplied by a folder picker or ZIP wrapper.
    $prefix=null;foreach(array_keys($files) as $name){if(!str_contains($name,'/')){$prefix='';break;}$first=explode('/',$name)[0];if($prefix===null)$prefix=$first;elseif($prefix!==$first){$prefix='';break;}}
    if($prefix){$normalized=[];foreach($files as $name=>$raw)$normalized[substr($name,strlen($prefix)+1)]=$raw;$files=$normalized;}
    if($kind==='opml'){if(count($files)!==1 || !preg_match('/\.opml$/i',array_key_first($files)))throw new RuntimeException('Choose one .opml file.');$result=tlf_opml_graph(reset($files),$title);}
    else{$single=!$container && count($files)===1 && (bool)preg_match('/\.(md|markdown)$/i',array_key_first($files));$result=tlf_markdown_graph($files,$title,$single);}
    $result['warnings']=array_values(array_unique(array_merge($result['warnings'],$ignored)));
    if(!is_dir($directory) && !mkdir($directory,0775,true))throw new RuntimeException('Could not stage source.');
    foreach($files as $name=>$raw){$target=$directory.'/files/'.tlf_text_path($name);if(!is_dir(dirname($target)) && !mkdir(dirname($target),0775,true))throw new RuntimeException('Could not stage source folder.');if(file_put_contents($target,$raw,LOCK_EX)===false)throw new RuntimeException('Could not stage source file.');}
    if(!mkdir($directory.'/images',0775,true))throw new RuntimeException('Could not stage images.');foreach($result['assets'] as $name=>$raw)if(file_put_contents($directory.'/images/'.$name,$raw,LOCK_EX)===false)throw new RuntimeException('Could not stage image.');
    $result['state']=['status'=>'success','message'=>($kind==='opml'?'OPML':'Markdown').' imported: '.$result['summary']['pages'].' pages, '.$result['summary']['images'].' images.','sourceName'=>$sourceName,'finishedAt'=>date(DATE_ATOM),'path'=>'source/text-source','summary'=>$result['summary'],'warnings'=>$result['warnings']];return $result;
}
function tlf_text_commit(array $result,string $stage,string $root):void {
    $dir=$root.'/storage/rp/text-source-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(4));if(!mkdir($dir,0775,true))throw new RuntimeException('Could not create source backup.');
    $cfg=read_json_file($root.'/project.json');if(!$cfg)throw new RuntimeException('Invalid project settings.');$cfg['content_mode']='graph';$cfg['graph_file']='graph.json';
    tlf_document_write_json($stage.'/graph.json',$result['graph']);tlf_document_write_json($stage.'/state.json',$result['state']);tlf_document_write_json($stage.'/project.json',$cfg);
    $moves=[$root.'/source/text-source'=>$stage.'/files',$root.'/images/source-import'=>$stage.'/images',$root.'/graph.json'=>$stage.'/graph.json',$root.'/storage/rp/text-source.json'=>$stage.'/state.json',$root.'/project.json'=>$stage.'/project.json'];
    // files are stored directly in source/text-source; the state path points there.
    $result['state']['path']='source/text-source';tlf_document_write_json($stage.'/state.json',$result['state']);
    $done=[];
    try{foreach($moves as $target=>$new){if(!is_dir(dirname($target)) && !mkdir(dirname($target),0775,true))throw new RuntimeException('Could not create source destination.');$backup=$dir.'/'.count($done);$exists=file_exists($target);if($exists && !rename($target,$backup))throw new RuntimeException('Could not back up active source files.');$done[]=['target'=>$target,'backup'=>$exists?$backup:null,'installed'=>false];if(!rename($new,$target))throw new RuntimeException('Could not activate source files.');$done[count($done)-1]['installed']=true;}}
    catch(Throwable $e){$errors=[];foreach(array_reverse($done) as $item){try{if($item['installed']){if(is_dir($item['target']))rp_remove_tree_permanently($item['target']);elseif(!unlink($item['target']))throw new RuntimeException('Remove failed');}if($item['backup']!==null && !rename($item['backup'],$item['target']))throw new RuntimeException('Restore failed');}catch(Throwable $restore){$errors[]=basename($item['target']);}}if($errors)throw new RuntimeException('Restore needs attention: '.implode(', ',$errors).'. Backups: '.$dir,0,$e);throw $e;}
}
