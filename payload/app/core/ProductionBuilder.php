<?php
declare(strict_types=1);

require_once __DIR__ . '/Markdown.php';
require_once __DIR__ . '/MetadataResolver.php';
require_once __DIR__ . '/BrainRepository.php';
require_once __DIR__ . '/ThemeResolver.php';
require_once __DIR__ . '/TheBrainMarkdownCompatibility.php';
require_once __DIR__ . '/content/ContentSource.php';
require_once __DIR__ . '/content/NoteSource.php';
require_once __DIR__ . '/content/MarkdownSource.php';
require_once __DIR__ . '/content/HtmlSource.php';
require_once __DIR__ . '/content/ContentSourceFactory.php';
require_once __DIR__ . '/ProjectConfig.php';
require_once __DIR__ . '/Publisher.php';
require_once __DIR__ . '/DeploymentBoundary.php';
require_once __DIR__ . '/MachineReadableBuilder.php';

require_once __DIR__.'/BuildRetention.php';
require_once __DIR__.'/WebsiteWorkspace.php';
final class ProductionBuilder
{
    private array $warnings=[];
    private array $workspaceGeneratedFiles=[];
    private BrainRepository $brain;
    private Publisher $publisher;
    private string $projectRoot;
    private array $site;
    private array $config;

    public function __construct(private string $engineRoot, private string $projectId)
    {
        $this->engineRoot=rtrim($engineRoot,DIRECTORY_SEPARATOR);
        $p=ProjectConfig::load($this->engineRoot,$this->projectId);
        $this->projectRoot=$p['root'];
        $this->site=$p['site'];
        $this->config=$p['config'];
        // The public URL determines the deployment prefix, independently of the
        // hosting filesystem folder. Apply it consistently to pages and assets.
        $publicUrl=trim((string)($this->config['base_url']??''));
        if ($publicUrl!=='' && filter_var($publicUrl,FILTER_VALIDATE_URL)) {
            $prefix=rtrim((string)(parse_url($publicUrl,PHP_URL_PATH)??''),'/');
            $this->site['base_path']=$prefix;
            $this->config['base_path']=$prefix;
        }
        $this->brain=new BrainRepository($this->projectRoot,$this->site);
        $this->publisher=new Publisher($this->projectRoot,$this->site,$this->engineRoot);
    }

