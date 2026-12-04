<?php
declare(strict_types=1);

require_once __DIR__ . '/ProjectConfig.php';
require_once __DIR__ . '/EditableSitePublisher.php';

require_once __DIR__.'/BuildRetention.php';
require_once __DIR__.'/WebsiteWorkspace.php';
final class EditableProductionBuilder
{
    private string $projectRoot;
    private string $siteRoot;
    private array $config;
    private array $site;
    private array $warnings=[];
    private array $workspaceGeneratedFiles=[];

    public function __construct(private string $engineRoot, private string $projectId)
    {
        $this->engineRoot=rtrim($engineRoot,DIRECTORY_SEPARATOR);
        $project=ProjectConfig::load($this->engineRoot,$projectId);
        $this->projectRoot=$project['root'];
        $this->config=$project['config'];
        $this->site=$project['site'];
        $this->siteRoot=$this->projectRoot.DIRECTORY_SEPARATOR.'site';

        if(ProjectConfig::workflow($this->config)!=='editable-site'){
            throw new RuntimeException('Safe Local Publish requires the Editable Site workflow.');
        }
    }

    public function build(): array
    {
        WebsiteWorkspace::capture($this->projectRoot);
        $this->preflight();

        // Always refresh the BWP-owned generated layer first. Existing
        // user-owned editable files remain protected by EditableSitePublisher.
        $editable=(new EditableSitePublisher($this->engineRoot,$this->projectId))->publish();

        $generated=$this->siteRoot.'/_bwp/generated/public';
        if(!is_dir($generated) || !is_file($generated.'/index.html')){
            throw new RuntimeException('Generated editable base is incomplete. Nothing published.');
        }

        $dist=$this->projectRoot.DIRECTORY_SEPARATOR.'dist';
        $tmp=$this->projectRoot.DIRECTORY_SEPARATOR.'.dist-editable-tmp-'.date('Ymd-His').'-'.bin2hex(random_bytes(2));
        $deploy=$tmp.DIRECTORY_SEPARATOR.'deploy';
        $public=$deploy.DIRECTORY_SEPARATOR.'public';
        $this->mkdir($public);

        try{
            // 1. Start from the exact generated base that Preview uses.
            $this->copyTree($generated,$public);
            foreach($this->filesUnder($generated)as $file){
                $rel=substr($file,strlen($generated)+1);
                $this->workspaceGeneratedFiles[$public.'/'.$rel]=true;
            }

            // 2. Copy BWP's browser runtime assets used by generated pages.
            // Generated HTML refers to these through /_bwp/assets/*.
            $this->copyTree($this->engineRoot.'/app/assets',$public.'/_bwp/assets');

            // Generated WOW pages currently use legacy flat /_bwp/assets/*
            // URLs, while the source assets are organized under css/ and js/.
            // Keep those public URLs intact for static deployment.
            $legacyAssetMap=[
                'navigation-collapse.css'=>'css/navigation-collapse.css',
                'navigation-overflow.css'=>'css/navigation-overflow.css',
                'navigation-collapse.js'=>'js/navigation-collapse.js',
                'navigation-overflow.js'=>'js/navigation-overflow.js',
                'gallery.js'=>'js/gallery.js',
                'tables.js'=>'js/tables.js',
                'forms.js'=>'js/forms.js',
            ];
            foreach($legacyAssetMap as $publicName=>$sourceRel){
                $asset=$this->engineRoot.'/app/assets/'.$sourceRel;
                if(is_file($asset)){
                    $this->copyFile($asset,$public.'/_bwp/assets/'.$publicName);
                }
            }

            // 3. Overlay user-owned global assets.
            $this->copyTree($this->siteRoot.'/assets',$public.'/assets');

            // 4. Overlay editable theme ASSETS only. Theme PHP stays local and
            // is never shipped to static production.
            $themeId=trim((string)($this->config['theme']??'default'));
            $localThemeAssets=$this->siteRoot.'/theme/'.$themeId.'/assets';
            if(is_dir($localThemeAssets)){
                $this->copyTree($localThemeAssets,$public.'/themes/'.$themeId.'/assets');
            }

            // 5. Copy explicitly public static files placed at the editable
            // site root. PHP/source/ownership internals are never copied.
            $this->copySafeRootFiles($public);

            $workspaceGenerated=WebsiteWorkspace::merge($this->projectRoot,$public,array_keys($this->workspaceGeneratedFiles));

            $manifest=[
                'bwp_production_schema'=>'1.1-editable',
                'project_id'=>$this->projectId,
                'site_name'=>(string)($this->site['name']??''),
                'workflow'=>'editable-site',
                'built_at'=>date(DATE_ATOM),
                'generated_pages'=>(int)($editable['generated_pages']??0),
                'source_layers'=>[
                    'generated'=>'site/_bwp/generated/public',
                    'bwp_browser_assets'=>'app/assets -> public/_bwp/assets',
                    'user_assets'=>'site/assets',
                    'theme_assets'=>'site/theme/<active-theme>/assets',
                ],
                'warnings'=>$this->warnings,
                'security'=>[
                    'static_public_output'=>true,
                    'brain_not_shipped'=>true,
                    'bwp_runtime_not_shipped'=>true,
                    'editable_php_source_not_shipped'=>true,
                    'activation_after_validation'=>true,
                ],
            ];
            $this->write($deploy.'/production-manifest.json',json_encode(
                $manifest,
                JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE
            ).PHP_EOL);

            $validation=$this->validate($deploy,$public);
            $manifest['validation']=$validation;
            $this->write($deploy.'/production-manifest.json',json_encode(
                $manifest,
                JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE
            ).PHP_EOL);

            // Fail-safe activation. The last working dist remains recoverable.
            $backup=null;
            if(is_dir($dist)){
                $backup=$this->projectRoot.DIRECTORY_SEPARATOR.'.dist-previous-'.date('Ymd-His').'-'.bin2hex(random_bytes(2));
            if(is_dir($backup)){
                $this->removeTree($backup);
            }
                if(!@rename($dist,$backup)){
                    throw new RuntimeException('Could not preserve previous dist directory.');
                }
            }
            if(!@rename($tmp,$dist)){
                if($backup&&is_dir($backup)) @rename($backup,$dist);
                throw new RuntimeException('Could not activate completed local production build.');
            }

            WebsiteWorkspace::commit($this->projectRoot,$workspaceGenerated);
            BuildRetention::stamp($backup);
            $this->warnings=array_merge($this->warnings,BuildRetention::prune($this->projectRoot,2));

            return [
                'dist'=>$dist,
                'deploy'=>$dist.DIRECTORY_SEPARATOR.'deploy',
                'public'=>$dist.DIRECTORY_SEPARATOR.'deploy'.DIRECTORY_SEPARATOR.'public',
                'pages'=>(int)($editable['generated_pages']??0),
                'files'=>(int)($validation['files']??0),
                'html'=>(int)($validation['html_files']??0),
                'links'=>(int)($validation['internal_references_checked']??0),
                'warnings'=>$this->warnings,
                'backup'=>$backup,
            ];
        }catch(Throwable $e){
            $this->removeTree($tmp);
            throw $e;
        }
    }

