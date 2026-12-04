<?php
declare(strict_types=1);

/**
 * Source-neutral build-time renderer for dynamic/structured pages.
 * Production output remains static except for explicitly configured form handlers.
 */
final class StructuredPageRenderer
{
    public static function render(array $page, BrainRepository $brain, array $site): string
    {
        $sp=is_array($page['structured_page']??null)?$page['structured_page']:[];
        $kind=strtolower(trim((string)($sp['kind']??'')));

        if($kind==='downloads') return self::downloads($sp,$brain,$site);
        if($kind==='collection') return self::collection($page,$sp,$brain,$site);
        // Reader reflections are a project-level page feature. Publisher
        // appends the form once to each eligible page.
        if($kind==='reflection') return '';

        // Generic collection pages imported from older sites may predate
        // structuredPage metadata. Their graph relations are still canonical.
        if(strtolower(trim((string)($page['type']??'')))==='collection') {
            return self::collection($page,['kind'=>'collection','query'=>['children'=>true]],$brain,$site);
        }
        return '';
    }

    private static function collection(array $page,array $sp,BrainRepository $brain,array $site): string
    {
        $q=is_array($sp['query']??null)?$sp['query']:[];
        $items=[];
        if(!empty($q['children'])) {
            $items=$brain->childrenForPage($page);
        } else {
            foreach($brain->allPages() as $candidate){
                if(empty($candidate['published'])||($candidate['id']??'')===($page['id']??'')) continue;
                $type=trim((string)($q['type']??''));
                if($type!=='' && strtolower((string)($candidate['type']??''))!==strtolower($type)) continue;
                if(isset($q['status']) && strtolower((string)$q['status'])!=='published') continue;
                if(!empty($q['requires']) && trim((string)self::field($candidate,(string)$q['requires']))==='') continue;
                $items[]=$candidate;
            }
        }
        self::sortCollection($items,(string)($q['sort']??''));
        $limit=(int)($q['limit']??0); if($limit>0)$items=array_slice($items,0,$limit);
        if(!$items)return '<p class="rp-collection-empty">No published items found.</p>';

        if((string)($q['groupBy']??'')==='month') return self::recentUpdates($items,$brain,$site);

        $source=strtolower(str_replace('\\','/',(string)($sp['sourceFile']??'')));
        if(str_ends_with($source,'/publications/essays/index.php')) return self::essayIndex($items,$brain,$site);

        $base=(string)($site['base_path']??'');
        $h='<div class="rp-collection"><div class="rp-collection-grid">';
        foreach($items as $x){
            $url=$brain->linkUrl((string)($x['url']??''),$base);
            $h.='<article class="rp-collection-card"><h2 class="rp-collection-title"><a href="'.self::e($url).'">'.self::e((string)($x['title']??'')).'</a></h2>';
            $description=trim((string)self::field($x,'description'));
            if($description!=='')$h.='<p class="rp-collection-description">'.self::e($description).'</p>';

            $updated=trim((string)self::field($x,'updated'));
            $tags=self::tags($x);
            if($updated!==''||$tags!==[]){
                $h.='<div class="rp-collection-meta">';
                if($updated!=='')$h.='<time datetime="'.self::e($updated).'">'.self::e($updated).'</time>';
                if($tags!==[]){
                    $h.='<div class="rp-collection-tags" aria-label="Themes">';
                    foreach($tags as $tag)$h.='<span class="rp-collection-tag">'.self::e($tag).'</span>';
                    $h.='</div>';
                }
                $h.='</div>';
            }
            $h.='</article>';
        }
        return $h.'</div></div>';
    }


    private static function essayIndex(array $items,BrainRepository $brain,array $site): string
    {
        $base=(string)($site['base_path']??'');
        $h='<ul class="essay-list">';
        foreach($items as $x){
            $url=$brain->linkUrl((string)($x['url']??''),$base);
            $description=trim((string)self::field($x,'description'));
            $updated=trim((string)self::field($x,'updated'));
            $tags=self::tags($x);
            $h.='<li class="essay-item"><article><h2 class="essay-title"><a href="'.self::e($url).'">'.self::e((string)($x['title']??'')).'</a></h2>';
            if($description!=='') $h.='<p class="essay-description">'.self::e($description).'</p>';
            if($updated!==''||$tags!==[]){
                $h.='<div class="essay-meta">';
                if($updated!=='') $h.='<time datetime="'.self::e($updated).'">'.self::e($updated).'</time>';
                if($tags!==[]){
                    $h.='<div class="essay-tags" aria-label="Essay themes">';
                    foreach($tags as $tag) $h.='<span class="essay-tag">'.self::e($tag).'</span>';
                    $h.='</div>';
                }
                $h.='</div>';
            }
            $h.='</article></li>';
        }
        return $h.'</ul>';
    }

