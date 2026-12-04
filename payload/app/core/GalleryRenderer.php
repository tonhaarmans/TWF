<?php
declare(strict_types=1);
final class GalleryRenderer {
 public static function render(string $root,array $page,array $site):string {
  $file=$root.'/gallery.json';if(!is_file($file))return '';$g=json_decode((string)file_get_contents($file),true);if(!is_array($g)||empty($g['items']))return '';
  $target=(string)($g['page']??'@home');$home=!empty($page['home'])||!empty($page['meta']['home'])||($page['url']??'')==='/';if($target==='@home'?!$home:$target!==(string)($page['id']??''))return '';
  $layout=(string)($g['layout']??'grid');if(!in_array($layout,['grid','masonry','slideshow'],true))return '';
  $e=fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$base=rtrim((string)($site['base_path']??''),'/');
  $out='<section class="tlf-photo-gallery" data-layout="'.$layout.'" aria-label="Photo gallery">';if(($g['title']??'')!=='')$out.='<h2>'.$e($g['title']).'</h2>';
  $out.='<div class="tlf-gallery-photos">';foreach($g['items'] as $i){$id=(string)($i['id']??'');if(!preg_match('/^[a-f0-9]{64}\.(png|jpg|gif|webp)$/',$id)||!is_file($root.'/images/gallery/'.$id))continue;$url=$base.'/images/gallery/'.$id;$out.='<figure><a href="'.$e($url).'" class="tlf-gallery-open" aria-label="'.$e('Open photo: '.($i['alt']?:'photo')).'"><img src="'.$e($url).'" alt="'.$e($i['alt']??'').'" loading="lazy" width="'.(int)($i['width']??0).'" height="'.(int)($i['height']??0).'"></a>';if(($i['caption']??'')!=='')$out.='<figcaption>'.$e($i['caption']).'</figcaption>';$out.='</figure>';}
  $out.='</div><div class="tlf-gallery-controls" hidden><button type="button" data-step="-1" aria-label="Previous photo">◀</button><span class="tlf-gallery-status" aria-live="polite"></span><button type="button" data-step="1" aria-label="Next photo">▶</button><button type="button" class="tlf-gallery-play">Play</button></div></section>';
  $out.='<style>'.file_get_contents(__DIR__.'/gallery/gallery.css').'</style><script>'.file_get_contents(__DIR__.'/gallery/gallery.js').'</script>';return $out;
 }
}
