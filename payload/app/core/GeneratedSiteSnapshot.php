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

final class GeneratedSiteSnapshot
{
    private string $projectRoot;
    private string $siteRoot;
    private array $site;
    private BrainRepository $brain;
    private Publisher $publisher;

    public function __construct(private string $engineRoot, private string $projectId)
    {
        $this->engineRoot=rtrim($engineRoot,DIRECTORY_SEPARATOR);
        $project=ProjectConfig::load($this->engineRoot,$projectId);
        $this->projectRoot=$project['root'];
        $this->site=$project['site'];
        $this->siteRoot=$this->projectRoot.DIRECTORY_SEPARATOR.'site';

        if(ProjectConfig::workflow($project['config'])!=='editable-site'){
            throw new RuntimeException('Generated editable snapshot requires Editable Site workflow.');
        }

        if(!is_file($this->projectRoot.'/brain/raw/thoughts.json')){
            throw new RuntimeException('No approved Brain snapshot. Run Update from TheBrain first.');
        }

        $this->brain=new BrainRepository($this->projectRoot,$this->site);
        $this->publisher=new Publisher($this->projectRoot,$this->site,$this->engineRoot,formatHtml:false);
    }

    public function build(): array
    {
        $target=$this->siteRoot.'/_bwp/generated/public';
        $tmp=$this->siteRoot.'/_bwp/.generated-tmp-'.date('Ymd-His').'-'.bin2hex(random_bytes(2));
        $public=$tmp.'/public';

        $this->mkdir($public);

        try{
            $pages=array_values(array_filter(
                $this->brain->allPages(),
                static fn(array $page):bool=>!empty($page['published'])
            ));

            foreach($pages as $page){
                $url=(string)($page['url']??'/');
                $html=$this->capture($url);
                $html=HtmlSourceLayout::format($this->injectUserAssets($html));
                $this->write($this->pageFile($public,$url),$html);
                $this->materializeRuntimeAssets($public,$html);
            }

            $this->write($public.'/sitemap.xml',$this->capture('/sitemap.xml'));
            if (($this->site['site_search']??false)===true) {
                $this->write($public.'/search-index.json',$this->capture('/search-index.json'));
            }
            $this->write($public.'/robots.txt',$this->capture('/robots.txt'));
            $this->write($public.'/feed/index.xml',$this->capture('/feed/'));

            foreach(['site-assets','images','media'] as $dir){
                $this->copyTree($this->projectRoot.'/'.$dir,$public.'/'.$dir);
            }
            $this->copyTree($this->engineRoot.'/app/assets',$public.'/_bwp/assets');

            $themeId=(string)($this->site['publishing']['theme']??'default');
            $this->copyTree(
                $this->engineRoot.'/themes/'.$themeId.'/assets',
                $public.'/themes/'.$themeId.'/assets'
            );

            $meta=[
                'schema'=>'1.0',
                'project_id'=>$this->projectId,
                'generated_at'=>date(DATE_ATOM),
                'pages'=>count($pages),
                'source'=>'Brain + active BWP theme',
                'editable_overlay'=>[
                    '/assets/css/custom.css',
                    '/assets/js/custom.js',
                    '/theme/<active-theme>/assets/*',
                ],
            ];
            $this->write($tmp.'/snapshot.json',json_encode(
                $meta,
                JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE
            ).PHP_EOL);

            $generatedRoot=$this->siteRoot.'/_bwp/generated';
            $backup=null;
            if(is_dir($generatedRoot)){
                $backup=$this->siteRoot.'/_bwp/.generated-backup-'.date('Ymd-His');
                if(!@rename($generatedRoot,$backup)){
                    throw new RuntimeException('Could not preserve the previous generated editable snapshot.');
                }
            }
            if(!@rename($tmp,$generatedRoot)){
                if($backup&&is_dir($backup)) @rename($backup,$generatedRoot);
                throw new RuntimeException('Could not activate the new generated editable snapshot.');
            }

            return [
                'pages'=>count($pages),
                'public'=>$generatedRoot.'/public',
                'backup'=>$backup,
            ];
        }catch(Throwable $e){
            $this->removeTree($tmp);
            throw $e;
        }
    }

    private function capture(string $uri): string
    {
        $oldUri=$_SERVER['REQUEST_URI']??null;
        $oldMethod=$_SERVER['REQUEST_METHOD']??null;
        $_SERVER['REQUEST_URI']=$uri;
        $_SERVER['REQUEST_METHOD']='GET';

        ob_start();
        try{
            $this->publisher->dispatch();
            $out=ob_get_clean();
        }catch(Throwable $e){
            ob_end_clean();
            throw new RuntimeException('Editable snapshot rendering failed for '.$uri.': '.$e->getMessage(),0,$e);
        }finally{
            if($oldUri===null) unset($_SERVER['REQUEST_URI']); else $_SERVER['REQUEST_URI']=$oldUri;
            if($oldMethod===null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD']=$oldMethod;
        }
        return is_string($out)?$out:'';
    }

    private function injectUserAssets(string $html): string
    {
        $css='<link rel="stylesheet" href="/assets/css/custom.css" data-bwp-editable-overlay="css">';
        $js='<script src="/assets/js/custom.js" defer data-bwp-editable-overlay="js"></script>';

        if(!str_contains($html,'data-bwp-editable-overlay="css"')){
            $html=str_ireplace('</head>',$css.'</head>',$html);
        }
        if(!str_contains($html,'data-bwp-editable-overlay="js"')){
            $html=str_ireplace('</body>',$js."\n".'</body>',$html);
        }
        return $html;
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

    private function materializeRuntimeAssets(string $public,string $html): void
    {
        preg_match_all('~(?:src|href)=["\']([^"\']+)["\']~i',$html,$m);
        foreach(array_unique($m[1]??[]) as $url){
            $path=parse_url((string)$url,PHP_URL_PATH);
            if(!is_string($path)) continue;
            if(!str_starts_with($path,'/_brain-media/')&&!str_starts_with($path,'/_brain-download/')) continue;
            $this->write($public.'/'.ltrim(rawurldecode($path),'/'),$this->capture($path));
        }
    }

    private function write(string $file,string $content): void
    {
        $this->mkdir(dirname($file));
        if(@file_put_contents($file,$content,LOCK_EX)===false){
            throw new RuntimeException('Could not write generated editable snapshot file: '.$file);
        }
    }

    private function copyTree(string $from,string $to): void
    {
        if(!is_dir($from)) return;
        $this->mkdir($to);

        $it=new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach($it as $item){
            $target=$to.DIRECTORY_SEPARATOR.$it->getSubPathName();
            if($item->isDir()){
                $this->mkdir($target);
            }else{
                $this->mkdir(dirname($target));
                if(!@copy($item->getPathname(),$target)){
                    throw new RuntimeException('Could not copy generated snapshot asset: '.$it->getSubPathName());
                }
            }
        }
    }

    private function mkdir(string $dir): void
    {
        if(!is_dir($dir)&&!@mkdir($dir,0775,true)&&!is_dir($dir)){
            throw new RuntimeException('Could not create generated editable snapshot directory.');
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
