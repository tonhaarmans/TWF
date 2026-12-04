<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$engine=dirname(__DIR__);
$id=trim((string)($argv[1]??''));
if($id===''){fwrite(STDERR,"Project id required.\n");exit(2);}
$project=$engine.'/projects/'.$id;
$file=$project.'/graph.json';

function slugify_home(string $name): string {
    $name=trim($name);
    if(function_exists('iconv')){
        $a=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name);
        if(is_string($a)&&$a!=='')$name=$a;
    }
    $name=strtolower($name);
    $name=preg_replace('/[^a-z0-9]+/','-',$name)??$name;
    return trim($name,'-') ?: 'page';
}
function title_penalty(string $title): int {
    $t=strtolower(trim($title));
    $p=0;
    if(preg_match('/^\s*[\[\(\{<=>#_*:+-]/',$title)) $p+=80;
    if(preg_match('/\b(admin|administration|beheer|maintenance|archive|archief|todo|to do|test|scratch|system|settings|updates?)\b/i',$title)) $p+=120;
    return $p;
}
function title_bonus(string $title): int {
    $t=strtolower(trim($title));
    if(preg_match('/^(welcome!?|home|start|introduction|intro|about)$/i',$t)) return 300;
    if(preg_match('/\b(welcome|introduction|getting started|start here)\b/i',$t)) return 180;
    return 0;
}

