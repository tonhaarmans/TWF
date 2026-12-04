<?php
declare(strict_types=1);

/** Source-independent localization. Explicit URLs and content are never rewritten. */
final class Multilingual
{
    public function __construct(private BrainRepository $brain, private array $site) {}

    public function enabled(): bool
    {
        return filter_var($this->site['multilingual']['enabled']??false,FILTER_VALIDATE_BOOLEAN);
    }

    private function code(mixed $value): string
    {
        if(!is_string($value)) return '';
        $value=strtolower(trim($value));
        return preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D',$value)?$value:'';
    }

    public function language(array $page): string
    {
        return $this->code($page['explicit_meta']['language']??$page['meta']['language']??'')
            ?: ($this->code($this->site['website_language']??'en')?:'en');
    }

    private function key(array $page): string
    {
        return trim((string)($page['explicit_meta']['translation_key']??$page['explicit_meta']['translation-key']??''));
    }

    /** Duplicate language/key pairs are ambiguous, so never choose one silently. */
    public function translations(array $page): array
    {
        $key=$this->key($page);
        if($key==='') return [];
        $groups=[];
        foreach($this->brain->allPages() as $candidate){
            if(empty($candidate['published']) || $this->key($candidate)!==$key) continue;
            $groups[$this->language($candidate)][]=$candidate;
        }
        $out=[];
        foreach($groups as $code=>$items) if(count($items)===1) $out[$code]=$items[0];
        // Without an unambiguous current member, show no potentially misleading switch.
        if(($out[$this->language($page)]['id']??null)!==($page['id']??null)) return [];
        ksort($out);
        return $out;
    }

    public function home(string $language): ?array
    {
        $homes=[];
        foreach($this->brain->allPages() as $page){
            if(empty($page['published']) || $this->language($page)!==$language) continue;
            if(!empty($page['meta']['home']) || filter_var($page['explicit_meta']['language-home']??false,FILTER_VALIDATE_BOOLEAN)) $homes[$page['id']]=$page;
        }
        // A translation of the main homepage also acts as that language's home.
        $global=$this->brain->pageByUrl('/');
        if($global){
            $translated=$this->translations($global)[$language]??null;
            if($translated) $homes[$translated['id']]=$translated;
        }
        return count($homes)===1?array_values($homes)[0]:null;
    }

    public function isHome(array $page): bool
    {
        return ($this->home($this->language($page))['id']??null)===($page['id']??null);
    }

    public function filterPages(array $pages,string $language): array
    {
        return array_values(array_filter($pages,fn($p)=>is_array($p) && $this->language($this->brain->pageById((string)($p['id']??''))??$p)===$language));
    }

    /** Inherit parent context for translations linked only by a jump. */
    public function parentsForPage(array $page, string $language): array
    {
        $parents=$this->brain->brainNavigationForPage($page)['parents']??[];
        if(!$parents){
            foreach($this->translations($page) as $peer){
                if(($peer['id']??null)===($page['id']??null))continue;
                foreach($this->brain->brainNavigationForPage($peer)['parents']??[] as $parent)$parents[]=$parent;
            }
        }
        $out=[];
        foreach($parents as $item){
            $parent=$this->brain->pageById((string)($item['id']??''))??$item;
            if($this->language($parent)!==$language)$parent=$this->translations($parent)[$language]??null;
            if(!$parent||empty($parent['published'])||($parent['id']??null)===($page['id']??null))continue;
            $out[(string)$parent['id']]=$parent;
        }
        return array_values($out);
    }

    /** Promote matching descendants past a container in another language. */
    private function tree(array $nodes,string $language,?string $homeId,array &$seen): array
    {
        $out=[];
        foreach($nodes as $node){
            $id=(string)($node['id']??'');
            $children=$this->tree($node['children']??[],$language,$homeId,$seen);
            $page=$this->brain->pageById($id);
            if($id===$homeId || ($page && $this->language($page)!==$language)){
                array_push($out,...$children);
            }elseif(!isset($seen[$id])){
                $seen[$id]=true;
                $node['children']=$children;
                if(!empty($node['published']) || $children) $out[]=$node;
            }else{
                array_push($out,...$children);
            }
        }
        return $out;
    }

    /** Map the existing editorial tree to translations, including Jump-only pages. */
    private function translatedTree(array $nodes, string $language, ?string $homeId, array &$seen): array
    {
        $out=[];
        foreach($nodes as $node){
            $children=$this->translatedTree($node['children']??[],$language,$homeId,$seen);
            $source=$this->brain->pageById((string)($node['id']??''));
            $target=$source ? ($this->translations($source)[$language]??null) : null;
            $hidden=$target && in_array(strtolower(trim((string)($target['explicit_meta']['navigation']??'yes'))),['no','false','0','off','hidden'],true);
            if(!$target || $hidden || ($target['id']??null)===$homeId || isset($seen[$target['id']])){
                array_push($out,...$children);
                continue;
            }
            $seen[$target['id']]=true;
            $out[]=['id'=>$target['id'],'title'=>$target['title'],'url'=>$target['url'],
                'published'=>true,'structural'=>false,'children'=>$children];
        }
        return $out;
    }

