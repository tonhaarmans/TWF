<?php
declare(strict_types=1);

/**
 * Rhizome Publisher Metadata & SEO Contract — RP 0.9 / contract 0.1
 *
 * Canonical content metadata is source-neutral.
 * Core owns essential SEO output; themes may render equivalent tags but must
 * not be required to do so.
 */
final class MetadataSeoContract
{
    public const CONTRACT_VERSION = '0.1';
    public const GENERATOR_NAME = 'TransLucid Web Factory';
    public const GENERATOR_META = '<meta name="generator" content="'.self::GENERATOR_NAME.'">';

    public static function inspectProject(string $projectRoot): array
    {
        $projectRoot=rtrim($projectRoot,"/\\");
        $projectFile=$projectRoot.DIRECTORY_SEPARATOR.'project.json';
        $graphFile=$projectRoot.DIRECTORY_SEPARATOR.'graph.json';

        $errors=[];$warnings=[];$notes=[];

        $project=[];
        if(is_file($projectFile)){
            $raw=(string)@file_get_contents($projectFile);
            if(str_starts_with($raw,"\xEF\xBB\xBF")) $raw=substr($raw,3);
            $decoded=json_decode($raw,true);
            if(is_array($decoded)) $project=$decoded;
            else $errors[]='project.json is not valid JSON.';
        }else{
            $errors[]='project.json is missing.';
        }

        $graph=[];
        if(is_file($graphFile)){
            $raw=(string)@file_get_contents($graphFile);
            if(str_starts_with($raw,"\xEF\xBB\xBF")) $raw=substr($raw,3);
            $decoded=json_decode($raw,true);
            if(is_array($decoded)) $graph=$decoded;
            else $errors[]='graph.json is not valid JSON.';
        }else{
            $errors[]='graph.json is missing.';
        }

        $baseUrl=rtrim(trim((string)($project['base_url']??'')),'/');
        if($baseUrl===''){
            $warnings[]='base_url is empty. Configure the final public HTTPS URL before deployment.';
        }elseif(!preg_match('~^https://[^/]+(?:/.*)?$~i',$baseUrl)){
            $warnings[]='base_url is not HTTPS. Production canonical URLs should use HTTPS.';
        }

        $nodes=is_array($graph['nodes']??null)?$graph['nodes']:[];
        $relations=is_array($graph['relations']??null)?$graph['relations']:[];

        $published=0;$described=0;$seoTitles=0;$feedItems=0;$socialImages=0;$redirects=0;
        $canonicalSeen=[];$livePaths=[];$homeCount=0;
        $publishedNodes=[];

        foreach($nodes as $node){
            if(!is_array($node)) continue;
            $id=trim((string)($node['id']??''));
            $title=trim((string)($node['title']??($node['Name']??'')));
            $explicit=is_array($node['explicit_meta']??null)?$node['explicit_meta']:[];
            foreach(['seo-title','description','social-image','feed','feed-date','redirect-from','published-date','updated'] as $key){
                if(array_key_exists($key,$node) && !array_key_exists($key,$explicit)) $explicit[$key]=$node[$key];
            }

            $status=strtolower(trim((string)($node['status']??($explicit['status']??''))));
            $isPublished=array_key_exists('published',$node)
                ? self::boolValue($node['published'],true)
                : !in_array($status,['draft','private','unpublished'],true);
            if(!$isPublished) continue;

            $pageDefined=!empty($node['pageDefined']) || array_key_exists('url',$node) || !empty($node['home']);
            if(!$pageDefined) continue;

            $published++;
            $publishedNodes[]=$node;
            if($title==='') $errors[]='Published page has no title'.($id!==''?': '.$id:'.');

            $path=self::normalisePath((string)($node['url']??(!empty($node['home'])?'/':'/'.$id.'/')));
            if(!empty($node['home']) || $path==='/') $homeCount++;

            if(isset($canonicalSeen[$path])) $errors[]='Duplicate published URL: '.$path;
            else $canonicalSeen[$path]=true;
            $livePaths[$path]=true;

            $description=trim((string)($explicit['description']??($node['description']??($node['summary']??''))));
            if($description!=='') $described++;
            else $warnings[]='No SEO description/summary: '.$path;

            $seoTitle=trim((string)($explicit['seo-title']??''));
            if($seoTitle!=='') $seoTitles++;

            $social=trim((string)($explicit['social-image']??($node['image']??'')));
            if($social!=='') $socialImages++;

            $feed=self::boolValue($explicit['feed']??false,false);
            if($feed){
                $feedItems++;
                $date=trim((string)($explicit['feed-date']??''));
                if($date==='') $warnings[]='feed is enabled but feed-date is missing: '.$path;
                elseif(!self::validDate($date)) $warnings[]='feed-date is not YYYY-MM-DD: '.$path;
            }

            foreach(['published-date','updated'] as $dateField){
                $date=trim((string)($explicit[$dateField]??''));
                if($date!=='' && !self::validDate($date)){
                    $warnings[]=$dateField.' is not YYYY-MM-DD: '.$path;
                }
            }

            $redirectFrom=trim((string)($explicit['redirect-from']??''));
            if($redirectFrom!=='') $redirects++;
        }

        if($published>0 && $homeCount===0) $warnings[]='No published homepage was detected.';
        if($homeCount>1) $errors[]='More than one published homepage was detected.';

        foreach($publishedNodes as $node){
            $explicit=is_array($node['explicit_meta']??null)?$node['explicit_meta']:[];
            $from=trim((string)($explicit['redirect-from']??($node['redirect-from']??'')));
            if($from==='') continue;
            $from=self::normalisePath($from);
            if(isset($livePaths[$from])) $errors[]='redirect-from collides with a published URL: '.$from;
        }

        $siteSocial=trim((string)($project['social_default_image']??''));
        if($siteSocial===''){
            $notes[]='No project social_default_image is configured; themes/Core may fall back to a theme image.';
        }

        $summary=[
            'publishedPages'=>$published,
            'describedPages'=>$described,
            'explicitSeoTitles'=>$seoTitles,
            'feedItems'=>$feedItems,
            'pagesWithSocialImage'=>$socialImages,
            'redirects'=>$redirects,
            'baseUrl'=>$baseUrl,
            'sitemap'=>'Core',
            'robots'=>'Core',
            'rss'=>'Core',
            'generator'=>self::GENERATOR_NAME,
        ];

        return [
            'contractVersion'=>self::CONTRACT_VERSION,
            'valid'=>count($errors)===0,
            'errors'=>array_values(array_unique($errors)),
            'warnings'=>array_values(array_unique($warnings)),
            'notes'=>array_values(array_unique($notes)),
            'summary'=>$summary,
        ];
    }

    private static function normalisePath(string $value): string
    {
        $value=parse_url(trim($value),PHP_URL_PATH) ?: '/';
        $value='/'.trim((string)$value,'/');
        return $value==='/'?'/':$value.'/';
    }

    private static function boolValue(mixed $value,bool $fallback): bool
    {
        if(is_bool($value)) return $value;
        if(is_int($value)) return $value!==0;
        if($value===null || $value==='') return $fallback;
        $parsed=filter_var($value,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
        return $parsed??$fallback;
    }

    private static function validDate(string $value): bool
    {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        $errors=DateTimeImmutable::getLastErrors();
        return $date!==false
            && ($errors===false || ($errors['warning_count']===0 && $errors['error_count']===0))
            && $date->format('Y-m-d')===$value;
    }
}
