<?php
declare(strict_types=1);
return [
    'id'=>'modern-business',
    'name'=>'Modern Business',
    'project_specific'=>false,
    'description'=>'Contemporary business theme with dynamic services, projects and contact sections.',
    'author'=>'Start Bootstrap / TWF adapter',
    'version'=>'0.3.7',
    'engine'=>'2',
    'templates'=>[
        'home'=>__DIR__.'/templates/home.php',
        'page'=>__DIR__.'/templates/page.php',
    ],
    'components'=>[
        'nav'=>__DIR__.'/components/nav.php',
        'footer'=>__DIR__.'/components/footer.php',
        'reading-tools'=>__DIR__.'/components/reading-tools.php',
    ],
    'assets'=>[
        'css'=>['css/modern-business.css','css/twf-adaptive-nav.css'],
        'js'=>['js/mb-menu.js','js/twf-adaptive-nav.js'],
    ],
    'settings'=>[
        'accent'=>['label'=>'Accent colour','type'=>'color','default'=>'#f47721','css_variable'=>'--mb-accent'],
        'content_width'=>['label'=>'Content width','type'=>'number','default'=>1140,'min'=>720,'max'=>1320,'css_variable'=>'--tlf-mb-content-width','unit'=>'px'],
        'contact_details'=>['label'=>'Business contact details','type'=>'text','default'=>''],
        'footer_text'=>['label'=>'Footer text','type'=>'text','default'=>''],
    ],
    'capabilities'=>[
        'home'=>true,'page'=>true,'brain_navigation'=>true,'gallery'=>true,'lightbox'=>true,
        'forms'=>false,'tables'=>true,'reading_help'=>true,'rtl'=>true,
        'accessibility'=>true,'responsive'=>true,'print'=>true
    ],
    'integration'=>[
        'type'=>'adapted',
        'upstream'=>'Start Bootstrap Modern Business',
        'upstream_version'=>'5.0.7',
        'license'=>'MIT',
        'runtime_dependency'=>'none',
    ],
];