try{
    if(!is_file($file)) throw new RuntimeException('graph.json is missing.');
    $raw=(string)file_get_contents($file);
    $raw=preg_replace('/^\xEF\xBB\xBF/','',$raw)??$raw;
    $g=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($g)||!is_array($g['nodes']??null)||!is_array($g['relations']??null))
        throw new RuntimeException('graph.json has invalid canonical structure.');

    $mode=strtolower(trim((string)($g['source']['mode']??'')));
    if($mode!=='content-only'){
        echo "Homepage selection unchanged: Brain is not content-only.\n";
        exit(0);
    }

    $projectSettings=is_file($project.'/project.json')?json_decode((string)file_get_contents($project.'/project.json'),true):[];
    if(($projectSettings['homepage_policy']??'automatic')==='preserve'){
        foreach($g['nodes'] as $n)if(!empty($n['home'])&&!empty($n['published'])){echo "Existing homepage preserved: ".$n['title']."\n";exit(0);}
    }
    $nodes=&$g['nodes'];
    $byId=[];
    foreach($nodes as $i=>$n) if(is_array($n)&&trim((string)($n['id']??''))!=='') $byId[(string)$n['id']]=$i;

    $parents=[];$children=[];
    foreach($g['relations'] as $r){
        if(!is_array($r)||strtolower((string)($r['type']??''))!=='child')continue;
        $from=(string)($r['from']??'');$to=(string)($r['to']??'');
        if(isset($byId[$from],$byId[$to])){$parents[$to][]=$from;$children[$from][]=$to;}
    }

    $oldHome=null;
    foreach($nodes as $n) if(is_array($n)&&!empty($n['home'])){$oldHome=(string)$n['id'];break;}

    $candidates=[];
    foreach($nodes as $n){
        if(!is_array($n)||empty($n['pageDefined'])||empty($n['published']))continue;
        $nid=(string)($n['id']??''); if($nid==='')continue;
        $title=(string)($n['title']??'');
        $content=trim((string)($n['content']??''));
        if($content==='')continue;

        $score=0;
        $score+=title_bonus($title);
        $score-=title_penalty($title);

        // Prefer content close to the structural top, but do not blindly turn
        // the first root-like maintenance Thought into Home.
        $parentCount=count($parents[$nid]??[]);
        if($parentCount===0)$score+=90;
        elseif($parentCount===1)$score+=35;

        $score+=min(40,(int)(strlen(strip_tags($content))/250));
        $score+=min(30,count($children[$nid]??[])*3);

        $candidates[]=['id'=>$nid,'title'=>$title,'score'=>$score,'parentCount'=>$parentCount];
    }
    if(!$candidates){ foreach($nodes as $n) if(!empty($n['published']) && !empty($n['pageDefined'])) $candidates[]=['id'=>(string)$n['id'],'title'=>(string)$n['title'],'score'=>0,'parentCount'=>count($parents[(string)$n['id']]??[])]; }
    if(!$candidates) throw new RuntimeException('No suitable content page could be selected as homepage.');

    usort($candidates,static function(array $a,array $b):int{
        if($a['score']!==$b['score'])return $b['score']<=>$a['score'];
        if($a['parentCount']!==$b['parentCount'])return $a['parentCount']<=>$b['parentCount'];
        return strnatcasecmp($a['title'],$b['title']);
    });
    $chosen=$candidates[0];
    // The public structural root takes precedence over title heuristics.
    // In particular, an About child must not replace the site's root.
    $sourceHomeId=(string)($g['sourceHomeId']??'');
    foreach($nodes as $n){
        if((string)($n['id']??'')===$sourceHomeId && !empty($n['published'])
            && (int)($n['kind']??1)===1){
            $chosen=['id'=>$sourceHomeId,'title'=>(string)$n['title'],'score'=>0,'parentCount'=>count($parents[$sourceHomeId]??[])];
            break;
        }
    }
    $newHome=(string)$chosen['id'];

    foreach($nodes as &$n){
        if(!is_array($n))continue;
        $nid=(string)($n['id']??'');
        if($nid===$newHome){
            $n['home']=true;
            $n['published']=true;
            $n['url']='/';
        }else{
            if(!empty($n['home'])||((string)($n['url']??''))==='/'){
                $n['home']=false;
                if(!empty($n['pageDefined'])){
                    $n['url']='/'.slugify_home((string)($n['title']??$nid)).'/';
                }else{
                    unset($n['url']);
                }
            }
        }
    }
    unset($n);

    $g['homepageSelection']=[
        'mode'=>'automatic-content-only',
        'selectedId'=>$newHome,
        'selectedTitle'=>(string)$chosen['title'],
        'score'=>(int)$chosen['score'],
        'previousHomeId'=>$oldHome,
        'generatedAt'=>date(DATE_ATOM)
    ];

    $stateDir=$project.'/storage/rp';
    if(!is_dir($stateDir)&&!mkdir($stateDir,0775,true)&&!is_dir($stateDir))
        throw new RuntimeException('Could not create storage/rp.');

    $backupDir=$stateDir.'/homepage-selection-backups/'.date('Ymd-His').'-'.bin2hex(random_bytes(2));
    if(!mkdir($backupDir,0775,true)&&!is_dir($backupDir))throw new RuntimeException('Could not create homepage backup.');
    copy($file,$backupDir.'/graph.json');

    $tmp=$file.'.home.tmp';
    file_put_contents($tmp,json_encode($g,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL,LOCK_EX);
    json_decode((string)file_get_contents($tmp),true,512,JSON_THROW_ON_ERROR);
    if(is_file($file)&&!@unlink($file)){@unlink($tmp);throw new RuntimeException('Could not replace graph.json.');}
    if(!@rename($tmp,$file))throw new RuntimeException('Could not activate homepage selection.');

    $report=[
        'schemaVersion'=>'1.0','projectId'=>$id,'brainMode'=>'content-only',
        'selected'=>$chosen,'previousHomeId'=>$oldHome,
        'topCandidates'=>array_slice($candidates,0,10),
        'generatedAt'=>date(DATE_ATOM)
    ];
    file_put_contents($project.'/HOMEPAGE-SELECTION-REPORT.json',
        json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL);

    echo "Content-only homepage selected: ".$chosen['title']."\n";
    echo "Previous home: ".($oldHome?:'(none)')."\n";
    echo "Report: ".$project."/HOMEPAGE-SELECTION-REPORT.json\n";
}catch(Throwable $e){
    fwrite(STDERR,"Homepage selection failed: ".$e->getMessage()."\n");exit(1);
}