    public function build(): array
    {
        WebsiteWorkspace::capture($this->projectRoot);
        $this->preflight();

        $dist=$this->projectRoot.DIRECTORY_SEPARATOR.'dist';
        $tmp=$this->projectRoot.DIRECTORY_SEPARATOR.'.dist-tmp-'.date('Ymd-His').'-'.bin2hex(random_bytes(2));
        $deploy=$tmp.DIRECTORY_SEPARATOR.'deploy';
        $public=$deploy.DIRECTORY_SEPARATOR.'public';
        $private=$deploy.DIRECTORY_SEPARATOR.'private';
        $this->mkdir($public); $this->mkdir($private);

        try {
            $themeId=(string)($this->site['publishing']['theme']??'default');
            $pages=array_values(array_filter($this->brain->allPages(),static fn(array $p):bool=>!empty($p['published'])));
            $this->publisher->trackAuthoredPageMoves($pages,$dist,$tmp);
            foreach($pages as $page){
                $url=(string)($page['url']??'/');
                $html=$this->capture($url);
                // Legacy/migrated document URLs are source paths only. Normalize them
                // at the production boundary as a final safety net, including links
                // embedded in authored HTML that bypass the Markdown link resolver.
                $html=$this->rewriteLegacyDocumentUrls($html);
                $html=$this->rewriteThemeMediaAliases($html,$themeId);
                if($this->formsEnabled()) $html=$this->prepareStaticFormHtml($html);
                $this->write($this->pageFile($public,$url),$html);
                $this->materializeRuntimeAssets($public,$html);
            }

            $this->publisher->saveAuthoredPageMoves();

            // RP Core: every production site gets a static 404 page.
            $notFoundHtml=$this->build404Html();
            $notFoundHtml=$this->rewriteThemeMediaAliases($notFoundHtml,$themeId);
            $this->write($public.'/404.html',$notFoundHtml);
            $this->materializeRuntimeAssets($public,$notFoundHtml);

            $this->write($public.'/robots.txt',$this->capture('/robots.txt'));
            $this->write($public.'/feed/index.xml',$this->capture('/feed/'));

            // All machine-readable output is rebuilt from the same publication-filtered canonical page set.
            $machine=new MachineReadableBuilder($this->brain,$this->site);
            foreach($machine->files() as $rel=>$data) $this->write($public.'/'.ltrim((string)$rel,'/'),(string)$data);

            // Project-owned static assets.
            foreach(['site-assets','images','media'] as $dir){
                $this->copyTree($this->projectRoot.'/'.$dir,$public.'/'.$dir);
            }

            // Migrated sites keep their existing static assets in the original
            // source tree. Treat that tree as read-only and copy only the
            // public asset directories into the generated build. Project-owned
            // assets above remain authoritative when the same relative file
            // exists in both places.
            $migrationSourceRoot=$this->migrationSourceRoot();
            if($migrationSourceRoot!==null){
                foreach(['site-assets','images','media'] as $dir){
                    $sourceDir=$migrationSourceRoot.DIRECTORY_SEPARATOR.$dir;
                    $targetDir=$public.DIRECTORY_SEPARATOR.$dir;
                    $this->copyTreeMissingOnly($sourceDir,$targetDir);
                }

                // Downloadable documents have one canonical public home: /documents/.
                // Preserve source mtimes so sitemap <lastmod> describes the document,
                // not the day RP happened to build the site.
                $migrationDocs=$migrationSourceRoot.DIRECTORY_SEPARATOR.'documents';
                if(is_dir($migrationDocs)){
                    $this->copyTreeMissingOnlyPreserveTimes($migrationDocs,$public.DIRECTORY_SEPARATOR.'documents');
                }
                $legacyDocs=$migrationSourceRoot.DIRECTORY_SEPARATOR.'site-assets'.DIRECTORY_SEPARATOR.'documents';
                if(is_dir($legacyDocs)){
                    $this->copyTreeMissingOnlyPreserveTimes($legacyDocs,$public.DIRECTORY_SEPARATOR.'documents');
                }
            }
            $projectDocs=$this->projectRoot.DIRECTORY_SEPARATOR.'documents';
            if(is_dir($projectDocs)){
                $this->copyTreeMissingOnlyPreserveTimes($projectDocs,$public.DIRECTORY_SEPARATOR.'documents');
            }
            $projectAssetDocs=$this->projectRoot.DIRECTORY_SEPARATOR.'site-assets'.DIRECTORY_SEPARATOR.'documents';
            if(is_dir($projectAssetDocs)){
                $this->copyTreeMissingOnlyPreserveTimes($projectAssetDocs,$public.DIRECTORY_SEPARATOR.'documents');
            }

            // site-assets/documents is a source convention, not a second public URL.
            // Keep the source untouched, but remove the duplicate from generated output.
            $duplicateAssetDocs=$public.DIRECTORY_SEPARATOR.'site-assets'.DIRECTORY_SEPARATOR.'documents';
            if(is_dir($duplicateAssetDocs)) $this->removeTreeStrict($duplicateAssetDocs);

            // Sitemaps describe the final public build, so generate them only after
            // all public assets/documents have been materialized.
            if($this->splitSitemapsEnabled()){
                $this->write($public.'/pages-sitemap.xml',$this->ensureSitemapStylesheetPi($this->capture('/pages-sitemap.xml')));
                $this->write($public.'/documents-sitemap.xml',$this->ensureSitemapStylesheetPi($this->buildDocumentsSitemapXml($public.'/documents')));
                $this->write($public.'/sitemap.xml',$this->ensureSitemapStylesheetPi($this->buildSitemapIndexXml()));
            }else{
                $this->write($public.'/sitemap.xml',$this->ensureSitemapStylesheetPi($this->capture('/sitemap.xml')));
            }
            $sitemapXsl=$this->engineRoot.'/app/assets/sitemap.xsl';
            if(is_file($sitemapXsl)) $this->write($public.'/sitemap.xsl',(string)file_get_contents($sitemapXsl));

            foreach(ProjectFavicon::files($this->engineRoot,$this->projectRoot) as $ext=>$file){
                $this->copyFile($file,$public.'/favicon.'.$ext);
            }
            $this->copyTree($this->engineRoot.'/app/assets',$public.'/_bwp/assets');

            // Generated pages use stable flat /_bwp/assets/* browser URLs.
            // The source tree is organized under app/assets/css and app/assets/js,
            // so materialize the flat deployment contract explicitly as well.
            $browserAssetMap=[
                'accessibility.css'=>'css/accessibility.css',
                'navigation-collapse.css'=>'css/navigation-collapse.css',
                'navigation-overflow.css'=>'css/navigation-overflow.css',
                'accessibility.js'=>'js/accessibility.js',
                'navigation-collapse.js'=>'js/navigation-collapse.js',
                'navigation-overflow.js'=>'js/navigation-overflow.js',
                'gallery.js'=>'js/gallery.js',
                'tables.js'=>'js/tables.js',
                'forms.js'=>'js/forms.js',
            ];
            foreach($browserAssetMap as $publicName=>$sourceRel){
                $src=$this->engineRoot.'/app/assets/'.$sourceRel;
                if(is_file($src)) $this->copyFile($src,$public.'/_bwp/assets/'.$publicName);
            }

            $this->copyTree($this->engineRoot.'/themes/'.$themeId.'/assets',$public.'/themes/'.$themeId.'/assets');
            $this->copyThemeMediaLibrary($themeId,$public);

            $forms=$this->formsEnabled();
            if($forms) $this->installFormsRuntime($public,$private);

            $this->writeRootHtaccess($public);
            $this->writeDeployReadme($deploy,$forms);

            $workspaceGenerated=WebsiteWorkspace::merge($this->projectRoot,$public,array_keys($this->workspaceGeneratedFiles));
            // Document sitemaps must reflect the merged final output.
            if($this->splitSitemapsEnabled()&&!WebsiteWorkspace::hasEdit($this->projectRoot,'documents-sitemap.xml')){
                $this->write($public.'/documents-sitemap.xml',$this->ensureSitemapStylesheetPi($this->buildDocumentsSitemapXml($public.'/documents')));
            }

            $manifest=[
                'bwp_production_schema'=>'1.0',
                'deployment_boundary'=>DeploymentBoundary::policy(),
                'project_id'=>$this->projectId,
                'site_name'=>(string)($this->site['name']??''),
                'built_at'=>date(DATE_ATOM),
                'published_pages'=>count($pages),
                'forms_runtime'=>$forms,
                'warnings'=>$this->warnings,
                'security'=>[
                    'private_outside_webroot'=>true,
                    'runtime_csrf_token'=>true,
                    'admin_idle_timeout_seconds'=>1800,
                    'admin_cookie_httponly'=>true,
                    'admin_cookie_samesite'=>'Strict',
                    'admin_cookie_secure_on_https'=>true,
                ],
                'excluded_by_architecture'=>[
                    'TheBrain export/raw data','BWP app/core authoring engine',
                    'builders and command files','runtime/php','project storage and backups',
                    'theme PHP templates/components'
                ],
            ];
            $this->write($deploy.'/production-manifest.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL);

            $this->validate($deploy,$public,$private,$forms);
            $capabilities=$this->validateBuildContract($public,$forms);

            $backup=null;
            if(is_dir($dist)){
                // Windows can keep the dist directory itself locked after Preview or
                // Local Production Test. Renaming the whole directory then fails with
                // ERROR_ACCESS_DENIED even though its files are readable. Preserve the
                // previous build by copying it to a unique backup instead. Activation
                // replaces dist contents in place, so the dist directory identity does
                // not have to change and open directory handles do not block Build.
                $backup=$this->projectRoot.DIRECTORY_SEPARATOR
                    .'.dist-previous-'.date('Ymd-His').'-'.bin2hex(random_bytes(2));
                $this->copyTree($dist,$backup);
            }

            try{
                $this->replaceTreeContents($tmp,$dist);
            }catch(Throwable $activateError){
                // Best-effort rollback from the complete backup. Never report success
                // unless the new deployment was fully activated and validated below.
                if($backup&&is_dir($backup)){
                    try{ $this->replaceTreeContents($backup,$dist); }catch(Throwable $ignored){}
                }
                throw new RuntimeException(
                    'Could not activate completed production build in place. '
                    .'Temporary build: '.$tmp.' | Target: '.$dist.' | '.$activateError->getMessage(),
                    0,
                    $activateError
                );
            }

            $activeDeploy=$dist.DIRECTORY_SEPARATOR.'deploy';
            $activePublic=$activeDeploy.DIRECTORY_SEPARATOR.'public';
            $activeIndex=$activePublic.DIRECTORY_SEPARATOR.'index.html';
            if(!is_file($activeIndex)){
                // A Build may never report success without a real static homepage.
                if($backup&&is_dir($backup)){
                    try{ $this->replaceTreeContents($backup,$dist); }catch(Throwable $ignored){}
                }
                throw new RuntimeException('Static production activation failed: public/index.html is missing. Previous dist was restored when available.');
            }

            $contract=[
                'schemaVersion'=>'1.0',
                'projectId'=>$this->projectId,
                'builtAt'=>date(DATE_ATOM),
                'staticPublicOutput'=>!$forms,
                'formsRuntime'=>$forms,
                'distRoot'=>$dist,
                'deployRoot'=>$activeDeploy,
                'publicRoot'=>$activePublic,
                'homeFile'=>$activeIndex,
                'publishedPages'=>count($pages),
                'canonicalSource'=>is_file($this->projectRoot.'/graph.json')?'graph.json':'brain/raw',
                'capabilities'=>$capabilities,
            ];
            $contractPath=$this->projectRoot.DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'rp'.DIRECTORY_SEPARATOR.'static-build.json';
            $this->write($contractPath,json_encode($contract,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL);

            WebsiteWorkspace::commit($this->projectRoot,$workspaceGenerated);
            BuildRetention::stamp($backup);
            $this->warnings=array_merge($this->warnings,BuildRetention::prune($this->projectRoot,2));

            // The activated build is already in dist. Remove this build's
            // temporary working directory; keep other work directories intact.
            $this->removeTree($tmp);
            if(is_dir($tmp)) $this->warnings[]='Could not remove temporary build directory: '.basename($tmp);

            return [
                'dist'=>$dist,
                'deploy'=>$activeDeploy,
                'public'=>$activePublic,
                'contract'=>$contractPath,
                'pages'=>count($pages),
                'forms'=>$forms,
                'warnings'=>$this->warnings,
                'backup'=>$backup
            ];
        } catch(Throwable $e){
            $this->removeTree($tmp);
            throw $e;
        }
    }

    /** Complete-by-contract: declared site capabilities may never disappear silently. */
    private function validateBuildContract(string $public,bool $forms): array
    {
        $bc=is_array($this->site['build_contract']??null)?$this->site['build_contract']:[];
        $required=is_array($bc['required_capabilities']??null)?$bc['required_capabilities']:[];
        $required=array_values(array_unique(array_filter(array_map(static fn($v)=>strtolower(trim((string)$v)),$required))));
        $htmlFiles=[]; $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public,FilesystemIterator::SKIP_DOTS));
        foreach($it as $f) if($f->isFile()&&strtolower($f->getExtension())==='html') $htmlFiles[]=$f->getPathname();
        $contains=static function(string $needle) use($htmlFiles):bool { foreach($htmlFiles as $f){$h=@file_get_contents($f);if(is_string($h)&&str_contains($h,$needle))return true;}return false; };
        $checks=[
            'pages'=>is_file($public.'/index.html'),
            'navigation'=>$contains('rhizome-panel'),
            'structured-pages'=>$contains('downloads-grid')||$contains('essay-list')||$contains('recent-updates__list'),
            'reader-reflections'=>$forms&&$contains('reader-reflections-form'),
            'discover'=>$contains('Explore another angle')||$contains('Continue exploring'),
            'search'=>is_file($public.'/search-index.json'),
            'api'=>is_file($public.'/api/index.json'),
            'sitemap'=>is_file($public.'/sitemap.xml'),
            'rss'=>is_file($public.'/feed/index.xml'),
            'json-ld'=>$contains('application/ld+json'),
            'llms'=>is_file($public.'/llms.txt')&&is_file($public.'/llms-full.txt'),
            'downloads'=>$contains('downloads-grid'),
            'media'=>is_dir($public.'/images')||is_dir($public.'/media')||is_dir($public.'/site-assets'),
            'generator-meta'=>$contains(MetadataSeoContract::GENERATOR_META),
        ];
        $result=[];
        foreach($required as $cap){
            $ok=(bool)($checks[$cap]??false); $result[$cap]=$ok?'built':'error';
            if(!$ok) throw new RuntimeException("Build contract failed: required capability '{$cap}' is missing from public output.");
        }
        return $result;
    }

