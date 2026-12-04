<?php
declare(strict_types=1);
$f=is_array($site['footer']??null)?$site['footer']:[];
$owner=trim((string)($f['owner']??''));
$copy=trim((string)($f['copyright']??''));
if($copy==='')$copy=date('Y');
$custom=trim((string)($themeSettings['footer_text']??''));
$siteName=trim((string)($site['name']??''));
$left=$custom!==''?$custom:$siteName;
$right='© '.$copy.($owner!==''?' '.$owner:'');
?>
<footer class="bj-footer"><div class="bj-footer-inner">
<?php if($left!==''):?><p class="bj-footer-site"><a class="bj-brand" href="<?=htmlspecialchars($url('/'),ENT_QUOTES,'UTF-8')?>"><svg viewBox="0 0 48 30" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M1 27 15 12l6 6L32 3l15 24M9 27l6-7 5 5M25 14l7-4 7 10"/></svg><?=htmlspecialchars($left,ENT_QUOTES,'UTF-8')?></a></p><?php endif;?>
<p class="bj-footer-meta"><?=htmlspecialchars($right,ENT_QUOTES,'UTF-8')?></p>
</div></footer>