    private function preflight(): void
    {
        if(!is_dir($this->siteRoot)){
            throw new RuntimeException('Editable site does not exist. Run Publish editable site first.');
        }
        if(!is_file($this->projectRoot.'/brain/raw/thoughts.json')){
            throw new RuntimeException('No approved Brain snapshot. Run Update from TheBrain first.');
        }

        // 8C.14.4a deliberately publishes a fully static public tree.
        $forms=is_array($this->site['forms']??null)?$this->site['forms']:[];
        if(!empty($forms['enabled'])){
            throw new RuntimeException(
                'Safe Local Publish 8C.14.4a currently supports static Editable Sites only. '.
                'This project has server-side forms enabled; nothing changed.'
            );
        }

        $baseUrl=trim((string)($this->site['base_url']??''));
        if($baseUrl===''){
            $this->warnings[]='base_url is empty. Set the final HTTPS URL before real deployment/FTP.';
        }elseif(!preg_match('~^https://~i',$baseUrl)){
            $this->warnings[]='base_url is not HTTPS. Final deployment should use the canonical HTTPS URL.';
        }

        // Editable PHP is allowed as SOURCE, but this first static production
        // phase refuses custom PHP page overrides because they are not yet
        // compiled into HTML. Silently ignoring such edits would be dangerous.
        $customPhp=$this->customPhpOverrides();
        if($customPhp){
            throw new RuntimeException(
                "Custom editable PHP page/source overrides are present and cannot yet be compiled safely:\n - ".
                implode("\n - ",$customPhp).
                "\nNothing changed. Static theme/CSS/JS/assets are supported in this phase."
            );
        }
    }

