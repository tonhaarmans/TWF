<?php
declare(strict_types=1);

$engine = dirname(__DIR__);
$core = $engine . '/app/core/BrainRepository.php';
$sync = $engine . '/bin/sync-canonical-brain.php';

$checks = 0;
function ok(bool $value, string $message): void {
    global $checks;
    $checks++;
    if (!$value) throw new RuntimeException($message);
}
function ndjson(string $file, array $rows): void {
    $lines = array_map(fn($r) => json_encode($r, JSON_UNESCAPED_SLASHES), $rows);
    file_put_contents($file, implode(PHP_EOL, $lines) . PHP_EOL);
}
function titles(array $nodes): array {
    $out=[];
    foreach ($nodes as $n) {
        $out[]=(string)($n['title']??'');
        foreach (titles($n['children']??[]) as $x) $out[]=$x;
    }
    return $out;
}
function rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}
    rmdir($dir);
}

try {
    if (!is_file($core)) throw new RuntimeException("Missing core: $core");
    if (!is_file($sync)) throw new RuntimeException("Missing sync helper: $sync");
    require_once $core;

    $tmp=sys_get_temp_dir().'/rp-preflight-'.bin2hex(random_bytes(5));
    mkdir($tmp,0777,true);

    // 1. Publication semantics directly through BrainRepository.
    $brain=$tmp.'/brain-project';
    mkdir($brain.'/brain/raw',0777,true);
    $ids=[
      'home'=>'10000000-0000-0000-0000-000000000001',
      'public'=>'10000000-0000-0000-0000-000000000002',
      'draft'=>'10000000-0000-0000-0000-000000000003',
      'draftchild'=>'10000000-0000-0000-0000-000000000004',
      'private'=>'10000000-0000-0000-0000-000000000005',
      'unpublished'=>'10000000-0000-0000-0000-000000000006',
      'navno'=>'10000000-0000-0000-0000-000000000007',
      'navchild'=>'10000000-0000-0000-0000-000000000008'
    ];
    $thoughts=[]; foreach($ids as $name=>$id)$thoughts[]=['Id'=>$id,'Name'=>$name,'Kind'=>1];
    ndjson($brain.'/brain/raw/thoughts.json',$thoughts);
    $links=[];
    foreach(['public','draft','private','unpublished','navno'] as $name)$links[]=['Relation'=>1,'ThoughtIdA'=>$ids['home'],'ThoughtIdB'=>$ids[$name],'Meaning'=>1];
    $links[]=['Relation'=>1,'ThoughtIdA'=>$ids['draft'],'ThoughtIdB'=>$ids['draftchild'],'Meaning'=>1];
    $links[]=['Relation'=>1,'ThoughtIdA'=>$ids['navno'],'ThoughtIdB'=>$ids['navchild'],'Meaning'=>1];
    ndjson($brain.'/brain/raw/links.json',$links);
    $notes=[
      'home'=>"---\nhome: yes\npublished: yes\n---\nHome",
      'public'=>"url: /public/\n---\nMETA<br>description: Public description<br>tags: alpha, beta<br>status: published\n---\nPublic",
      'draft'=>"---\npublished: yes\nstatus: draft\n---\nDraft",
      'draftchild'=>"---\npublished: yes\n---\nDraft child",
      'private'=>"---\npublished: yes\nstatus: private\n---\nPrivate",
      'unpublished'=>"---\npublished: yes\nstatus: unpublished\n---\nUnpublished",
      'navno'=>"---\npublished: yes\nnavigation: no\n---\nNav no",
      'navchild'=>"---\npublished: yes\n---\nNav child"
    ];
    foreach($notes as $name=>$body){mkdir($brain.'/brain/raw/'.$ids[$name],0777,true);file_put_contents($brain.'/brain/raw/'.$ids[$name].'/Notes.md',$body);}

    $repo=new BrainRepository($brain);
    $pages=[]; foreach($repo->allPages() as $p)$pages[$p['thought']]=$p;
    ok(($pages['public']['published']??false)===true,'published page did not publish');
    ok(($pages['public']['description']??'')==='Public description','legacy <br> description metadata was not parsed');
    ok((string)($pages['public']['explicit_meta']['tags']??'')==='alpha, beta','legacy <br> tags metadata was not parsed');
    ok(($pages['draft']['published']??true)===false,'draft leaked');
    ok(($pages['private']['published']??true)===false,'private leaked');
    ok(($pages['unpublished']['published']??true)===false,'unpublished leaked');
    ok(($pages['navno']['published']??false)===true,'navigation:no incorrectly unpublished');
    $nav=titles($repo->navigationTree());
    ok(!in_array('draft',$nav,true) && !in_array('draftchild',$nav,true),'draft branch leaked or child was promoted');
    ok(!in_array('private',$nav,true) && !in_array('unpublished',$nav,true),'editorial exclusion leaked into navigation');
    ok(!in_array('navno',$nav,true) && in_array('navchild',$nav,true),'navigation:no promotion semantics failed');

    // 2. Canonical graph semantics.
    $canon=$tmp.'/canonical-project'; mkdir($canon,0777,true);
    $nodes=[
      ['id'=>'home','title'=>'home','home'=>true,'url'=>'/','published'=>true,'pageDefined'=>true,'content'=>'Home'],
      ['id'=>'public','title'=>'public','url'=>'/public/','published'=>true,'pageDefined'=>true,'content'=>'Public'],
      ['id'=>'draft','title'=>'draft','url'=>'/draft/','published'=>true,'status'=>'draft','pageDefined'=>true,'content'=>'Draft'],
      ['id'=>'draftchild','title'=>'draftchild','url'=>'/draft-child/','published'=>true,'pageDefined'=>true,'content'=>'Child'],
      ['id'=>'navno','title'=>'navno','url'=>'/navno/','published'=>true,'navigation'=>'no','pageDefined'=>true,'content'=>'Nav'],
      ['id'=>'navchild','title'=>'navchild','url'=>'/navchild/','published'=>true,'pageDefined'=>true,'content'=>'Child']
    ];
    $rels=[
      ['from'=>'home','to'=>'public','type'=>'child'],['from'=>'home','to'=>'draft','type'=>'child'],
      ['from'=>'draft','to'=>'draftchild','type'=>'child'],['from'=>'home','to'=>'navno','type'=>'child'],
      ['from'=>'navno','to'=>'navchild','type'=>'child']
    ];
    file_put_contents($canon.'/graph.json',json_encode(['nodes'=>$nodes,'relations'=>$rels],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
    $crepo=new BrainRepository($canon);
    $cp=[];foreach($crepo->allPages() as $p)$cp[$p['thought']]=$p;
    ok(($cp['draft']['published']??true)===false,'canonical draft leaked');
    $cnav=titles($crepo->navigationTree());
    ok(!in_array('draft',$cnav,true) && !in_array('draftchild',$cnav,true),'canonical draft branch leaked');
    ok(!in_array('navno',$cnav,true) && in_array('navchild',$cnav,true),'canonical navigation:no promotion failed');

    // 3. Exact sync-helper behavior in an isolated temporary engine.
    $syncEngine=$tmp.'/engine';
    mkdir($syncEngine.'/bin',0777,true);
    mkdir($syncEngine.'/projects/TEST',0777,true);
    copy($sync,$syncEngine.'/bin/sync-canonical-brain.php');
    $oldGraph=[
      'nodes'=>[
        ['id'=>$ids['home'],'title'=>'home','home'=>true,'url'=>'/','published'=>true,'pageDefined'=>true,'content'=>'old'],
        ['id'=>$ids['public'],'title'=>'public','url'=>'/public/','published'=>true,'pageDefined'=>true,'content'=>'old'],
        ['id'=>$ids['draft'],'title'=>'draft','url'=>'/draft/','published'=>true,'pageDefined'=>true,'content'=>'old'],
        ['id'=>$ids['draftchild'],'title'=>'draftchild','url'=>'/draft-child/','published'=>true,'pageDefined'=>true,'content'=>'old'],
        ['id'=>$ids['private'],'title'=>'private','url'=>'/private/','published'=>true,'pageDefined'=>true,'content'=>'old'],
        ['id'=>$ids['unpublished'],'title'=>'unpublished','url'=>'/unpublished/','published'=>true,'pageDefined'=>true,'content'=>'old'],
        ['id'=>$ids['navno'],'title'=>'navno','url'=>'/navno/','published'=>true,'pageDefined'=>true,'content'=>'old'],
        ['id'=>$ids['navchild'],'title'=>'navchild','url'=>'/navchild/','published'=>true,'pageDefined'=>true,'content'=>'old']
      ],
      'relations'=>[]
    ];
    file_put_contents($syncEngine.'/projects/TEST/graph.json',json_encode($oldGraph,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
    $source=$brain.'/brain/raw';
    $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($syncEngine.'/bin/sync-canonical-brain.php').' TEST '.escapeshellarg($source).' 2>&1';
    exec($cmd,$output,$rc);
    ok($rc===0,'sync helper failed: '.implode(' | ',$output));
    $synced=json_decode((string)file_get_contents($syncEngine.'/projects/TEST/graph.json'),true,512,JSON_THROW_ON_ERROR);
    $by=[];foreach($synced['nodes'] as $n)$by[$n['title']]=$n;
    ok(($by['home']['home']??false)===true && ($by['home']['url']??'')==='/', 'homepage identity was not preserved');
    ok(($by['public']['description']??'')==='Public description','sync did not preserve description metadata');
    ok(($by['public']['tags']??'')==='alpha, beta','sync did not preserve tags metadata');
    ok(($by['draft']['status']??'')==='draft' && ($by['draft']['published']??true)===false,'sync did not preserve/exclude draft');
    ok(($by['private']['published']??true)===false && ($by['unpublished']['published']??true)===false,'sync did not exclude private/unpublished');
    ok(($by['draftchild']['published']??true)===false,'sync did not propagate draft-parent exclusion to descendant');
    ok(is_file($syncEngine.'/projects/TEST/GRAPH-SYNC-REPORT.json'),'sync report missing');
    $backupRoot=$syncEngine.'/projects/TEST/storage/rp/graph-sync-backups';
    ok(is_dir($backupRoot) && count(glob($backupRoot.'/*/graph.json')?:[])>=1,'sync backup missing');

    rrmdir($tmp);
    echo "RP PREFLIGHT: PASS".PHP_EOL;
    echo "Checks: ".$checks.PHP_EOL;
    echo "Publication semantics: PASS".PHP_EOL;
    echo "Canonical graph semantics: PASS".PHP_EOL;
    echo "TheBrain sync safety: PASS".PHP_EOL;
    exit(0);
} catch(Throwable $e) {
    fwrite(STDERR,"RP PREFLIGHT: FAIL".PHP_EOL);
    fwrite(STDERR,$e->getMessage().PHP_EOL);
    exit(1);
}
