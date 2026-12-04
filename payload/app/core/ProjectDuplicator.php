<?php
declare(strict_types=1);
require_once __DIR__.'/ProjectConfig.php';

final class ProjectDuplicator
{
    public static function duplicate(string $engine, string $sourceId, string $newId, string $name): array
    {
        ProjectConfig::assertId($newId);
        $name=trim($name);
        if ($name==='' || strlen($name)>320) throw new RuntimeException('A project name is required (maximum 160 characters).');
        $source=ProjectConfig::load($engine,$sourceId);
        $root=$source['root']; $parent=ProjectConfig::projectsRoot($engine);
        foreach (scandir($parent) ?: [] as $existing) if (strcasecmp($existing,$newId)===0) throw new RuntimeException('That project ID already exists.');
        if (is_link($root)) throw new RuntimeException('Linked project folders cannot be duplicated.');
        foreach (['source-sync-state.json','build-job-state.json','local-production-job-state.json'] as $state) {
            $s=json_decode((string)@file_get_contents($root.'/storage/rp/'.$state),true);
            if (in_array($s['status']??'', ['running','building','starting'],true)) throw new RuntimeException('Wait until the project operation finishes before duplicating.');
        }
        $target=$parent.'/'.$newId;
        $stage=$parent.'/.duplicate-'.bin2hex(random_bytes(8));
        if (!mkdir($stage,0775)) throw new RuntimeException('Could not create project copy.');
        try {
            self::copy($root,$stage,true);
            $cfg=$source['config'];
            $map=[str_replace('\\','/',$root)=>str_replace('\\','/',$target)];
            $external=(string)($cfg['migration']['sourceRoot']??'');
            if ($external!=='' && !is_dir($external)) throw new RuntimeException('The authored HTML source folder is unavailable. Restore it before duplicating.');
            if ($external!=='' && self::inside($stage,$external)) throw new RuntimeException('The authored source cannot contain the project workspace. Choose a separate source folder.');
            if ($external!=='' && is_dir($external) && !self::inside($external,$root)) {
                // Imported/migrated HTML is copied so rebuilding the copy cannot edit the original.
                $dest=$stage.'/authored-source';
                self::copy($external,$dest,true);
                $map[rtrim(str_replace('\\','/',$external),'/')]=str_replace('\\','/',$target).'/authored-source';
            }
            $cfg=self::rewrite($cfg,$map);
            $cfg['project_id']=$newId; $cfg['name']=$name;
            $cfg['workflow']=ProjectConfig::workflow($source['config']);
            $cfg['created_at']=gmdate('c'); $cfg['updated_at']=gmdate('c');
            $cfg['duplicate_of']=$sourceId;
            $cfg['publication_confirmation_required']=true;
            $cfg['base_url']=''; $cfg['base_path']=''; $cfg['publish_targets']=[];
            if(!is_array($cfg['forms']??null))$cfg['forms']=[];
            $cfg['forms']['enabled']=false;
            if (isset($cfg['forms']['reader_reflections'])) $cfg['forms']['reader_reflections']['enabled']=false;
            unset($cfg['hosting'],$cfg['ftp'],$cfg['sftp'],$cfg['deployment']);
            if (strcasecmp($sourceId,'WOW3')===0) {
                $cfg['website_language']=$cfg['website_language']??'nl';
                $cfg['wow']=array_replace(['simple_menu'=>true,'page_backgrounds'=>true,'immersive_home'=>true],$cfg['wow']??[]);
                $cfg['authored_content']['mode']='html';
            }
            file_put_contents($stage.'/project.json',json_encode($cfg,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL,LOCK_EX);
            // Keep source provenance and conflict baselines, but no job/deployment/credential state.
            foreach(['document-source.json','spreadsheet-source.json','text-source.json','rpjson-source.json','content-sync-state.json'] as $stateFile){
                $sourceFile=$root.'/storage/rp/'.$stateFile;
                if(!is_file($sourceFile))continue;
                $data=json_decode((string)file_get_contents($sourceFile),true,512,JSON_THROW_ON_ERROR);
                if(!is_dir($stage.'/storage/rp'))mkdir($stage.'/storage/rp',0775,true);
                file_put_contents($stage.'/storage/rp/'.$stateFile,json_encode(self::rewrite($data,$map),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            }
            // Rewrite internal absolute paths in all canonical content/configuration JSON files.
            foreach (['graph.json','MIGRATION-MANIFEST.json','factory-pages.json'] as $file) {
                if (!is_file($stage.'/'.$file)) continue;
                $data=json_decode((string)file_get_contents($stage.'/'.$file),true,512,JSON_THROW_ON_ERROR);
                file_put_contents($stage.'/'.$file,json_encode(self::rewrite($data,$map),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            }
            if (!is_file($stage.'/graph.json') && !is_file($stage.'/brain/raw/thoughts.json')) throw new RuntimeException('The copy has no usable content source.');
            if (is_dir($target) || !rename($stage,$target)) throw new RuntimeException('Could not activate project copy.');
            return ['id'=>$newId,'name'=>$name,'message'=>'Project copied. Publishing is disabled until you confirm a destination in Project Settings.'];
        } catch (Throwable $e) { self::remove($stage); throw $e; }
    }

    private static function inside(string $path,string $root): bool
    {
        $p=rtrim(str_replace('\\','/',realpath($path) ?: $path),'/');
        $r=rtrim(str_replace('\\','/',realpath($root) ?: $root),'/');
        return strcasecmp($p,$r)===0 || str_starts_with(strtolower($p),strtolower($r).'/');
    }

    private static function rewrite(mixed $value,array $map): mixed
    {
        if (is_array($value)) { foreach($value as &$v)$v=self::rewrite($v,$map); return $value; }
        if (!is_string($value)) return $value;
        $normal=str_replace('\\','/',$value);
        // Longest prefix wins, e.g. an external authored-source root inside a project parent.
        uksort($map,static fn($a,$b)=>strlen($b)<=>strlen($a));
        foreach($map as $from=>$to) if(strcasecmp($normal,$from)===0 || str_starts_with(strtolower($normal),strtolower($from).'/')) return $to.substr($normal,strlen($from));
        return $value;
    }

    private static function copy(string $from,string $to,bool $top=false): void
    {
        if (is_link($from)) throw new RuntimeException('Linked source files must be replaced by regular files before duplicating.');
        if (is_file($from)) { if(!copy($from,$to))throw new RuntimeException('Could not copy '.basename($from));return; }
        if (!is_dir($to) && !mkdir($to,0775,true)) throw new RuntimeException('Could not create copy folder.');
        foreach(new FilesystemIterator($from,FilesystemIterator::SKIP_DOTS) as $entry){
            $n=$entry->getFilename();
            if ($top && (in_array($n,['dist','build','storage','private','forms.php','.git','.svn','node_modules'],true) || str_starts_with($n,'.dist-') || str_ends_with($n,'.log'))) continue;
            self::copy($entry->getPathname(),$to.'/'.$n);
        }
    }
    private static function remove(string $path): void
    {
        if(is_link($path)||is_file($path)){@unlink($path);return;}
        if(!is_dir($path))return;
        foreach(new FilesystemIterator($path,FilesystemIterator::SKIP_DOTS) as $e) self::remove($e->getPathname());
        @rmdir($path);
    }
}
