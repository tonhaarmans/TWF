<?php
declare(strict_types=1);
return [
 'id'=>'docsy','name'=>'Docsy','project_specific'=>false,
 'description'=>'Documentation-first TWF theme with a Docsy-faithful cover, feature band, navbar and sidebar composition.','author'=>'Docsy Authors / TWF adapter','version'=>'0.3.1','engine'=>'2',
 'templates'=>['home'=>__DIR__.'/templates/home.php','page'=>__DIR__.'/templates/page.php'],
 'components'=>['nav'=>__DIR__.'/components/nav.php','footer'=>__DIR__.'/components/footer.php','reading-tools'=>__DIR__.'/components/reading-tools.php'],
 'assets'=>['css'=>['css/docsy-tlf.css'],'js'=>['js/docsy-tlf.js']],
 'settings'=>[
   'navigation_layout'=>['label'=>'Navigation layout','type'=>'select','default'=>'sidebar','options'=>['sidebar'=>'Top + sidebar','top'=>'Top navigation','drawer'=>'Drawer']],
   'accent'=>['label'=>'Accent colour','type'=>'color','default'=>'#30638e','css_variable'=>'--td-accent'],
   'content_width'=>['label'=>'Content width','type'=>'number','default'=>920,'min'=>640,'max'=>1280,'css_variable'=>'--td-content-width','unit'=>'px'],
   'footer_text'=>['label'=>'Footer text','type'=>'text','default'=>''],
   'panel_style'=>['label'=>'Panel style','type'=>'select','default'=>'flat','options'=>['flat'=>'Flat','bordered'=>'Bordered','soft'=>'Soft']],
 ],
 'capabilities'=>['home'=>true,'page'=>true,'brain_navigation'=>true,'gallery'=>true,'lightbox'=>true,'forms'=>false,'tables'=>true,'reading_help'=>true,'rtl'=>true,'accessibility'=>true,'responsive'=>true,'print'=>true],
 'integration'=>['type'=>'adapted','upstream'=>'Docsy','license'=>'Apache-2.0','runtime_dependency'=>'none'],
];
