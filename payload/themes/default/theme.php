<?php
declare(strict_types=1);
return [
    'id'=>'default','name'=>'Default',
    'project_specific' => false,'description'=>'Versatile light and dark theme for TransLucid Web Factory.',
    'author'=>'TransLucid Web Factory','version'=>'1.3.3','engine'=>'2',
    'templates'=>['home'=>__DIR__.'/templates/home.php','page'=>__DIR__.'/templates/page.php'],
    'components'=>['published_form_output'=>__DIR__.'/components/published-form-output.php'],
    'assets'=>['css'=>['css/open-space.css'],'js'=>['js/open-space.js']],
    'settings'=>[
 'accent_palette'=>['label'=>'Accent color','type'=>'select','default'=>'orange','options'=>['orange'=>'Orange','blue'=>'Blue','green'=>'Green','violet'=>'Violet','red'=>'Red','neutral'=>'Neutral']],
 'color_scheme'=>['label'=>'Default color scheme','type'=>'select','default'=>'light','options'=>['light'=>'Light','dark'=>'Dark']],
 'open_hero'=>['label'=>'Open Space hero','type'=>'select','default'=>'slideshow','options'=>['slideshow'=>'Slideshow','image'=>'Single image','text'=>'Text only','off'=>'No hero']],
 'open_features'=>['label'=>'Open Space feature strip','type'=>'select','default'=>'no','options'=>['yes'=>'Show','no'=>'Hide']],
 'open_gallery'=>['label'=>'Open Space homepage gallery','type'=>'select','default'=>'no','options'=>['yes'=>'Show','no'=>'Hide']],
 'open_group_nav'=>['label'=>'Open Space group first three navigation items','type'=>'select','default'=>'no','options'=>['yes'=>'Articles dropdown','no'=>'Normal navigation']],
 'open_sidebar'=>['label'=>'Open Space sidebar','type'=>'select','default'=>'yes','options'=>['yes'=>'Show','no'=>'Hide']],
        'content_width'=>['label'=>'Content width','type'=>'number','default'=>760,'min'=>560,'max'=>980,'css_variable'=>'--publisher-content-width','unit'=>'px'],
        'text_scale'=>['label'=>'Text scale','type'=>'number','default'=>1.10,'min'=>0.90,'max'=>1.35,'css_variable'=>'--publisher-text-scale','unit'=>'rem'],
        'brain_navigation'=>['label'=>'Navigation','type'=>'select','default'=>'all','options'=>['all'=>'Parents + Children + Siblings + Jumps','connections'=>'Parents + Children + Jumps','hierarchy'=>'Parents + Children','off'=>'Off']],
    ],
    'capabilities'=>['home'=>true,'page'=>true,'brain_navigation'=>true,'gallery'=>true,'lightbox'=>true,'forms'=>true,'tables'=>true,'reading_help'=>true,'rtl'=>true,'accessibility'=>true,'responsive'=>true,'print'=>true],
];