    private static function recentUpdates(array $items,BrainRepository $brain,array $site): string
    {
        $base=(string)($site['base_path']??'');
        $h='<div class="recent-updates__months">';
        $lastMonth='';
        foreach($items as $x){
            $raw=trim((string)self::field($x,'updated'));
            $ts=$raw!==''?strtotime($raw):false;
            if($ts===false) continue;
            $month=date('F Y',$ts);
            if($month!==$lastMonth){
                if($lastMonth!=='')$h.='</ol></section>';
                $h.='<section class="recent-updates__month"><h2 class="recent-updates__month-title">'.self::e($month).'</h2><ol class="recent-updates__list">';
                $lastMonth=$month;
            }
            $url=$brain->linkUrl((string)($x['url']??''),$base);
            $type=self::typeLabel($x);
            $description=trim((string)self::field($x,'description'));
            $h.='<li class="recent-updates__item"><article class="recent-updates__entry">';
            $h.='<div class="recent-updates__meta"><time datetime="'.self::e($raw).'">'.self::e(date('j F',$ts)).'</time><span class="recent-updates__type">'.self::e($type).'</span></div>';
            $h.='<h3 class="recent-updates__title"><a href="'.self::e($url).'">'.self::e((string)($x['title']??'')).'</a></h3>';
            if($description!=='')$h.='<p class="recent-updates__description">'.self::e($description).'</p>';
            $h.='</article></li>';
        }
        if($lastMonth!=='')$h.='</ol></section>';
        return $h.'</div>';
    }

    private static function sortCollection(array &$items,string $spec): void
    {
        $parts=array_values(array_filter(array_map('trim',explode(',',$spec))));
        if(!$parts)$parts=['title-asc'];
        usort($items,static function(array $a,array $b)use($parts):int{
            foreach($parts as $part){
                $dir=str_ends_with(strtolower($part),'-desc')?-1:1;
                $field=preg_replace('/-(asc|desc)$/i','',$part);
                $av=(string)self::field($a,(string)$field);
                $bv=(string)self::field($b,(string)$field);
                $key=strtolower((string)$field);
                $cmp=in_array($key,['updated','publisheddate','published-date','feeddate','feed-date','listingdate','listing-date'],true)?strcmp($av,$bv):strnatcasecmp($av,$bv);
                if($cmp!==0)return $dir*$cmp;
            }
            return strnatcasecmp((string)($a['title']??''),(string)($b['title']??''));
        });
    }

    private static function field(array $page,string $field): mixed
    {
        $normalized=strtolower(str_replace('_','-',trim($field)));
        if(in_array($normalized,['listing-date','listingdate'],true)){
            foreach(['feed_date','feed-date','updated','published_date','published-date'] as $k){
                if(array_key_exists($k,$page) && $page[$k]!==null && $page[$k]!=='') return $page[$k];
                if(isset($page['explicit_meta']) && is_array($page['explicit_meta']) && array_key_exists($k,$page['explicit_meta']) && $page['explicit_meta'][$k]!=='') return $page['explicit_meta'][$k];
            }
            return '';
        }
        $aliases=[
            'description'=>['description','summary'],
            'summary'=>['summary','description'],
            'feeddate'=>['feed_date','feed-date'],
            'feed-date'=>['feed_date','feed-date'],
            'publisheddate'=>['published_date','published-date'],
            'published-date'=>['published_date','published-date'],
        ];
        $keys=$aliases[strtolower($field)]??[$field,str_replace('-','_',$field),str_replace('_','-',$field)];
        foreach($keys as $k){
            if(array_key_exists($k,$page) && $page[$k]!==null && $page[$k]!=='') return $page[$k];
            if(isset($page['explicit_meta']) && is_array($page['explicit_meta']) && array_key_exists($k,$page['explicit_meta'])) return $page['explicit_meta'][$k];
        }
        return '';
    }

    private static function tags(array $page): array
    {
        $raw=self::field($page,'tags');
        if(is_string($raw)) $raw=preg_split('/\s*,\s*/u',$raw)?:[];
        if(!is_array($raw)) return [];
        return array_values(array_filter(array_map(static fn($v)=>trim((string)$v),$raw),static fn($v)=>$v!==''));
    }

