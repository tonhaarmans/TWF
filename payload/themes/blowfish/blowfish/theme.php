<?php
declare(strict_types=1);
return [
 'id'=>'blowfish','name'=>'Blowfish','project_specific'=>false,
 'description'=>'Elegant, content-first TLF theme adapted from the open-source Blowfish design language.','author'=>'Nuno Coração / TWF adapter','version'=>'0.2.0','engine'=>'2',
 'templates'=>['home'=>__DIR__.'/templates/home.php','page'=>__DIR__.'/templates/page.php'],
 'components'=>['nav'=>__DIR__.'/components/nav.php','footer'=>__DIR__.'/components/footer.php','reading-tools'=>__DIR__.'/components/reading-tools.php'],
 'assets'=>['css'=>['css/blowfish-tlf.css'],'js'=>['js/blowfish-tlf.js']],
 'settings'=>[
   'homepage_layout'=>['label'=>'Homepage layout','type'=>'select','default'=>'hero','options'=>['hero'=>'Hero','card'=>'Card','page'=>'Page']],
   'navigation_layout'=>['label'=>'Navigation layout','type'=>'select','default'=>'top','options'=>['top'=>'Top navigation','sidebar'=>'Top + sidebar','drawer'=>'Drawer']],
   'accent'=>['label'=>'Accent colour','type'=>'color','default'=>'#2563eb','css_variable'=>'--bf-accent'],
   'content_width'=>['label'=>'Content width','type'=>'number','default'=>880,'min'=>640,'max'=>1280,'css_variable'=>'--bf-content-width','unit'=>'px'],
   'footer_text'=>['label'=>'Footer text','type'=>'text','default'=>''],
   'panel_style'=>['label'=>'Panel style','type'=>'select','default'=>'flat','options'=>['flat'=>'Flat','bordered'=>'Bordered','soft'=>'Soft']],
 ],
 'capabilities'=>['home'=>true,'page'=>true,'brain_navigation'=>true,'gallery'=>true,'lightbox'=>true,'forms'=>false,'tables'=>true,'reading_help'=>true,'rtl'=>true,'accessibility'=>true,'responsive'=>true,'print'=>true],
 'integration'=>['type'=>'adapted','upstream'=>'Blowfish','license'=>'MIT','runtime_dependency'=>'none'],
];
