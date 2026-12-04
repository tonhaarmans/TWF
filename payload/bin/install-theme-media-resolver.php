<?php
declare(strict_types=1);
$engine=dirname(__DIR__);
$file=$engine.'/bin/resolve-project-assets.php';
if(!is_file($file)) throw new RuntimeException('resolve-project-assets.php not found.');
$s=(string)file_get_contents($file);
$backup=$file.'.before-theme-media-'.date('Ymd-His');
if(!copy($file,$backup)) throw new RuntimeException('Could not back up resolver.');

if(!str_contains($s,"theme-media-resolver.php")){
    $anchor="$engine = dirname(__DIR__);";
    $rep=$anchor."\nrequire_once __DIR__ . '/theme-media-resolver.php';";
    if(!str_contains($s,$anchor)) throw new RuntimeException('Resolver engine anchor not found.');
    $s=str_replace($anchor,$rep,$s,1);
}

$anchor2="    $graph=loadJson($graphFile);";
if(!str_contains($s,'$themeMediaAliases=')){
    $block=<<<'PHP'

    $projectCfg=is_file($project.'/project.json')?loadJson($project.'/project.json'):[];
    $activeTheme=strtolower(trim((string)($projectCfg['theme']??'default')));
    $themeMediaAliases=rp_theme_media_alias_map($engine,$activeTheme);
PHP;
    if(!str_contains($s,$anchor2)) throw new RuntimeException('Resolver graph anchor not found.');
    $s=str_replace($anchor2,$anchor2.$block,$s,1);
}

$anchor3="            $status='unresolved'; $resolved=null; $method=null;";
if(!str_contains($s,"method='theme-media-alias'")){
    $block=<<<'PHP'

            if(str_starts_with(trim($requested),'@')){
                $key=strtolower(trim($requested));
                if(isset($themeMediaAliases[$key])){
                    $resolved=$themeMediaAliases[$key]; $status='resolved'; $method='theme-media-alias';
                } else {
                    $status='unresolved-theme-media-alias';
                }
            }
PHP;
    if(!str_contains($s,$anchor3)) throw new RuntimeException('Resolver image anchor not found.');
    $s=str_replace($anchor3,$anchor3.$block,$s,1);
}

if(file_put_contents($file,$s,LOCK_EX)===false) throw new RuntimeException('Could not update resolver.');
echo "Theme Media Library resolver installed.\nBackup: {$backup}\n";