    private function mergeTrees(array $primary, array $extra): array
    {
        foreach($extra as $node){
            $found=false;
            foreach($primary as &$existing){
                if(($existing['id']??null)===($node['id']??null)){
                    $existing['children']=$this->mergeTrees($existing['children']??[],$node['children']??[]);
                    $found=true;break;
                }
            }
            unset($existing);
            if(!$found) $primary[]=$node;
        }
        return $primary;
    }

    public function navigation(string $language): array
    {
        $home=$this->home($language);$homeId=$home['id']??null;$seen=[];
        $nodes=$this->brain->navigationTree();
        // A language homepage may be a Jump or a disconnected root, not a child of NL.
        if($homeId && ($home['url']??'')!=='/') $nodes=array_merge($this->brain->navigationBranch($homeId),$nodes);
        $tree=$this->tree($nodes,$language,$homeId,$seen);
        $translatedSeen=[];
        $mapped=$this->translatedTree($this->brain->navigationTree(),$language,$homeId,$translatedSeen);
        $tree=$this->mergeTrees($mapped,$tree);
        $flat=array_values(array_filter($tree,static fn($n)=>!empty($n['published'])));
        if($home){$home['home']=true;$home['children']=[];}
        return [$flat,$tree,$home];
    }

    public function localUrl(string $path,string $language): string
    {
        if($path==='/') return (string)($this->home($language)['url']??$path);
        $page=$this->brain->pageByUrl($path);
        if(!$page) return $path;
        return (string)($this->translations($page)[$language]['url']??$path);
    }

    public function switchHtml(array $page,callable $url): string
    {
        $translations=$this->translations($page);
        if(count($translations)<2) return '';
        $esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $labels=['nl'=>'Nederlands','en'=>'English','fr'=>'Français','de'=>'Deutsch','es'=>'Español','ar'=>'العربية','he'=>'עברית'];
        $out='<nav class="tlf-site-languages control-button" data-tlf-language-switch aria-label="'.($this->language($page)==='nl'?'Taal kiezen':'Choose language').'">';
        $first=true;
        foreach($translations as $code=>$target){
            if(!$first) $out.='<span class="tlf-language-divider" aria-hidden="true">|</span>';
            $first=false;
            $label=strtoupper($code);
            $fullLabel=$labels[$code]??$code;
            if($target['id']===$page['id']) $out.='<span lang="'.$esc($code).'" title="'.$esc($fullLabel).'" aria-label="'.$esc($fullLabel).'" aria-current="page">'.$esc($label).'</span>';
            else $out.='<a lang="'.$esc($code).'" title="'.$esc($fullLabel).'" aria-label="'.$esc($fullLabel).'" hreflang="'.$esc($code).'" rel="alternate" href="'.$esc($url((string)$target['url'])).'">'.$esc($label).'</a>';
        }
        return $out.'</nav>';
    }

    public function applyHtmlLanguage(string $html,string $language): string
    {
        $dir=in_array(explode('-',$language)[0],['ar','he','fa','ur'],true)?'rtl':'ltr';
        return preg_replace_callback('~<html\b[^>]*>~i',static function($m)use($language,$dir){
            $tag=preg_replace('~\s+(?:lang|dir)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i','',$m[0]);
            return substr($tag,0,-1).' lang="'.$language.'" dir="'.$dir.'">';
        },$html,1)??$html;
    }

    public static function switchCss(): string
    {
        return '.tlf-site-languages{display:inline-flex;flex:none;align-items:center;justify-content:center;gap:.5rem;font:inherit;line-height:1;min-height:40px;padding:8px 14px;border:1px solid rgba(255,255,255,.25);border-radius:999px;background:rgba(8,9,11,.66);color:#fff;box-sizing:border-box;white-space:nowrap}.tlf-site-languages a,.tlf-site-languages span{color:inherit;font-size:.85rem;letter-spacing:.04em;text-decoration:none}.tlf-site-languages a{opacity:.72}.tlf-site-languages a:hover{opacity:1;text-decoration:underline}.tlf-site-languages [aria-current=page]{font-weight:700;text-decoration:underline;text-underline-offset:4px}.tlf-site-languages .tlf-language-divider{opacity:.4}.tlf-site-languages a:focus-visible{outline:2px solid currentColor;outline-offset:4px}.home-poster .site-controls .tlf-site-languages{min-height:44px;padding:10px 15px;border-color:var(--home-border,rgba(255,255,255,.25));background:rgba(8,9,11,.66);backdrop-filter:blur(14px);color:var(--home-text,#fff)}@media(max-width:600px){.site-header-bar{flex-wrap:wrap}.tlf-site-languages{padding:8px 10px;gap:.35rem}}';
    }
}
