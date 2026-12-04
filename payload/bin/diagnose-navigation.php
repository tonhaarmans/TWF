<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/core/BrainRepository.php';

$projectId=$argv[1]??'Metta';
$projectRoot=dirname(__DIR__).'/projects/'.$projectId;
if(!is_dir($projectRoot)){fwrite(STDERR,"Project not found: {$projectRoot}\n");exit(2);}

try{
    $repo=new BrainRepository($projectRoot);
    $tree=$repo->navigationTree();

    $flatten=static function(array $nodes,int $depth=0) use (&$flatten):array{
        $rows=[];
        foreach($nodes as $node){
            $rows[]=[
                'depth'=>$depth,
                'id'=>(string)($node['id']??''),
                'title'=>(string)($node['title']??''),
                'url'=>$node['url']??null,
                'published'=>(bool)($node['published']??false),
                'structural'=>(bool)($node['structural']??false),
                'orphan'=>(bool)($node['orphan']??false),
            ];
            foreach($flatten(is_array($node['children']??null)?$node['children']:[],$depth+1) as $row)$rows[]=$row;
        }
        return $rows;
    };

    $rows=$flatten($tree);
    $contact=null;
    foreach($repo->allPages() as $page){
        if(strcasecmp((string)($page['title']??''),'Contact')===0 || (string)($page['url']??'')==='/contact/'){
            $contact=[
                'id'=>(string)($page['id']??''),
                'title'=>(string)($page['title']??''),
                'url'=>(string)($page['url']??''),
                'published'=>(bool)($page['published']??false),
                'explicit_meta'=>$page['explicit_meta']??[],
            ];
            break;
        }
    }

    $inNav=false;
    if($contact)foreach($rows as $row)if($row['id']===$contact['id']){$inNav=true;break;}

    $result=[
        'project'=>$projectId,
        'generatedAt'=>date(DATE_ATOM),
        'contactPage'=>$contact,
        'contactInNavigation'=>$inNav,
        'navigationTree'=>$rows,
    ];
    $file=$projectRoot.'/NAVIGATION-DIAGNOSTIC.json';
    file_put_contents($file,json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL);

    echo "Navigation diagnostic completed.\n";
    echo "Contact page found: ".($contact?'yes':'no')."\n";
    echo "Contact in navigation: ".($inNav?'yes':'no')."\n";
    echo "Output: {$file}\n";
}catch(Throwable $e){
    fwrite(STDERR,"Diagnostic failed: ".$e->getMessage()."\n");exit(1);
}
