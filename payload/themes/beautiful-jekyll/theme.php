<?php
declare(strict_types=1);
return [
 'id'=>'beautiful-jekyll','name'=>'Beautiful Jekyll','project_specific'=>false,
 'description'=>'Native TWF adaptation preserving Beautiful Jekyll’s editorial and blog-oriented visual grammar.','author'=>'Dean Attali / TWF adapter','version'=>'0.5.6','engine'=>'2',
 'templates'=>['home'=>__DIR__.'/templates/home.php','page'=>__DIR__.'/templates/page.php'],
 'components'=>['nav'=>__DIR__.'/components/nav.php','footer'=>__DIR__.'/components/footer.php','reading-tools'=>__DIR__.'/components/reading-tools.php'],
 'assets'=>['css'=>['css/beautiful-jekyll-tlf.css','css/twf-adaptive-nav.css'],'js'=>['js/beautiful-jekyll-tlf.js','js/twf-adaptive-nav.js']],
 'settings'=>[
   'navigation_layout'=>[
     'label'=>'Navigation layout','type'=>'select','default'=>'top',
     'options'=>['top'=>'Top navigation','menu'=>'Menu button','drawer'=>'Drawer'],
   ],
   'accent'=>['label'=>'Link colour','type'=>'color','default'=>'#536443','css_variable'=>'--bj-link'],
   'content_width'=>['label'=>'Content width','type'=>'number','default'=>900,'min'=>640,'max'=>1200,'css_variable'=>'--bj-content-width','unit'=>'px'],
   'footer_text'=>['label'=>'Footer text','type'=>'text','default'=>''],
   'panel_style'=>[
     'label'=>'Panel style',
     'type'=>'select',
     'default'=>'flat',
     'options'=>[
       'flat'=>'Flat',
       'bordered'=>'Bordered',
       'soft'=>'Soft',
     ],
   ],
 ],
 'capabilities'=>['home'=>true,'page'=>true,'brain_navigation'=>true,'gallery'=>true,'lightbox'=>true,'forms'=>false,'tables'=>true,'reading_help'=>true,'rtl'=>true,'accessibility'=>true,'responsive'=>true,'print'=>true],
 'integration'=>['type'=>'adapted','upstream'=>'Beautiful Jekyll','license'=>'MIT','runtime_dependency'=>'none'],
];
