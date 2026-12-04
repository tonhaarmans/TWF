<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/core/BrainRepository.php';

$projectId=$argv[1]??'Metta';
$rpRoot=dirname(__DIR__);
$projectRoot=$rpRoot.'/projects/'.$projectId;
$repoFile=$rpRoot.'/app/core/BrainRepository.php';
$graphFile=$projectRoot.'/graph.json';

if(!is_dir($projectRoot)){fwrite(STDERR,"Project not found: {$projectRoot}\n");exit(2);}

try{
    $repo=new BrainRepository($projectRoot);
    $tree=$repo->navigationTree();
    $all=$repo->allPages();

    $contact=null;
    foreach($all as $page){
        if(strcasecmp((string)($page['title']??''),'Contact')===0 || (string)($page['url']??'')==='/contact/'){
            $contact=$page; break;
        }
    }

    $graph=[];
    if(is_file($graphFile)){
        $raw=(string)file_get_contents($graphFile);
        if(str_starts_with($raw,"\xEF\xBB\xBF"))$raw=substr($raw,3);
        $graph=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    }

    $contactId=(string)($contact['id']??'');
    $parents=[];
    $children=[];
    $jumps=[];
    foreach((array)($graph['relations']??[]) as $rel){
        if(!is_array($rel))continue;
        $from=(string)($rel['from']??'');
        $to=(string)($rel['to']??'');
        $type=strtolower(trim((string)($rel['type']??'')));
        if($contactId!=='' && $type==='child' && $to===$contactId)$parents[]=$from;
        if($contactId!=='' && $type==='child' && $from===$contactId)$children[]=$to;
        if($contactId!=='' && $type==='jump' && ($from===$contactId || $to===$contactId))$jumps[]=$rel;
    }

    $src=is_file($repoFile)?(string)file_get_contents($repoFile):'';
    $markers=[
        'hasOrphanFlag'=>str_contains($src,"'orphan'"),
        'hasContentOnlyCheck'=>str_contains($src,'isContentOnlyTheBrainGraph'),
        'hasStructuralContainerCheck'=>str_contains($src,'publicStructuralContainer'),
        'preservesSourceKind'=>
            str_contains($src,"sourceKind") ||
            str_contains($src,"\$node['kind']"),
    ];

    $flatten=static function(array $nodes,int $depth=0) use (&$flatten):array{
        $rows=[];
        foreach($nodes as $node){
            $rows[]=[
                'depth'=>$depth,
                'id'=>(string)($node['id']??''),
                'title'=>(string)($node['title']??''),
                'url'=>$node['url']??null,
                'orphan'=>$node['orphan']??null,
            ];
            foreach($flatten(is_array($node['children']??null)?$node['children']:[],$depth+1) as $r)$rows[]=$r;
        }
        return $rows;
    };
    $rows=$flatten($tree);
    $contactInNav=false;
    foreach($rows as $r)if($contactId!=='' && $r['id']===$contactId){$contactInNav=true;break;}

    $result=[
        'project'=>$projectId,
        'generatedAt'=>date(DATE_ATOM),
        'brainRepository'=>[
            'file'=>$repoFile,
            'sha256'=>is_file($repoFile)?hash_file('sha256',$repoFile):null,
            'patchMarkers'=>$markers,
        ],
        'graphSource'=>$graph['source']??null,
        'contact'=>[
            'id'=>$contactId,
            'title'=>$contact['title']??null,
            'url'=>$contact['url']??null,
            'published'=>$contact['published']??null,
            'navigation'=>$contact['explicit_meta']['navigation']??null,
            'parentChildRelations'=>$parents,
            'childRelations'=>$children,
            'jumpRelations'=>$jumps,
            'inNavigationTree'=>$contactInNav,
        ],
        'topLevelNavigation'=>array_map(static fn(array $n)=>[
            'id'=>(string)($n['id']??''),
            'title'=>(string)($n['title']??''),
            'url'=>$n['url']??null,
            'orphan'=>$n['orphan']??null,
        ],$tree),
    ];

    $file=$projectRoot.'/NAVIGATION-DIAGNOSTIC-2.json';
    file_put_contents($file,json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL);

    echo "Navigation diagnostic 2 completed.\n";
    echo "Content-only marker in repository: ".($markers['hasContentOnlyCheck']?'yes':'no')."\n";
    echo "Orphan-navigation marker in repository: ".($markers['hasOrphanFlag']?'yes':'no')."\n";
    echo "Contact parent relations: ".count($parents)."\n";
    echo "Contact in navigation: ".($contactInNav?'yes':'no')."\n";
    echo "Output: {$file}\n";
}catch(Throwable $e){
    fwrite(STDERR,"Diagnostic failed: ".$e->getMessage()."\n");exit(1);
}