    private function preflight(): void
    {
        if(!is_file($this->projectRoot.'/brain/raw/thoughts.json') && !is_file($this->projectRoot.'/graph.json')) throw new RuntimeException('No approved Brain snapshot or canonical graph.json found.');

        $baseUrl=trim((string)($this->site['base_url']??''));
        if($baseUrl===''){
            $this->warnings[]='base_url is empty; configure the final HTTPS public URL before final SEO deployment.';
        } elseif(!preg_match('~^https://[^/]+(?:/.*)?$~i',$baseUrl)){
            $this->warnings[]='base_url is not an HTTPS URL; production canonical/SEO output should use HTTPS.';
        }

        if($this->formsEnabled()){
            $file=$this->projectRoot.'/forms.php';
            if(!is_file($file)) throw new RuntimeException('Forms are enabled but forms.php is missing.');
            $cfg=require $file;
            if(!is_array($cfg)) throw new RuntimeException('forms.php did not return an array.');
            $recipient=trim((string)($cfg['recipient']??''));
            $from=trim((string)($cfg['from']??''));
            $hash=trim((string)($cfg['export']['password_hash']??''));
            if($recipient===''||str_ends_with(strtolower($recipient),'@example.com')) $this->warnings[]='Forms recipient is empty/example.';
            if($from===''||str_ends_with(strtolower($from),'@example.com')) $this->warnings[]='Forms from-address is empty/example.';
            if($hash==='') $this->warnings[]='CSV admin password_hash is empty.';

            $mail=is_array($cfg['mail']??null)?$cfg['mail']:[];
            $transport=strtolower(trim((string)($mail['transport']??'mail')));
            if($transport==='smtp'){
                if(trim((string)($mail['host']??''))==='') $this->warnings[]='SMTP host is empty.';
                if((int)($mail['port']??0)<1) $this->warnings[]='SMTP port is empty.';
                if(trim((string)($mail['username']??''))==='') $this->warnings[]='SMTP username is empty.';
                if((string)($mail['password']??'')==='') $this->warnings[]='SMTP password is empty.';
            }else{
                $this->warnings[]='PHP mail() transport selected; SMTP is recommended for production.';
            }
        }
    }

