<?php
declare(strict_types=1);
require_once __DIR__ . '/ThemeResolver.php';
require_once __DIR__ . '/ProjectFavicon.php';
require_once __DIR__ . '/BrainRepository.php';
require_once __DIR__ . '/Multilingual.php';
require_once __DIR__ . '/Markdown.php';
require_once __DIR__ . '/ThemeSettings.php';
require_once __DIR__ . '/StructuredPageRenderer.php';
require_once __DIR__ . '/MachineReadableBuilder.php';
require_once __DIR__ . '/DiscoverRenderer.php';
require_once __DIR__ . '/AuthoredContentResolver.php';
require_once __DIR__ . '/MetadataSeoContract.php';
require_once __DIR__ . '/AiDiscoverabilitySchema.php';
require_once __DIR__ . '/HtmlSourceLayout.php';
require_once __DIR__ . '/ReadingTime.php';
final class Publisher
{
    private array $site; private ThemeResolver $theme; private BrainRepository $brain;
    private ContentSource $contentSource;
    private AuthoredContentResolver $authoredContent;
    private string $engineRoot;
    public function __construct(private string $projectRoot, array $site, ?string $engineRoot=null, private bool $formatHtml=true){
        $this->projectRoot=rtrim($projectRoot,DIRECTORY_SEPARATOR); $this->site=$site;
        $this->engineRoot=rtrim($engineRoot ?? $this->projectRoot,DIRECTORY_SEPARATOR);
        $this->theme=new ThemeResolver($this->projectRoot,(string)($site['publishing']['theme']??'default'),'default',$this->engineRoot);
        $this->brain=new BrainRepository($this->projectRoot, $this->site);
        $this->contentSource = ContentSourceFactory::create($this->site);
        $this->authoredContent = new AuthoredContentResolver($this->projectRoot);
    }
    public function trackAuthoredPageMoves(array $pages, string $previousDist, string $nextDist): void
    {
        $this->authoredContent->trackPageMoves($pages,$previousDist,$nextDist);
    }

    public function saveAuthoredPageMoves(): void
    {
        $this->authoredContent->savePageMoves();
    }

