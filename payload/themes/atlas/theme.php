<?php
declare(strict_types=1);
return [
    'id'=>'atlas',
    'name'=>'Atlas',
    'project_specific'=>false,
    'description'=>'Editorial theme with a restrained masthead, balanced feature stories and flexible section grids.',
    'author'=>'TransLucid Web Factory',
    'version'=>'0.5.2',
    'engine'=>'2',
    'templates'=>[
        'home'=>__DIR__.'/templates/home.php',
        'page'=>__DIR__.'/templates/page.php'
    ],
    'components'=>['published_form_output'=>__DIR__.'/components/published-form-output.php'],
    'assets'=>['css'=>['css/site.css','css/twf-adaptive-nav.css'],'js'=>['js/twf-adaptive-nav.js']],
    'settings'=>[
        'content_width'=>[
            'label'=>'Content width','type'=>'number','default'=>790,'min'=>620,'max'=>980,
            'css_variable'=>'--publisher-content-width','unit'=>'px'
        ],
        'text_scale'=>[
            'label'=>'Text scale','type'=>'number','default'=>1.08,'min'=>0.90,'max'=>1.35,
            'css_variable'=>'--publisher-text-scale','unit'=>'rem'
        ],
        'brain_navigation'=>[
            'label'=>'Related navigation','type'=>'select','default'=>'connections',
            'options'=>[
                'all'=>'Parents + Children + Siblings + Jumps',
                'connections'=>'Parents + Children + Jumps',
                'hierarchy'=>'Parents + Children',
                'off'=>'Off'
            ]
        ],
    ],
    'capabilities'=>[
        'home'=>true,'page'=>true,'brain_navigation'=>true,'gallery'=>true,
        'lightbox'=>true,'forms'=>true,'tables'=>true,'reading_help'=>true,
        'rtl'=>true,'accessibility'=>true,'responsive'=>true,'print'=>true
    ],
];
