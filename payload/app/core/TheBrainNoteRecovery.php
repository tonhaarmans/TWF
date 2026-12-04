<?php
declare(strict_types=1);
final class TheBrainNoteRecovery
{
    private static function rows(string $file): array {
        if(!is_file($file))return [];$out=[];
        foreach(file($file,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[] as $line){$row=json_decode(ltrim($line,"\xEF\xBB\xBF"),true,512,JSON_THROW_ON_ERROR);if(is_array($row))$out[]=$row;}
        return $out;
    }
    /** Recover only explicitly declared missing Notes.md, from a configured Brain. */
    public static function files(string $source,array $thoughts,?string $project=null): array {
        $active=[];foreach($thoughts as $t)$active[(string)$t['Id']]=(string)($t['Name']??$t['Id']);
        $configFile=$project!==null?$project.'/storage/thebrain-note-source.json':'';
        $cfg=is_file($configFile)?json_decode(file_get_contents($configFile),true,512,JSON_THROW_ON_ERROR):[];
        $meta=is_file($source.'/meta.json')?json_decode(ltrim(file_get_contents($source.'/meta.json'),"\xEF\xBB\xBF"),true,512,JSON_THROW_ON_ERROR):[];
        $files=[];$missing=[];
        foreach(self::rows($source.'/attachments.json') as $a){
            $id=(string)($a['SourceId']??'');
            if(!isset($active[$id])||strcasecmp((string)($a['Name']??''),'Notes.md')!==0||(int)($a['DataLength']??0)<=0)continue;
            if(!preg_match('/^[a-f0-9-]{36}$/i',$id))throw new RuntimeException('Invalid Thought ID in note attachment.');
            if(is_file($source.'/'.$id.'/Notes.md'))continue;
            $root=rtrim(str_replace('\\','/',(string)($cfg['root']??'')),'/');
            $brain=(string)($meta['BrainId']??'');
            if($brain===''||($cfg['brain_id']??'')!==$brain||($a['BrainId']??$brain)!==$brain){$missing[]=$active[$id].' ['.$id.']';continue;}
            $file=$root.'/'.$id.'/Notes.md';$realRoot=realpath($root);$real=realpath($file);
            if(!$realRoot||!$real||!str_starts_with(str_replace('\\','/',$real),rtrim(str_replace('\\','/',$realRoot),'/').'/')||!is_file($real)||!is_readable($real)||filesize($real)===0){$missing[]=$active[$id].' ['.$id.']';continue;}
            $files[$id]=$real;
        }
        if($missing)throw new RuntimeException('Incomplete TheBrain export: declared Notes.md missing for '.implode(', ',$missing).'. Original graph preserved. Configure the matching local Brain note folder or export complete notes.');
        return $files;
    }
}
