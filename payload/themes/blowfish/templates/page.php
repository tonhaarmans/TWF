<?php
declare(strict_types=1);
$style=(string)($themeSettings['site_style']??$themeSettings['homepage_style']??'lite');
if($style==='studio'){require __DIR__.'/page-studio.php';}elseif($style==='lowkey'){require __DIR__.'/page-lowkey.php';}else{require __DIR__.'/page-lite.php';}