    private function customPhpOverrides(): array
    {
        $out=[];
        $starterAllowed=[
            'index.php',
            'includes/header.php',
            'includes/footer.php',
        ];

        $manifest=[];
        $mf=$this->siteRoot.'/.bwp-manifest.json';
        if(is_file($mf)){
            $decoded=json_decode((string)file_get_contents($mf),true);
            if(is_array($decoded)) $manifest=$decoded;
        }

        $it=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->siteRoot,FilesystemIterator::SKIP_DOTS)
        );
        foreach($it as $f){
            if(!$f->isFile()||strtolower($f->getExtension())!=='php') continue;
            $rel=str_replace('\\','/',substr($f->getPathname(),strlen($this->siteRoot)+1));

            if(str_starts_with($rel,'_bwp/')) continue;
            if(str_starts_with($rel,'theme/')) continue; // theme PHP remains local source

            if(in_array($rel,$starterAllowed,true)){
                $entry=$manifest['files'][$rel]??null;
                if(is_array($entry)){
                    $starter=(string)($entry['starter_sha256']??'');
                    if($starter!=='' && hash_equals($starter,hash_file('sha256',$f->getPathname()))) continue;
                    if(!empty($entry['starter_untouched'])) continue;
                }
                // Compatibility with the untouched original scaffold.
                if($rel==='index.php'){
                    $body=(string)file_get_contents($f->getPathname());
                    if(str_contains($body,'This is the editable BWP site source.')) continue;
                }
                if(in_array($rel,['includes/header.php','includes/footer.php'],true)){
                    // These starter includes are not part of generated static
                    // output yet; preserving them is harmless while untouched.
                    $entry=$manifest['files'][$rel]??null;
                    if(is_array($entry)&&!empty($entry['starter_untouched'])) continue;
                }
            }

            $out[]=$rel;
        }
        sort($out,SORT_NATURAL|SORT_FLAG_CASE);
        return $out;
    }

    private function copySafeRootFiles(string $public): void
    {
        $allowed=['favicon.ico','site.webmanifest','browserconfig.xml','apple-touch-icon.png'];
        foreach($allowed as $name){
            $src=$this->siteRoot.'/'.$name;
            if(is_file($src)) $this->copyFile($src,$public.'/'.$name);
        }
    }

    private function validate(string $deploy,string $public): array
    {
        foreach(['index.html','sitemap.xml','robots.txt'] as $required){
            if(!is_file($public.'/'.$required)){
                throw new RuntimeException('Production validation failed: missing public/'.$required);
            }
        }

        $files=$this->filesUnder($deploy);
        $htmlFiles=[];
        foreach($files as $file){
            $rel='/'.str_replace('\\','/',substr($file,strlen($deploy)+1));
            $lower=strtolower($rel);

            foreach(['/brain/','/runtime/','/app/core/','/storage/','/.bwp-','/theme.php','/project.json'] as $bad){
                if(str_contains($lower,strtolower($bad))){
                    throw new RuntimeException('Safety validation failed: forbidden production path '.$rel);
                }
            }

            if(str_ends_with($lower,'.php')){
                throw new RuntimeException('Static production validation failed: PHP file leaked into public output: '.$rel);
            }

            if(str_ends_with($lower,'.html')) $htmlFiles[]=$file;
        }

        $checked=0;
        $broken=[];
        foreach($htmlFiles as $htmlFile){
            $html=(string)file_get_contents($htmlFile);

            // PHP/runtime warnings must never be baked into production HTML.
            foreach(['Warning: session_','Fatal error:','C:\\BWP\\','C:/BWP/'] as $needle){
                if(str_contains($html,$needle)){
                    throw new RuntimeException(
                        'Production validation failed: runtime/debug output detected in '.
                        str_replace('\\','/',substr($htmlFile,strlen($public)+1))
                    );
                }
            }

            preg_match_all('~(?:href|src)=["\']([^"\']+)["\']~i',$html,$m);
            foreach(array_unique($m[1]??[]) as $ref){
                $ref=trim((string)$ref);
                if($ref===''||str_starts_with($ref,'#')) continue;
                if(preg_match('~^(?:https?:|mailto:|tel:|data:|javascript:|//)~i',$ref)) continue;

                $path=parse_url($ref,PHP_URL_PATH);
                if(!is_string($path)||$path==='') continue;
                $checked++;

                if(str_starts_with($path,'/')){
                    $target=$public.'/'.ltrim(rawurldecode($path),'/');
                }else{
                    $target=dirname($htmlFile).'/'.rawurldecode($path);
                }

                $target=preg_replace('~[\\\\/]+~',DIRECTORY_SEPARATOR,$target)??$target;
                if(str_ends_with($path,'/')) $target=rtrim($target,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.html';

                if(is_dir($target)) $target=rtrim($target,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.html';

                if(!file_exists($target)){
                    // Extensionless route convention.
                    $candidate=rtrim($target,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.html';
                    if(!is_file($candidate)){
                        $broken[]=str_replace('\\','/',substr($htmlFile,strlen($public)+1)).' -> '.$ref;
                    }
                }
            }
        }

        if($broken){
            $sample=array_slice($broken,0,20);
            throw new RuntimeException(
                "Production validation failed: ".count($broken)." broken internal references.\n - ".
                implode("\n - ",$sample).
                (count($broken)>20?"\n - ...":"")
            );
        }

        return [
            'status'=>'pass',
            'files'=>count($files),
            'html_files'=>count($htmlFiles),
            'internal_references_checked'=>$checked,
            'broken_internal_references'=>0,
            'static_public_output'=>true,
        ];
    }

    private function filesUnder(string $root): array
    {
        if(!is_dir($root)) return [];
        $out=[];
        $it=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)
        );
        foreach($it as $f) if($f->isFile()) $out[]=$f->getPathname();
        return $out;
    }

    private function mkdir(string $dir): void
    {
        if(!is_dir($dir)&&!@mkdir($dir,0775,true)&&!is_dir($dir)){
            throw new RuntimeException('Could not create '.$dir);
        }
    }

    private function write(string $file,string $data): void
    {
        $this->workspaceGeneratedFiles[$file]=true;
        $this->mkdir(dirname($file));
        if(@file_put_contents($file,$data,LOCK_EX)===false){
            throw new RuntimeException('Could not write '.$file);
        }
    }

    private function copyFile(string $src,string $dst): void
    {
        $this->mkdir(dirname($dst));
        if(!@copy($src,$dst)) throw new RuntimeException('Could not copy '.$src);
    }

    private function copyTree(string $src,string $dst): void
    {
        if(!is_dir($src)) return;
        $this->mkdir($dst);
        $it=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach($it as $item){
            $target=$dst.DIRECTORY_SEPARATOR.$it->getSubPathName();
            if($item->isDir()) $this->mkdir($target);
            else $this->copyFile($item->getPathname(),$target);
        }
    }

    private function removeTree(string $dir): void
    {
        if(!is_dir($dir)) return;
        $it=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach($it as $item){
            $item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