    public function dispatch(): void {
        $path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH) ?: '/';
        $base=rtrim((string)($this->site['base_path']??''),'/');
        $formPath=($base!=='' && str_starts_with($path,$base))?(substr($path,strlen($base)) ?: '/'):$path;
        $machinePath=ltrim($formPath,'/');
        if(in_array($machinePath,['search-index.json','api/graph/index.json','llms.txt','llms-full.txt','api/index.json','api/pages/index.json','api/data/index.json','api/health/index.json','data/semantic.json'],true)){
            $files=(new MachineReadableBuilder($this->brain,$this->site))->files();
            if(isset($files[$machinePath])){
                $isJson=str_ends_with($machinePath,'.json');
                header('Content-Type: '.($isJson?'application/json':'text/plain').'; charset=utf-8');
                header('Cache-Control: no-cache');
                echo $files[$machinePath];
                return;
            }
        }
        if($formPath==='/_bwp/forms/token'){
            $core=$this->engineRoot.'/app/forms/FormsCore.php';$cfg=$this->projectRoot.'/forms.php';
            if(!is_file($core)||!is_file($cfg)){http_response_code(503);header('Content-Type: application/json; charset=UTF-8');echo '{"ok":false,"message":"Forms are not configured."}';return;}
            require_once $core;
            BwpFormsCore::ensureStorage($this->projectRoot);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, private');
            echo json_encode(['token'=>BwpFormsCore::token()],JSON_UNESCAPED_SLASHES);
            return;
        }
        if($formPath==='/_bwp/forms/submit'){
            $core=$this->engineRoot.'/app/forms/FormsCore.php';$cfg=$this->projectRoot.'/forms.php';
            if(!is_file($core)||!is_file($cfg)){http_response_code(503);echo 'Forms are not configured.';return;}
            require_once $core;$formConfig=require $cfg;BwpFormsCore::handle(is_array($formConfig)?$formConfig:[],$this->projectRoot);
        }
        if($formPath==='/_bwp/forms/export-login'){
            $core=$this->engineRoot.'/app/forms/FormsCore.php';$cfg=$this->projectRoot.'/forms.php';
            if(!is_file($core)||!is_file($cfg)){http_response_code(503);echo 'Forms are not configured.';return;}
            require_once $core;$formConfig=require $cfg;BwpFormsCore::exportLogin(is_array($formConfig)?$formConfig:[]);
        }
        if($formPath==='/_bwp/forms/export'){
            $core=$this->engineRoot.'/app/forms/FormsCore.php';$cfg=$this->projectRoot.'/forms.php';
            if(!is_file($core)||!is_file($cfg)){http_response_code(503);echo 'Forms are not configured.';return;}
            require_once $core;$formConfig=require $cfg;BwpFormsCore::exportCsv(is_array($formConfig)?$formConfig:[],$this->projectRoot);
        }
        if($formPath==='/_bwp/forms/admin'){
            $core=$this->engineRoot.'/app/forms/FormsCore.php';$cfg=$this->projectRoot.'/forms.php';
            if(!is_file($core)||!is_file($cfg)){http_response_code(503);echo 'Forms are not configured.';return;}
            require_once $core;$formConfig=require $cfg;BwpFormsCore::admin(is_array($formConfig)?$formConfig:[],$this->projectRoot);
        }
        if($formPath==='/_bwp/forms/submissions'){
            if(!$this->isLocalPreview()){http_response_code(404);return;}
            $core=$this->engineRoot.'/app/forms/FormsCore.php';$cfg=$this->projectRoot.'/forms.php';
            if(!is_file($core)||!is_file($cfg)){http_response_code(503);echo 'Forms are not configured.';return;}
            require_once $core;$formConfig=require $cfg;BwpFormsCore::localSubmissions(is_array($formConfig)?$formConfig:[],$this->projectRoot);
        }
        if($formPath==='/_bwp/forms/logout'){
            $core=$this->engineRoot.'/app/forms/FormsCore.php';
            if(!is_file($core)){http_response_code(503);echo 'Forms are not configured.';return;}
            require_once $core;BwpFormsCore::logout();
        }
        if($formPath==='/_bwp/forms/success'){
            $this->renderFormSuccess();
            return;
        }
        if($base!=='' && str_starts_with($path,$base)) $path=substr($path,strlen($base)) ?: '/';
        if ($path==='/feed' || $path==='/feed/') { $this->renderFeed(); return; }
        if ($path==='/sitemap.xml') { $this->renderSitemap(); return; }
        if ($path==='/pages-sitemap.xml') { $this->renderPagesSitemap(); return; }
        if ($path==='/documents-sitemap.xml') { $this->renderDocumentsSitemap(); return; }
        if ($path==='/robots.txt') { $this->renderRobots(); return; }
        if ($path==='/_bwp/form-test') { $this->handleLocalFormTest(); return; }
        // RP 1.0: serve shared core assets generically in Preview. A page may
        // reference any installed app/assets/css or app/assets/js file; Preview
        // must obey the same asset contract as Production instead of maintaining
        // a fragile hand-written allow-list.
        if (preg_match('~^/_bwp/assets/(css|js)/([A-Za-z0-9._-]+)$~', $path, $assetMatch)) {
            $kind=$assetMatch[1]; $name=$assetMatch[2];
            $file=$this->engineRoot.'/app/assets/'.$kind.'/'.$name;
            if(!is_file($file)){http_response_code(404); return;}
            header('Content-Type: '.($kind==='css'?'text/css':'application/javascript').'; charset=utf-8');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            readfile($file); return;
        }
        if ($path==='/_bwp/assets/accessibility.css') {
            $file=$this->engineRoot.'/app/assets/css/accessibility.css';
            if(!is_file($file)){http_response_code(404); return;}
            header('Content-Type: text/css; charset=utf-8');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
            return;
        }
        if ($path==='/_bwp/assets/accessibility.js') {
            $file=$this->engineRoot.'/app/assets/js/accessibility.js';
            if(!is_file($file)){http_response_code(404); return;}
            header('Content-Type: application/javascript; charset=utf-8');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
            return;
        }
        if ($path==='/_bwp/assets/gallery.js') {
            $file=$this->engineRoot.'/app/assets/js/gallery.js';
            if(!is_file($file)){http_response_code(404); return;}
            header('Content-Type: application/javascript; charset=utf-8');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
            return;
        }
        if ($path==='/_bwp/assets/tables.js') {
            $file=$this->engineRoot.'/app/assets/js/tables.js';
            if(!is_file($file)){http_response_code(404); return;}
            header('Content-Type: application/javascript; charset=utf-8');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
            return;
        }
        if ($path==='/_bwp/assets/forms.js') {
            $file=$this->engineRoot.'/app/assets/js/forms.js';
            if(!is_file($file)){http_response_code(404); return;}
            header('Content-Type: application/javascript; charset=utf-8');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            readfile($file);
            return;
        }
        if ($path==='/_bwp/assets/navigation-collapse.css') {
            $file=$this->engineRoot.'/app/assets/css/navigation-collapse.css';
            if(!is_file($file)){http_response_code(404); return;}
            header('Content-Type: text/css; charset=utf-8');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            readfile($file); return;
        }
        if ($path==='/_bwp/assets/navigation-collapse.js') {
            $file=$this->engineRoot.'/app/assets/js/navigation-collapse.js';
            if(!is_file($file)){http_response_code(404); return;}
            header('Content-Type: application/javascript; charset=utf-8');
            header('Content-Length: '.filesize($file));
            header('Cache-Control: no-cache');
            header('X-Content-Type-Options: nosniff');
            readfile($file); return;
        }
        if ($path==='/_bwp/seo-check.json') { $this->renderSeoCheck(); return; }
        if ($path==='/_bwp/content-model.json') { $this->renderContentModelCheck(); return; }
        if (preg_match('~^/_brain-download/([a-f0-9-]{36})/(.+)$~i', $path, $m)) {
            $download=$this->brain->downloadFile($m[1], $m[2]);
            if(!$download){http_response_code(404); return;}
            $file=(string)$download['file']; $name=(string)$download['name'];
            header('Content-Type: application/octet-stream');
            header('Content-Length: '.filesize($file));
            header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($name));
            header('X-Content-Type-Options: nosniff');
            readfile($file); return;
        }
        if (preg_match('~^/_brain-media/([a-f0-9-]{36})/(.+)$~i', $path, $m)) {
            $file=$this->brain->mediaFile($m[1], $m[2]);
            if(!$file){http_response_code(404); return;}
            $mime=['png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp','svg'=>'image/svg+xml','avif'=>'image/avif'][strtolower(pathinfo($file,PATHINFO_EXTENSION))] ?? 'application/octet-stream';
            header('Content-Type: '.$mime);
            header('Content-Length: '.filesize($file));
            header('X-Content-Type-Options: nosniff');
            readfile($file); return;
        }
        $page=$this->brain->pageByUrl($path);

        // The site root always resolves to the explicit homepage when one is
        // marked with `home: yes`, even when that page has a legacy/project
        // URL such as /Extra/.
        if(!$page && $path==='/'){
            $homeNode=$this->brain->navigationHomeNode();
            if($homeNode && !empty($homeNode['id'])){
                $page=$this->brain->pageById((string)$homeNode['id']);
            }
        }

        if(!$page){
            $redirect=$this->brain->redirectTargetForUrl($path);
            if($redirect!==null){
                $location=$redirect;
                if($base!=='' && $location!==$base && !str_starts_with($location,$base.'/')){
                    $location=$base.($location==='/'?'':$location);
                }
                header('Location: '.$location,true,301);
                return;
            }
            http_response_code(404);
            $themeId=strtolower(trim((string)($this->site['publishing']['theme']??$this->site['theme']??'')));
            if($themeId==='wow'){
                $title='This window is not here';
                $body='<p>The page you were looking for could not be found. It may have moved, changed its address, or no longer be published.</p><p><a href="/">Return to Wide Open Windows</a></p>';
            }else{
                $title='Page not found';
                $body='<p>The page you were looking for could not be found.</p><p><a href="/">Return to the homepage</a></p>';
            }
            $this->render('page',['title'=>$title,'content'=>$body,'page'=>null,'children'=>[],'brainNavigation'=>['parents'=>[],'children'=>[],'siblings'=>[],'jumps'=>[]],'breadcrumbs'=>[]]);
            return;
        }
        $localization=new Multilingual($this->brain,$this->site);
        $template=(!empty($page['meta']['home']) || ($localization->enabled() && $localization->isHome($page)))?'home':'page';
        $content=$this->contentSource->render($page,$this->brain,$this->site);

        // RP 1.0 / migrated WOW: existing rendered source pages are the
        // authoritative authored-content source. Read them directly here, at
        // the final hand-off to the theme. This path is strictly READ-ONLY.
        $migratedContent=$this->authoredContent->resolve($page);
        if($migratedContent!==null){
            $content=$migratedContent;
        }

        // Read-only HTML owns only its marked body. Current graph metadata
        // and the theme regenerate heading, background and document framing.
        $content=$this->authoredContent->applyAuthoredFrame($page,$content);

        // RP 0.9e/0.9g — visible page title for ordinary/content-only Brains.
        if ($this->isContentOnlyBrain() && !$this->contentContainsH1($content)) {
            $title=trim((string)($page['title'] ?? ''));
            if ($title !== '') {
                $content='<h1 class="rp-page-title">'
                    .htmlspecialchars($title,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
                    .'</h1>'
                    .$content;
            }
        }

        require_once __DIR__.'/GalleryRenderer.php';
        $content.=GalleryRenderer::render($this->projectRoot,$page,$this->site);
        $content.=StructuredPageRenderer::render($page,$this->brain,$this->site);
        if(DiscoverRenderer::enabledForPage($page,$template,$this->site)){
            $content.=DiscoverRenderer::render($page,$this->brain,$this->site);
        }

        // RP 0.9 Generic Forms v1 — render project-defined forms on their bound page.
        // Reader Reflections remains a legacy/specialized feature for now.
        $genericFormHtml=$this->genericFormsForPage($page,$template);
        if($genericFormHtml!==''){
            $content.=$genericFormHtml;
        }

        if($this->readerReflectionsEnabledForPage($page,$template)){
            $content.=StructuredPageRenderer::reflectionForm($page,$this->site);
        }
        $content=$this->injectPreviewFormToken($content);

        // BWP 8C.10.4 — per-page presentation override.
        // `template: wow` selects an installed presentation theme for this page
        // only. Unknown values fail safely and keep the site's active theme.
        $pageTheme=null;
        $requestedTemplate=trim((string)($page['explicit_meta']['template'] ?? ''));
        if ($requestedTemplate !== '') {
            // First interpret template: as a presentation template inside the
            // active theme (e.g. template: course). If no such template exists,
            // retain the older per-page theme override behaviour.
            if ($this->theme->hasTemplate($requestedTemplate)) {
                $template=$requestedTemplate;
            } else {
                try {
                    $candidate=new ThemeResolver($this->projectRoot,$requestedTemplate,$this->theme->id(),$this->engineRoot);
                    if (!$candidate->usedThemeFallback() && $candidate->id()===$requestedTemplate) $pageTheme=$candidate;
                } catch (Throwable) {
                    $pageTheme=null;
                }
            }
        }
        // BWP 8C.12.7 — Advanced/Developer page assets (escape hatch).
        // Only local files below /site-assets/ are accepted. This keeps normal
        // Note authoring script-free while still allowing deliberately managed
        // page-specific CSS/JS (and JSON/data fetched by that JS).
        $pageCss=[];
        $structuredKind=strtolower(trim((string)($page['structured_page']['kind']??'')));
        if(in_array($structuredKind,['collection','downloads'],true)) $pageCss[]='/_bwp/assets/css/structured-pages.css';
        if($this->isContentOnlyBrain()) {
            $pageCss[]='/_bwp/assets/css/content-only.css';
        }
        if($this->genericFormDefinitionsForPage($page,$template)) {
            $pageCss[]='/_bwp/assets/css/generic-forms.css';
        }
        if($this->readerReflectionsEnabledForPage($page,$template)) {
            // Core fallback styling keeps the form usable in every RP theme.
            $pageCss[]='/_bwp/assets/css/reader-reflections.css';
            // Migrated/project-owned presentation may refine the core style.
            $legacyReflectionCss=$this->projectRoot.'/site-assets/legacy/css/reader-reflections.css';
            if(is_file($legacyReflectionCss)) $pageCss[]=($base?:'').'/site-assets/legacy/css/reader-reflections.css';
        }
        // Project/page-specific presentation is loaded last so a migrated site's
        // exact visual rules can intentionally refine the generic RP base styles.
        $pageCss=array_merge($pageCss,$this->pageAssetUrls((string)($page['explicit_meta']['page-css'] ?? ''),'css',$base));
        // RP 1.0: persistent user-owned style override, loaded last.
        if($this->authoredContent->hasStyleOverride()) $pageCss[]=($base?:'').'/site-assets/rp-overrides.css';
        $pageCss=array_values(array_unique($pageCss));
        $pageJs=$this->pageAssetUrls((string)($page['explicit_meta']['page-js'] ?? ''),'js',$base);

        // RP 0.9 Forms — Core resolves published page-bound form output.
        // Themes receive presentation-ready records and never read storage/JSON themselves.
        $publishedFormEntries=$this->publishedFormEntriesForPage($page);

        $this->render($template,['title'=>$page['title'],'content'=>$content,'page'=>$page,'entityModel'=>$this->brain->entityModelForPage($page),'categoryCourses'=>$this->brain->coursesForCategoryPage($page),'children'=>$this->brain->childrenForPage($page),'brainNavigation'=>$this->brain->brainNavigationForPage($page),'breadcrumbs'=>$this->brain->breadcrumbPathForPage($page),'pageCss'=>$pageCss,'pageJs'=>$pageJs,'publishedFormEntries'=>$publishedFormEntries],$pageTheme);
    }
    // BWP 8C.11.3 — crawler policy and sitemap discovery.
    /**
     * BWP 8C.11.5 — one public URL resolver for canonical, OG/Twitter,
     * JSON-LD, RSS, sitemap and robots.txt.
     */
    /**
     * BWP 8C.12.2c — local-only submission test endpoint.
     * This is deliberately unavailable on a public deployment. It lets us test
     * the complete validation -> submit -> success/error -> thank-you flow
     * without binding BWP to an external form provider.
     */
    /**
     * Read authored content from an existing migrated WOW index.html.
     *
     * Source root comes from project.json -> migration.sourceRoot. The source
     * website is never modified. For normal WOW pages the authored body is the
     * HTML inside .page-content, ending before generated Discover/reflections.
     * Pages that do not use this proven contract simply keep their normal graph
     * content so special/dynamic page types are not broken by this compatibility
     * layer.
     */
    private function readMigratedWowAuthoredContent(array $page): ?string
    {
        $projectFile=$this->projectRoot.'/project.json';
        if(!is_file($projectFile)) return null;

        try {
            $raw=(string)file_get_contents($projectFile);
            $raw=preg_replace('/^\xEF\xBB\xBF/','',$raw) ?? $raw;
            $project=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        } catch(Throwable) {
            return null;
        }

        $migration=is_array($project['migration']??null)?$project['migration']:[];
        if(empty($migration['sourceReadOnly'])) return null;
        $root=rtrim(str_replace('\\','/',trim((string)($migration['sourceRoot']??''))),'/');
        if($root==='' || !is_dir($root)) return null;

        $url=trim((string)($page['url']??''));
        if($url==='') return null;
        $path=(string)(parse_url($url,PHP_URL_PATH)??$url);
        $path=trim($path,'/');
        $file=$path==='' ? $root.'/index.html' : $root.'/'.$path.'/index.html';
        if(!is_file($file)) return null; // genuinely new/non-materialized page

        $html=(string)file_get_contents($file);
        if($html==='') return null;

        if(!preg_match('~<div\b[^>]*class=["\'][^"\']*\bpage-content\b[^"\']*["\'][^>]*data-reading-content[^>]*>~i',$html,$m,PREG_OFFSET_CAPTURE)){
            return null; // special page: keep normal graph/structured renderer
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

        // Older migrated pages may contain generated structured output inside
        // .page-content. Keep only the authored portion; current structured
        // output is rebuilt from graph.json by StructuredPageRenderer.
        $structuredEnds=[];
        foreach([
            "~<div\\b[^>]*class=[\"'][^\"']*\\bessay-index\\b~i",
            "~<section\\b[^>]*class=[\"'][^\"']*\\brp-structured-page\\b~i",
            "~<div\\b[^>]*class=[\"'][^\"']*\\brp-structured-page\\b~i",
        ] as $pattern){
            if(preg_match($pattern,$content,$sm,PREG_OFFSET_CAPTURE)) $structuredEnds[]=$sm[0][1];
        }
        if($structuredEnds){
            $content=trim(substr($content,0,min($structuredEnds)));
        }

        if($content===''){
            throw new RuntimeException('Migrated WOW authored content extracted as empty: '.$file);
        }

        // Preserve an authored source H1 even when it lives in the legacy
        // page-header outside .page-content. The theme can then use that H1 as
        // the visible page title while graph title remains navigation/metadata.
        if(!preg_match('~<h1\\b[^>]*>.*?</h1\\s*>~is',$content)
            && preg_match('~<h1\\b[^>]*>(.*?)</h1\\s*>~is',$html,$hm)){
            $content='<h1>'.trim((string)$hm[1]).'</h1>'."\n".$content;
        }

        return $content;
    }

    private function isContentOnlyBrain(): bool
    {
        $file=$this->projectRoot.'/graph.json';
        if(!is_file($file)) return false;

        try {
            $raw=(string)file_get_contents($file);
            $raw=preg_replace('/^\xEF\xBB\xBF/','',$raw) ?? $raw;
            $graph=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            return strtolower(trim((string)($graph['source']['type'] ?? '')))==='thebrain'
                && strtolower(trim((string)($graph['source']['mode'] ?? '')))==='content-only';
        } catch (Throwable) {
            return false;
        }
    }

    private function contentContainsH1(string $html): bool
    {
        return preg_match('~<h1\b[^>]*>.*?</h1\s*>~is',$html)===1;
    }

    /**
     * Published Forms output for the current page.
     *
     * Core owns lookup/filtering. Themes only decide how to present the returned
     * entries. The current Reader Reflections snapshot is mapped into a generic
     * presentation contract so future form types can use the same theme hook.
     */
    private function publishedFormEntriesForPage(array $page): array
    {
        $url=$this->normaliseFormPagePath((string)($page['url'] ?? ''));
        if($url==='') return [];

        $candidates=[
            $this->projectRoot.'/build/data/reader-reflections.json',
            $this->projectRoot.'/generated/reader-reflections.json',
        ];
        $file='';
        foreach($candidates as $candidate){
            if(is_file($candidate)){ $file=$candidate; break; }
        }
        if($file==='') return [];

        try {
            $raw=(string)file_get_contents($file);
            $raw=preg_replace('/^\xEF\xBB\xBF/','',$raw) ?? $raw;
            $payload=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        } catch(Throwable) {
            return [];
        }

        $records=is_array($payload['reflections'] ?? null) ? $payload['reflections'] : [];
        $entries=[];
        foreach($records as $record){
            if(!is_array($record)) continue;
            if($this->normaliseFormPagePath((string)($record['page_url'] ?? ''))!==$url) continue;
            $body=trim((string)($record['reflection'] ?? ''));
            if($body==='') continue;
            $entries[]=[
                'type'=>'reader-reflection',
                'id'=>(string)($record['id'] ?? ''),
                'name'=>trim((string)($record['name'] ?? '')),
                'body'=>$body,
                'submitted_at'=>(string)($record['submitted_at'] ?? ''),
                'page_url'=>$url,
            ];
        }
        return $entries;
    }

    private function normaliseFormPagePath(string $value): string
    {
        $value=trim($value);
        if($value==='') return '';
        $path=parse_url($value,PHP_URL_PATH);
        if(!is_string($path) || $path==='') return '';
        $path='/'.trim($path,'/');
        return $path==='/' ? '/' : $path;
    }

    /**
     * Return generic project form definitions bound to this page.
     *
     * Project forms.php may contain:
     *   'forms' => [
     *      'contact' => [
     *          'page' => '/contact/',
     *          'title' => 'Contact us',
     *          'submit_label' => 'Send message',
     *          'fields' => [...]
     *      ]
     *   ]
     *
     * The backend remains FormsCore; Core owns HTML generation so themes only
     * provide presentation.
     */
    private function genericFormDefinitionsForPage(array $page,string $template): array
    {
        if($template==='home') return [];

        $siteForms=is_array($this->site['forms']??null)?$this->site['forms']:[];
        if(empty($siteForms['enabled']) || strtolower(trim((string)($siteForms['provider']??'')))!=='php') return [];

        $cfgFile=$this->projectRoot.'/forms.php';
        if(!is_file($cfgFile)) return [];

        try {
            $cfg=require $cfgFile;
        } catch(Throwable) {
            return [];
        }
        if(!is_array($cfg)) return [];

        $defs=is_array($cfg['forms']??null)?$cfg['forms']:[];
        if(!$defs) return [];

        $pagePath=$this->normaliseFormPagePath((string)($page['url']??''));
        if($pagePath==='') return [];

        $out=[];
        foreach($defs as $key=>$def){
            if(!is_array($def) || !empty($def['disabled'])) continue;
            $bound=$this->normaliseFormPagePath((string)($def['page']??''));
            if($bound==='' || $bound!==$pagePath) continue;
            $def['_key']=is_string($key)?$key:(string)($def['id']??'form');
            $out[]=$def;
        }
        return $out;
    }

    private function genericFormsForPage(array $page,string $template): string
    {
        $defs=$this->genericFormDefinitionsForPage($page,$template);
        if(!$defs) return '';

        $action=rtrim((string)($this->site['base_path']??''),'/').'/_bwp/forms/submit';
        $pageUrl=$this->normaliseFormPagePath((string)($page['url']??''));
        $html='';

        foreach($defs as $def){
            $formId=trim((string)($def['id']??$def['_key']??'form'));
            if($formId==='') $formId='form';
            $title=trim((string)($def['title']??''));
            $intro=trim((string)($def['intro']??''));
            $submit=trim((string)($def['submit_label']??'Send'));
            $fields=is_array($def['fields']??null)?$def['fields']:[];

            $html.='<section class="rp-generic-form" data-rp-form="'.htmlspecialchars($formId,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">';
            if($title!=='') $html.='<h2>'.htmlspecialchars($title,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</h2>';
            if($intro!=='') $html.='<p class="rp-form-intro">'.htmlspecialchars($intro,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>';
            $html.='<form method="post" action="'.htmlspecialchars($action,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">';
            $html.='<input type="hidden" name="_csrf" value="">';
            $html.='<input type="hidden" name="_form" value="'.htmlspecialchars($formId,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">';
            $html.='<input type="hidden" name="_success" value="/_bwp/forms/success">';
            $html.='<input type="hidden" name="_failure" value="'.htmlspecialchars($pageUrl,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">';
            $html.='<input type="hidden" name="page_url" value="'.htmlspecialchars($pageUrl,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">';
            $html.='<div class="rp-form-honeypot" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';

            foreach($fields as $name=>$field){
                if(!is_array($field)) continue;
                $name=is_string($name)?$name:trim((string)($field['name']??''));
                if($name==='' || !preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/',$name)) continue;
                $type=strtolower(trim((string)($field['type']??'text')));
                if(!in_array($type,['text','email','tel','textarea'],true)) $type='text';
                $label=trim((string)($field['label']??ucfirst(str_replace(['_','-'],' ',$name))));
                $required=!empty($field['required']);
                $id='rp-form-'.$formId.'-'.$name;
                $html.='<div class="rp-form-field">';
                $html.='<label for="'.htmlspecialchars($id,ENT_QUOTES,'UTF-8').'">'.htmlspecialchars($label,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                if($required) $html.=' <span aria-hidden="true">*</span>';
                $html.='</label>';
                if($type==='textarea'){
                    $rows=max(3,min(12,(int)($field['rows']??6)));
                    $html.='<textarea id="'.htmlspecialchars($id,ENT_QUOTES,'UTF-8').'" name="'.htmlspecialchars($name,ENT_QUOTES,'UTF-8').'" rows="'.$rows.'"'.($required?' required':'').'></textarea>';
                } else {
                    $html.='<input id="'.htmlspecialchars($id,ENT_QUOTES,'UTF-8').'" type="'.$type.'" name="'.htmlspecialchars($name,ENT_QUOTES,'UTF-8').'"'.($required?' required':'').'>';
                }
                $html.='</div>';
            }
            $html.='<p class="rp-form-actions"><button type="submit">'.htmlspecialchars($submit,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</button></p>';
            $html.='</form></section>';
        }
        return $html;
    }

    private function readerReflectionsEnabledForPage(array $page,string $template): bool
    {
        $forms=is_array($this->site['forms']??null)?$this->site['forms']:[];
        if(empty($forms['enabled'])||strtolower(trim((string)($forms['provider']??'')))!=='php') return false;
        $feature=is_array($forms['reader_reflections']??null)?$forms['reader_reflections']:[];
        if(empty($feature['enabled'])) return false;
        if($template==='home') return false;
        $url=(string)($page['url']??'');
        $exclude=is_array($feature['exclude']??null)?$feature['exclude']:[];
        return !in_array($url,$exclude,true);
    }

    private function handleLocalFormTest(): void
    {
        if(!$this->isLocalPreview()){
            http_response_code(404);
            return;
        }

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');

        if(strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'))!=='POST'){
            http_response_code(405);
            header('Allow: POST');
            echo json_encode(['ok'=>false,'message'=>'POST required.'],JSON_UNESCAPED_SLASHES)."\n";
            return;
        }

        // Honeypot: bots that fill this field receive a quiet success response.
        // No submission is stored or mailed by this local test endpoint.
        $honeypot=trim((string)($_POST['website']??''));
        if($honeypot==='') $honeypot=trim((string)($_POST['_gotcha']??''));
        if($honeypot!==''){
            echo json_encode(['ok'=>true,'spam'=>true],JSON_UNESCAPED_SLASHES)."\n";
            return;
        }

        // Optional test switch: add ?mode=error to the form action to exercise
        // BWP's failure UI without changing any server code.
        $mode=strtolower(trim((string)($_GET['mode']??'success')));
        if($mode==='error'){
            http_response_code(503);
            echo json_encode([
                'ok'=>false,
                'message'=>'Local test handler: simulated server error.'
            ],JSON_UNESCAPED_SLASHES)."\n";
            return;
        }

        echo json_encode([
            'ok'=>true,
            'message'=>'Local test handler: submission accepted.',
            'received'=>[
                'name'=>trim((string)($_POST['name']??'')),
                'email'=>trim((string)($_POST['email']??'')),
            ],
        ],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
    }

    private function absolutePublicUrl(string $value): string
    {
        $value=trim($value);
        if($value==='') return '';
        if(preg_match('~^https?://~i',$value)) return $value;
        if(str_starts_with($value,'//')){
            $scheme=(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')?'https:':'http:';
            return $scheme.$value;
        }

        $configured=rtrim((string)($this->site['base_url']??''),'/');
        if($configured!==''){
            $prefix=rtrim((string)(parse_url($configured,PHP_URL_PATH)??''),'/');
            if($prefix!==''&&($value===$prefix||str_starts_with($value,$prefix.'/'))) {
                $value=substr($value,strlen($prefix))?:'/';
            }
            return $value==='/' ? $configured.'/' : $configured.'/'.ltrim($value,'/');
        }

        $scheme=(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')?'https':'http';
        $host=(string)($_SERVER['HTTP_HOST']??'localhost');
        return $value==='/' ? $scheme.'://'.$host.'/' : $scheme.'://'.$host.'/'.ltrim($value,'/');
    }

    private function isLocalPreview(): bool
    {
        $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
        $host=preg_replace('/:\d+$/','',$host) ?? $host;
        $remote=(string)($_SERVER['REMOTE_ADDR']??'');
        return in_array($host,['127.0.0.1','localhost','::1'],true)
            || in_array($remote,['127.0.0.1','::1'],true);
    }

    /**
     * Local diagnostic endpoint. It checks the metadata model rather than
     * scraping rendered HTML, so all SEO outputs are validated against the
     * same source of truth used by the Publisher.
     */
    /**
     * Local-only content-model report used while introducing entity/localized
     * content. It intentionally exposes no source files or credentials.
     */
    private function renderContentModelCheck(): void
    {
        if(!$this->isLocalPreview()){
            http_response_code(404);
            return;
        }
        $items=$this->brain->localizedContentReport();
        $errors=[];$warnings=[];
        foreach($items as $item){
            foreach((array)($item['errors'] ?? []) as $e) $errors[]=(string)$item['title'].': '.$e;
            foreach((array)($item['warnings'] ?? []) as $w) $warnings[]=(string)$item['title'].': '.$w;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        echo json_encode([
            'status'=>$errors?'error':($warnings?'warning':'ok'),
            'localized_versions'=>count($items),
            'items'=>$items,
            'errors'=>$errors,
            'warnings'=>$warnings,
        ],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
    }

    private function renderSeoCheck(): void
    {
        if(!$this->isLocalPreview()){
            http_response_code(404);
            return;
        }

        $errors=[];
        $warnings=[];
        $pages=array_values(array_filter(
            $this->brain->allPages(),
            static fn(array $page): bool => !empty($page['published'])
        ));

        $canonicalSeen=[];
        $livePaths=[];
        foreach($pages as $page){
            $path=(string)($page['url']??'/');
            $canonical=$this->absolutePublicUrl($path);
            $title=trim((string)($page['title']??''));
            $explicit=(array)($page['explicit_meta']??[]);
            $description=trim((string)($explicit['description']??''));
            if($description==='') $description=trim((string)($page['summary']??''));

            if($title===''){
                $errors[]="Published page has no title: {$path}";
            }
            if(isset($canonicalSeen[$canonical])){
                $errors[]="Duplicate canonical URL: {$canonical}";
            }else{
                $canonicalSeen[$canonical]=true;
            }

            $normalPath='/' . trim($path,'/');
            if($normalPath!=='/') $normalPath.='/';
            $livePaths[$normalPath]=true;

            if($description===''){
                $warnings[]="No SEO description/summary: {$path}";
            }

            $feed=strtolower(trim((string)($explicit['feed']??'')));
            if(in_array($feed,['yes','true','1','on'],true)
                && trim((string)($explicit['feed-date']??''))===''){
                $warnings[]="feed-date is optional; RSS uses publication/update date when available: {$path}";
            }
        }

        // Redirect sources should never shadow a live published URL.
        foreach($pages as $page){
            $explicit=(array)($page['explicit_meta']??[]);
            $from=trim((string)($explicit['redirect-from']??''));
            if($from==='') continue;
            $normal='/' . trim($from,'/');
            if($normal!=='/') $normal.='/';
            if(isset($livePaths[$normal])){
                $errors[]="redirect-from collides with a published URL: {$normal}";
            }
        }

        $baseUrl=trim((string)($this->site['base_url']??''));
        if($baseUrl===''){
            $warnings[]='base_url is empty; preview URLs are being used. Set base_url before production deployment.';
        }

        $urls=[
            'home'=>$this->absolutePublicUrl('/'),
            'sitemap'=>$this->absolutePublicUrl('/sitemap.xml'),
            'feed'=>$this->absolutePublicUrl('/feed/'),
            'robots'=>$this->absolutePublicUrl('/robots.txt'),
        ];

        $origins=[];
        foreach($urls as $value){
            $parts=parse_url($value);
            if(!is_array($parts)) continue;
            $origin=(string)($parts['scheme']??'').'://'.(string)($parts['host']??'');
            if(isset($parts['port'])) $origin.=':'.$parts['port'];
            $origins[$origin]=true;
        }
        if(count($origins)>1){
            $errors[]='Public SEO endpoints resolve to different origins.';
        }

        $payload=[
            'status'=>$errors ? 'error' : ($warnings ? 'warning' : 'ok'),
            'site'=>(string)($this->site['name']??''),
            'base_url'=>$baseUrl,
            'urls'=>$urls,
            'counts'=>[
                'published_pages'=>count($pages),
                'sitemap_pages'=>count($this->brain->sitemapPages()),
                'feed_items'=>count($this->brain->feedPages()),
            ],
            'checks'=>[
                'single_public_origin'=>count($origins)<=1,
                'unique_canonical_urls'=>!array_filter($errors,static fn(string $e): bool => str_starts_with($e,'Duplicate canonical URL:')),
                'redirects_do_not_shadow_live_pages'=>!array_filter($errors,static fn(string $e): bool => str_starts_with($e,'redirect-from collides')),
            ],
            'errors'=>$errors,
            'warnings'=>$warnings,
        ];

        header('Content-Type: application/json; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        echo json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
    }

    private function renderRobots(): void
    {
        $basePath=rtrim((string)($this->site['base_path']??''),'/');
        $sitemapPath=($basePath?:'').'/sitemap.xml';

        header('Content-Type: text/plain; charset=utf-8');
        // These directives are advisory. They cannot stop browsers or non-compliant crawlers.
        $policy=(string)($this->site['ai_crawl_policy']??'open');
        if(!in_array($policy,['open','balanced','protected'],true)) $policy='open';
        echo "User-agent: *\n";
        echo "Allow: /\n\n";
        if($policy!=='open') {
            // Balanced keeps identifiable AI search and user-initiated access available.
            $bots=['GPTBot','ClaudeBot','CCBot','Google-Extended'];
            if($policy==='protected') {
                $bots=array_merge($bots,['OAI-SearchBot','ChatGPT-User','PerplexityBot','Bytespider','Amazonbot','FacebookBot']);
            }
            foreach($bots as $bot) echo "User-agent: {$bot}\nDisallow: /\n\n";
        }
        echo 'Sitemap: '.$this->absolutePublicUrl($sitemapPath)."\n";
    }

    private function splitSitemapsEnabled(): bool
    {
        $seo=is_array($this->site['seo']??null)?$this->site['seo']:[];
        $mode=strtolower(trim((string)($seo['sitemap_mode']??'')));
        if($mode==='split') return true;
        if($mode==='single') return false;
        $migration=is_array($this->site['migration']??null)?$this->site['migration']:[];
        return strtoupper(trim((string)($migration['adapter']??'')))==='WOW';
    }

    private function renderSitemap(): void
    {
        if(!$this->splitSitemapsEnabled()){
            $this->renderPagesSitemap();
            return;
        }
        $basePath=rtrim((string)($this->site['base_path']??''),'/');
        header('Content-Type: application/xml; charset=utf-8');
        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        echo "<?xml-stylesheet type=\"text/xsl\" href=\"/sitemap.xsl\"?>\n";
        echo "<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach(['pages-sitemap.xml','documents-sitemap.xml'] as $name){
            $path=($basePath?:'').'/'.$name;
            echo "  <sitemap>\n";
            echo '    <loc>'.htmlspecialchars($this->absolutePublicUrl($path),ENT_XML1|ENT_QUOTES,'UTF-8')."</loc>\n";
            echo '    <lastmod>'.gmdate('Y-m-d')."</lastmod>\n";
            echo "  </sitemap>\n";
        }
        echo "</sitemapindex>\n";
    }

    private function renderPagesSitemap(): void
    {
        $basePath=rtrim((string)($this->site['base_path']??''),'/');
        header('Content-Type: application/xml; charset=utf-8');
        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        echo "<?xml-stylesheet type=\"text/xsl\" href=\"/sitemap.xsl\"?>\n";
        echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach($this->brain->sitemapPages() as $page){
            $path='/' . trim((string)($page['url']??''),'/') . '/';
            if($path==='//') $path='/';
            if($basePath!=='' && $path!==$basePath && !str_starts_with($path,$basePath.'/')) $path=$basePath.$path;
            echo "  <url>\n";
            echo '    <loc>'.htmlspecialchars($this->absolutePublicUrl($path),ENT_XML1|ENT_QUOTES,'UTF-8')."</loc>\n";
            $lastmod=trim((string)($page['sitemap_lastmod']??''));
            if($lastmod!=='') echo '    <lastmod>'.htmlspecialchars($lastmod,ENT_XML1|ENT_QUOTES,'UTF-8')."</lastmod>\n";
            echo "  </url>\n";
        }
        echo "</urlset>\n";
    }

    private function renderDocumentsSitemap(): void
    {
        $basePath=rtrim((string)($this->site['base_path']??''),'/');
        $roots=[];
        $projectDocs=$this->projectRoot.'/documents';
        if(is_dir($projectDocs)) $roots[]=$projectDocs;
        $migration=is_array($this->site['migration']??null)?$this->site['migration']:[];
        $sourceRoot=rtrim(trim((string)($migration['sourceRoot']??'')),'/\\');
        if($sourceRoot!=='' && is_dir($sourceRoot.'/documents')) $roots[]=$sourceRoot.'/documents';
        $files=[];
        foreach(array_unique($roots) as $root){
            $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
            foreach($it as $file){
                if(!$file->isFile()) continue;
                $rel=str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
                $files[$rel]=true;
            }
        }
        ksort($files,SORT_NATURAL|SORT_FLAG_CASE);
        header('Content-Type: application/xml; charset=utf-8');
        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        echo "<?xml-stylesheet type=\"text/xsl\" href=\"/sitemap.xsl\"?>\n";
        echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach(array_keys($files) as $rel){
            $path=($basePath?:'').'/documents/'.str_replace('%2F','/',rawurlencode($rel));
            echo "  <url><loc>".htmlspecialchars($this->absolutePublicUrl($path),ENT_XML1|ENT_QUOTES,'UTF-8')."</loc></url>\n";
        }
        echo "</urlset>\n";
    }

    private function renderFeed(): void
    {
        $basePath=rtrim((string)($this->site['base_path']??''),'/');
        $siteName=trim((string)($this->site['name']??''));
        if ($siteName === '') {
            $homePage=$this->brain->pageByUrl('/');
            $siteName=trim((string)($homePage['title']??''));
        }
        if ($siteName === '') $siteName='Website';
        $home=$this->absolutePublicUrl(($basePath?:'').'/');
        $feedUrl=$this->absolutePublicUrl(($basePath?:'').'/feed/');
        $items='';
        foreach($this->brain->feedPages() as $page){
            $title=(string)($page['title']??'');
            $path='/' . trim((string)($page['url']??''),'/') . '/';
            if($path==='//') $path='/';
            if($basePath!=='' && $path!==$basePath && !str_starts_with($path,$basePath.'/')) $path=$basePath.$path;
            $link=$this->absolutePublicUrl($path);
            $summary=trim((string)($page['summary']??''));
            $ts=strtotime((string)($page['feed_date']??''));
            $pubDate=$ts!==false ? gmdate(DATE_RSS,$ts) : '';
            $items.="<item>\n";
            $items.='<title>'.htmlspecialchars($title,ENT_XML1|ENT_QUOTES,'UTF-8')."</title>\n";
            $items.='<link>'.htmlspecialchars($link,ENT_XML1|ENT_QUOTES,'UTF-8')."</link>\n";
            $items.='<guid isPermaLink="true">'.htmlspecialchars($link,ENT_XML1|ENT_QUOTES,'UTF-8')."</guid>\n";
            if($pubDate!=='') $items.='<pubDate>'.$pubDate."</pubDate>\n";
            if($summary!=='') $items.='<description>'.htmlspecialchars($summary,ENT_XML1|ENT_QUOTES,'UTF-8')."</description>\n";
            $items.="</item>\n";
        }
        header('Content-Type: application/rss+xml; charset=utf-8');
        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        echo "<rss version=\"2.0\"><channel>\n";
        echo '<title>'.htmlspecialchars($siteName,ENT_XML1|ENT_QUOTES,'UTF-8')."</title>\n";
        echo '<link>'.htmlspecialchars($home,ENT_XML1|ENT_QUOTES,'UTF-8')."</link>\n";
        echo '<description>'.htmlspecialchars($siteName.' updates',ENT_XML1|ENT_QUOTES,'UTF-8')."</description>\n";
        echo '<atom:link xmlns:atom="http://www.w3.org/2005/Atom" href="'.htmlspecialchars($feedUrl,ENT_XML1|ENT_QUOTES,'UTF-8').'" rel="self" type="application/rss+xml" />'."\n";
        echo $items;
        echo "</channel></rss>\n";
    }

    /**
     * Resolve explicit per-page CSS/JS metadata for Advanced/Developer use.
     *
     * Accepted examples:
     *   page-css: /site-assets/css/quiz.css
     *   page-js: /site-assets/js/quiz.js
     * Multiple files may be comma-separated or written on separate lines.
     * Remote URLs, traversal and files outside /site-assets/ are rejected.
     */
    private function pageAssetUrls(string $raw,string $kind,string $basePath): array
    {
        if (trim($raw)==='') return [];
        $ext=$kind==='css' ? '.css' : '.js';
        $items=preg_split('/[\r\n,]+/',$raw) ?: [];
        $urls=[];
        foreach($items as $item){
            $item=trim($item);
            if($item==='') continue;
            $path=parse_url($item,PHP_URL_PATH);
            if(!is_string($path) || $path==='') continue;
            $path='/' . ltrim(str_replace('\\','/',$path),'/');
            if(!str_starts_with($path,'/site-assets/')) continue;
            if(str_contains($path,'..') || !str_ends_with(strtolower($path),$ext)) continue;
            $local=$this->projectRoot . str_replace('/',DIRECTORY_SEPARATOR,$path);
            if(!is_file($local)) continue;
            $urls[]=($basePath?:'').$path;
        }
        return array_values(array_unique($urls));
    }


    private function injectPreviewFormToken(string $html): string
    {
        if(!str_contains($html,'name="_csrf"') || !str_contains($html,'value=""')) return $html;
        $cfg=$this->projectRoot.'/forms.php';
        $core=$this->engineRoot.'/app/forms/FormsCore.php';
        if(!is_file($cfg)||!is_file($core)) return $html;
        require_once $core;
        $token=BwpFormsCore::token();
        $safe=htmlspecialchars($token,ENT_QUOTES,'UTF-8');
        return preg_replace_callback(
            '~(<input\b[^>]*\bname=["\']_csrf["\'][^>]*\bvalue=["\'])[^"\']*(["\'][^>]*>)~i',
            static fn(array $m):string=>$m[1].$safe.$m[2],
            $html,
            1
        ) ?? $html;
    }

    private function renderFormSuccess(): void
    {
        $site=$this->site;
        $themeResolver=$this->theme;
        $basePath=rtrim((string)($site['base_path']??''),'/');
        $themeStyleUrls=$themeResolver->assetUrls($basePath,'css');
        $themeScriptUrls=$themeResolver->assetUrls($basePath,'js');
        $themeScriptUrls[] = ($basePath ?: '') . '/_bwp/assets/js/gallery.js';
        $themeStyleUrls[] = ($basePath ?: '') . '/_bwp/assets/css/gallery-viewer.css';

        // RP 0.9 — Reading Help is a Core UI capability shared by every theme.
        // Themes own presentation; Core owns behaviour and the accessible fallback toolbar.
        $themeStyleUrls[] = ($basePath ?: '') . '/_bwp/assets/css/reading-help.css';
        $themeScriptUrls[] = ($basePath ?: '') . '/_bwp/assets/js/reading-help.js';
        $themeStyleUrls = array_values(array_unique($themeStyleUrls));
        $themeScriptUrls = array_values(array_unique($themeScriptUrls));
        $theme=$themeResolver->manifest();
        $themeSettings=ThemeSettings::resolve($theme,$site);
        $themeCssVariables=ThemeSettings::cssVariables($themeSettings,$theme);

        // Theme components expect the same basic variables that normal page
        // rendering provides. Define them here as well for the generic
        // BWP success page.
        $url=function(string $value) use($basePath): string {
            $value='/' . trim($value,'/');
            if($value!=='/') $value.='/';
            return ($basePath?:'').$value;
        };
        $navigation=$this->brain->navigation();
        $navigationTree=$this->brain->navigationTree();
        $navigationHome=$this->brain->navigationHomeNode();
        $entityModel=[];

        $status=strtolower(trim((string)($_GET['form']??'ok')));
        $storedOnly=($status==='stored');

        $title=$storedOnly ? 'Inschrijving ontvangen' : 'Bedankt';
        $message=$storedOnly
            ? 'Je inschrijving is veilig opgeslagen. De e-mailbevestiging kon in deze omgeving niet worden verzonden.'
            : 'Je gegevens zijn ontvangen. Bedankt voor je inschrijving.';

        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, private');

        $cssUrl=($basePath?:'').'/_bwp/assets/accessibility.css';
        $home=($basePath?:'').'/';

        ob_start();
        echo '<!doctype html><html lang="nl" id="top"><head>';
        echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo MetadataSeoContract::GENERATOR_META.'<meta name="robots" content="noindex,nofollow">';
        echo '<title>'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').' · '.htmlspecialchars((string)($site['name']??''),ENT_QUOTES,'UTF-8').'</title>';
        echo '<link rel="stylesheet" href="'.htmlspecialchars($cssUrl,ENT_QUOTES,'UTF-8').'">';
        foreach($themeStyleUrls as $u) echo '<link rel="stylesheet" href="'.htmlspecialchars($u,ENT_QUOTES,'UTF-8').'">';
        echo '</head><body'.($themeCssVariables!==''?' style="'.htmlspecialchars($themeCssVariables,ENT_QUOTES,'UTF-8').'"':'').'>';
        echo '<a class="bwp-skip-link" href="#main-content">Ga naar hoofdinhoud</a>';

        // Use theme header/footer when available; otherwise the core page still works.
        try { require $themeResolver->component('header'); } catch (Throwable) {}

        echo '<main id="main-content" class="bwp-form-success bbb-page" tabindex="-1">';
        echo '<section class="bwp-form-success-card">';
        echo '<p class="bwp-form-success-kicker">Formulier</p>';
        echo '<h1>'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</h1>';
        echo '<p>'.htmlspecialchars($message,ENT_QUOTES,'UTF-8').'</p>';
        echo '<p><a class="bwp-form-success-home" href="'.htmlspecialchars($home,ENT_QUOTES,'UTF-8').'">Terug naar de website</a></p>';
        echo '</section>';
        echo '</main>';

        try { require $themeResolver->component('footer'); } catch (Throwable) {}

        echo '<script src="'.htmlspecialchars(($basePath?:'').'/_bwp/assets/accessibility.js',ENT_QUOTES,'UTF-8').'" defer></script>';
        foreach($themeScriptUrls as $u) echo '<script src="'.htmlspecialchars($u,ENT_QUOTES,'UTF-8').'" defer></script>';
        echo '</body></html>';
        $html=(string)ob_get_clean();
        echo $this->formatHtml ? HtmlSourceLayout::format($html) : $html;
    }

    /**
     * Project-level built-in favicon. Themes do not own project branding.
     */
    private function projectFaviconHref(): string
    {
        $file=$this->projectRoot.'/project.json';
        if(!is_file($file)) return '';

        try {
            $raw=(string)file_get_contents($file);
            $raw=preg_replace('/^\xEF\xBB\xBF/','',$raw) ?? $raw;
            $project=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            $choice=strtolower(trim((string)($project['favicon'] ?? '')));
        } catch (Throwable) {
            return '';
        }

        $svg='';
        if($choice==='brain'){
            // Neutral RP brain/network symbol; not TheBrain branding.
            $svg='<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
                .'<g fill="none" stroke="#27313a" stroke-width="5" stroke-linecap="round" stroke-linejoin="round">'
                .'<path d="M29 10c-7-5-16 1-15 9-7 1-9 11-3 15-5 6 0 15 7 15 2 7 11 8 15 2V15c0-4-1-6-4-5Z"/>'
                .'<path d="M35 10c7-5 16 1 15 9 7 1 9 11 3 15 5 6 0 15-7 15-2 7-11 8-15 2V15c0-4 1-6 4-5Z"/>'
                .'<path d="M20 22c6 0 9 4 9 9M44 22c-6 0-9 4-9 9M19 41c5-1 9 1 11 5M45 41c-5-1-9 1-11 5"/>'
                .'</g></svg>';
        }

        if(in_array($choice,['tlf','custom'],true)) {
            $files=ProjectFavicon::files($this->engineRoot,$this->projectRoot);
            return rtrim((string)($this->site['base_path']??''),'/').'/favicon.png?v='.substr(hash_file('sha256',$files['png']),0,12);
        }
        if($svg==='') return '';
        return 'data:image/svg+xml,'.rawurlencode($svg);
    }


    private function siteLongestPublishedTitleUnits(): float
    {
        $max=0.0;
        foreach($this->brain->allPages() as $page){
            if(!is_array($page) || empty($page['published'])) continue;
            $title=trim((string)($page['title'] ?? ''));
            if($title==='') continue;

            $units=0.0;
            $chars=preg_split('//u',$title,-1,PREG_SPLIT_NO_EMPTY) ?: [];
            foreach($chars as $ch){
                if(preg_match('/[MW@#%&]/u',$ch)) $units+=1.35;
                elseif(preg_match('/[ilI1\.\,\:\;\!\|\'`]/u',$ch)) $units+=0.48;
                elseif(preg_match('/\s/u',$ch)) $units+=0.52;
                elseif(preg_match('/[A-Z0-9]/u',$ch)) $units+=1.02;
                else $units+=0.88;
            }
            $max=max($max,$units);
        }
        return $max;
    }

    private function htmlHasMetaName(string $html,string $name): bool
    {
        return preg_match(
            '~<meta\b[^>]*\bname\s*=\s*["\']'.preg_quote($name,'~').'["\'][^>]*>~i',
            $html
        )===1;
    }

    private function htmlHasMetaProperty(string $html,string $property): bool
    {
        return preg_match(
            '~<meta\b[^>]*\bproperty\s*=\s*["\']'.preg_quote($property,'~').'["\'][^>]*>~i',
            $html
        )===1;
    }

    private function htmlHasLinkRel(string $html,string $rel,?string $type=null): bool
    {
        if(preg_match_all('~<link\b[^>]*>~i',$html,$matches)!==1 && empty($matches[0])) return false;
        foreach((array)($matches[0]??[]) as $tag){
            if(!preg_match('~\brel\s*=\s*["\']([^"\']+)["\']~i',$tag,$m)) continue;
            $rels=preg_split('/\s+/',strtolower(trim((string)$m[1]))) ?: [];
            if(!in_array(strtolower($rel),$rels,true)) continue;
            if($type===null) return true;
            if(preg_match('~\btype\s*=\s*["\']([^"\']+)["\']~i',$tag,$tm)
                && strtolower(trim((string)$tm[1]))===strtolower($type)) return true;
        }
        return false;
    }

    private function htmlHasJsonLd(string $html): bool
    {
        return preg_match(
            '~<script\b[^>]*\btype\s*=\s*["\']application/ld\+json["\'][^>]*>~i',
            $html
        )===1;
    }

    public function render(string $template,array $data=[],?ThemeResolver $pageTheme=null):void{
        $site=$this->site; $themeResolver=$pageTheme ?? $this->theme; $theme=$themeResolver->manifest(); $themeId=$themeResolver->id(); $themeSettings=ThemeSettings::resolve($theme,$site); $themeCssVariables=ThemeSettings::cssVariables($themeSettings,$theme); $basePath=rtrim((string)($site['base_path']??''),'/');
        $asset=fn(string $path):string=>$themeResolver->assetUrl($basePath,$path);
        $themeStyleUrls=$themeResolver->assetUrls($basePath,'css');
        $themeScriptUrls=$themeResolver->assetUrls($basePath,'js');
        $themeScriptUrls[] = ($basePath ?: '') . '/_bwp/assets/js/gallery.js';
        $themeStyleUrls[] = ($basePath ?: '') . '/_bwp/assets/css/gallery-viewer.css';

        // RP 0.9 — Reading Help is a shared Core capability for normal pages too.
        // Themes may provide their own toolbar markup (data-rp-reading-tools),
        // while Core provides the common behaviour and baseline styling.
        if ($themeResolver->supports('reading_help')) {
            $themeStyleUrls[] = ($basePath ?: '') . '/_bwp/assets/css/reading-help.css';
            $themeScriptUrls[] = ($basePath ?: '') . '/_bwp/assets/js/reading-help.js';
        }
        if ($themeResolver->supports('navigation_collapse')) {
            $themeStyleUrls[] = ($basePath ?: '') . '/_bwp/assets/navigation-collapse.css';
            $themeScriptUrls[] = ($basePath ?: '') . '/_bwp/assets/navigation-collapse.js';
            $themeStyleUrls = array_values(array_unique($themeStyleUrls));
            $themeScriptUrls = array_values(array_unique($themeScriptUrls));
        }
        $themeStyleUrls = array_values(array_unique($themeStyleUrls));
        $themeScriptUrls = array_values(array_unique($themeScriptUrls));
        $themeBodyClasses=['bwp-theme-' . preg_replace('/[^A-Za-z0-9_-]/','-', $themeId)];
        $url=function(string $url) use($basePath):string { $url='/' . trim($url,'/'); if($url!=='/')$url.='/'; return ($basePath?:'').$url; };
        $mediaUrl=function(?array $mediaPage) use($basePath,$site): ?string {
            if (!$mediaPage) return null;
            $image=(string)($mediaPage['image']??'');
            $hero=$site['document_hero']??[];
            if($image==='' && ($hero['mode']??'fallback')!=='fallback' && (($hero['scope']??'home')==='all' || !empty($mediaPage['home']) || ($mediaPage['url']??'')==='/')) {
                $candidate=(string)($hero['path']??'');
                if(preg_match('~^images/document-cover/main\.(png|jpg|gif|webp)$~',$candidate))$image=$candidate;
            }
            if($image==='')return null;
            $resolved=$this->brain->mediaUrl($mediaPage,$image,$basePath);
            return $resolved !== '' ? $resolved : null;
        };
        $currentPage=isset($data['page']) && is_array($data['page']) ? $data['page'] : null;
        $localization=new Multilingual($this->brain,$site);
        $pageLanguage=$localization->language($currentPage ?? []);
        $languageSwitchHtml='';
        if($localization->enabled()) $site['website_language']=$pageLanguage;
        // The page language applies even on single-language websites. A page's explicit
        // language takes precedence over the project default (Multilingual::language).
        if($currentPage){
            if(!isset($data['entityModel']) || !is_array($data['entityModel'])) $data['entityModel']=[];
            $data['entityModel']['language']=['code'=>$pageLanguage,'locale'=>$pageLanguage];
        }
        $pageImage=$mediaUrl($currentPage);
        $pageImageAlt=$currentPage ? trim((string)($currentPage['image_alt'] ?? '')) : '';
        $pageImageCaption=$currentPage ? trim((string)($currentPage['image_caption'] ?? '')) : '';
        if($pageImage && $currentPage && empty($currentPage['image']))$pageImageAlt=(string)($site['document_hero']['alt']??'');
        $downloadUrl=function(?array $downloadPage, string $location) use($basePath): string {
            if (!$downloadPage) return '';
            return $this->brain->downloadUrl($downloadPage,$location,$basePath);
        };
        $pageDownloads=$currentPage ? (array)($currentPage['downloads'] ?? []) : [];
        $pageMedia=$currentPage ? (array)($currentPage['media_attachments'] ?? []) : [];
        $publishedMediaUrl=function(?array $mediaPage, string $type, string $location) use($basePath): string {
            if (!$mediaPage) return '';
            return $this->brain->publishedMediaUrl($mediaPage,$type,$location,$basePath);
        };

        // BWP 8C.8.13 — Thought Image policy.
        //
        // A Thought Image is the page's primary image and is reused consistently
        // for page/header presentation, theme cards/previews and social metadata.
        // Inline note images remain content images and are never promoted
        // automatically to page/card/social image.
        //
        // Social-image metadata remains an intentional per-page override.
        // Fallback without a Thought Image: site social_default_image, then the theme's social-default.png.
        $primaryImage=$pageImage ?: '';

        // Themes can use this closure wherever they render cards/previews.
        // No Thought Image means no card image; the theme may render a text-only card.
        $cardImage=function(?array $cardPage) use($mediaUrl): string {
            return $mediaUrl($cardPage) ?: '';
        };

        $socialImage='';
        if ($currentPage) {
            $override=trim((string)($currentPage['explicit_meta']['social-image'] ?? ''));
            if ($override !== '') {
                if (preg_match('~^(?:https?:)?//~i',$override) || str_starts_with($override,'/')) $socialImage=$override;
                else $socialImage=$this->brain->mediaUrl($currentPage,$override,$basePath);
            }
            if ($socialImage === '' && $primaryImage !== '') $socialImage=$primaryImage;
        }
        if ($socialImage === '') {
            $siteDefault=trim((string)($site['social_default_image'] ?? ''));
            if ($siteDefault !== '') {
                // External/protocol-relative defaults cannot be verified locally and are accepted as configured.
                if (preg_match('~^(?:https?:)?//~i',$siteDefault)) {
                    $socialImage=$siteDefault;
                } else {
                    // Root-relative/project-relative defaults must actually exist in the project.
                    // If they do not, fall through to the theme's guaranteed social-default image.
                    $localDefault=ltrim(str_replace('\\','/',$siteDefault),'/');
                    if ($localDefault !== '' && !str_contains($localDefault,'..')) {
                        $candidate=$this->projectRoot.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$localDefault);
                        if (is_file($candidate)) $socialImage=($basePath?:'').'/'.$localDefault;
                    }
                }
            }
        }
        // Project-specific social art: use only a file verified locally.
        // WOW3 keeps its known artwork, also when the website lives outside the project folder.
        if ($socialImage === '' && strcasecmp((string)($site['project']['id']??''),'WOW3')===0) {
            $config=json_decode((string)@file_get_contents($this->projectRoot.'/project.json'),true) ?: [];
            $websiteFolder=trim((string)($config['website_folder']??''));
            $sourceFolder=trim((string)($config['authored_content']['source_folder']??''));
            foreach ([$this->projectRoot,$websiteFolder,$sourceFolder] as $folder) {
                if ($folder==='' || !is_dir($folder)) continue;
                if (is_file(rtrim($folder,'/\\').'/images/social/wow.jpg')) {
                    $socialImage=($basePath?:'').'/images/social/wow.jpg';
                    break;
                }
            }
        }
        if ($socialImage === '') $socialImage=$asset('images/social-default.png');

        $absoluteUrl=fn(string $value): string=>$this->absolutePublicUrl($value);
        $socialImageAbsolute=$absoluteUrl($socialImage);
        $pageCanonical=$absoluteUrl($url($currentPage ? (string)$currentPage['url'] : '/'));

        $feedUrl=$absoluteUrl(($basePath?:'').'/feed/');

        // AI Discoverability — never publish an empty website identity.
        $schemaSiteName=AiDiscoverabilitySchema::siteName($site);
        // BWP 8C.11.4 — stable machine-readable site identity.
        $siteJsonLd=[
            '@context'=>'https://schema.org',
            '@type'=>'WebSite',
            'name'=>$schemaSiteName,
            'url'=>$absoluteUrl(($basePath?:'').'/'),
        ];
        $siteJsonLd=array_filter($siteJsonLd, static fn($v)=>$v!=='');
        $siteJsonLdJson=(string)json_encode(
            $siteJsonLd,
            JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT
        );

        // BWP 8C.10.2 — SEO & canonical.
        $pageTitle=(string)($data['title'] ?? ($site['name'] ?? ''));
        $seoTitle=$currentPage ? trim((string)($currentPage['explicit_meta']['seo-title'] ?? '')) : '';
        if($seoTitle==='') $seoTitle=$pageTitle;
        $seoDescription=$currentPage ? trim((string)($currentPage['explicit_meta']['description'] ?? '')) : '';
        if($seoDescription==='') $seoDescription=$currentPage ? trim((string)($currentPage['summary'] ?? '')) : '';

        $socialTitle=$seoTitle;
        $socialDescription=$seoDescription;

        // BWP 8C.10.3b — optional machine-readable editorial dates.
        // Values were already validated/normalised by MetadataResolver.
        $publishedDate=$currentPage ? (string)($currentPage['published_date'] ?? '') : '';
        $updatedDate=$currentPage ? (string)($currentPage['updated'] ?? '') : '';

        // BWP 8C.11.2 — JSON-LD structured data.
        $siteCanonical=$absoluteUrl($url('/'));
        $jsonLd=[
            '@context'=>'https://schema.org',
            '@type'=>$currentPage ? 'WebPage' : 'WebSite',
            'name'=>$seoTitle,
            'url'=>$pageCanonical,
        ];
        if($seoDescription!=='') $jsonLd['description']=$seoDescription;
        if($currentPage){
            $jsonLd['isPartOf']=[
                '@type'=>'WebSite',
                'name'=>$schemaSiteName,
                'url'=>$siteCanonical,
            ];
            if($publishedDate!=='') $jsonLd['datePublished']=$publishedDate;
            if($updatedDate!=='') $jsonLd['dateModified']=$updatedDate;

            // The primary Thought Image is preferred for page structured data.
            // Width/height are added when BWP can inspect a local raster image.
            if($primaryImage!==''){
                $imageObject=['@type'=>'ImageObject','url'=>$absoluteUrl($primaryImage)];
                $imagePath=parse_url($primaryImage,PHP_URL_PATH);
                if(is_string($imagePath) && $imagePath!==''){
                    $relative=ltrim(rawurldecode($imagePath),'/');
                    if($basePath!=='' && str_starts_with('/'.$relative,$basePath.'/')){
                        $relative=ltrim(substr('/'.$relative,strlen($basePath)),'/');
                    }
                    $local=$this->projectRoot.'/'.str_replace('/',DIRECTORY_SEPARATOR,$relative);
                    if(is_file($local)){
                        $size=@getimagesize($local);
                        if(is_array($size)){
                            $imageObject['width']=(int)$size[0];
                            $imageObject['height']=(int)$size[1];
                        }
                    }
                }
                $jsonLd['image']=$imageObject;
            }
        }
        $jsonLdJson=json_encode($jsonLd,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        if(!is_string($jsonLdJson)) $jsonLdJson='{}';

        // BWP 8C.9.1a: filter Brain navigation centrally. This keeps the setting
        // functional even when a theme uses an older brain-nav component.
        if (array_key_exists('brainNavigation', $data)) {
            $mode=(string)($themeSettings['brain_navigation'] ?? 'all');
            $brainNav=is_array($data['brainNavigation']) ? $data['brainNavigation'] : [];
            if ($mode === 'off') {
                $data['brainNavigation']=[];
            } elseif ($mode === 'hierarchy') {
                $data['brainNavigation']=[
                    'parents'=>$brainNav['parents'] ?? [],
                    'children'=>$brainNav['children'] ?? [],
                ];
            } elseif ($mode === 'connections') {
                $data['brainNavigation']=[
                    'parents'=>$brainNav['parents'] ?? [],
                    'children'=>$brainNav['children'] ?? [],
                    'jumps'=>$brainNav['jumps'] ?? [],
                ];
            }
        }

        $navigation=$this->brain->navigation(); $navigationTree=$this->brain->navigationTree(); $navigationHome=$this->brain->navigationHomeNode();
        $docsLanguages=$site['multilingual_documents']??[];$docsCode=(string)($currentPage['explicit_meta']['documentation-language']??'');
        if($docsLanguages&&$docsCode!==''){
            $prefix='/'.$docsCode;$navigation=array_values(array_filter($this->brain->allPages(),static fn($n)=>!empty($n['published'])&&(($n['url']??'')===$prefix||str_starts_with((string)($n['url']??''),$prefix.'/'))));
            usort($navigation,static fn($a,$b)=>(int)($a['order']??0)<=>(int)($b['order']??0));
            $navigationHome=null;foreach($navigation as $n)if(($n['url']??'')===$prefix){$navigationHome=$n;break;}
            $navigation=array_values(array_filter($navigation,static fn($n)=>($n['url']??'')!==$prefix));
            foreach($navigationTree as $branch)if(($branch['id']??'')===($navigationHome['id']??'')){$navigationTree=$branch['children']??[];break;}
            if($navigationHome){$navigationHome['home']=true;$navigationHome['children']=[];}
            $data['entityModel']['language']=['code'=>$docsCode,'locale'=>$docsCode];
        }
        if($docsLanguages&&$docsCode===''){
            $navigation=[];$navigationTree=[];
            foreach($this->brain->allPages() as $n){$code=(string)($n['explicit_meta']['documentation-language']??'');if(isset($docsLanguages[$code])&&($n['url']??'')==='/'.$code){$n['title']=(string)($docsLanguages[$code]['label']??$code);$n['children']=[];$navigation[]=$n;$navigationTree[]=$n;}}
        }
        if($localization->enabled() && $currentPage && !$docsLanguages){
            [$navigation,$navigationTree,$navigationHome]=$localization->navigation($pageLanguage);
            foreach(['children','breadcrumbs'] as $key){
                if(isset($data[$key]) && is_array($data[$key])) $data[$key]=$localization->filterPages($data[$key],$pageLanguage);
            }
            if(isset($data['brainNavigation'])){
                foreach($data['brainNavigation'] as $key=>$items){
                    if($key==='parents') $data['brainNavigation'][$key]=$localization->parentsForPage($currentPage,$pageLanguage);
                    elseif(is_array($items)) $data['brainNavigation'][$key]=$localization->filterPages($items,$pageLanguage);
                }
            }
            $data['entityModel']['language']=['code'=>$pageLanguage,'locale'=>$pageLanguage];
            // Localize generated UI links only; authored HTML links remain the author's choice.
            $plainUrl=$url;
            $url=fn(string $path):string=>$plainUrl($localization->localUrl($path,$pageLanguage));
            $languageSwitchHtml=$localization->switchHtml($currentPage,$plainUrl);
            $jsonLd['inLanguage']=$pageLanguage;
            $jsonLdJson=json_encode($jsonLd,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
        }
        // RP v0.9v4 — one stable title-width metric for the whole site.
        // Use the complete set of published pages, not the page-specific
        // navigation tree. This guarantees the same value on every page.
        $navigationLongestTitleUnits=$this->siteLongestPublishedTitleUnits();
        $formAction=($basePath ?: '').'/_bwp/forms/submit';

        // Static pages are rendered by the CLI publisher. A PHP session must
        // never be started while generating them: the command-center has
        // already written console output, and a build-time CSRF token would
        // also be invalid for a later browser session. ProductionBuilder
        // injects csrf.js, which obtains the real session token at runtime.
        $formCsrfToken='';
        if(PHP_SAPI!=='cli'){
            $formsCore=$this->engineRoot.'/app/forms/FormsCore.php';
            if(is_file($formsCore)){
                require_once $formsCore;
                $formCsrfToken=BwpFormsCore::token();
            }
        }

        extract($data,EXTR_SKIP);
        $readingArticle=static fn(string $body): string => ReadingTime::prepend($body,(string)($pageLanguage ?? $lang ?? 'en'),!in_array($site['reading_time'] ?? true,[false,0,'0','no','off'],true));
        // RP 1.0: generator identification is a core output contract, not a
        // theme responsibility. Inject it into every HTML template in Preview
        // and Production, including third-party themes.
        ob_start();
        require $themeResolver->template($template);
        $html=(string)ob_get_clean();
        if($themeId==='wow' && (bool)($site['wow']['immersive_home']??(strcasecmp((string)($site['project']['id']??''),'WOW3')===0)) && ((($currentPage['url']??'')==='/') || ($localization->enabled() && $currentPage && $localization->isHome($currentPage)))) $html=preg_replace('~<body\b~i','<body data-tlf-immersive-home="true"',$html,1)??$html;
        $menuLimit=max(0,(int)($site['navigation']['visible_items']??0));
        $html=preg_replace('~<body\b~i','<body data-tlf-nav-limit="'.$menuLimit.'"',$html,1)??$html;

        if($currentPage && !$docsLanguages){
            $html=$localization->applyHtmlLanguage($html,$pageLanguage);
            if($languageSwitchHtml!=='' && !str_contains($html,'data-tlf-language-switch')){
                $html=preg_replace_callback('~<body\b[^>]*>~i',static fn($m)=>$m[0].$languageSwitchHtml,$html,1)??$html;
            }
        }
        if($docsLanguages){$lang=htmlspecialchars($docsCode?:'en',ENT_QUOTES,'UTF-8');$html=preg_replace_callback('~<html\b[^>]*>~i',static function($m)use($lang){$tag=preg_replace('~\s+lang\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i','',$m[0]);return substr($tag,0,-1).' lang="'.$lang.'">';},$html,1)??$html;}
        $html=preg_replace_callback('~(<head\b[^>]*>)(.*?)(</head\s*>)~is',static function(array $head): string {
            $generatorTag=<<<'REGEX'
~<meta(?:\s+[^\s"'<>/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>]+))?)*?\s+name\s*=\s*(?:"generator"|'generator'|generator(?=[\s/>]))(?:"[^"]*"|'[^']*'|[^"'<>])*?>~i
REGEX;
            $content=preg_replace($generatorTag,'',$head[2])??$head[2];
            return $head[1].$content.MetadataSeoContract::GENERATOR_META.$head[3];
        },$html,1)??$html;

        // RP 0.9 — Metadata & SEO Contract v0.1.
        // Essential SEO metadata is a Core output responsibility. Themes may
        // render these tags themselves, but Core injects only tags that are
        // missing so project-specific themes keep their existing presentation.
        $headAdd=[];
        if($localization->enabled() && $currentPage && !$docsLanguages){
            foreach($localization->translations($currentPage) as $code=>$translated){
                $headAdd[]='<link rel="alternate" hreflang="'.htmlspecialchars($code,ENT_QUOTES,'UTF-8').'" href="'.htmlspecialchars($absoluteUrl(($basePath?:'').'/'.ltrim((string)$translated['url'],'/')),ENT_QUOTES,'UTF-8').'">';
            }
            if($languageSwitchHtml!=='') $headAdd[]='<style>'.Multilingual::switchCss().'</style>';
        }
        if($docsLanguages && ($currentPage['id']??'')==='docs-home' && isset($docsLanguages['en'])){
            $languageUrls=[];foreach($docsLanguages as $code=>$lang)$languageUrls[$code]=$url('/'.$code);
            $languageConfig=json_encode(['urls'=>$languageUrls],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR);
            $languageScript=file_get_contents($this->engineRoot.'/app/assets/documentation-language.js');
            if($languageScript===false)throw new RuntimeException('Documentation language selector is missing.');
            $headAdd[]='<script id="tlf-documentation-languages" type="application/json">'.$languageConfig.'</script><script>'.$languageScript.'</script>';
        }

        if($docsLanguages)$headAdd[]='<style>.tlf-language-switch{display:flex;flex-wrap:wrap;align-items:center;gap:.6rem;padding:.75rem 1rem;margin:0 0 1.5rem;border:1px solid currentColor;border-radius:.4rem}.tlf-language-switch a[aria-current=page]{font-weight:700;text-decoration:none}.tlf-language-switch a:focus-visible{outline:2px solid currentColor;outline-offset:3px}</style>';
        if($docsLanguages&&$currentPage){$docsKey=(string)($currentPage['explicit_meta']['documentation-key']??'start');foreach($docsLanguages as $code=>$lang){$href=$absoluteUrl($url('/'.$code.($docsKey==='start'?'':'/'.$docsKey)));$headAdd[]='<link rel="alternate" hreflang="'.htmlspecialchars((string)$code,ENT_QUOTES,'UTF-8').'" href="'.htmlspecialchars($href,ENT_QUOTES,'UTF-8').'">';}$headAdd[]='<link rel="alternate" hreflang="x-default" href="'.htmlspecialchars($absoluteUrl($url('/')),ENT_QUOTES,'UTF-8').'">';}

        $esc=static fn(string $v): string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');

        if($seoDescription!=='' && !$this->htmlHasMetaName($html,'description')){
            $headAdd[]='<meta name="description" content="'.$esc($seoDescription).'">';
        }
        if(!$this->htmlHasLinkRel($html,'canonical')){
            $headAdd[]='<link rel="canonical" href="'.$esc($pageCanonical).'">';
        }

        if(!$this->htmlHasMetaProperty($html,'og:type')){
            $headAdd[]='<meta property="og:type" content="website">';
        }
        if(!$this->htmlHasMetaProperty($html,'og:title')){
            $headAdd[]='<meta property="og:title" content="'.$esc($socialTitle).'">';
        }
        if(!$this->htmlHasMetaProperty($html,'og:url')){
            $headAdd[]='<meta property="og:url" content="'.$esc($pageCanonical).'">';
        }
        if($socialDescription!=='' && !$this->htmlHasMetaProperty($html,'og:description')){
            $headAdd[]='<meta property="og:description" content="'.$esc($socialDescription).'">';
        }
        // Legacy templates may already have an unwanted theme fallback.
        // Replace that exact default only when Core has a verified, different image.
        if ($socialImageAbsolute!=='' && !str_contains($socialImageAbsolute,'/themes/default/assets/images/social-default.png')) {
            $html=preg_replace_callback('~<meta\b[^>]*(?:property|name)\s*=\s*["\'](?:og:image|twitter:image)["\'][^>]*>~i',
                static function(array $match)use($socialImageAbsolute,$esc):string {
                    if(!str_contains($match[0],'/themes/default/assets/images/social-default.png')) return $match[0];
                    return preg_replace('~\bcontent\s*=\s*(["\'])[^"\']*\1~i',
                        'content="'.$esc($socialImageAbsolute).'"',$match[0],1)??$match[0];
                },$html)??$html;
        }
        if($socialImageAbsolute!=='' && !$this->htmlHasMetaProperty($html,'og:image')){
            $headAdd[]='<meta property="og:image" content="'.$esc($socialImageAbsolute).'">';
        }

        if(!$this->htmlHasMetaName($html,'twitter:card')){
            $headAdd[]='<meta name="twitter:card" content="summary_large_image">';
        }
        if(!$this->htmlHasMetaName($html,'twitter:title')){
            $headAdd[]='<meta name="twitter:title" content="'.$esc($socialTitle).'">';
        }
        if($socialDescription!=='' && !$this->htmlHasMetaName($html,'twitter:description')){
            $headAdd[]='<meta name="twitter:description" content="'.$esc($socialDescription).'">';
        }
        if($socialImageAbsolute!=='' && !$this->htmlHasMetaName($html,'twitter:image')){
            $headAdd[]='<meta name="twitter:image" content="'.$esc($socialImageAbsolute).'">';
        }

        // Repair an empty RSS label supplied by a legacy theme, without touching valid labels.
        $html=preg_replace_callback('~<link\b(?=[^>]*\brel\s*=\s*["\']alternate["\'])(?=[^>]*\btype\s*=\s*["\']application/rss\+xml["\'])[^>]*>~i',
            static function(array $m)use($esc,$schemaSiteName):string {
                return preg_replace('~\btitle\s*=\s*(["\'])\s*RSS\s*\1~i',
                    'title="'.$esc($schemaSiteName).' RSS"',$m[0],1)??$m[0];
            },$html)??$html;
        if(!$this->htmlHasLinkRel($html,'alternate','application/rss+xml')){
            $headAdd[]='<link rel="alternate" type="application/rss+xml" title="'.$esc($schemaSiteName).' RSS" href="'.$esc($feedUrl).'">';
        }

        if(!$this->htmlHasJsonLd($html)){
            $headAdd[]='<script type="application/ld+json">'.$jsonLdJson.'</script>';
            if($currentPage){
                $headAdd[]='<script type="application/ld+json">'.$siteJsonLdJson.'</script>';
            }
        }
        // Additional semantic types are additive: existing theme JSON-LD remains intact.
        // Explicit page metadata type: article/essay/post or list/collection.
        // WOW3 collection pages also support the established books/essays routes.
        $extraSchemas=AiDiscoverabilitySchema::enhance(
            $site,$currentPage,$html,$pageCanonical,$siteCanonical,$schemaSiteName,
            $seoTitle,$seoDescription,$publishedDate,$updatedDate,$pageLanguage
        );
        foreach($extraSchemas as $schema){
            $encoded=json_encode($schema,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
            if(is_string($encoded)) $headAdd[]='<script type="application/ld+json">'.$encoded.'</script>';
        }

        if($headAdd){
            $injection=implode('', $headAdd);
            $html=preg_replace_callback('~</head>~i',static fn(array $end): string => $injection.$end[0],$html,1) ?? $html;
        }

        // RP v0.9r — project-level favicon.
        $faviconHref=$this->projectFaviconHref();
        $iconConfig=json_decode((string)@file_get_contents($this->projectRoot.'/project.json'),true) ?: [];
        if(($iconConfig['favicon']??'')==='none')$html=preg_replace('~<link\b[^>]*\brel\s*=\s*[\"\'][^\"\']*icon[^\"\']*[\"\'][^>]*>~i','',$html) ?? $html;
        if($faviconHref!==''){
            // A project choice takes precedence over theme branding.
            $html=preg_replace('~<link\b[^>]*\brel\s*=\s*[\"\'][^\"\']*(?:icon)[^\"\']*[\"\'][^>]*>~i','',$html) ?? $html;
            $favicon='<link rel="icon" type="'.(str_ends_with((string)parse_url($faviconHref,PHP_URL_PATH),'/favicon.png')?'image/png':'image/svg+xml').'" href="'
                .htmlspecialchars($faviconHref,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')
                .'">';
            if(str_ends_with((string)parse_url($faviconHref,PHP_URL_PATH),'/favicon.png'))$favicon.='<link rel="shortcut icon" href="'.htmlspecialchars(rtrim((string)($this->site['base_path']??''),'/').'/favicon.ico?'.(parse_url($faviconHref,PHP_URL_QUERY) ?: ''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">';
            $html=preg_replace('~</head>~i',$favicon.'</head>',$html,1) ?? $html;
        }
        // RP 0.9 — shared Reading Help fallback UI. A theme may provide its own
        // toolbar by marking it data-rp-reading-tools; otherwise Core inserts one.
        $isLandingPage = stripos($html,'data-page-type="home"') !== false
            || stripos($html,"data-page-type='home'") !== false;
        if(!$isLandingPage && ($themeId!=='shop' || $themeResolver->supports('reading_help')) && stripos($html,'data-rp-reading-tools')===false){
            $nlUi=strtolower(explode('-', $pageLanguage)[0])==='nl';
            $readingTools='<aside class="rp-reading-tools" data-rp-reading-tools aria-label="'.($nlUi?'Leeshulp':'Reading help').'">'
                .'<span id="reading-time" class="rp-reading-time" hidden></span>'
                .'<button id="reading-mode-btn" type="button" aria-label="'.($nlUi?'Leesmodus wisselen':'Switch reading mode').'" aria-pressed="false" title="'.($nlUi?'Leesmodus wisselen':'Switch reading mode').'">◐</button>'
                .'<button id="reading-font-smaller" type="button" aria-label="'.($nlUi?'Letters verkleinen':'Make text smaller').'" title="'.($nlUi?'Kleinere letters':'Smaller text').'">A−</button>'
                .'<button id="reading-font-larger" type="button" aria-label="'.($nlUi?'Letters vergroten':'Make text larger').'" title="'.($nlUi?'Grotere letters':'Larger text').'">A+</button>'
                .'<button id="reading-spacing-btn" type="button" aria-label="'.($nlUi?'Regelafstand wijzigen':'Change line spacing').'" title="'.($nlUi?'Regelafstand':'Line spacing').'">↕</button>'
                .'<button id="reading-reset-btn" type="button" aria-label="'.($nlUi?'Leesinstellingen herstellen':'Reset reading settings').'" title="'.($nlUi?'Herstellen':'Reset').'">↺</button>'
                .'<a class="rp-reading-top" href="#top" aria-label="'.($nlUi?'Terug naar boven':'Back to top').'" title="'.($nlUi?'Terug naar boven':'Back to top').'">↑</a>'
                .'</aside>';
            $html=preg_replace('~</body>~i',$readingTools.'</body>',$html,1) ?? ($html.$readingTools);
        }
        // Standard theme reading navigation and attribution (r25e). Project-specific themes are excluded.
        if(in_array($themeId,['atlas','beautiful-jekyll','blowfish','default','default-light','docsy','modern-business','paper','shop'],true)){
            $html=preg_replace('~<span\b[^>]*\bid="(?:os-)?reading-time"[^>]*>.*?</span>~is','',$html) ?? $html;
            $html=preg_replace('~<body\b~i','<body data-twf-standard-reading="'.$themeId.'"',$html,1) ?? $html;
            $langKey=strtolower(explode('-',str_replace('_','-',$pageLanguage))[0]);
            $topText=['nl'=>'Terug naar boven','fr'=>'Retour en haut','de'=>'Nach oben','es'=>'Volver arriba','it'=>'Torna in alto','pt'=>'Voltar ao topo'][$langKey]??'Back to top';
            $creditText=['nl'=>'Gemaakt met TransLucid Web Factory','fr'=>'Créé avec TransLucid Web Factory','de'=>'Erstellt mit TransLucid Web Factory','es'=>'Creado con TransLucid Web Factory','it'=>'Creato con TransLucid Web Factory','pt'=>'Criado com TransLucid Web Factory'][$langKey]??'Powered by TransLucid Web Factory';
            // Remove the old shared fallback toolbar arrow (theme-provided arrows removed in their templates).
            $html=preg_replace('~<a\b[^>]*class="rp-reading-top"[^>]*>.*?</a>~is','',$html) ?? $html;
            if(!preg_match('~\bid=["\']top["\']~i',$html)) $html=preg_replace('~(<body\b[^>]*>)~i','$1<span id="top"></span>',$html,1) ?? $html;
            $topLink='<div class="twf-bottom-top"><a href="#top"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false" style="vertical-align:-.2em"><path d="M12 16V3m-5 5 5-5 5 5M5 13H3v7a1 1 0 0 0 1 1h16a1 1 0 0 0 1-1v-7h-2"/></svg> '.htmlspecialchars($topText,ENT_QUOTES,'UTF-8').'</a></div>';
            $credit='<div class="twf-footer-credit"><a href="https://lucid.wideopenwindows.be/">'.htmlspecialchars($creditText,ENT_QUOTES,'UTF-8').'</a></div>';
            if(preg_match_all('~<footer\b[^>]*>~i',$html,$footerMatches,PREG_OFFSET_CAPTURE) && ($footerEnd=strripos($html,'</footer>'))!==false){
                $footerStart=end($footerMatches[0])[1];
                $footerHtml=substr($html,$footerStart,$footerEnd-$footerStart);
                if($themeId==='atlas' && preg_match('~</div>\s*$~i',$footerHtml)) {
                    $credit=str_replace('class="twf-footer-credit"','class="twf-footer-credit atlas-credit-inline"',$credit);
                    $footerHtml=preg_replace_callback('~</div>\s*$~i',static fn(array $m):string=>$credit.$m[0],$footerHtml,1) ?? $footerHtml;
                } else { $footerHtml.=$credit; }
                $html=substr($html,0,$footerStart).$footerHtml.$topLink.substr($html,$footerEnd);
            }else{
                // Respect intentionally hidden footers, but Default Dark has no footer template at all.
                $bottom=($themeId==='default'?'<footer class="twf-default-footer">'.$credit.$topLink.'</footer>':'');
                $html=preg_replace_callback('~</main>~i',static fn(array $m):string=>$m[0].$bottom,$html,1) ?? $html;
            }
            $standardCss='<style>html:has(body[data-twf-standard-reading]){scroll-behavior:smooth}.twf-bottom-top,.twf-footer-credit{box-sizing:border-box;width:100%;max-width:1440px;margin:0 auto;padding:8px 24px;text-align:right;font:400 12px/1.5 system-ui,sans-serif;color:inherit}.twf-bottom-top a,.twf-footer-credit a{display:inline!important;color:inherit!important;text-decoration:none}.twf-bottom-top a:hover,.twf-footer-credit a:hover{text-decoration:underline}.twf-bottom-top,.twf-footer-credit{flex:0 0 100%;grid-column:1/-1}.twf-bottom-top{padding-block:4px}.atlas-footer{flex-wrap:wrap}.atlas-footer .twf-bottom-top{flex-basis:100%}.twf-default-footer{border-top:1px solid #7775}.atlas-footer .atlas-credit-inline{flex:0 1 auto;width:auto;margin:0 0 0 auto;padding:0}body[data-twf-standard-reading="paper"] .paper-footer{flex-wrap:wrap}body[data-twf-standard-reading="paper"] .twf-footer-credit{flex:1 1 auto;width:auto;min-width:180px;margin:0 0 0 auto;padding:4px 12px}body[data-twf-standard-reading="shop"] footer{flex-wrap:wrap}@media(prefers-reduced-motion:reduce){html:has(body[data-twf-standard-reading]){scroll-behavior:auto}}@media print{.twf-bottom-top{display:none}}</style>';
            $html=preg_replace_callback('~</head>~i',static fn(array $m):string=>$standardCss.$m[0],$html,1) ?? $html;
        }
        // Project-level analytics. Keep analytics out of themes so a theme switch
        // cannot silently remove tracking. Simple Analytics needs no site ID.
        $analytics=is_array($this->site['analytics']??null) ? $this->site['analytics'] : [];
        $provider=strtolower(trim((string)($analytics['provider']??'')));
        $enabled=array_key_exists('enabled',$analytics) ? (bool)$analytics['enabled'] : false;

        // Migration compatibility for Wide Open Windows: the legacy site used
        // Simple Analytics site-wide. Existing WOW projects predate the analytics
        // config key, so preserve that behaviour until explicitly disabled.
        $projectId=(string)($this->site['project']['id']??'');
        if($projectId==='WOW' && !$analytics){
            $provider='simple-analytics';
            $enabled=true;
        }

        if($enabled && in_array($provider,['simple-analytics','simpleanalytics'],true)
            && stripos($html,'scripts.simpleanalyticscdn.com/latest.js')===false){
            $analyticsScript='<script async src="https://scripts.simpleanalyticscdn.com/latest.js"></script>';
            $html=preg_replace('~</body>~i',$analyticsScript.'</body>',$html,1) ?? ($html.$analyticsScript);
        } elseif($enabled && $provider==='custom') {
            $custom=trim((string)($analytics['code']??''));
            if($custom!=='' && !str_contains($html,$custom)){
                $html=preg_replace('~</body>~i',$custom.'</body>',$html,1) ?? ($html.$custom);
            }
        }

        if (($this->site['site_search']??false)===true && !preg_match('~\bid=["\']site-search["\']~i',$html)) {
            require_once __DIR__.'/SiteSearch.php';
            $html=SiteSearch::inject($html,$basePath,$pageLanguage);
        }

        // Never duplicate the public site name in a homepage's browser title.
        $isHomepage=$currentPage && ($localization->enabled() && $localization->isHome($currentPage)
            || in_array('/'.trim((string)($currentPage['url']??''),'/').'/',['//','/en/'],true));
        if($isHomepage && $schemaSiteName!==''){
            $titleName=preg_quote($schemaSiteName,'~');
            $html=preg_replace('~<title>\s*'.$titleName.'\s*[|·—-]\s*'.$titleName.'\s*</title>~iu',
                '<title>'.htmlspecialchars($schemaSiteName,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</title>',$html,1)??$html;
        }
        echo $this->formatHtml ? HtmlSourceLayout::format($html) : $html;
    }
}
