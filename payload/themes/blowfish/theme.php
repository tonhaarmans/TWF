<?php
declare(strict_types=1);
return [
 'id'=>'blowfish','name'=>'Blowfish','project_specific'=>false,
 'description'=>'Native TWF port of the open-source Blowfish design language, using upstream composition patterns.','author'=>'Nuno Coração / TWF adapter','version'=>'0.11.2','engine'=>'2',
 'templates'=>['home'=>__DIR__.'/templates/home.php','page'=>__DIR__.'/templates/page.php'],
 'components'=>['nav'=>__DIR__.'/components/nav.php','footer'=>__DIR__.'/components/footer.php','reading-tools'=>__DIR__.'/components/reading-tools.php'],
 'assets'=>['css'=>['css/blowfish-tlf.css','css/studio.css','css/twf-adaptive-nav.css'],'js'=>['js/blowfish-tlf.js','js/studio.js','js/twf-adaptive-nav.js']],
 'fallback_image'=>'images/blowfish-preview.jpg',
 'settings'=>[
   'site_style'=>['label'=>'Site style','type'=>'select','default'=>'studio','options'=>['lite'=>'Lite','lowkey'=>'Lowkey','studio'=>'Creative Studio']],
   'color_mode'=>['label'=>'Color mode','type'=>'select','default'=>'dark','options'=>['auto'=>'Automatic','light'=>'Light','dark'=>'Dark']],
   'navigation_layout'=>['label'=>'Navigation layout','type'=>'select','default'=>'top','options'=>['top'=>'Top navigation','sidebar'=>'Top + sidebar','drawer'=>'Drawer']],
   'accent'=>['label'=>'Accent colour','type'=>'color','default'=>'#2563eb','css_variable'=>'--bf-accent'],
   'content_width'=>['label'=>'Content width','type'=>'number','default'=>880,'min'=>640,'max'=>1280,'css_variable'=>'--bf-content-width','unit'=>'px'],
   'footer_text'=>['label'=>'Footer text','type'=>'text','default'=>''],
   'panel_style'=>['label'=>'Panel style','type'=>'select','default'=>'flat','options'=>['flat'=>'Flat','bordered'=>'Bordered','soft'=>'Soft']],
 ],
 'capabilities'=>['home'=>true,'page'=>true,'brain_navigation'=>true,'gallery'=>true,'lightbox'=>true,'forms'=>false,'tables'=>true,'reading_help'=>true,'rtl'=>true,'accessibility'=>true,'responsive'=>true,'print'=>true],
 'integration'=>['type'=>'adapted','upstream'=>'Blowfish','license'=>'MIT','runtime_dependency'=>'none'],
];
