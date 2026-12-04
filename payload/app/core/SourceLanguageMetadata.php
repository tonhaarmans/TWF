<?php
declare(strict_types=1);
/** Shared metadata contract for file importers; explicit routes remain author-owned. */
function tlf_source_language_metadata(array $node,array $fields): array {
    $meta=is_array($node['meta']??null)?$node['meta']:[];
    $language=strtolower(trim((string)($fields['language']??'')));
    if($language!==''){
        if(!preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/D',$language))throw new RuntimeException('Invalid page language: '.$language);
        $meta['language']=$language;
    }
    $key=trim((string)($fields['translation_key']??$fields['translation-key']??''));
    if($key!=='')$meta['translation_key']=$key;
    $route=trim((string)($fields['page-url']??$fields['url']??''));
    if($route!==''){
        if(!str_starts_with($route,'/') || str_starts_with($route,'//') || preg_match('~[\\\\\x00-\x20?#]~',$route) || preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)~',$route))throw new RuntimeException('Page URL must be a safe internal path.');
        if(!empty($node['home']) && $route!=='/')throw new RuntimeException('The global homepage URL must remain /.');
        $node['url']=$route==='/'?'/':rtrim($route,'/').'/';
    }
    $node['meta']=$meta;return $node;
}
