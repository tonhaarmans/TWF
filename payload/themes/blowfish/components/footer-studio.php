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
<footer class="sf-footer"><div class="sf-footer-inner">
<?php if($left!==''):?><p class="sf-footer-site"><a class="sf-brand" href="<?=htmlspecialchars($url('/'),ENT_QUOTES,'UTF-8')?>"><svg viewBox="0 0 48 30" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 4H30L16 26H3Z" fill="currentColor" stroke="none"/><path d="M34 4H46L32 26H20Z" fill="currentColor" stroke="none"/></svg><?=htmlspecialchars($left,ENT_QUOTES,'UTF-8')?></a></p><?php endif;?>
<p class="sf-footer-meta"><?=htmlspecialchars($right,ENT_QUOTES,'UTF-8')?></p>
</div></footer>
