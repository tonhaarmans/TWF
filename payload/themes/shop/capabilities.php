<?php declare(strict_types=1);
$shared = require dirname(__DIR__).'/shared-presentation.php';
return [
 'accent_color'=>['group'=>'Colors & Links','label'=>'Accent colour','type'=>'color','default'=>'#975332','css_variable'=>'--shop-link'],
 'website_width'=>$shared['website_width'],
 'text_link_style'=>$shared['text_link_style'],
 'typography_style'=>['group'=>'Typography','label'=>'Typography','type'=>'select','default'=>'classic','options'=>['classic'=>'Classic serif','sans'=>'Clean sans-serif']],
 'navigation_layout'=>['group'=>'Navigation','label'=>'Navigation layout','type'=>'select','default'=>'top','options'=>['top'=>'Top navigation','drawer'=>'Compact menu']],
 'product_columns'=>['group'=>'Product catalog','label'=>'Product columns','type'=>'select','default'=>'three','options'=>['two'=>'2 columns','three'=>'3 columns','four'=>'4 columns']],
 'product_card_style'=>['group'=>'Product catalog','label'=>'Product cards','type'=>'select','default'=>'flat','options'=>['flat'=>'Flat','bordered'=>'Bordered','soft'=>'Soft']],
];
