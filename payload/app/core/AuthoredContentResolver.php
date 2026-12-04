<?php
declare(strict_types=1);

/**
 * RP 1.0 authored-content overlay.
 *
 * A configured read-only migration source may contain user-maintained HTML.
 * Build reads that HTML on every render; it never writes to the source tree.
 * Explicit RP content markers win. Legacy .page-content extraction is retained
 * as a migration fallback.
 */
final class AuthoredContentResolver
{
    private array $project=[];
    private ?string $sourceRoot=null;
    private array $previousRoutes=[];
    private array $currentRoutes=[];
    private array $carriedRoutes=[];
    private ?string $sourceRoutesFile=null;

    public function __construct(private string $projectRoot)
    {
        $file=rtrim($projectRoot,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'project.json';
        if(!is_file($file)) return;
        try{
            $raw=(string)file_get_contents($file);
            $raw=preg_replace('/^\xEF\xBB\xBF/','',$raw) ?? $raw;
            $cfg=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            if(!is_array($cfg)) return;
            $this->project=$cfg;
            $migration=is_array($cfg['migration']??null)?$cfg['migration']:[];
            if(empty($migration['sourceReadOnly'])) return;
            $root=rtrim(str_replace('\\','/',trim((string)($migration['sourceRoot']??''))),'/');
            if($root!=='' && is_dir($root)) $this->sourceRoot=$root;
        }catch(Throwable){
            $this->project=[];
        }
    }

    private function wow3HtmlSource(): bool
    {
        if (isset($this->project['authored_content']['mode'])) return $this->project['authored_content']['mode']==='html';
        return strcasecmp((string)($this->project['project_id']??''),'WOW3')===0;
    }

    public function sourceRoot(): ?string { return $this->sourceRoot; }

    public function trackPageMoves(array $pages, string $previousDist, string $nextDist): void
    {
        if ($this->sourceRoot===null || !$this->wow3HtmlSource()) return;
        $this->sourceRoutesFile=$nextDist.'/authored-source-routes.json';

        foreach ($pages as $page) {
            $route=$this->relativeSourceFile((string)($page['url']??''));
            if ($route!==null) $this->currentRoutes[strtolower($route)]=true;
        }

        $snapshot=$this->readJson($previousDist.'/authored-source-routes.json');
        if (($snapshot['sourceRoot']??null)===$this->sourceRoot) {
            $this->previousRoutes=$snapshot['routes']??[];
        }
        $index=$this->readJson($previousDist.'/deploy/public/api/pages/index.json');
        foreach (($index['data']??[]) as $record) {
            $id=(string)($record['id']??'');
            if ($id!=='' && !isset($this->previousRoutes[$id])) {
                $this->previousRoutes[$id]=(string)($record['url']??'');
            }
        }
    }

    public function savePageMoves(): void
    {
        if ($this->sourceRoutesFile===null) return;
        $json=json_encode([
            'sourceRoot'=>$this->sourceRoot,
            'routes'=>$this->carriedRoutes,
        ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if (file_put_contents($this->sourceRoutesFile,$json,LOCK_EX)===false) {
            throw new RuntimeException('Could not save authored HTML source routes.');
        }
    }

    private function readJson(string $file): array
    {
        if (!is_file($file)) return [];
        $data=json_decode((string)file_get_contents($file),true);
        return is_array($data)?$data:[];
    }

    public function resolve(array $page): ?string
    {
        $file=$this->sourceFileForUrl((string)($page['url']??''));
        $id=(string)($page['id']??'');
        $oldUrl=(string)($this->previousRoutes[$id]??'');
        $oldRoute=$this->relativeSourceFile($oldUrl);
        if ($oldRoute!==null && !isset($this->currentRoutes[strtolower($oldRoute)])) {
            $oldFile=$this->sourceFileForUrl($oldUrl);
            $oldBody=$this->markedBody($oldFile);
            if ($oldBody!==null && $oldBody!=='') {
                if ($file===null) {
                    $this->carriedRoutes[$id]=$oldUrl;
                    $file=$oldFile;
                } elseif (($newBody=$this->markedBody($file))===null
                    || $this->hashContent($newBody)!==$this->hashContent($oldBody)) {
                    throw new RuntimeException('Authored HTML exists at both '.$oldUrl.' and '.$page['url'].'. Reconcile the two source files before building.');
                }
            }
        }
        if($this->wow3HtmlSource()) {
            $reportFile=$this->projectRoot.'/AUTHORED-HTML-REPORT.json';
            $report=[];
            if(is_file($reportFile)) $report=json_decode((string)file_get_contents($reportFile),true) ?: [];
            $path=trim((string)(parse_url((string)($page['url']??''),PHP_URL_PATH)??''),'/');
            $root=rtrim(str_replace('\\','/',(string)($this->project['migration']['sourceRoot']??'')),'/');
            $report[(string)($page['url']??'')]=[
                'expectedFile'=>$root.($path===''?'/index.html':'/'.$path.'/index.html'),
                'found'=>$file!==null,
                'markers'=>$file!==null && str_contains((string)file_get_contents($file),'RP:CONTENT-START'),
                'checkedAt'=>date(DATE_ATOM)
            ];
            file_put_contents($reportFile,json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
        }
        if($file===null) return null;
        $html=(string)file_get_contents($file);
        if($html==='') return null;

        if(preg_match('~<!--\s*RP:CONTENT-START\s*-->(.*?)<!--\s*RP:CONTENT-END\s*-->~is',$html,$mm)){
            $content=trim((string)$mm[1]);
            if($content==='') throw new RuntimeException('RP authored content section is empty: '.$file);

            $baseline=$this->baselineForPage($page);
            if($baseline!==null){
                $current=$this->hashContent($content);
                $known=$baseline['editableHash']??null;
                if($current===$known && !$this->wow3HtmlSource()) return null;
            }
            return self::cleanMarkedContent($content);
        }

        if(!preg_match('~<div\b[^>]*class=["\'][^"\']*\bpage-content\b[^"\']*["\'][^>]*data-reading-content[^>]*>~i',$html,$m,PREG_OFFSET_CAPTURE)){
            return null;
        }
        $start=$m[0][1]+strlen($m[0][0]);
        $tail=substr($html,$start);
        $ends=[];
        foreach([
            '~<aside\b[^>]*class=["\'][^"\']*\bwow-discover\b~i',
            '~<section\b[^>]*class=["\'][^"\']*\breader-reflections\b~i',
        ] as $pattern){
            if(preg_match($pattern,$tail,$em,PREG_OFFSET_CAPTURE)) $ends[]=$em[0][1];
        }
        if(!$ends) return null;
        $content=trim(substr($tail,0,min($ends)));

        $structured=[];
        foreach([
            '~<div\b[^>]*class=["\'][^"\']*\bessay-index\b~i',
            '~<section\b[^>]*class=["\'][^"\']*\brp-structured-page\b~i',
            '~<div\b[^>]*class=["\'][^"\']*\brp-structured-page\b~i',
        ] as $pattern){
            if(preg_match($pattern,$content,$sm,PREG_OFFSET_CAPTURE)) $structured[]=$sm[0][1];
        }
        if($structured) $content=trim(substr($content,0,min($structured)));
        if($content===''){
            // Legacy generated WOW pages can contain no authored body inside
            // page-content: their text may have been rendered into page-subtitle
            // and page-content then contains only generated Discover/reflections.
            // Such an unmarked page is not proof of destructive content loss.
            // The strict empty check remains in force for explicit RP markers.
            return null;
        }
        return $this->withSourceH1($content,$html);
    }

    /**
     * Marker-owned HTML is body content only. The current graph/theme owns
     * the page heading, background, footer and other surrounding presentation.
     * Never copy the old document's head styles or pre-marker HTML into it.
     */
    public function applyAuthoredFrame(array $page,string $content): string
    {
        return self::cleanGeneratedStyles($content);
    }

    private static function cleanMarkedContent(string $content): string
    {
        $content=trim(self::cleanGeneratedStyles($content));
        // Previous releases prepended the generated document heading to the
        // editable body. Regenerate that leading page heading from metadata.
        return trim(preg_replace('~^<h1\\b[^>]*>.*?</h1\\s*>\\s*~is','',$content,1) ?? $content);
    }

    /** Remove only known generated blocks left by the old frame overlay. */
    private static function cleanGeneratedStyles(string $content): string
    {
        return preg_replace_callback('~<style\\b[^>]*>(.*?)</style\\s*>~is',static function(array $m): string {
            $css=trim($m[1]);
            // Exact generated WOW cover rule; retain unrelated authored CSS.
            $cover='~^\\.page-main\\s*\\{\\s*background-image\\s*:\\s*url\\(.*?\\)\\s*;\\s*background-size\\s*:\\s*cover\\s*;\\s*background-position\\s*:\\s*right\\s+center\\s*;\\s*background-repeat\\s*:\\s*no-repeat\\s*;\\s*background-attachment\\s*:\\s*fixed\\s*;?\\s*\\}\\s*$~is';
            $footer='.footer.wow-footer-credit{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:.4rem1.5rem;box-sizing:border-box;}.wow-footer-credit.wow-footer-links{min-width:0;}.wow-footer-credit.wow-footer-credit-link{margin-left:auto;white-space:nowrap;}@media(max-width:700px){.wow-footer-credit.wow-footer-credit-link{white-space:normal;}}';
            $compact=preg_replace('~\\s+~','',$css);
            return preg_match($cover,$css) || $compact===$footer ? '' : $m[0];
        },$content) ?? $content;
    }

    public function hasStyleOverride(): bool
    {
        if(is_file($this->projectRoot.'/site-assets/rp-overrides.css')) return true;
        return $this->sourceRoot!==null && is_file($this->sourceRoot.'/site-assets/rp-overrides.css');
    }

    private function baselineForPage(array $page): ?array
    {
        $id=trim((string)($page['id']??''));
        if($id==='') return null;
        $file=$this->projectRoot.'/storage/rp/content-sync-state.json';
        if(!is_file($file)) return null;
        try{
            $state=json_decode((string)file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
            $entry=$state['pages'][$id]??null;
            return is_array($entry)?$entry:null;
        }catch(Throwable){ return null; }
    }

    private function hashContent(string $content): string
    {
        $content=str_replace(["\r\n","\r"],"\n",trim($content));
        return hash('sha256',$content);
    }

    private function markedBody(?string $file): ?string
    {
        if ($file===null) return null;
        $html=(string)file_get_contents($file);
        if (!preg_match('~<!--\s*RP:CONTENT-START\s*-->(.*?)<!--\s*RP:CONTENT-END\s*-->~is',$html,$match)) return null;
        return trim($match[1]);
    }

    private function relativeSourceFile(string $url): ?string
    {
        if ($url==='') return null;
        $path=trim((string)(parse_url($url,PHP_URL_PATH)??$url),'/');
        foreach (explode('/',$path) as $segment) {
            $decoded=rawurldecode($segment);
            if (in_array($decoded,['.','..'],true) || strpbrk($decoded,"/\\")!==false) return null;
        }
        return $path===''?'index.html':$path.'/index.html';
    }

    private function sourceFileForUrl(string $url): ?string
    {
        $route=$this->relativeSourceFile($url);
        if ($this->sourceRoot===null || $route===null) return null;
        $file=$this->sourceRoot.'/'.$route;
        return is_file($file)?$file:null;
    }

    private function withSourceH1(string $content,string $html): string
    {
        if(!preg_match('~<h1\b[^>]*>.*?</h1\s*>~is',$content)
            && preg_match('~<h1\b[^>]*>(.*?)</h1\s*>~is',$html,$hm)){
            return '<h1>'.trim((string)$hm[1]).'</h1>'."\n".$content;
        }
        return $content;
    }
}
