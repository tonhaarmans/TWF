<?php
declare(strict_types=1);
$shared = require dirname(__DIR__).'/shared-presentation.php';
return [
 'navigation_layout'=>['group'=>'Navigation','label'=>'Navigation layout','type'=>'select','default'=>'legacy','options'=>['legacy'=>'Keep existing navigation','sidebar'=>'Sidebar','top'=>'Top navigation','drawer'=>'Compact menu']],
 'typography_style'=>['group'=>'Typography','label'=>'Typography','type'=>'select','default'=>'classic','description'=>'Choose the body and heading typeface for the reading experience. Fonts are local, with system fallbacks.','options'=>['classic'=>'Classic serif','modern'=>'Modern serif','sans'=>'Clean sans-serif']],
 'accent_color'=>['group'=>'Colors & Links','label'=>'Accent colour','type'=>'color','default'=>'#8a4c32','css_variable'=>'--paper-accent','description'=>'Accent colour for links and navigation. Dark mode adjusts contrast.'],
 'website_width'=>$shared['website_width'],
 'text_link_style'=>$shared['text_link_style'],
 'navigation_list_style'=>$shared['navigation_list_style'],
 'page_image'=>['group'=>'Content','label'=>'Page image','type'=>'select','default'=>'above_content','options'=>['above_content'=>'Above content','none'=>'None']],
];