    private function formsEnabled(): bool
    {
        $f=is_array($this->site['forms']??null)?$this->site['forms']:[];
        return !empty($f['enabled'])&&strtolower(trim((string)($f['provider']??'')))==='php';
    }

    private function capture(string $uri): string
    {
        $oldUri=$_SERVER['REQUEST_URI']??null; $oldMethod=$_SERVER['REQUEST_METHOD']??null;
        $oldStatus=http_response_code();
        $_SERVER['REQUEST_URI']=$uri; $_SERVER['REQUEST_METHOD']='GET';
        http_response_code(200);
        ob_start();
        try{
            $this->publisher->dispatch();
            $status=http_response_code();
            $out=ob_get_clean();
            if(is_int($status) && $status>=400){
                throw new RuntimeException('HTTP '.$status.' while rendering '.$uri);
            }
        }catch(Throwable $e){
            if(ob_get_level()>0) ob_end_clean();
            throw new RuntimeException('Rendering failed for '.$uri.': '.$e->getMessage(),0,$e);
        }finally{
            if($oldUri===null) unset($_SERVER['REQUEST_URI']); else $_SERVER['REQUEST_URI']=$oldUri;
            if($oldMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$oldMethod;
            if(is_int($oldStatus) && $oldStatus>=100) http_response_code($oldStatus); else http_response_code(200);
        }
        return is_string($out)?$out:'';
    }

    private function pageFile(string $public,string $url): string
    {
        $path=trim(rawurldecode(parse_url($url,PHP_URL_PATH)?:'/'),'/');
        if($path==='') return $public.'/index.html';
        $parts=[];
        foreach(explode('/',$path) as $seg){
            if($seg===''||$seg==='.'||$seg==='..') continue;
            $parts[]=preg_replace('/[^A-Za-z0-9._~-]+/u','-',$seg)?:'page';
        }
        return $public.'/'.implode('/',$parts).'/index.html';
    }

    /**
     * Theme Media aliases can still appear in rendered HTML through the legacy
     * /_brain-media/<page>/<image> route. Convert those browser references to
     * the static Theme Media Library contract before runtime assets are
     * materialized.
     *
     * Example:
     *   /_brain-media/home/%40atlas/welcome
     * becomes:
     *   /theme-media/atlas/welcome.jpg
     */
    private function rewriteThemeMediaAliases(string $html,string $themeId): string
    {
        if($html===''||$themeId===''||!preg_match('/^[A-Za-z0-9._-]+$/',$themeId)) return $html;

        $manifestFile=$this->engineRoot.'/themes/'.$themeId.'/media/media-library.json';
        if(!is_file($manifestFile)) return $html;

        $manifest=json_decode((string)file_get_contents($manifestFile),true);
        if(!is_array($manifest)) throw new RuntimeException('Invalid Theme Media Library manifest: '.$manifestFile);

        $aliases=is_array($manifest['aliases']??null)?$manifest['aliases']:[];
        $map=[];
        foreach($aliases as $alias=>$entry){
            if(!is_array($entry)) continue;
            $aliasKey=strtolower(trim((string)$alias));
            $file=ltrim(str_replace('\\','/',trim((string)($entry['file']??''))),'/');
            if($aliasKey===''||$file===''||str_contains($file,'..')) continue;
            $src=$this->engineRoot.'/themes/'.$themeId.'/media/'.$file;
            if(!is_file($src)) continue;
            $map['@'.strtolower($themeId).'/'.$aliasKey]='/theme-media/'.$themeId.'/'.$file;
        }
        if(!$map) return $html;

        return preg_replace_callback(
            '~/_brain-media/[^"\'?#\s<>]+~i',
            static function(array $m) use($map): string {
                $path=(string)$m[0];
                $decoded=rawurldecode($path);
                foreach($map as $alias=>$target){
                    if(str_ends_with(strtolower($decoded),strtolower($alias))) return $target;
                }
                return $path;
            },
            $html
        ) ?? $html;
    }

    private function materializeRuntimeAssets(string $public,string $html): void
    {
        preg_match_all('~(?:src|href)=["\']([^"\']+)["\']~i',$html,$m);
        foreach(array_unique($m[1]??[]) as $url){
            $path=parse_url((string)$url,PHP_URL_PATH);
            if(!is_string($path)) continue;
            if(!str_starts_with($path,'/_brain-media/')&&!str_starts_with($path,'/_brain-download/')) continue;

            // Page images are optional. The asset preflight already reports a
            // missing image as a warning, so production rendering must not turn
            // the same condition back into a fatal build error. Downloads remain
            // strict because a published download link promises an actual file.
            if(str_starts_with($path,'/_brain-media/')){
                try{
                    $data=$this->capture($path);
                    $this->write($public.'/'.ltrim(rawurldecode($path),'/'),$data);
                }catch(Throwable $e){
                    $this->warnings[]='Optional image unavailable during build: '.rawurldecode($path).'. Page was published without this image.';
                }
                continue;
            }

            $this->write($public.'/'.ltrim(rawurldecode($path),'/'),$this->capture($path));
        }
    }

    private function prepareStaticFormHtml(string $html): string
    {
        if(!str_contains($html,'name="_csrf"')) return $html;

        // A preview/session CSRF token must never be baked into static production HTML.
        $html=preg_replace(
            '~(<input\b[^>]*\bname=["\']_csrf["\'][^>]*\bvalue=["\'])[^"\']*(["\'][^>]*>)~i',
            '$1$2',
            $html
        ) ?? $html;

        // Static/local-production preview must not depend on Apache .htaccess
        // rewrites. Point the form directly at the PHP runtime router; this also
        // works on Apache/IONOS production.
        $html=preg_replace(
            "~(<form\\b[^>]*\\baction=[\"'])/_bwp/forms/submit/?([\"'][^>]*>)~i",
            '$1/_bwp/forms/index.php?route=submit$2',
            $html
        ) ?? $html;

        $script='<script src="/_bwp/forms/csrf.js" defer></script>';
        if(!str_contains($html,'/_bwp/forms/csrf.js')){
            $html=str_ireplace('</body>',$script."\n".'</body>',$html);
        }
        return $html;
    }

    private function installFormsRuntime(string $public,string $private): void
    {
        $core=$this->engineRoot.'/app/forms/FormsCore.php';
        $cfg=$this->projectRoot.'/forms.php';
        if(!is_file($core)||!is_file($cfg)) throw new RuntimeException('Forms production runtime is incomplete.');

        $this->copyFile($core,$private.'/FormsCore.php');
        $this->copyFile($cfg,$private.'/forms.php');
        $this->write($private.'/.htaccess',"Require all denied\nDeny from all\n");
        // FormsCore receives deploy/ as its project root and therefore stores
        // submissions in deploy/private/forms. Create that exact directory here;
        // never create deploy/private/private/forms.
        $this->mkdir($private.'/forms');
        $this->write($private.'/forms/.htaccess',"Require all denied\nDeny from all\n");

        $handler=<<<'PHP'
<?php
declare(strict_types=1);

// Local Preview/Local Production use the generated deploy/public + deploy/private
// layout. Production hosting may place the private runtime anywhere outside the
// document root. Resolve that location without assuming provider directory names.
$deployRoot=dirname(__DIR__,3);

$envRoot=getenv('RP_FORMS_DEPLOY_ROOT');
if(is_string($envRoot)&&trim($envRoot)!==''){
    $deployRoot=rtrim(trim($envRoot),"\\/");
}else{
    $pathFile=__DIR__.'/runtime-path.php';
    if(is_file($pathFile)){
        $configured=require $pathFile;
        if(is_string($configured)&&trim($configured)!==''){
            $deployRoot=rtrim(trim($configured),"\\/");
        }
    }
}

$core=$deployRoot.'/private/FormsCore.php';
$cfgFile=$deployRoot.'/private/forms.php';
if(!is_file($core)||!is_file($cfgFile)){
    http_response_code(503);
    exit('Forms runtime is not configured. Set RP_FORMS_DEPLOY_ROOT or _bwp/forms/runtime-path.php.');
}
require_once $core;
$cfg=require $cfgFile;
if(!is_array($cfg)){http_response_code(500);exit('Invalid forms configuration.');}

$route=trim((string)($_GET['route']??''),'/');
if($route==='token'){
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, private');
    echo json_encode(['token'=>BwpFormsCore::token()],JSON_UNESCAPED_SLASHES);
    exit;
}
if($route==='submit') BwpFormsCore::handle($cfg,$deployRoot);
if($route==='admin') BwpFormsCore::admin($cfg,$deployRoot);
if($route==='export-login') BwpFormsCore::exportLogin($cfg);
if($route==='export') BwpFormsCore::exportCsv($cfg,$deployRoot);
if($route==='logout') BwpFormsCore::logout();

http_response_code(404); echo 'Not found.';
PHP;
        $this->write($public.'/_bwp/forms/index.php',$handler.PHP_EOL);

        $runtimePath=<<<'PHP'
<?php
declare(strict_types=1);

/*
 * Rhizome Publisher Forms — production private-runtime location.
 *
 * Local Preview / Local Production:
 *   Leave this blank. RP automatically uses deploy/private.
 *
 * Production hosting:
 *   Set this to the absolute server path of the RP DEPLOYMENT ROOT.
 *   That directory must contain:
 *       private/FormsCore.php
 *       private/forms.php
 *       private/forms/
 *
 * Example only:
 *   return '/home/account/rp-sites/example-site';
 *
 * Alternative for hosts that support environment variables:
 *   set RP_FORMS_DEPLOY_ROOT and leave this file blank.
 */
return '';
PHP;
        $this->write($public.'/_bwp/forms/runtime-path.php',$runtimePath.PHP_EOL);
        $this->write($public.'/_bwp/forms/.htaccess',
            "Options -Indexes\n"
            ."RewriteEngine On\n"
            ."RewriteRule ^(token|submit|admin|export-login|export|logout)/?$ index.php?route=$1 [L,QSA]\n"
            ."<Files \"runtime-path.php\">\nRequire all denied\n</Files>\n"
        );
        $csrfJs=<<<'JS'
(()=>{fetch('/_bwp/forms/index.php?route=token',{credentials:'same-origin',cache:'no-store'})
.then(r=>r.ok?r.json():Promise.reject())
.then(d=>{if(!d||!d.token)return;document.querySelectorAll('input[name="_csrf"]').forEach(i=>i.value=d.token);})
.catch(()=>{});})();
JS;
        $this->write($public.'/_bwp/forms/csrf.js',$csrfJs.PHP_EOL);

        // Success is deliberately static in production: no BWP authoring runtime required.
        $themeId=rawurlencode((string)($this->site['publishing']['theme']??'default'));
        $siteName=htmlspecialchars((string)($this->site['name']??''),ENT_QUOTES,'UTF-8');
        $success='<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'.MetadataSeoContract::GENERATOR_META.'<meta name="robots" content="noindex,nofollow"><title>Bedankt · '.$siteName.'</title><link rel="stylesheet" href="/themes/'.$themeId.'/assets/css/site.css"></head><body><main class="bbb-page bwp-form-success"><section class="bwp-form-success-card"><p class="bwp-form-success-kicker">Formulier</p><h1>Bedankt</h1><p>Je gegevens zijn ontvangen.</p><p><a class="bwp-form-success-home" href="/">Terug naar de website</a></p></section></main></body></html>';
        $this->write($public.'/_bwp/forms/success/index.html',HtmlSourceLayout::format($success));
    }

    private function ensureSitemapStylesheetPi(string $xml): string
    {
        $pi='<?xml-stylesheet type="text/xsl" href="/sitemap.xsl"?>';
        // Remove any existing sitemap stylesheet PI first, so Build produces one
        // deterministic declaration immediately after the XML declaration.
        $xml=preg_replace('/<\?xml-stylesheet\s+[^?]*href=["\']\/sitemap\.xsl["\'][^?]*\?>\s*/i','',$xml) ?? $xml;
        $xml=ltrim($xml,"\xEF\xBB\xBF\r\n\t " );
        if(preg_match('/^<\?xml\s+[^?]*\?>/i',$xml,$m)){
            $decl=$m[0];
            $rest=ltrim(substr($xml,strlen($decl)),"\r\n");
            return $decl."\n".$pi."\n".$rest;
        }
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n".$pi."\n".$xml;
    }


    private function buildDocumentsSitemapXml(string $documentsRoot): string
    {
        $basePath=rtrim((string)($this->config['base_path']??''),'/');
        $siteUrl=rtrim((string)($this->config['site_url']??$this->config['url']??''),'/');
        if($siteUrl==='') $siteUrl='https://wideopenwindows.be';
        $files=[];
        if(is_dir($documentsRoot)){
            $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($documentsRoot,FilesystemIterator::SKIP_DOTS));
            foreach($it as $file){
                if(!$file->isFile()) continue;
                $rel=str_replace('\\','/',substr($file->getPathname(),strlen($documentsRoot)+1));
                // Work-in-progress files may be downloadable when linked explicitly,
                // but they are not advertised to search engines via the sitemap.
                $segments=array_map('strtolower',explode('/',$rel));
                if(in_array('inprogress',$segments,true)) continue;
                $files[$rel]=$file->getMTime();
            }
        }
        ksort($files,SORT_NATURAL|SORT_FLAG_CASE);
        $xml="<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml.="<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach($files as $rel=>$mtime){
            $encoded=implode('/',array_map('rawurlencode',explode('/',$rel)));
            $loc=$siteUrl.($basePath?:'').'/documents/'.$encoded;
            $xml.="  <url>\n";
            $xml.='    <loc>'.htmlspecialchars($loc,ENT_XML1|ENT_QUOTES,'UTF-8')."</loc>\n";
            $xml.='    <lastmod>'.gmdate('Y-m-d',(int)$mtime)."</lastmod>\n";
            $xml.="  </url>\n";
        }
        $xml.="</urlset>\n";
        return $xml;
    }