    private static function typeLabel(array $page): string
    {
        $type=strtolower(trim((string)($page['type']??'')));
        $map=['essay'=>'Essay','book'=>'Book','perspective'=>'Perspective','observation'=>'Observation','investigation'=>'Investigation','project'=>'Project','resource'=>'Resource','method'=>'Method','reflection'=>'Reflection','page'=>'Page','collection'=>'Collection'];
        return $map[$type]??($type!==''?ucfirst($type):'Page');
    }

    public static function reflectionForm(array $page,array $site): string
    {
        $forms=is_array($site['forms']??null)?$site['forms']:[];
        if(empty($forms['enabled'])||strtolower(trim((string)($forms['provider']??'')))!=='php') return '';

        $title=(string)($page['title']??'Untitled page');
        $url=(string)($page['url']??'/');
        return '<section class="reader-reflections" aria-labelledby="reader-reflections-title">'
            .'<h2 id="reader-reflections-title">Leave a reflection</h2>'
            .'<p class="reader-reflections-intro">If this page prompted a thought, question or observation, you can send it to Wide Open Windows. Nothing is published automatically.</p>'
            .'<form method="post" action="/_bwp/forms/submit" class="reader-reflections-form" autocomplete="off" data-bwp-submit="fetch" data-success-message="Thank you. Your reflection has been received." data-error-message="Sorry, your reflection could not be sent. Please try again.">'
            .'<input type="hidden" hidden name="_csrf" value="">'
            .'<input type="hidden" hidden name="_form" value="reader-reflection">'
            .'<input type="hidden" hidden name="_success" value="'.self::e($url).'?reflection=sent">'
            .'<input type="hidden" hidden name="_failure" value="'.self::e($url).'?reflection=error">'
            .'<input type="hidden" hidden name="page_title" value="'.self::e($title).'">'
            .'<input type="hidden" hidden name="page_url" value="'.self::e($url).'">'
            .'<div class="reader-reflections-trap" aria-hidden="true" style="position:absolute!important;left:-10000px!important;top:auto!important;width:1px!important;height:1px!important;overflow:hidden!important;opacity:0!important;pointer-events:none!important"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
            .'<p><label>Name <small>(optional)</small><br><input type="text" name="name" maxlength="100" autocomplete="name"></label></p>'
            .'<p><label>Email <small>(not published)</small><br><input type="email" name="email" maxlength="254" required autocomplete="email"></label></p>'
            .'<p><label>Your reflection<br><textarea name="reflection" rows="5" maxlength="4000" minlength="10" required></textarea></label></p>'
            .'<p><button type="submit">Send reflection</button></p>'
            .'<p class="reader-reflections-note"><small>Submissions are moderated. Sending a reflection does not mean it will be published.</small></p>'
            .'</form></section>';
    }

    private static function downloads(array $sp,BrainRepository $brain,array $site): string
    {
        $sections=is_array($sp['sections']??null)?$sp['sections']:[];
        $intro=is_array($sp['introduction']??null)?$sp['introduction']:[];
        $h='<div class="downloads-introduction">'; foreach($intro as $p)$h.='<p>'.self::e((string)$p).'</p>'; $h.='</div>';
        $base=(string)($site['base_path']??'');
        foreach($sections as $section){
            $h.='<section class="downloads-section"><h2>'.self::e((string)($section['title']??'')).'</h2>';
            $si=trim((string)($section['introduction']??'')); if($si!=='')$h.='<p class="downloads-section-introduction">'.self::e($si).'</p>';
            $h.='<div class="downloads-grid">';
            foreach((array)($section['items']??[]) as $d){
                $h.='<article class="download-card"><div class="download-card-content"><h3>'.self::e((string)($d['title']??'')).'</h3><p class="download-description">'.self::e((string)($d['description']??'')).'</p>';
                if(is_array($d['review']??null))$h.='<blockquote class="download-review"><p>“'.self::e((string)($d['review']['quote']??'')).'”</p><footer>— '.self::e((string)($d['review']['source']??'')).'</footer></blockquote>';
                $href=$brain->linkUrl((string)($d['file']??''),$base);
                $h.='</div><p class="download-action"><a class="download-button" href="'.self::e($href).'" target="_blank" rel="noopener">'.self::e((string)($d['button']??'Download')).'</a></p></article>';
            }
            $h.='</div></section>';
        }
        $use=trim((string)($sp['use']??'')); if($use!=='')$h.='<section class="downloads-use"><h2>Use</h2><p>'.self::e($use).'</p></section>';
        return $h;
    }

    private static function e(string $v):string{return htmlspecialchars($v,ENT_QUOTES,'UTF-8');}
}
