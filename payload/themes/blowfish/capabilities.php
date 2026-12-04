<?php
declare(strict_types=1);
return [
 'site_style'=>['group'=>'Appearance','label'=>'Site style','description'=>'Choose an upstream-inspired Blowfish composition for the entire site.','type'=>'select','default'=>'studio','options'=>['lite'=>'Lite','lowkey'=>'Lowkey','studio'=>'Creative Studio']],
 'color_mode'=>['group'=>'Appearance','label'=>'Color mode','description'=>'Choose the light or dark palette for the selected site style.','type'=>'select','default'=>'dark','options'=>['auto'=>'Automatic','light'=>'Light','dark'=>'Dark']],
 'navigation_layout'=>['group'=>'Navigation','label'=>'Navigation layout','description'=>'Choose a clean Blowfish top navigation, a top navigation with section sidebar, or a compact drawer.','type'=>'select','default'=>'top','options'=>['top'=>'Top navigation','sidebar'=>'Top + sidebar','drawer'=>'Drawer']],
 'accent_color'=>['group'=>'Appearance','label'=>'Accent color','description'=>'Choose the primary accent used for links, focus and active navigation.','type'=>'select','default'=>'blue','options'=>['blue'=>'Blue','cyan'=>'Cyan','slate'=>'Slate']],
 'link_style'=>['group'=>'Appearance','label'=>'Link style','description'=>'Choose how links in reading content are distinguished.','type'=>'select','default'=>'underlined','options'=>['underlined'=>'Underlined','subtle'=>'Subtle','minimal'=>'Minimal']],
 'typography_style'=>['group'=>'Typography','label'=>'Typography','description'=>'Choose the typographic character while retaining Blowfish’s content-first hierarchy.','type'=>'select','default'=>'system','options'=>['system'=>'System','humanist'=>'Humanist','technical'=>'Technical']],
 'content_width_style'=>['group'=>'Layouts','label'=>'Content width','description'=>'Controls the maximum width of the reading content.','type'=>'select','default'=>'standard','options'=>['narrow'=>'Narrow','standard'=>'Standard','wide'=>'Wide']],
 'spacing_style'=>['group'=>'Layouts','label'=>'Spacing','description'=>'Controls vertical and internal spacing.','type'=>'select','default'=>'comfortable','options'=>['compact'=>'Compact','comfortable'=>'Comfortable','spacious'=>'Spacious']],
 'panel_style'=>['group'=>'Layouts','label'=>'Panel style','description'=>'Controls how content panels and relation groups are separated from the page.','type'=>'select','default'=>'flat','options'=>['flat'=>'Flat','bordered'=>'Bordered','soft'=>'Soft']],
];