    private function buildSitemapIndexXml(): string
    {
        $basePath=rtrim((string)($this->config['base_path']??''),'/');
        $siteUrl=rtrim((string)($this->config['site_url']??$this->config['url']??''),'/');
        if($siteUrl==='') $siteUrl='https://wideopenwindows.be';
        $xml="<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml.="<?xml-stylesheet type=\"text/xsl\" href=\"/sitemap.xsl\"?>\n";
        $xml.="<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach(['pages-sitemap.xml','documents-sitemap.xml'] as $name){
            $loc=$siteUrl.($basePath?:'').'/'.$name;
            $xml.="  <sitemap>\n";
            $xml.='    <loc>'.htmlspecialchars($loc,ENT_XML1|ENT_QUOTES,'UTF-8')."</loc>\n";
            $xml.="  </sitemap>\n";
        }
        $xml.="</sitemapindex>\n";
        return $xml;
    }

    private function splitSitemapsEnabled(): bool
    {
        $seo=is_array($this->config['seo']??null)?$this->config['seo']:[];
        $mode=strtolower(trim((string)($seo['sitemap_mode']??'')));
        if($mode==='split') return true;
        if($mode==='single') return false;
        $migration=is_array($this->config['migration']??null)?$this->config['migration']:[];
        return strtoupper(trim((string)($migration['adapter']??'')))==='WOW';
    }

    private function rewriteLegacyDocumentUrls(string $html): string
    {
        // Canonical production location is /documents/. This catches root-relative,
        // ordinary relative and absolute same-site legacy URLs in href/src attributes
        // without touching non-document site-assets such as CSS, JS or images.
        return preg_replace_callback(
            '~(?P<prefix>(?:https?://[^\s\"\'<>]+)?/|(?<![A-Za-z0-9._-]))site-assets/documents/~i',
            static function(array $m): string {
                $prefix=(string)($m['prefix'] ?? '');
                if($prefix!=='' && preg_match('~^https?://~i',$prefix)){
                    return rtrim($prefix,'/').'/documents/';
                }
                if($prefix==='/') return '/documents/';
                return $prefix.'documents/';
            },
            $html
        ) ?? $html;
    }

    private function build404Html(): string
    {
        // Prefer the active Publisher/theme's own not-found rendering.
        $oldUri=$_SERVER['REQUEST_URI']??null;
        $oldMethod=$_SERVER['REQUEST_METHOD']??null;
        $oldStatus=http_response_code();
        $_SERVER['REQUEST_URI']='/__rp_404__';
        $_SERVER['REQUEST_METHOD']='GET';
        http_response_code(200);
        ob_start();
        try{
            $this->publisher->dispatch();
            $html=ob_get_clean();
        }catch(Throwable $e){
            if(ob_get_level()>0) ob_end_clean();
            $html='';
        }finally{
            if($oldUri===null) unset($_SERVER['REQUEST_URI']); else $_SERVER['REQUEST_URI']=$oldUri;
            if($oldMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$oldMethod;
            if(is_int($oldStatus)&&$oldStatus>=100) http_response_code($oldStatus); else http_response_code(200);
        }

        if(is_string($html)&&stripos($html,'<html')!==false) return $html;

        $siteName=htmlspecialchars((string)($this->site['name']??'Website'),ENT_QUOTES,'UTF-8');
        return HtmlSourceLayout::format('<!doctype html><html lang="en"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .MetadataSeoContract::GENERATOR_META.'<meta name="robots" content="noindex,follow"><title>Page not found · '.$siteName.'</title>'
            .'</head><body><main><h1>Page not found</h1><p>The page you requested could not be found.</p>'
            .'<p><a href="/">Return to '.$siteName.'</a></p></main></body></html>');
    }

    private function writeRootHtaccess(string $public): void
    {
        $ht=<<<'HT'
Options -Indexes
DirectoryIndex index.html index.php index.xml index.json
ErrorDocument 404 /404.html

<FilesMatch "(^\.|\.bak$|\.backup|\.ndjson$|project\.json$|forms\.php$)">
  Require all denied
</FilesMatch>
HT;

        // Optional reviewed, project-specific Apache rules preserved by migration.
        // RP Core stays generic; migrated redirects/headers/caching live with project data.
        $legacy=$this->projectRoot.'/migration/apache-public.conf';
        if(is_file($legacy)){
            $extra=trim((string)file_get_contents($legacy));
            if($extra!==''){
                $ht.=PHP_EOL.PHP_EOL
                    ."# Migrated project server rules (reviewed/preserved by RP)".PHP_EOL
                    .$extra.PHP_EOL;
            }
        }

        $this->write($public.'/.htaccess',$ht.PHP_EOL);
    }

    private function writeDeployReadme(string $deploy,bool $forms): void
    {
        $t="BWP PRODUCTION DEPLOYMENT\n=========================\n\n";
        $t.="BWP and TheBrain stay local. Upload only this deployment output.\n\n";
        $t.="Recommended layout:\n  deploy/public/   <- domain/subdomain document root\n  deploy/private/  <- sibling outside the public document root\n\n";
        if($forms){
            $t.="PHP forms are enabled. Keep public and private as siblings exactly as packaged.\n";
            $t.="Point the IONOS document root to deploy/public, never to deploy/.\n";
            $t.="Registrations Admin sessions expire after 30 minutes of inactivity.\n";
            $t.="Admin cookies are HttpOnly + SameSite=Strict and Secure on HTTPS.\n\n";
        }
        $t.="Never upload the local BWP project, Brain export, runtime or backups.\n";
        $this->write($deploy.'/DEPLOY-README.txt',$t);
    }

    private function validate(string $deploy,string $public,string $private,bool $forms): void
    {
        $requiredPublic=[
            'index.html','404.html','sitemap.xml','robots.txt','.htaccess',
            'llms.txt','llms-full.txt',
            'api/index.json','api/pages/index.json','api/data/index.json','api/health/index.json',
            'data/semantic.json','search-index.json'
        ];
        // Split sitemap files only belong to projects that explicitly use the
        // split sitemap contract (or legacy WOW migration mode). A normal
        // single-sitemap project must not fail production validation because
        // pages-sitemap.xml/documents-sitemap.xml intentionally do not exist.
        if($this->splitSitemapsEnabled()){
            $requiredPublic[]='pages-sitemap.xml';
            $requiredPublic[]='documents-sitemap.xml';
        }
        foreach($requiredPublic as $r){
            if(!is_file($public.'/'.$r)) throw new RuntimeException('Production validation failed: missing public/'.$r);
        }
        // A static build is only valid when every root-relative browser asset
        // referenced by generated HTML exists in the deployment tree. Preview can
        // dynamically serve aliases that do not exist on a static host, so this
        // check prevents a false PASS that only appears after staging/publish.
        $missingRefs=[];
        foreach($this->filesUnder($public) as $htmlFile){
            if(strtolower(pathinfo($htmlFile,PATHINFO_EXTENSION))!=='html') continue;
            $html=(string)@file_get_contents($htmlFile);
            if($html==='') continue;
            preg_match_all('~(?:src|href)=["\'](/[^"\'#?]+)~i',$html,$m);
            foreach(array_unique($m[1]??[]) as $ref){
                $path=rawurldecode((string)parse_url($ref,PHP_URL_PATH));
                if($path===''||$path==='/'||!str_starts_with($path,'/_bwp/assets/')) continue;
                $candidate=$public.'/'.$this->staticReferencePath($path);
                if(is_file($candidate)) continue;
                if(is_dir($candidate) && is_file(rtrim($candidate,"/\\").'/index.html')) continue;
                $missingRefs[$ref]=true;
            }
        }
        if($missingRefs){
            $refs=array_slice(array_keys($missingRefs),0,20);
            throw new RuntimeException("Static production validation failed: missing browser assets/targets:
 - ".implode("
 - ",$refs));
        }

        // Security boundary: development/source-control artifacts must never enter deploy/public.
        foreach($this->filesUnder($public) as $candidate){
            $rel=str_replace('\\','/',substr($candidate,strlen($public)+1));
            $segments=explode('/',$rel);
            foreach($segments as $seg){
                $low=strtolower($seg);
                if(in_array($low,['.git','.svn','.hg'],true) || str_ends_with($low,'.bak') || str_contains($low,'.backup')){
                    throw new RuntimeException('Production security validation failed: forbidden artifact '.$rel);
                }
            }
        }

        $boundaryErrors=DeploymentBoundary::validate($deploy,$forms);
        if($boundaryErrors){
            throw new RuntimeException("Deployment boundary validation failed:
 - ".implode("
 - ",$boundaryErrors));
        }
        if($forms){
            foreach([$public.'/_bwp/forms/index.php',$public.'/_bwp/forms/.htaccess',$public.'/_bwp/forms/csrf.js',$private.'/FormsCore.php',$private.'/forms.php',$private.'/forms/.htaccess'] as $r){
                if(!is_file($r)) throw new RuntimeException('Forms production validation failed: missing '.$r);
            }
            if(is_dir($private.'/private')){
                throw new RuntimeException('Forms production validation failed: obsolete private/private directory exists.');
            }
        }
    }

    private function staticReferencePath(string $path): string
    {
        $clean=trim($path,'/');
        if($clean==='') return 'index.html';
        // Extensionless/site URLs are directory-style static pages.
        if(pathinfo($clean,PATHINFO_EXTENSION)==='') return $clean.'/index.html';
        return $clean;
    }

    private function filesUnder(string $root): array
    {
        if(!is_dir($root)) return [];
        $o=[];$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
        foreach($it as $f) if($f->isFile()) $o[]=$f->getPathname();
        return $o;
    }

    /**
     * Return the configured migrated source root when it is a usable directory.
     * The source is read-only during Build.
     */
    private function migrationSourceRoot(): ?string
    {
        $migration=is_array($this->config['migration']??null)?$this->config['migration']:[];
        $root=trim((string)($migration['sourceRoot']??''));
        if($root==='') return null;
        $root=rtrim($root,"\\/");
        return is_dir($root)?$root:null;
    }

    /**
     * Copy a source tree without overwriting files already materialized in the
     * build. This lets project-owned assets take precedence over migrated ones.
     */
    private function copyTreeMissingOnly(string $src,string $dst): void
    {
        if(!is_dir($src)) return;
        $this->mkdir($dst);
        $it=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach($it as $item){
            $target=$dst.DIRECTORY_SEPARATOR.$it->getSubPathName();
            if($item->isDir()){
                $this->mkdir($target);
                continue;
            }
            if(!is_file($target)) $this->copyFile($item->getPathname(),$target);
        }
    }

    /**
     * Copy a tree without overwriting existing public files and preserve each
     * source file's modification time. Used for downloadable documents so
     * sitemap lastmod remains meaningful after a Build.
     */
    private function copyTreeMissingOnlyPreserveTimes(string $src,string $dst): void
    {
        if(!is_dir($src)) return;
        $this->mkdir($dst);
        $it=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach($it as $item){
            $target=$dst.DIRECTORY_SEPARATOR.$it->getSubPathName();
            if($item->isDir()){
                $this->mkdir($target);
                continue;
            }
            if(is_file($target)) continue;
            $this->copyFile($item->getPathname(),$target);
            $mtime=$item->getMTime();
            if($mtime>0 && !@touch($target,$mtime,$mtime)){
                $this->warnings[]='Could not preserve document modification time: '.$target;
            }
        }
    }

    private function mkdir(string $d): void
    {
        if(!is_dir($d)&&!@mkdir($d,0775,true)&&!is_dir($d)) throw new RuntimeException('Could not create '.$d);
    }

    private function write(string $f,string $data): void
    {
        $this->workspaceGeneratedFiles[$f]=true;
        $this->mkdir(dirname($f));
        if(file_put_contents($f,$data,LOCK_EX)===false) throw new RuntimeException('Could not write '.$f);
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
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
        foreach($it as $item){
            $target=$dst.DIRECTORY_SEPARATOR.$it->getSubPathName();
            if($item->isDir()) $this->mkdir($target); else $this->copyFile($item->getPathname(),$target);
        }
    }

    /**
     * RP 0.9 — Theme Media Library contract.
     * Only files declared by the active theme's media/media-library.json are
     * published. Browser paths are stable: /theme-media/<theme>/<file>.
     */
    private function copyThemeMediaLibrary(string $themeId,string $public): void
    {
        if($themeId===''||!preg_match('/^[A-Za-z0-9._-]+$/',$themeId)){
            throw new RuntimeException('Invalid active theme id for Theme Media Library.');
        }

        $themeRoot=$this->engineRoot.'/themes/'.$themeId;
        $manifestFile=$themeRoot.'/media/media-library.json';
        if(!is_file($manifestFile)) return;

        $raw=(string)file_get_contents($manifestFile);
        $manifest=json_decode($raw,true);
        if(!is_array($manifest)) throw new RuntimeException('Invalid Theme Media Library manifest: '.$manifestFile);

        $aliases=is_array($manifest['aliases']??null)?$manifest['aliases']:[];
        foreach($aliases as $alias=>$entry){
            if(!is_array($entry)) continue;
            $file=ltrim(str_replace('\\','/',trim((string)($entry['file']??''))),'/');
            if($file===''||str_contains($file,'..')) throw new RuntimeException('Unsafe Theme Media Library file for @'.$themeId.'/'.$alias.'.');
            $src=$themeRoot.'/media/'.$file;
            if(!is_file($src)) continue; // Library slots may be declared before artwork is supplied.
            $this->copyFile($src,$public.'/theme-media/'.$themeId.'/'.$file);
        }
    }

    private function replaceTreeContents(string $source,string $target): void
    {
        if(!is_dir($source)) throw new RuntimeException('Activation source directory is missing: '.$source);
        $this->mkdir($target);

        // Remove contents, not the target directory itself. This is deliberately
        // friendlier to Windows when another process still holds a directory handle.
        $entries=@scandir($target);
        if(!is_array($entries)) throw new RuntimeException('Could not read activation target: '.$target);
        foreach($entries as $entry){
            if($entry==='.'||$entry==='..') continue;
            $path=$target.DIRECTORY_SEPARATOR.$entry;
            if(is_dir($path) && !is_link($path)){
                $this->removeTreeStrict($path);
            }else{
                if(!@unlink($path) && file_exists($path)){
                    $last=error_get_last();
                    $detail=is_array($last)&&isset($last['message'])?(string)$last['message']:'unknown filesystem error';
                    throw new RuntimeException('Could not replace locked build file: '.$path.' | '.$detail);
                }
            }
        }

        $this->copyTree($source,$target);
    }

    private function removeTreeStrict(string $dir): void
    {
        if(!is_dir($dir)) return;
        $it=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach($it as $i){
            $path=$i->getPathname();
            if($i->isDir() && !$i->isLink()){
                if(!@rmdir($path) && is_dir($path)){
                    throw new RuntimeException('Could not replace locked build directory: '.$path);
                }
            }else{
                if(!@unlink($path) && file_exists($path)){
                    throw new RuntimeException('Could not replace locked build file: '.$path);
                }
            }
        }
        if(!@rmdir($dir) && is_dir($dir)){
            throw new RuntimeException('Could not replace locked build directory: '.$dir);
        }
    }

    private function removeTree(string $dir): void
    {
        if(!is_dir($dir)) return;
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $i){$i->isDir()?@rmdir($i->getPathname()):@unlink($i->getPathname());}
        @rmdir($dir);
    }
}
