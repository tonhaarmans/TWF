<?php
declare(strict_types=1);

/* TLF Theme Capability Contract — Atlas 0.3.12 */
return [
    'page_image' => [
        'group'=>'Content','label'=>'Page image','description'=>'Choose whether the page primary image is shown above normal page content.',
        'type'=>'select','default'=>'above-content','options'=>['none'=>'None','above-content'=>'Above content'],
    ],
    'related_items' => [
        'group'=>'Content','label'=>'Related items','description'=>'Choose how jump/related relations are presented on normal content pages.',
        'type'=>'select','default'=>'links','options'=>['none'=>'None','links'=>'Links','cards'=>'Cards'],
    ],
    'link_style' => [
        'group'=>'Colors & Links','label'=>'Link style','description'=>'Choose how links in reading content are distinguished.',
        'type'=>'select','default'=>'underlined','options'=>['underlined'=>'Underlined','subtle'=>'Subtle','minimal'=>'Minimal'],
    ],
    'typography_style' => [
        'group'=>'Typography','label'=>'Typography','description'=>'Choose the typographic character while retaining the Atlas editorial identity.',
        'type'=>'select','default'=>'modern','options'=>['modern'=>'Modern','humanist'=>'Humanist','classic'=>'Classic'],
    ],
    'content_width_style' => [
        'group'=>'Layouts','label'=>'Content width','description'=>'Controls the maximum width of the main reading area.',
        'type'=>'select','default'=>'standard','options'=>['narrow'=>'Narrow','standard'=>'Standard','wide'=>'Wide'],
    ],
    'spacing_style' => [
        'group'=>'Layouts','label'=>'Spacing','description'=>'Controls vertical and internal space around content.',
        'type'=>'select','default'=>'comfortable','options'=>['compact'=>'Compact','comfortable'=>'Comfortable','spacious'=>'Spacious'],
    ],
    'panel_style' => [
        'group'=>'Layouts','label'=>'Panel style','description'=>'Controls how Atlas content surfaces are separated from the page background.',
        'type'=>'select','default'=>'soft','options'=>['flat'=>'Flat','bordered'=>'Bordered','soft'=>'Soft'],
    ],
    'home_cards' => [
        'group'=>'Homepage','label'=>'Explore cards','description'=>'Choose how top-level sections are presented below homepage content.',
        'type'=>'select','default'=>'detailed','options'=>['none'=>'None','simple'=>'Simple','detailed'=>'Detailed'],
    ],
    'hero_style' => [
        'group'=>'Homepage','label'=>'Hero','description'=>'Choose the Atlas homepage opening treatment.',
        'type'=>'select','default'=>'full','options'=>['none'=>'None','compact'=>'Compact','full'=>'Full','diagonal'=>'Diagonal image hero'],
    ],
    'footer_style' => [
        'group'=>'Footer','label'=>'Footer','description'=>'Choose whether Atlas adds a footer and how much site information it contains.',
        'type'=>'select','default'=>'none','options'=>['none'=>'None','simple'=>'Simple','full'=>'Full'],
    ],
];
