<?php
declare(strict_types=1);
// Keep select definitions in sync with the manifest; the Factory GUI reads this contract.
$manifest = require __DIR__ . '/theme.php';
$groups = [
    'accent_palette' => ['Appearance', 'Accent color', 'Choose the accent palette for both light and dark modes.'],
    'color_scheme' => ['Appearance', 'Default color mode', 'Initial mode for visitors without a saved reading preference.'],
    'open_hero' => ['Homepage', 'Hero', 'Choose the opening treatment.'],
    'open_features' => ['Homepage', 'Feature strip', 'Show or hide the four feature blocks.'],
    'open_sidebar' => ['Homepage', 'Sidebar', 'Show or hide the homepage sidebar.'],
    'open_gallery' => ['Homepage', 'Gallery', 'Show or hide the homepage gallery.'],
    'open_group_nav' => ['Navigation', 'Grouped navigation', 'Group the first three navigation items under Articles.'],
];
$out = [];
foreach ($groups as $key => [$group, $label, $description]) {
    $out[$key] = array_replace($manifest['settings'][$key], compact('group', 'label', 'description'));
}
$out['page_image'] = ['group'=>'Content','label'=>'Page image','type'=>'select','default'=>'above-content','options'=>['none'=>'None','above-content'=>'Above content']];
return $out;
