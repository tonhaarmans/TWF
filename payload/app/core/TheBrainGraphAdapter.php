<?php
declare(strict_types=1);
require_once __DIR__ . '/BrainModeDetector.php';
require_once __DIR__ . '/TheBrainPublication.php';
require_once __DIR__ . '/TheBrainNoteRecovery.php';

/** Convert an approved TheBrain snapshot into canonical RP graph.json.
 * Read-only with respect to the source snapshot.
 */
final class TheBrainGraphAdapter
{
    public static function convert(string $rawRoot, string $siteName='', ?string $project=null): array
    {
        $thoughts=self::readNdjson($rawRoot.'/thoughts.json');
        // TheBrain retains forgotten thoughts in exports, including their notes.
        // Filter before building IDs, relations, home candidates or pages.
        $thoughts=array_values(array_filter($thoughts,static function(array $thought): bool {
            $forgotten=trim((string)($thought['ForgottenDateTime']??''));
            return $forgotten==='' || str_starts_with($forgotten,'0001-01-01');
        }));
        $recoveredNotes=TheBrainNoteRecovery::files($rawRoot,$thoughts,$project);
        $links=TheBrainPublication::orderedLinks(self::readNdjson($rawRoot.'/links.json'));
        if(!$thoughts) throw new RuntimeException('No thoughts found in approved TheBrain snapshot.');

        $detected=BrainModeDetector::detect($rawRoot);
        foreach($recoveredNotes as $noteFile){
            [$recoveredMeta]=BrainModeDetector::readNote($noteFile);
            if($recoveredMeta)$detected['mode']='rp-aware';
        }
        $mode=(string)$detected['mode'];
        $ids=[];$thoughtBy=[];
        foreach($thoughts as $t){$id=trim((string)($t['Id']??''));if($id==='')continue;$ids[$id]=true;$thoughtBy[$id]=$t;}

        $relations=[];$hasNormalParent=[];
        foreach($links as $l){
            $a=(string)($l['ThoughtIdA']??'');$b=(string)($l['ThoughtIdB']??''); if(!isset($ids[$a],$ids[$b])) continue;
            $r=(int)($l['Relation']??0);
            if($r===1){$relations[]=['from'=>$a,'to'=>$b,'type'=>'child'];if((int)($thoughtBy[$a]['Kind']??1)===1&&(int)($thoughtBy[$b]['Kind']??1)===1)$hasNormalParent[$b]=true;}
            elseif($r===2){$relations[]=['from'=>$b,'to'=>$a,'type'=>'child'];if((int)($thoughtBy[$a]['Kind']??1)===1&&(int)($thoughtBy[$b]['Kind']??1)===1)$hasNormalParent[$a]=true;}
            elseif($r===3)$relations[]=['from'=>$a,'to'=>$b,'type'=>'jump'];
            elseif($r===4)$relations[]=['from'=>$a,'to'=>$b,'type'=>'sibling'];
        }

        $notesBy=[];$metaBy=[];$explicitHome=null;
        foreach($thoughts as $t){
            $id=trim((string)($t['Id']??''));if($id==='')continue;
            $noteFile=$recoveredNotes[$id]??($rawRoot.'/'.$id.'/Notes.md');
            [$meta,$body]=BrainModeDetector::readNote($noteFile);
            $notesBy[$id]=['exists'=>is_file($noteFile),'body'=>$body];$metaBy[$id]=$meta;
            if($mode==='rp-aware' && BrainModeDetector::yes($meta['home']??null))$explicitHome=$id;
        }

        $sourceHomeId=TheBrainPublication::rootId($thoughts,$hasNormalParent);
        $homeId=$explicitHome ?? $sourceHomeId;
        if($homeId===null){
            // Prefer a top-level normal Thought that actually has a Note.
            foreach($thoughts as $t){$id=trim((string)($t['Id']??''));if($id!==''&&(int)($t['Kind']??1)===1&&!isset($hasNormalParent[$id])&&!empty($notesBy[$id]['exists'])){$homeId=$id;break;}}
            if($homeId===null)foreach($thoughts as $t){$id=trim((string)($t['Id']??''));if($id!==''&&(int)($t['Kind']??1)===1&&!isset($hasNormalParent[$id])){$homeId=$id;break;}}
        }

        $nodes=[];$usedUrls=[];
        foreach($thoughts as $t){
            $id=trim((string)($t['Id']??'')); if($id==='') continue;
            $title=(string)($t['Name']??$id);$meta=$metaBy[$id]??[];$note=$notesBy[$id]??['exists'=>false,'body'=>''];
            $pageDefined=$mode==='content-only'?(int)($t['Kind']??1)===1:(bool)$note['exists'];
            $node=['id'=>$id,'title'=>$title,'content'=>(string)$note['body'],'contentFormat'=>'markdown','kind'=>(int)($t['Kind']??1),'pageDefined'=>$pageDefined];

            if($mode==='rp-aware'){
                if($meta){$node['meta']=$meta;if(isset($meta['title'])&&trim((string)$meta['title'])!=='')$node['title']=(string)$meta['title'];}
                $pageRaw=strtolower(trim((string)($meta['page']??'')));
                $explicitNo=in_array($pageRaw,['no','false','0','off'],true);
                $explicitYes=in_array($pageRaw,['yes','true','1','on'],true);
                $hasUrl=isset($meta['url'])&&trim((string)$meta['url'])!=='';
                $pageDefined=$explicitNo?false:($explicitYes||$hasUrl||$pageDefined||$id===$homeId);
                $node['pageDefined']=$pageDefined;
                if($id===$homeId&&!$explicitNo){$node['home']=true;$node['url']='/';}
                elseif($hasUrl&&$pageDefined)$node['url']=(string)$meta['url'];
                if($explicitNo)$node['published']=false;
            }else{
                // Content-only: Notes become pages; empty Thoughts remain structural.
                if($id===$homeId){$node['home']=true;$node['pageDefined']=true;$node['published']=true;$node['url']='/';$usedUrls['/']=true;}
                elseif($pageDefined){
                    $slug=BrainModeDetector::slug($title,'page');$url='/'.$slug.'/';
                    if(isset($usedUrls[$url])){$slug.='-'.substr(preg_replace('/[^a-zA-Z0-9]/','',$id)??'',0,8);$url='/'.$slug.'/';}
                    $usedUrls[$url]=true;$node['url']=$url;$node['published']=true;
                }else{$node['published']=false;}
            }
            if(TheBrainPublication::isPrivate($t)){ $node['status']='private'; $node['published']=false; $node['home']=false; }
            $node['sourceAccess']=(int)($t['ACType']??0);
            $nodes[]=$node;
        }

        return [
            'schemaVersion'=>'1.0',
            'sourceHomeId'=>$sourceHomeId,
            'site'=>['name'=>$siteName!==''?$siteName:'RP TheBrain Graph'],
            'source'=>['type'=>'thebrain','mode'=>$mode],
            'nodes'=>$nodes,
            'relations'=>$relations
        ];
    }

    public static function write(string $rawRoot,string $target,string $siteName=''): array{
        $g=self::convert($rawRoot,$siteName);$json=json_encode($g,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if($json===false)throw new RuntimeException('Could not encode canonical graph.');$tmp=$target.'.tmp';
        if(file_put_contents($tmp,$json.PHP_EOL,LOCK_EX)===false||!@rename($tmp,$target)){@unlink($tmp);throw new RuntimeException('Could not write graph.json.');}
        return $g;
    }
    private static function readNdjson(string $f):array{if(!is_file($f))throw new RuntimeException('Missing '.basename($f));$out=[];foreach(file($f,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[] as $line){$line=preg_replace('/^\xEF\xBB\xBF/','',$line)??$line;$r=json_decode($line,true);if(is_array($r))$out[]=$r;}return $out;}
}
