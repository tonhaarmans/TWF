<?php
declare(strict_types=1);
$shared = require dirname(__DIR__).'/shared-presentation.php';
return [
 'navigation_layout'=>['group'=>'Navigation','label'=>'Navigation layout','description'=>'Choose Docsy-style documentation navigation with a sidebar, a simple top navigation, or a compact drawer.','type'=>'select','default'=>'sidebar','options'=>['sidebar'=>'Top + sidebar','top'=>'Top navigation','drawer'=>'Drawer']],
 'accent_color'=>['group'=>'Colors & Links','label'=>'Accent color','description'=>'Choose the accent used for links, focus and active navigation.','type'=>'select','default'=>'blue','options'=>['blue'=>'Blue','teal'=>'Teal','violet'=>'Violet']],
 'website_width'=>$shared['website_width'],
 'text_link_style'=>$shared['text_link_style'],
 'navigation_list_style'=>$shared['navigation_list_style'],
 'page_image'=>['group'=>'Content','label'=>'Page image','type'=>'select','default'=>'above_content','options'=>['above_content'=>'Above content','none'=>'None']],
 'link_style'=>['group'=>'Colors & Links','label'=>'Legacy link style','description'=>'Used when Text link style is Theme default.','type'=>'select','default'=>'underlined','options'=>['underlined'=>'Underlined','subtle'=>'Subtle','minimal'=>'Minimal']],
 'typography_style'=>['group'=>'Typography','label'=>'Typography','description'=>'Choose the typographic character while retaining Docsy’s documentation-first hierarchy.','type'=>'select','default'=>'system','options'=>['system'=>'System','humanist'=>'Humanist','technical'=>'Technical']],
 'content_width_style'=>['group'=>'Layouts','label'=>'Legacy content width','description'=>'Used when Website width is Keep existing layout.','type'=>'select','default'=>'standard','options'=>['narrow'=>'Narrow','standard'=>'Standard','wide'=>'Wide']],
 'spacing_style'=>['group'=>'Layouts','label'=>'Spacing','description'=>'Controls vertical and internal spacing.','type'=>'select','default'=>'comfortable','options'=>['compact'=>'Compact','comfortable'=>'Comfortable','spacious'=>'Spacious']],
 'panel_style'=>['group'=>'Layouts','label'=>'Panel style','description'=>'Controls how content panels and relation groups are separated from the page.','type'=>'select','default'=>'flat','options'=>['flat'=>'Flat','bordered'=>'Bordered','soft'=>'Soft']],
];
