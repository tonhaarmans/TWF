<?php
declare(strict_types=1);
return [
    'id'=>'paper','name'=>'Paper',
    'project_specific' => false,'description'=>'A quiet editorial reading theme for essays, books and long-form writing.',
    'author'=>'Wide Open Windows','version'=>'1.1.2','engine'=>'2','extends'=>'default',
    'templates'=>['home'=>__DIR__.'/templates/home.php','page'=>__DIR__.'/templates/page.php'],
    'components'=>['nav'=>__DIR__.'/components/nav.php','breadcrumbs'=>__DIR__.'/components/breadcrumbs.php','footer'=>__DIR__.'/components/footer.php','published_form_output'=>__DIR__.'/components/published-form-output.php'],
    'assets'=>['css'=>['css/site.css'],'js'=>['js/drawer.js']],
    'settings'=>[
        'content_width'=>['group'=>'Layouts','label'=>'Legacy content width','type'=>'number','default'=>820,'min'=>560,'max'=>980,'css_variable'=>'--publisher-content-width','unit'=>'px'],
        'text_scale'=>['group'=>'Typography','label'=>'Text scale','type'=>'number','default'=>1.10,'min'=>0.90,'max'=>1.35,'css_variable'=>'--publisher-text-scale','unit'=>'rem'],
        'header_style'=>['group'=>'Navigation','label'=>'Navigation layout','type'=>'select','default'=>'full','options'=>['full'=>'Sidebar on wide screens','compact'=>'Compact drawer']],
        'brain_navigation'=>['group'=>'Content','label'=>'Related page navigation','type'=>'select','default'=>'all','options'=>['all'=>'Parents + Children + Siblings + Jumps','connections'=>'Parents + Children + Jumps','hierarchy'=>'Parents + Children','off'=>'Off']],
        'footer_text'=>['group'=>'Footer','label'=>'Footer text','type'=>'text','default'=>''],
    ],
    'capabilities'=>['home'=>true,'page'=>true,'drawer_navigation'=>true,'navigation_collapse'=>true,'brain_navigation'=>true,'gallery'=>true,'lightbox'=>true,'forms'=>true,'tables'=>true,'reading_help'=>true,'rtl'=>true,'accessibility'=>true,'responsive'=>true,'print'=>true],
];
