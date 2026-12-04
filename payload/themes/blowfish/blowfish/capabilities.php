<?php
declare(strict_types=1);
return [
 'navigation_layout'=>['group'=>'Navigation','label'=>'Navigation layout','description'=>'Choose a clean Blowfish top navigation, a top navigation with section sidebar, or a compact drawer.','type'=>'select','default'=>'top','options'=>['top'=>'Top navigation','sidebar'=>'Top + sidebar','drawer'=>'Drawer']],
 'accent_color'=>['group'=>'Colors & Links','label'=>'Accent color','description'=>'Choose the primary accent used for links, focus and active navigation.','type'=>'select','default'=>'blue','options'=>['blue'=>'Blue','cyan'=>'Cyan','slate'=>'Slate']],
 'link_style'=>['group'=>'Colors & Links','label'=>'Link style','description'=>'Choose how links in reading content are distinguished.','type'=>'select','default'=>'underlined','options'=>['underlined'=>'Underlined','subtle'=>'Subtle','minimal'=>'Minimal']],
 'typography_style'=>['group'=>'Typography','label'=>'Typography','description'=>'Choose the typographic character while retaining Blowfish’s content-first hierarchy.','type'=>'select','default'=>'system','options'=>['system'=>'System','humanist'=>'Humanist','technical'=>'Technical']],
 'content_width_style'=>['group'=>'Layouts','label'=>'Content width','description'=>'Controls the maximum width of the reading content.','type'=>'select','default'=>'standard','options'=>['narrow'=>'Narrow','standard'=>'Standard','wide'=>'Wide']],
 'spacing_style'=>['group'=>'Layouts','label'=>'Spacing','description'=>'Controls vertical and internal spacing.','type'=>'select','default'=>'comfortable','options'=>['compact'=>'Compact','comfortable'=>'Comfortable','spacious'=>'Spacious']],
 'panel_style'=>['group'=>'Layouts','label'=>'Panel style','description'=>'Controls how content panels and relation groups are separated from the page.','type'=>'select','default'=>'flat','options'=>['flat'=>'Flat','bordered'=>'Bordered','soft'=>'Soft']],
];
