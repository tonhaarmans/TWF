<?php
declare(strict_types=1);

/**
 * Source-neutral build-time "continue exploring" projection.
 *
 * Selection uses only the publication-filtered canonical repository. Themes own
 * presentation; projects can choose a class prefix and labels. No runtime PHP is
 * required on the published site.
 */
final class DiscoverRenderer
{
    public static function enabledForPage(array $page,string $template,array $site): bool
    {
        $features=is_array($site['features']??null)?$site['features']:[];
        $cfg=is_array($features['discover']??null)?$features['discover']:[];
        if(empty($cfg['enabled'])) return false;
        if($template==='home' && empty($cfg['include_home'])) return false;
        $url=(string)($page['url']??'');
        $exclude=is_array($cfg['exclude']??null)?$cfg['exclude']:[];
        return !in_array($url,$exclude,true);
    }

    public static function render(array $page,BrainRepository $brain,array $site): string
    {
        $features=is_array($site['features']??null)?$site['features']:[];
        $cfg=is_array($features['discover']??null)?$features['discover']:[];
        $prefix=trim((string)($cfg['class_prefix']??'rp-discover')) ?: 'rp-discover';
        if(!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/',$prefix)) $prefix='rp-discover';
        $max=max(0,min(6,(int)($cfg['max_recommendations']??3)));

        $nav=$brain->brainNavigationForPage($page);
        $siblings=self::clickable((array)($nav['siblings']??[]));
        $currentId=(string)($page['id']??'');
        $previous=null; $next=null;

        // The canonical relation API does not encode route direction. A stable
        // sibling order (metadata order, then title) provides a reproducible route.
        if($siblings!==[]){
            // relationItems excludes current sibling; insert current by its same
            // sort semantics, then pick neighbours.
            $route=$siblings;
            $route[]=['id'=>$currentId,'title'=>(string)($page['title']??''),'url'=>(string)($page['url']??''),'published'=>true];
            usort($route,static fn(array $a,array $b):int=>strnatcasecmp((string)$a['title'],(string)$b['title']));
            foreach($route as $i=>$item){
                if((string)($item['id']??'')!==$currentId) continue;
                if($i>0) $previous=$route[$i-1];
                if($i+1<count($route)) $next=$route[$i+1];
                break;
            }
        }

        $recommended=[]; $seen=[$currentId=>true];
        foreach([$previous,$next] as $item) if(is_array($item)&&($item['id']??'')!=='') $seen[(string)$item['id']]=true;
        $sources=[
            ['items'=>self::clickable((array)($nav['jumps']??[])),'reason'=>'related-to'],
            ['items'=>$siblings,'reason'=>'same-group'],
            ['items'=>self::clickable((array)($nav['children']??[])),'reason'=>'route-nearby'],
            ['items'=>self::clickable((array)($nav['parents']??[])),'reason'=>'route-nearby'],
        ];
        foreach($sources as $source){
            foreach($source['items'] as $item){
                $id=(string)($item['id']??''); if($id===''||isset($seen[$id])) continue;
                $target=$brain->pageById($id); if(!$target||empty($target['published'])) continue;
                $seen[$id]=true;
                $recommended[]=['page'=>$target,'reason'=>$source['reason']];
                if(count($recommended)>=$max) break 2;
            }
        }
        if($previous===null && $next===null && $recommended===[]) return '';

        $h='<aside class="'.self::e($prefix).'" aria-labelledby="rp-discover-title">'
          .'<header class="'.self::e($prefix).'__header"><p class="'.self::e($prefix).'__eyebrow">Discover</p>'
          .'<h2 id="rp-discover-title">Continue exploring</h2></header>';
        if($previous!==null||$next!==null){
            $h.='<nav class="'.self::e($prefix).'__route" aria-label="Reading route">';
            if($previous!==null) $h.=self::routeLink($previous,'previous','Previous',$prefix);
            else $h.='<span aria-hidden="true"></span>';
            if($next!==null) $h.=self::routeLink($next,'next','Next',$prefix);
            $h.='</nav>';
        }
        if($recommended!==[]){
            $h.='<section class="'.self::e($prefix).'__related" aria-labelledby="rp-discover-related-title"><h3 id="rp-discover-related-title">Explore another angle</h3><ul class="'.self::e($prefix).'__list">';
            foreach($recommended as $r){
                $p=$r['page']; $summary=trim((string)($p['description']??$p['summary']??$p['explicit_meta']['description']??''));
                $h.='<li class="'.self::e($prefix).'__item"><a class="'.self::e($prefix).'__card" href="'.self::e((string)($p['url']??'/')).'">'
                  .'<span class="'.self::e($prefix).'__kind">'.self::e(self::reasonLabel((string)$r['reason'])).'</span>'
                  .'<strong class="'.self::e($prefix).'__title">'.self::e((string)($p['title']??'')).'</strong>';
                if($summary!=='') $h.='<span class="'.self::e($prefix).'__description">'.self::e($summary).'</span>';
                $h.='</a></li>';
            }
            $h.='</ul></section>';
        }
        return $h.'</aside>';
    }

    private static function clickable(array $items): array { return array_values(array_filter($items,static fn(array $i):bool=>!empty($i['published'])&&is_string($i['url']??null)&&($i['url']??'')!=='')); }
    private static function routeLink(array $item,string $direction,string $label,string $prefix): string
    {
        return '<a class="'.self::e($prefix).'__route-link '.self::e($prefix).'__route-link--'.$direction.'" href="'.self::e((string)$item['url']).'">'
            .'<span class="'.self::e($prefix).'__direction">'.$label.'</span><span class="'.self::e($prefix).'__route-title">'.self::e((string)$item['title']).'</span></a>';
    }
    private static function reasonLabel(string $reason): string { return match($reason){'contrasts-with'=>'A contrasting view','develops'=>'Develops','illustrates'=>'Illustrates','questions'=>'Questions','related-to'=>'Related','route-nearby'=>'Along the route','same-group'=>'In the same theme',default=>'Explore'}; }
    private static function e(string $v): string { return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
}
