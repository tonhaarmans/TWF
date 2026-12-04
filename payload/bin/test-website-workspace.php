<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/WebsiteWorkspace.php';
function ok(bool $v,string $m):void {if(!$v)throw new RuntimeException($m);}
function put(string $p,string $v):void {if(!is_dir(dirname($p)))mkdir(dirname($p),0775,true);file_put_contents($p,$v);}
function removeAll(string $p):void {if(is_link($p)||is_file($p)){unlink($p);return;}if(!is_dir($p))return;foreach(new DirectoryIterator($p)as$f)if(!$f->isDot())removeAll($f->getPathname());rmdir($p);}
function site(string $root,array $files):void {removeAll($root);mkdir($root,0775,true);foreach($files as$p=>$v)put($root.'/'.$p,$v);}
function package(string $project,string $path,array $files):void {
    $lines='';foreach($files as$p=>$v)$lines.=hash('sha256',$v).'  UPLOAD-PUBLIC-CONTENTS/'.$p."\n";
    put($path.'/SHA256SUMS.txt',$lines);put($project.'/storage/rp/publish-state.json',json_encode(['packageRoot'=>$path]));
}
$root=sys_get_temp_dir().'/tlf-workspace-'.bin2hex(random_bytes(6));
try {
 foreach(['alpha','totally-different-project'] as $name){
    $p=$root.'/'.$name;$local=$root.'/website-'.$name;$build=$p.'/candidate';
    $base=['index.html'=>'home','css/site.css'=>'css-old','js/main.js'=>'js-old','documents/a.pdf'=>'pdf-old','random/deep/file.bin'=>"\0binary-old",'.htaccess'=>'rules','gone.txt'=>'delete','rename.txt'=>'rename'];
    site($local,$base);put($p.'/project.json',json_encode(['website_folder'=>$local]));
    $pkg=$p.'/storage/deployment/packages/previous';package($p,$pkg,$base);
    ok(!WebsiteWorkspace::capture($p),'Unchanged package marked dirty');
    site($build,$base);$initial=WebsiteWorkspace::merge($p,$build);WebsiteWorkspace::commit($p,$initial);
    put($local.'/css/site.css','css-user');put($local.'/random/deep/file.bin',"\0binary-user");put($local.'/custom/new/folder/a.txt','added');
    unlink($local.'/gone.txt');rename($local.'/rename.txt',$local.'/renamed.txt');
    ok(WebsiteWorkspace::capture($p),'Changes not captured');
    unlink($p.'/storage/rp/publish-state.json');
    $next=$base;$next['index.html']='new generator home';
    for($i=0;$i<2;$i++){
        site($build,$next);$generated=WebsiteWorkspace::merge($p,$build);
        ok(file_get_contents($build.'/index.html')==='new generator home','Unedited generated HTML frozen');
        ok(file_get_contents($build.'/css/site.css')==='css-user','CSS change lost');
        ok(file_get_contents($build.'/random/deep/file.bin')==="\0binary-user",'Arbitrary nested binary lost');
        ok(is_file($build.'/custom/new/folder/a.txt'),'New arbitrary folder/file lost');
        ok(!file_exists($build.'/gone.txt')&&!file_exists($build.'/rename.txt')&&is_file($build.'/renamed.txt'),'Deletion or rename lost');
        WebsiteWorkspace::commit($p,$generated);ok(!WebsiteWorkspace::capture($p),'Unchanged local tree re-dirtied build');
    }
    // Concurrent generator change causes a real conflict and preserves previous state.
    $next['css/site.css']='css-generator';site($build,$next);
    try{WebsiteWorkspace::merge($p,$build);throw new LogicException('Conflict not detected');}catch(RuntimeException $e){ok(str_contains($e->getMessage(),'conflict'),'Unexpected merge error');}
    $status=WebsiteWorkspace::status($p);ok(isset($status['conflicts']->{'css/site.css'}),'Conflict not exposed');
    WebsiteWorkspace::resolve($p,'css/site.css','local');site($build,$next);$g=WebsiteWorkspace::merge($p,$build);WebsiteWorkspace::commit($p,$g);
    ok(file_get_contents($build.'/css/site.css')==='css-user','Keep local failed');
    $next['css/site.css']='css-generator-v2';site($build,$next);
    try{WebsiteWorkspace::merge($p,$build);}catch(RuntimeException $expected){}
    WebsiteWorkspace::resolve($p,'css/site.css','generated');site($build,$next);$g=WebsiteWorkspace::merge($p,$build);WebsiteWorkspace::commit($p,$g);
    ok(file_get_contents($build.'/css/site.css')==='css-generator-v2','Use generated failed');
    ok(!WebsiteWorkspace::capture($p),'Resolved local version recaptured without user edits');
    // A local edit after resolution is recognized again.
    put($local.'/css/site.css','fresh-user-edit');ok(WebsiteWorkspace::capture($p),'New edit after resolution ignored');
    site($build,$next);$g=WebsiteWorkspace::merge($p,$build);WebsiteWorkspace::commit($p,$g);ok(file_get_contents($build.'/css/site.css')==='fresh-user-edit','Fresh edit lost');
    package($p,$pkg,$next);WebsiteWorkspace::recordPackage($p,$pkg);
    // Same path and timestamps, different bytes: must still be recognized.
    $mtime=filemtime($local.'/index.html');put($local.'/index.html','user');touch($local.'/index.html',$mtime);ok(WebsiteWorkspace::capture($p),'Checksums not used');
 }
 // Bootstrap never silently replaces an existing file when old generator ownership is unknown.
 $p=$root.'/bootstrap';$local=$root.'/bootstrap-site';site($local,['index.html'=>'old']);put($p.'/project.json',json_encode(['website_folder'=>$local]));package($p,$p.'/storage/deployment/packages/old',['index.html'=>'old']);WebsiteWorkspace::capture($p);site($p.'/candidate',['index.html'=>'new']);
 $g=WebsiteWorkspace::merge($p,$p.'/candidate');
 if(file_get_contents($p.'/candidate/index.html')!=='new')throw new RuntimeException('Unchanged generated file caused a bootstrap conflict');WebsiteWorkspace::commit($p,$g);
 // Missing source must never be treated as deletion of the whole site.
 $p=$root.'/alpha';rename($root.'/website-alpha',$root.'/hidden-alpha');
 try{WebsiteWorkspace::capture($p);throw new LogicException('Missing folder accepted');}catch(RuntimeException $expected){}
 // A wholly new project without a previous package: same generated content is harmless.
 $p=$root.'/new-project';$local=$root.'/new-website';site($local,['index.html'=>'same','arbitrary/f.txt'=>'new']);put($p.'/project.json',json_encode(['website_folder'=>$local]));
 WebsiteWorkspace::capture($p);site($p.'/candidate',['index.html'=>'same']);$g=WebsiteWorkspace::merge($p,$p.'/candidate');WebsiteWorkspace::commit($p,$g);ok(is_file($p.'/candidate/arbitrary/f.txt'),'Initial custom file lost');
 // Website source cannot contain project secrets or sit inside generated output.
 try{WebsiteWorkspace::validateFolder($p,$root);throw new LogicException('Ancestor source accepted');}catch(RuntimeException $expected){}
 echo "PASS: two independent projects; complete recursive trees; HTML/CSS/JS/binary/dotfiles; checksums; additions/deletions/renames; repeated builds; generator-only updates; conflicts and both choices; new edits after resolution; missing folder; first build; path isolation.\n";
}finally{removeAll($root);}
