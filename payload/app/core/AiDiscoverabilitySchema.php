<?php
declare(strict_types=1);
/**
 * Additive AI discoverability structured data.
 * Never infer editorial publication dates or article authors from filenames.
 * Called after theme rendering so list items reflect links visible on the page.
 */
final class AiDiscoverabilitySchema
{
    public static function siteName(array $site): string
    {
        $name=trim((string)($site['name']??''));
        if($name!=='') return $name;
        $id=strtoupper(trim((string)($site['project']['id']??'')));
        $host=strtolower((string)(parse_url((string)($site['base_url']??''),PHP_URL_HOST)??''));
        if($id==='WOW3'||$id==='WOW'||$host==='wideopenwindows.be'||$host==='www.wideopenwindows.be'){
            return 'Wide Open Windows';
        }
        $url=(string)($site['base_url']??'');
        $host=(string)(parse_url($url,PHP_URL_HOST)??'');
        if($host!=='') return $host;
        $project=trim((string)($site['project']['id']??''));
        return $project!==''?$project:'Website';
    }

    public static function enhance(
        array $site,?array $page,string $html,string $pageUrl,string $siteUrl,
        string $siteName,string $title,string $description,string $published,string $updated,string $lang
    ): array {
        $results=[];
        if(!$page) return $results;
        $rawPath=(string)($page['url']??'/');
        $path='/'.trim($rawPath,'/').'/';
        if($path==='//') $path='/';
        $isWow=in_array(strtoupper((string)($site['project']['id']??'')),['WOW','WOW3'],true);
        $isHome=$path==='/'||($isWow&&$path==='/en/');
        if($isHome && $isWow){
            $results[]=[
                '@context'=>'https://schema.org','@type'=>'Organization',
                '@id'=>rtrim($siteUrl,'/').'/#organization',
                'name'=>'Wide Open Windows','url'=>$siteUrl,
                'founder'=>['@type'=>'Person','name'=>'Ton Haarmans'],
            ];
        }
        // Explicit Schema.org role is independent of the visual/page template type.
        // Supported Note metadata: schema: article|collection|about|profile|webpage|none
        $meta=(array)($page['explicit_meta']??[]);
        $role=strtolower(trim((string)($meta['schema']??($meta['schema-type']??''))));
        $aliases=[
            'article'=>'article','blogposting'=>'article','blogpost'=>'article',
            'collection'=>'collection','collectionpage'=>'collection','list'=>'collection',
            'about'=>'about','aboutpage'=>'about',
            'profile'=>'profile','profilepage'=>'profile',
            'webpage'=>'webpage','page'=>'webpage',
            'none'=>'none',
        ];
        $role=$aliases[$role]??'';
        $type=strtolower(trim((string)($meta['type']??($page['type']??''))));
        if($role===''){
            if(in_array($type,['article','essay','post','blog','blogpost','newsarticle'],true))$role='article';
            elseif(in_array($type,['list','collection','index'],true))$role='collection';
            elseif($isWow&&in_array($path,['/contents/4levenswerelden/','/contents/en/4lifeworlds/'],true))$role='article';
            elseif($isWow&&in_array($path,[
                '/contents/boeken/','/contents/en/books/','/contents/essays/','/contents/en/essays/',
                '/contents/studies/','/contents/en/studies/'
            ],true))$role='collection';
        }
        if(!$isHome && $role==='article'){
            $article=[
                '@context'=>'https://schema.org','@type'=>'Article',
                '@id'=>$pageUrl.'#article','headline'=>$title,
                'mainEntityOfPage'=>['@type'=>'WebPage','@id'=>$pageUrl],
                'inLanguage'=>$lang?:'en',
            ];
            if($description!=='')$article['description']=$description;
            if($published!=='')$article['datePublished']=$published;
            if($updated!=='')$article['dateModified']=$updated;
            $author=trim((string)($meta['author']??''));
            if($author!=='')$article['author']=['@type'=>'Person','name'=>$author];
            elseif($isWow)$article['author']=['@type'=>'Person','name'=>'Ton Haarmans'];
            if($isWow)$article['publisher']=['@type'=>'Organization','name'=>'Wide Open Windows','url'=>$siteUrl];
            $results[]=$article;
        }
        if(!$isHome && in_array($role,['collection','about','profile'],true)){
            $pageType=['collection'=>'CollectionPage','about'=>'AboutPage','profile'=>'ProfilePage'][$role];
            $typed=[
                '@context'=>'https://schema.org','@type'=>$pageType,
                '@id'=>$pageUrl.'#schema-page','name'=>$title,
                'url'=>$pageUrl,'inLanguage'=>$lang?:'en',
            ];
            if($description!=='')$typed['description']=$description;
            if($role==='profile'){
                $person=trim((string)($meta['person']??($meta['author']??'')));
                if($person!=='')$typed['mainEntity']=['@type'=>'Person','name'=>$person];
            }
            $results[]=$typed;
        }
        if($role==='collection'){
            $items=self::documentLinks($html,$pageUrl);
            if($items){
                $results[]=[
                    '@context'=>'https://schema.org','@type'=>'ItemList',
                    '@id'=>$pageUrl.'#items','name'=>$title,
                    'numberOfItems'=>count($items),'itemListElement'=>$items,
                ];
            }
        }
        return $results;
    }

    private static function documentLinks(string $html,string $pageUrl): array
    {
        // Read links without reserializing or otherwise changing the source HTML.
        if(!preg_match_all('~<a\b([^>]*)>(.*?)</a\s*>~is',$html,$links,PREG_SET_ORDER))return [];
        $items=[];$seen=[];
        foreach($links as $link){
            if(!preg_match('~\bhref\s*=\s*(["\'])(.*?)\1~is',$link[1],$m))continue;
            $href=html_entity_decode(trim($m[2]),ENT_QUOTES|ENT_HTML5,'UTF-8');
            if(!preg_match('~\.pdf(?:[?#]|$)~i',$href))continue;
            if(preg_match('~^(?:https?:)?//~i',$href)){
                $url=$href;
            }elseif(str_starts_with($href,'/')){
                $parsed=parse_url($pageUrl);
                $url=(string)($parsed['scheme']??'https').'://'.(string)($parsed['host']??'').$href;
            }else{
                $url=rtrim($pageUrl,'/').'/'.ltrim($href,'/');
            }
            if(isset($seen[$url]))continue;
            $text=trim(preg_replace('~\s+~u',' ',strip_tags($link[2]))??'');
            if($text==='')continue;
            $seen[$url]=true;
            $items[]=['@type'=>'ListItem','position'=>count($items)+1,'name'=>$text,'url'=>$url];
        }
        return $items;
    }
}
