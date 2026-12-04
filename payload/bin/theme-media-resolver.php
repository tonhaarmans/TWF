<?php
declare(strict_types=1);

/*
 RP 0.9 Theme Media Library resolver helper.
 Required by resolve-project-assets.php.
*/
function rp_theme_media_alias_map(string $engine,string $themeId): array {
    if($themeId==='' || !preg_match('/^[A-Za-z0-9._-]+$/',$themeId)) return [];
    $manifest=$engine.'/themes/'.$themeId.'/media/media-library.json';
    if(!is_file($manifest)) return [];
    $raw=(string)file_get_contents($manifest);
    $j=json_decode($raw,true);
    if(!is_array($j) || !is_array($j['aliases']??null)) return [];
    $out=[];
    foreach($j['aliases'] as $name=>$entry){
        if(!is_array($entry)) continue;
        $file=ltrim(str_replace('\\','/',trim((string)($entry['file']??''))),'/');
        if($file==='' || str_contains($file,'..')) continue;
        $src=$engine.'/themes/'.$themeId.'/media/'.$file;
        if(is_file($src)) $out['@'.strtolower($themeId).'/'.strtolower((string)$name)]='theme-media/'.$themeId.'/'.$file;
    }
    return $out;
}
