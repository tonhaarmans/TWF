<?php
declare(strict_types=1);
$manifest = require __DIR__.'/theme.php';
$settings = $manifest['settings'];
$shared = require dirname(__DIR__).'/shared-presentation.php';
return [
    'accent' => $settings['accent'] + ['group'=>'Appearance','description'=>'Choose the accent colour for the website.'],
    'website_width' => $shared['website_width'],
    'content_width' => array_replace($settings['content_width'], ['label'=>'Legacy content width','group'=>'Layouts','description'=>'Only used with Keep existing layout. Maximum width of content pages in pixels (720–1320).']),
    'text_link_style' => $shared['text_link_style'],
    'navigation_list_style' => $shared['navigation_list_style'],
    'page_image' => ['group'=>'Content','label'=>'Page image','type'=>'select','default'=>'above_content','options'=>['above_content'=>'Above content','none'=>'None']],
    'contact_details' => $settings['contact_details'] + ['group'=>'Footer','description'=>'Optional business contact details displayed in the footer.'],
    'footer_text' => $settings['footer_text'] + ['group'=>'Footer','description'=>'Optional footer text; leave empty for the default copyright.'],
];
