<?php declare(strict_types=1);
require_once __DIR__.'/../lib/catalog.php';
$shopRoot=$this->projectRoot;
$catalog=new TlfShopCatalog($shopRoot);
$config=json_decode((string)file_get_contents($shopRoot.'/project.json'),true,512,JSON_THROW_ON_ERROR);
$shopSettings=$themeSettings??[];
$shopClasses=[]; foreach(['website_width'=>'legacy','typography_style'=>'classic','navigation_layout'=>'top','product_columns'=>'three','product_card_style'=>'flat','text_link_style'=>'legacy'] as $k=>$v) $shopClasses[]='shop-'.str_replace('_','-',$k).'-'.($shopSettings[$k]??$v);
$demo=(bool)($config['shop']['demo']??true);
$current=$catalog->nodes[(string)($page['id']??'')]??null;
if(!$current)foreach($catalog->nodes as $candidate)if(rtrim($candidate['url'],'/')===rtrim((string)($page['url']??'/'),'/')){$current=$candidate;break;}
$current=$current??['id'=>'unknown','title'=>$seoTitle??'Shop','shop'=>[]];
// Some engine versions expose HTML graph notes as an empty content-source result.
if(trim(strip_tags((string)$content))==='' && !empty($current['content'])) {
 $content=($current['contentFormat']??'markdown')==='html' ? (string)$current['content'] : Markdown::toHtml((string)$current['content']);
}

$esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
$href=static fn($s)=>$url((string)$s);
// Small local illustrations are self-contained, including in preview routers
// which do not expose arbitrary project /images paths.
$shopImage=static function(string $src)use($shopRoot,$href):string {
 $root=realpath($shopRoot.'/images'); $file=realpath($shopRoot.'/'.$src);
 if($root!==false && $file!==false && str_starts_with($file,$root.DIRECTORY_SEPARATOR) && is_file($file) && filesize($file)<=524288) {
  $mime=['svg'=>'image/svg+xml','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp'][strtolower(pathinfo($file,PATHINFO_EXTENSION))]??null;
  if($mime!==null)return 'data:'.$mime.';base64,'.base64_encode((string)file_get_contents($file));
 }
 return $href('/'.ltrim($src,'/'));
};
$isProduct=$catalog->product($current); $kind=$current['shop']['kind']??'page';
$items=$catalog->products($kind==='collection'?$current['id']:null);
$nav=array_values(array_filter($catalog->nodes,fn($n)=>$catalog->visible($n)&&!empty($n['shop'])&&empty($n['home'])&&($n['meta']['navigation']??'yes')!=='no'&&($n['shop']['kind']??'')==='collection'));
$locale=(string)($entityModel['language']['locale']??$entityModel['language']['code']??$config['language']??'en');
$shopNl=strtolower(substr($locale,0,2))==='nl';
$shopHasProducts=count($catalog->products())>0;
$canonical=(string)($pageCanonical??'');
$displayPrice=static function(array $p)use($locale):string {
 $v=$p['price']['amountMinor']??null; if($v===null)return TlfShopCatalog::price($p);
 $currency=strtoupper((string)($p['price']['currency']??'EUR')); $lang=strtolower(substr($locale,0,2));
 if(class_exists('NumberFormatter')){ $fmt=new NumberFormatter($locale,NumberFormatter::CURRENCY); $formatted=$fmt->formatCurrency($v/100,$currency); if($formatted!==false)return $formatted; }
 $comma=in_array($lang,['nl','de','fr','es','it','pt'],true); $amount=number_format($v/100,2,$comma?',':'.',$comma?'.':',');
 $symbol=['EUR'=>'€','USD'=>'US$','GBP'=>'£','JPY'=>'¥'][$currency]??$currency;
 return in_array($lang,['de','fr','es','it','pt'],true)?$amount.' '.$symbol:$symbol.' '.$amount;
};
$card=static function(array $n)use($esc,$href,$shopImage,$displayPrice):void {$p=$n['product'];$img=$p['images'][0]??[];?>
<a class="shop-card" data-name="<?= $esc($n['title']) ?>" data-price="<?= $esc($p['price']['amountMinor']??999999999) ?>" data-type="<?= $esc($p['productType']) ?>" href="<?= $esc($href($n['url'])) ?>"><div class="shop-card-image"><?php if(!empty($img['src'])):?><img src="<?= $esc($shopImage($img['src'])) ?>" alt="<?= $esc($img['alt']??$n['title']) ?>" loading="lazy"><?php endif;?></div><div class="shop-card-copy"><span class="eyebrow"><?= $esc($p['formats']??$p['productType']) ?></span><h3><?= $esc($n['title']) ?></h3><span class="price"><?= $esc($displayPrice($p)) ?></span></div></a>
<?php };
?>
<!doctype html><html id="top" lang="<?= $esc($locale) ?>" dir="<?= in_array(explode('-',$locale)[0],['ar','he','fa','ur'],true)?'rtl':'ltr' ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="generator" content="TransLucid Web Factory"><title><?= $esc($current['title']) ?> · <?= $esc($config['site_title']??$config['title']??$site['name']) ?></title><meta name="description" content="<?= $esc($seoDescription??$current['summary']??'') ?>"><?php if($canonical!==''):?><link rel="canonical" href="<?= $esc($canonical) ?>"><?php endif;?>
<link rel="stylesheet" href="<?= $esc(($basePath ?: '').'/_bwp/assets/accessibility.css') ?>"><?php foreach($themeStyleUrls as $u):?><link rel="stylesheet" href="<?= $esc($u) ?>"><?php endforeach;?>
<?php if($isProduct): $p=$current['product'];$schema=['@context'=>'https://schema.org','@type'=>'Product','name'=>$current['title'],'sku'=>$p['sku']??'','description'=>strip_tags($current['summary']??'')]; if(!$demo && TlfShopCatalog::purchase($p,false)!=='' && isset($p['price']['amountMinor']))$schema['offers']=['@type'=>'Offer','price'=>number_format($p['price']['amountMinor']/100,2,'.',''),'priceCurrency'=>$p['price']['currency'],'url'=>TlfShopCatalog::purchase($p,false),'availability'=>'https://schema.org/InStock'];?><script type="application/ld+json"><?= json_encode($schema,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_SLASHES) ?></script><?php endif;?></head>
<body class="<?= $esc(implode(' ',$shopClasses)) ?>"<?= !empty($themeCssVariables)?' style="'.$esc($themeCssVariables).'"':'' ?>><a class="skip" href="#main-content"><?= $shopNl ? 'Ga naar de inhoud' : 'Skip to content' ?></a><?php if($demo && $shopHasProducts):?><div class="demo-bar"><?= $shopNl ? 'Demo-winkel · Voorbeeldproducten en prijzen · Afrekenen is niet aangesloten' : 'Demo shop · Example products and prices · Checkout is not connected' ?></div><?php endif;?>
<header class="shop-header"><a class="brand" href="<?= $esc($href('/')) ?>"><?php if(($config['project_id']??'')==='forma-and-field'):?><svg class="brand-mark ff-mark" aria-hidden="true" viewBox="0 0 42 42" fill="none"><rect x="1" y="1" width="40" height="40" rx="4" stroke="currentColor" stroke-width="1.5"/><path d="M10 32V10h13M10 20h10M32 10v22H19M32 22H22" stroke="currentColor" stroke-width="2.5" stroke-linecap="square"/></svg><?php else:?><span class="brand-mark" aria-hidden="true">✳</span><?php endif;?><?= $esc($config['site_title']??$config['title']??$site['name']) ?></a><div class="nav-space"><button class="menu-toggle" aria-expanded="false" aria-controls="shop-nav" hidden><?= $shopNl ? 'Menu' : 'Menu' ?></button><nav id="shop-nav" aria-label="<?= $shopNl ? 'Winkel' : 'Shop' ?>"><button type="button" class="shop-menu-close" aria-label="Close menu" hidden>×</button><?php if($shopHasProducts):?><a href="<?= $esc($href('/')) ?>"><?= $shopNl ? 'Alle producten' : 'All products' ?></a><?php endif;?><?php foreach($nav as $n):?><a href="<?= $esc($href($n['url'])) ?>"<?= $n['id']===$current['id']?' aria-current="page"':'' ?>><?= $esc($n['title']) ?></a><?php endforeach;?><?php if(isset($catalog->nodes['about'])):?><a href="<?= $esc($href('/about/')) ?>"><?= $shopNl ? 'Over' : 'About' ?></a><?php endif;?></nav></div><details class="shop-reading" data-rp-reading-tools><summary aria-label="Reading tools" title="Reading tools">Reading tools</summary><div class="shop-reading-controls"><button id="reading-mode-btn" type="button" aria-label="Reading mode">◐</button><button id="reading-font-smaller" type="button" aria-label="Smaller text">A−</button><button id="reading-font-larger" type="button" aria-label="Larger text">A+</button><button id="reading-spacing-btn" type="button" aria-label="Line spacing">↕</button><button id="reading-reset-btn" type="button">Reset</button></div></details></header>
<main id="main-content" tabindex="-1" data-reading-content>
<?php if($isProduct):$p=$current['product'];$purchase=TlfShopCatalog::purchase($p,$demo);?>
<p class="breadcrumb"><a href="<?= $esc($href('/')) ?>">Shop</a> / <?= $esc($current['title']) ?></p><article class="product-layout"><div class="product-gallery"><?php foreach($p['images']??[] as $img):?><img src="<?= $esc($shopImage($img['src'])) ?>" alt="<?= $esc($img['alt']??$current['title']) ?>"><?php endforeach;?></div><div class="product-copy"><span class="eyebrow"><?= $esc($p['formats']??$p['productType']) ?></span><h1><?= $esc($current['title']) ?></h1><p class="product-price"><?= $esc($displayPrice($p)) ?></p><div class="prose"><?= $readingArticle((string)$content) ?></div><?php if($purchase!==''):?><a class="button" href="<?= $esc($purchase) ?>" rel="noopener noreferrer"><?= $esc($p['purchase']['label']??'Buy now') ?></a><?php else:?><button class="button" disabled><?= $demo?'Demo product':'Unavailable' ?></button><p class="fine"><?= $demo?'This example cannot be purchased.':'Checkout is not available.' ?></p><?php endif;?><p class="fine">SKU <?= $esc($p['sku']??'') ?></p></div></article>
<?php $related=[];foreach($catalog->relations as $r)if($r['type']==='child'&&$r['to']===$current['id'])foreach($catalog->products($r['from']) as $n)if($n['id']!==$current['id'])$related[$n['id']]=$n;if($related):?><section class="related-products"><h2>You may also like</h2><div class="product-grid"><?php foreach(array_slice(array_values($related),0,3) as $n)$card($n);?></div></section><?php endif;?>
<?php elseif(in_array($kind,['home','collection'],true) && $shopHasProducts):?>
<section class="shop-hero"><div><span class="eyebrow"><?= $kind==='home'?'Digital goods &amp; everyday objects':'Collection' ?></span><h1><?= $esc($current['title']) ?></h1><div class="prose"><?= $readingArticle((string)$content) ?></div><a class="button" href="#catalog">Explore the collection <span aria-hidden="true">↗</span></a></div><?php if(!empty($current['image'])):?><div class="hero-art shop-photo"><img src="<?= $esc($shopImage($current['image'])) ?>" alt="<?= $esc($current['imageAlt']??'') ?>"></div><?php else:?><div class="hero-art" aria-hidden="true"><div class="orbit"></div><div class="book-shape">Thoughtful.<br>Everyday.</div><span class="spark">✳</span></div><?php endif;?></section>
<section id="catalog"><div class="section-heading"><h2><?= $kind==='home'?'Discover the collection':$esc($current['title']) ?></h2><span><?= count($items) ?> products</span></div><div class="catalog-tools" hidden><label>Search products<input type="search" id="product-search" placeholder="Search this collection" autocomplete="off"></label><label>Product type<select id="product-type"><option value="">All types</option><option value="digital">Digital downloads</option><option value="physical">Physical products</option><option value="external">External retailer</option></select></label><label>Sort by<select id="product-sort"><option value="default">Featured order</option><option value="name">Name A–Z</option><option value="low">Price low to high</option><option value="high">Price high to low</option></select></label></div><p id="catalog-status" class="fine" role="status" aria-live="polite"></p><div class="product-grid" id="product-catalog"><?php foreach($items as $n)$card($n);?></div><p class="empty-results" id="empty-results" hidden>No products match. Try another search or product type.</p></section>
<?php else:?><article class="prose text-page"><h1><?= $esc($current['title']) ?></h1><?= $readingArticle((string)$content) ?></article><?php endif;?>
</main><footer><span><?= $esc($config['site_title']??$config['title']??'Shop') ?></span><div class="shop-footer-links"><?php foreach($catalog->nodes as $n)if($catalog->visible($n)&&!isset($n['product'])&&($n['meta']['navigation']??'yes')!=='no'&&in_array($n['shop']['kind']??'page',['page'],true)&&empty($n['home'])):?><a href="<?= $esc($href($n['url'])) ?>"><?= $esc($n['title']) ?></a><?php endif;?></div></footer>
<script src="<?= $esc(($basePath ?: '').'/_bwp/assets/accessibility.js') ?>" defer></script><script src="<?= $esc(($basePath ?: '').'/_bwp/assets/js/reading-help.js') ?>" defer></script><?php foreach($themeScriptUrls as $u):?><script src="<?= $esc($u) ?>" defer></script><?php endforeach;?></body></html>
