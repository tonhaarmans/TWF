<?php
declare(strict_types=1);

/** Per-project, three-way preservation of an entire local public website. */
final class WebsiteWorkspace
{
    private static function dir(string $project): string { return $project.'/storage/website-workspace'; }
    private static function read(string $file): array {
        if (!is_file($file)) return [];
        $raw=(string)file_get_contents($file);
        $data=json_decode(str_starts_with($raw,"\xEF\xBB\xBF")?substr($raw,3):$raw,true);
        if (!is_array($data)) throw new RuntimeException('Invalid website workspace record: '.$file);
        return $data;
    }
    private static function write(string $file,array $data): void {
        self::mkdir(dirname($file)); $tmp=$file.'.tmp-'.bin2hex(random_bytes(6));
        try {
            if (file_put_contents($tmp,json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),LOCK_EX)===false || !rename($tmp,$file)) throw new RuntimeException('Cannot save website workspace record.');
        } finally { if (is_file($tmp)) @unlink($tmp); }
    }
    private static function mkdir(string $dir): void { if (!is_dir($dir)&&!mkdir($dir,0775,true)&&!is_dir($dir)) throw new RuntimeException('Cannot create website workspace storage.'); }
    private static function locked(string $project,callable $fn): mixed {
        self::mkdir(self::dir($project));$handle=fopen(self::dir($project).'/lock','c');
        if (!$handle||!flock($handle,LOCK_EX|LOCK_NB)) throw new RuntimeException('Website changes are already being processed. Try again when the current operation finishes.');
        try { return $fn(); } finally { flock($handle,LOCK_UN);fclose($handle); }
    }
    private static function valid(string $path): bool {
        return $path!==''&&!str_contains($path,'\\')&&!preg_match('/[\x00-\x1f]/',$path)&&!array_intersect(explode('/',$path),['','.','..']);
    }
    public static function validateLocalOnly(mixed $paths): array {
        if(is_string($paths))$paths=preg_split('/\r?\n/',$paths);
        if(!is_array($paths))throw new RuntimeException('Local-only paths must be a list.');
        $out=[];
        foreach($paths as $path){
            if(!is_string($path))throw new RuntimeException('Invalid local-only path.');
            $path=trim(str_replace('\\','/',$path));if($path==='')continue;
            $path=rtrim($path,'/');
            if(!self::valid($path)||preg_match('/[:*?<>|]/',$path))throw new RuntimeException('Use a relative local-only file or folder, for example @notes.');
            $out[strtolower($path)]=$path;
        }
        return array_values($out);
    }
    public static function localOnly(string $project): array {
        return self::validateLocalOnly(self::read($project.'/project.json')['local_only_paths']??[]);
    }
    private static function excluded(string $rel,array $paths,bool $directory=false): bool {
        $rel=strtolower(str_replace('\\','/',$rel));
        $parts=explode('/',$rel);if(!$directory)array_pop($parts);
        foreach($parts as $part)if(str_starts_with($part,'@'))return true;
        foreach($paths as $path){$path=strtolower($path);if($rel===$path||str_starts_with($rel,$path.'/'))return true;}
        return false;
    }
    /** Fail closed on stale staged output; never silently repackage private files. */
    public static function assertPublicExclusions(string $project,string $public): void {
        $paths=self::localOnly($project);if(!is_dir($public))return;
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
        foreach($it as $file)if(self::excluded($it->getSubPathName(),$paths,$file->isDir()))throw new RuntimeException('Local-only files remain in staged output. Run Build and validation again before Package.');
    }
    private static function removeLocalOnly(string $public,array $paths): void {
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $file){
            if(!self::excluded($it->getSubPathName(),$paths,$file->isDir()))continue;
            if($file->isLink()||$file->isFile()){if(!unlink($file->getPathname()))throw new RuntimeException('Cannot exclude local-only file from build.');}
            elseif($file->isDir()&&!rmdir($file->getPathname()))throw new RuntimeException('Cannot exclude local-only folder from build.');
        }
    }
    public static function folder(string $project): string {
        $config=self::read($project.'/project.json');
        if (array_key_exists('website_folder',$config)) return str_replace('\\','/',rtrim(trim((string)$config['website_folder']),"\\/"));
        // Compatibility: an already chosen authored website is also the workspace.
        $legacy=self::read($project.'/storage/public-asset-sources.json');
        if (!empty($legacy['documents'])) return str_replace('\\','/',dirname((string)$legacy['documents']));
        return str_replace('\\','/',rtrim(trim((string)($config['migration']['sourceRoot']??'')),"\\/"));
    }
    public static function validateFolder(string $project,string $folder): void {
        if ($folder==='') return;
        if (!preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~',$folder)||!is_dir($folder)||is_link($folder)) throw new RuntimeException('Choose an existing absolute website folder.');
        $site=strtolower(str_replace('\\','/',(string)realpath($folder)));
        $root=strtolower(str_replace('\\','/',(string)realpath($project)));
        if ($site===$root||str_starts_with($root,$site.'/')||preg_match('~^'.preg_quote($root,'~').'/(?:dist|build|storage|brain|\.dist-[^/]*)(?:/|$)~',$site)) throw new RuntimeException('Choose the public website folder, outside project build, storage and source data folders.');
    }
    public static function canChangeFolder(string $project,string $folder): void {
        if($folder==='')return;
        $s=self::read(self::dir($project).'/state.json');
        if(isset($s['folder'])&&strcasecmp($s['folder'],$folder)!==0&&(!empty($s['edits'])||!empty($s['pending'])))throw new RuntimeException('The current website folder has preserved changes. Resolve them before selecting another folder.');
    }
    public static function inventory(string $folder,array $excluded=[]): array {
        if (!is_dir($folder)||is_link($folder)) throw new RuntimeException('Website folder is unavailable: '.$folder);
        $out=[];$directory=new RecursiveDirectoryIterator($folder,FilesystemIterator::SKIP_DOTS);
        $filter=new RecursiveCallbackFilterIterator($directory,function($file)use($folder,$excluded){
            $rel=substr(str_replace('\\','/',$file->getPathname()),strlen(str_replace('\\','/',$folder))+1);
            return !self::excluded($rel,$excluded,$file->isDir());
        });$it=new RecursiveIteratorIterator($filter);
        foreach ($it as $file) {
            if ($file->isLink()) throw new RuntimeException('Linked files/folders cannot be tracked: '.$file->getPathname());
            if (!$file->isFile()) continue;
            $rel=substr(str_replace('\\','/',$file->getPathname()),strlen(str_replace('\\','/',$folder))+1);
            if (!self::valid($rel)) throw new RuntimeException('Unsupported website filename: '.$rel);
            $hash=hash_file('sha256',$file->getPathname());
            if ($hash===false) throw new RuntimeException('Cannot read website file: '.$rel);
            $out[$rel]=$hash;
        }
        ksort($out);return $out;
    }
    private static function blob(string $project,string $file,string $hash): void {
        $target=self::dir($project).'/blobs/'.$hash;self::mkdir(dirname($target));
        if (!is_file($target)) {
            $tmp=$target.'.tmp-'.bin2hex(random_bytes(4));
            try {
                if (!copy($file,$tmp)||hash_file('sha256',$tmp)!==$hash) throw new RuntimeException('Website changed while preserving it. Retry: '.$file);
                if (!rename($tmp,$target)) throw new RuntimeException('Cannot activate saved website file.');
            } finally { if(is_file($tmp)) @unlink($tmp); }
        }
        if (hash_file('sha256',$target)!==$hash) throw new RuntimeException('Saved website file is damaged.');
    }
    private static function packageBaseline(string $project): array {
        $state=self::read($project.'/storage/rp/publish-state.json');$package=(string)($state['packageRoot']??'');
        $packages=realpath($project.'/storage/deployment/packages');$real=$package!==''?realpath($package):false;
        if($real&&$packages&&str_starts_with(str_replace('\\','/',$real),str_replace('\\','/',$packages).'/'))return self::checksums($real);
        // Build/source changes may already have invalidated publish-state. The
        // last verified package remains the comparison baseline in that case.
        if(!$packages)return [];
        $candidates=[];
        foreach(new DirectoryIterator($packages)as $item){
            if($item->isDot()||$item->isLink()||!$item->isDir())continue;
            $manifest=self::read($item->getPathname().'/release-manifest.json');
            if(empty($manifest['staging_verified'])||empty($manifest['boundary_validated'])||!is_file($item->getPathname().'/SHA256SUMS.txt'))continue;
            $candidates[$item->getPathname()]=(string)($manifest['created_at']??'').'|'.$item->getFilename();
        }
        arsort($candidates,SORT_STRING);
        foreach($candidates as $path=>$stamp){$files=self::checksums($path);if($files)return $files;}
        return [];
    }
    private static function checksums(string $package): array {
        $file=$package.'/SHA256SUMS.txt'; if (!is_file($file)) return [];
        $out=[];
        foreach (file($file,FILE_IGNORE_NEW_LINES)?:[] as $line) if (preg_match('~^([a-f0-9]{64})\s+\*?UPLOAD-PUBLIC-CONTENTS/(.+)$~',$line,$m)&&self::valid($m[2])) $out[$m[2]]=$m[1];
        return $out;
    }
    public static function capture(string $project): bool {
        $folder=self::folder($project);if ($folder==='') return false;
        self::validateFolder($project,$folder);
        return self::locked($project,function()use($project,$folder):bool {
            $file=self::dir($project).'/state.json';$s=self::read($file);
            $excluded=self::localOnly($project);
            if(($s['localOnly']??[])!==$excluded)$s['pending']=true;
            $s['atFoldersExcluded']=true;
            $s['localOnly']=$excluded;
            foreach(['observed','package','generated','edits','conflicts','owned','candidateOwned']as $key){
                foreach(array_keys($s[$key]??[])as $rel)if(self::excluded($rel,$excluded))unset($s[$key][$rel]);
            }
            if (isset($s['folder'])&&strcasecmp($s['folder'],$folder)!==0) {
                if(!empty($s['edits'])||!empty($s['pending']))throw new RuntimeException('The previous website folder still has preserved changes. Keep that folder selected until those changes are resolved.');
                $s=[];
            }
            $baseline=!empty($s['package'])?$s['package']:self::packageBaseline($project);
            $baseline=array_filter($baseline,fn($hash,$rel)=>!self::excluded($rel,$excluded),ARRAY_FILTER_USE_BOTH);
            $before=$s['observed']??$baseline;$now=self::inventory($folder,$excluded);
            foreach(array_unique(array_merge(array_keys($before),array_keys($now))) as $rel) {
                if (($before[$rel]??null)===($now[$rel]??null)) continue;
                $hash=$now[$rel]??null;
                if ($hash!==null) self::blob($project,$folder.'/'.$rel,$hash);
                // Installing our own verified package updates the editor shell and
                // generated indices. These bytes are already published output, not
                // a competing manual edit. Keep unrelated edits intact.
                if ($hash!==null && ($baseline[$rel]??null)===$hash) {
                    unset($s['edits'][$rel],$s['conflicts'][$rel]);
                    continue;
                }
                $base=array_key_exists($rel,$s['generated']??[])?$s['generated'][$rel]:($baseline[$rel]??null);
                if($base&&self::savedText($project,$base)===null){
                    $pub=self::read($project.'/storage/rp/publish-state.json');
                    foreach(array_filter([$s['packagePath']??null,$pub['packageRoot']??null])as $package){
                        $prior=$package.'/UPLOAD-PUBLIC-CONTENTS/'.$rel;
                        if(is_file($prior)&&hash_file('sha256',$prior)===$base){self::blob($project,$prior,$base);break;}
                    }
                }
                // The editor may still contain the old generated shell. Compare new
                // editor changes against its prior snapshot, not a newer unseen menu.
                if(preg_match('/\.html?$/i',$rel)){
                    $prior=$s['edits'][$rel]['base']??($before[$rel]??null);
                    if(self::savedText($project,$prior)!==null)$base=$prior;
                }
                $shellBase=$before[$rel]??null;
                // The user may unpack a package and immediately edit its body
                // before the next capture. Recognise its verified shell as well.
                if($hash!==null && preg_match('/\.html?$/i',$rel) && isset($baseline[$rel])){
                    $packageHash=$baseline[$rel];
                    $packageText=self::savedText($project,$packageHash);
                    if($packageText===null){
                        $pub=self::read($project.'/storage/rp/publish-state.json');
                        foreach(array_filter([$s['packagePath']??null,$pub['packageRoot']??null])as $package){
                            $prior=$package.'/UPLOAD-PUBLIC-CONTENTS/'.$rel;
                            if(is_file($prior)&&hash_file('sha256',$prior)===$packageHash){self::blob($project,$prior,$packageHash);$packageText=self::savedText($project,$packageHash);break;}
                        }
                    }
                    $lp=self::regions((string)self::savedText($project,$hash));
                    $pp=$packageText!==null?self::regions($packageText):null;
                    if($lp&&$pp&&self::sameRegion($lp[0],$pp[0])&&self::sameRegion($lp[2],$pp[2])){
                        $base=$packageHash;$shellBase=$packageHash;
                    }
                }
                $s['edits'][$rel]=['local'=>$hash,'base'=>$base,'mtime'=>$hash!==null?filemtime($folder.'/'.$rel):null];
                if(preg_match('/\.html?$/i',$rel)&&$shellBase!==null)$s['edits'][$rel]['shellBase']=$shellBase;
                unset($s['conflicts'][$rel]);$s['pending']=true;
            }
            foreach($now as $rel=>$hash)if(preg_match('/\.html?$/i',$rel)&&self::regions((string)file_get_contents($folder.'/'.$rel))!==null)self::blob($project,$folder.'/'.$rel,$hash);
            $s['folder']=$folder;$s['observed']=$now;$s['package']=$baseline;
            self::write($file,$s);return !empty($s['pending']);
        });
    }
    /** Split only an unambiguous authored region; malformed markers stay conflicts. */
    private static function regions(string $html): ?array {
        $start='<!-- RP:CONTENT-START -->';$end='<!-- RP:CONTENT-END -->';
        if(substr_count($html,$start)!==1||substr_count($html,$end)!==1)return null;
        $a=strpos($html,$start)+strlen($start);$b=strpos($html,$end);
        if($b<$a)return null;
        return [substr($html,0,$a),substr($html,$a,$b-$a),substr($html,$b)];
    }
    private static function sameRegion(string $a,string $b): bool {
        return trim(str_replace("\r\n","\n",$a))===trim(str_replace("\r\n","\n",$b));
    }
    private static function savedText(string $project,?string $hash): ?string {
        if(!$hash)return null;$file=self::dir($project).'/blobs/'.$hash;
        return is_file($file)&&hash_file('sha256',$file)===$hash?(string)file_get_contents($file):null;
    }
    /** Keep local content and refresh generated shell only when three-way evidence permits. */
    private static function mergePage(string $project,array $edit,string $candidate): ?string {
        $local=self::savedText($project,$edit['local']);$base=self::savedText($project,$edit['base']);
        if($local===null||$base===null)return null;
        $l=self::regions($local);$b=self::regions($base);$g=self::regions($candidate);
        if(!$l||!$b||!$g)return null;
        $shell=self::savedText($project,$edit['shellBase']??null);$shellParts=$shell!==null?self::regions($shell):null;
        if($shellParts){$b[0]=$shellParts[0];$b[2]=$shellParts[2];}
        $out=[];
        foreach([0,1,2]as $i){
            if(self::sameRegion($l[$i],$g[$i])||self::sameRegion($l[$i],$b[$i]))$out[$i]=$g[$i];
            elseif(self::sameRegion($g[$i],$b[$i]))$out[$i]=$l[$i];
            else return null;
        }
        return implode('',$out);
    }
    /** Preserve output only in the temporary candidate; conflicts leave dist intact. */
    public static function merge(string $project,string $public,?array $generatorPaths=null): array {
        if (self::folder($project)===''){self::removeLocalOnly($public,self::localOnly($project));return [];}
        return self::locked($project,function()use($project,$public,$generatorPaths):array {
            $file=self::dir($project).'/state.json';$s=self::read($file);
            $excluded=self::localOnly($project);self::removeLocalOnly($public,$excluded);
            foreach(['edits','conflicts','observed','owned']as $key)foreach(array_keys($s[$key]??[])as $rel)if(self::excluded($rel,$excluded))unset($s[$key][$rel]);
            // Remember generator ownership across builds. Source-tree copies of retired
            // output must not turn into custom assets on the next build.
            $currentOwned=$generatorPaths===null?null:[];
            if($currentOwned!==null){
                $prefix=rtrim(str_replace('\\','/',$public),'/').'/';
                foreach($generatorPaths as $path){
                    $path=str_replace('\\','/',(string)$path);
                    if(str_starts_with($path,$prefix))$path=substr($path,strlen($prefix));
                    if(self::valid($path))$currentOwned[$path]=true;
                }
                foreach(($s['owned']??[])as $rel=>$flag){
                    if(isset($currentOwned[$rel])||!self::valid($rel))continue;
                    // Runtime/theme assets are copied outside the page writer and
                    // are registered below; their absence from generatorPaths is normal.
                    if(preg_match('~^(?:_bwp|themes|theme-media)/~',$rel))continue;
                    // A real local edit still goes through the conflict check below.
                    self::remove($public.'/'.$rel);
                }
            }
            $generated=self::inventory($public);$conflicts=[];
            // Preserve exact pre-merge HTML for future content/shell comparisons.
            foreach($generated as $rel=>$hash)if(preg_match('/\.html?$/i',$rel)){
                $text=(string)file_get_contents($public.'/'.$rel);
                if(self::regions($text)!==null)self::blob($project,$public.'/'.$rel,$hash);
            }
            $candidateOwned=$generatorPaths===null?array_fill_keys(array_keys($generated),true):[];
            $owned=$s['owned']??[];
            $owned=array_replace($owned,$candidateOwned);
            $prefix=rtrim(str_replace('\\','/',$public),'/').'/';
            foreach($generatorPaths??[]as $path){
                $path=str_replace('\\','/',(string)$path);
                if(str_starts_with($path,$prefix))$path=substr($path,strlen($prefix));
                if(self::valid($path)){$owned[$path]=true;$candidateOwned[$path]=true;}
            }
            if($generatorPaths!==null)foreach($generated as $rel=>$hash){
                if(preg_match('~^(?:_bwp|themes|theme-media)/~',$rel)){$owned[$rel]=true;$candidateOwned[$rel]=true;}
            }
            // Revision 1 synthesized bootstrap edits even when local == package.
            // Those are not user changes. Retire them without touching source files.
            foreach(($s['conflicts']??[])as $rel=>$conflict){
                if(($conflict['local']??null)===($conflict['base']??null)
                    &&isset($s['edits'][$rel])
                    &&$s['edits'][$rel]['local']===$s['edits'][$rel]['base'])unset($s['edits'][$rel]);
            }
            $apply=[];
            foreach(($s['edits']??[])as $rel=>$edit){
                if(!self::valid($rel))throw new RuntimeException('Invalid saved website path.');
                $new=$generated[$rel]??null;$user=$edit['local'];$base=$edit['base'];
                // Source assets are copied inputs, not competing generator output.
                // Real conflicts apply only to files actually emitted by the generator.
                if(!isset($owned[$rel])){$apply[$rel]=$edit;continue;}
                if($user===$base||$new===$user){unset($s['edits'][$rel]);continue;}
                if($new!==$base){
                    if($new!==null&&$user!==null&&preg_match('/\.html?$/i',$rel)){
                        $merged=self::mergePage($project,$edit,(string)file_get_contents($public.'/'.$rel));
                        if($merged!==null){
                            $hash=hash('sha256',$merged);$blob=self::dir($project).'/blobs/'.$hash;
                            if(!is_file($blob)&&file_put_contents($blob,$merged,LOCK_EX)===false)throw new RuntimeException('Cannot save merged website page.');
                            $apply[$rel]=['local'=>$hash,'mtime'=>$edit['mtime']??null];continue;
                        }
                    }
                    if($new!==null)self::blob($project,$public.'/'.$rel,$new);
                    $conflicts[$rel]=['base'=>$base,'local'=>$user,'generated'=>$new];
                    if($new&&$user){
                        $bt=self::savedText($project,$base);$lt=self::savedText($project,$user);$gt=self::savedText($project,$new);
                        $st=self::savedText($project,$edit['shellBase']??null);
                        $br=($st??$bt)!==null?self::regions($st??$bt):null;$lr=$lt!==null?self::regions($lt):null;$gr=$gt!==null?self::regions($gt):null;
                        if($br&&$lr&&$gr&&self::sameRegion($br[0],$lr[0])&&self::sameRegion($br[2],$lr[2]))$conflicts[$rel]['scope']='content';
                    }
                }else $apply[$rel]=$edit;
            }
            // Keep all current source-owned files, even if unchanged since the last
            // package. An old internal copy must not replace a cover or document.
            $folder=self::folder($project);
            foreach(($s['observed']??[])as $rel=>$hash){
                if(isset($owned[$rel])||($generated[$rel]??null)===$hash)continue;
                self::blob($project,$folder.'/'.$rel,$hash);
                $apply[$rel]=['local'=>$hash,'mtime'=>filemtime($folder.'/'.$rel)];
            }
            $s['conflicts']=$conflicts;$s['candidateOwned']=$candidateOwned;unset($s['bootstrapChecked']);self::write($file,$s);
            if($conflicts)throw new RuntimeException(count($conflicts).' website file conflict(s). Open Project workspace > Settings > Website changes to review the actual conflicting edits. No new build was activated.');
            foreach($apply as $rel=>$edit)if($edit['local']===null){
                self::remove($public.'/'.$rel);$dir=dirname($public.'/'.$rel);
                while($dir!==$public&&strlen($dir)>strlen($public)&&is_dir($dir)&&!is_link($dir)){
                    if(count(scandir($dir))!==2)break;
                    if(!rmdir($dir))throw new RuntimeException('Cannot remove empty website folder.');$dir=dirname($dir);
                }
            }
            foreach($apply as $rel=>$edit){
                if($edit['local']===null)continue;
                $source=self::dir($project).'/blobs/'.$edit['local'];
                if(!is_file($source)||hash_file('sha256',$source)!==$edit['local'])throw new RuntimeException('Saved website file is missing or damaged: '.$rel);
                $target=$public.'/'.$rel;
                if(is_dir($target))self::removeEmpty($target);
                self::mkdir(dirname($target));
                if(!copy($source,$target))throw new RuntimeException('Cannot apply website change: '.$rel);
                if(!empty($edit['mtime']))touch($target,(int)$edit['mtime']);
            }
            return $generated;
        });
    }
    private static function remove(string $file): void {
        if (is_link($file)||is_file($file)) { if(!unlink($file)) throw new RuntimeException('Cannot apply website deletion: '.$file); }
        // Edits represent individual files. Do not delete new generator files in a directory.
    }
    private static function removeEmpty(string $dir): void {
        foreach(new DirectoryIterator($dir) as $f) if(!$f->isDot()) {
            if ($f->isLink()||!$f->isDir()) throw new RuntimeException('A website file/folder replacement conflicts with generated content.');
            self::removeEmpty($f->getPathname());
        }
        if(!rmdir($dir)) throw new RuntimeException('Cannot replace empty website folder.');
    }
    public static function hasEdit(string $project,string $path): bool {
        $s=self::read(self::dir($project).'/state.json');return array_key_exists($path,$s['edits']??[]);
    }
    public static function commit(string $project,array $generated): void {
        if(self::folder($project)==='')return;
        self::locked($project,function()use($project,$generated):void {
            $file=self::dir($project).'/state.json';$s=self::read($file);$s['generated']=$generated;$s['owned']=array_replace($s['owned']??[],$s['candidateOwned']??[]);unset($s['candidateOwned']);$s['pending']=false;$s['conflicts']=[];self::write($file,$s);
        });
    }
    public static function recordPackage(string $project,string $package): void {
        if(self::folder($project)==='')return;
        self::locked($project,function()use($project,$package):void {
            $file=self::dir($project).'/state.json';$s=self::read($file);$s['package']=self::checksums($package);$s['packagePath']=$package;self::write($file,$s);
        });
    }
    public static function status(string $project): array {
        $s=self::read(self::dir($project).'/state.json');$counts=['added'=>0,'changed'=>0,'deleted'=>0];
        foreach(($s['conflicts']??[])as $rel=>$conflict){
            foreach(['base','local','generated']as $kind){
                $text=self::savedText($project,$conflict[$kind]??null);
                if($text!==null){$parts=self::regions($text);$s['conflicts'][$rel]['preview'][$kind]=substr($parts?$parts[1]:$text,0,40000);}
            }
        }
        foreach(($s['edits']??[])as $edit) $counts[$edit['local']===null?'deleted':($edit['base']===null?'added':'changed')]++;
        return ['folder'=>self::folder($project),'counts'=>$counts,'pending'=>!empty($s['pending']),'conflicts'=>(object)($s['conflicts']??[]),'tracked'=>count($s['observed']??[]),'changes'=>(object)($s['edits']??[])];
    }
    public static function resolve(string $project,string $path,string $choice): void {
        if(!self::valid($path)||!in_array($choice,['local','generated'],true))throw new RuntimeException('Invalid website conflict choice.');
        self::locked($project,function()use($project,$path,$choice):void {
            $file=self::dir($project).'/state.json';$s=self::read($file);$conflict=$s['conflicts'][$path]??null;
            if(!$conflict)throw new RuntimeException('This conflict is no longer current. Refresh the list.');
            if($choice==='generated')unset($s['edits'][$path]);
            else {
                if(($conflict['scope']??'')==='content'){
                    $local=self::regions((string)self::savedText($project,$conflict['local']));
                    $next=self::regions((string)self::savedText($project,$conflict['generated']));
                    if(!$local||!$next)throw new RuntimeException('Cannot read conflicting content.');
                    $merged=$next[0].$local[1].$next[2];$hash=hash('sha256',$merged);
                    $blob=self::dir($project).'/blobs/'.$hash;
                    if(!is_file($blob)&&file_put_contents($blob,$merged,LOCK_EX)===false)throw new RuntimeException('Cannot save resolved content.');
                    $s['edits'][$path]['local']=$hash;
                }
                $s['edits'][$path]['base']=$conflict['generated'];
            }
            unset($s['conflicts'][$path]);$s['pending']=true;self::write($file,$s);
        });
    }
}
