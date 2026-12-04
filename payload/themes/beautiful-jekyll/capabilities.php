<?php
declare(strict_types=1);

/*
 * TLF Theme Capability Contract — Beautiful Jekyll.
 * Configurable presentation choices exposed by this theme.
 */

return [
    'navigation_layout' => [
        'group' => 'Navigation',
        'label' => 'Navigation layout',
        'description' => 'Choose how the primary site navigation is presented. Top navigation shows links across the header when they fit; Menu button keeps navigation behind a compact button; Drawer opens navigation in a panel from the right.',
        'type' => 'select',
        'default' => 'top',
        'options' => [
            'top' => 'Top navigation',
            'menu' => 'Menu button',
            'drawer' => 'Drawer',
        ],
    ],
    'accent_color' => [
        'group' => 'Colors & Links',
        'label' => 'Accent color',
        'description' => 'Choose the restrained accent used for reading-content links, keyboard focus and small interactive details.',
        'type' => 'select',
        'default' => 'neutral',
        'options' => [
            'neutral' => 'Neutral',
            'blue' => 'Blue',
            'teal' => 'Teal',
        ],
    ],
    'link_style' => [
        'group' => 'Colors & Links',
        'label' => 'Link style',
        'description' => 'Choose how links in reading content are distinguished. Hover and keyboard focus remain visible in every style.',
        'type' => 'select',
        'default' => 'underlined',
        'options' => [
            'underlined' => 'Underlined',
            'subtle' => 'Subtle',
            'minimal' => 'Minimal',
        ],
    ],
    'typography_style' => [
        'group' => 'Typography',
        'label' => 'Typography',
        'description' => 'Choose the typographic character of the site. This changes presentation only; heading hierarchy, content and Reading Aids remain unchanged.',
        'type' => 'select',
        'default' => 'classic',
        'options' => [
            'classic' => 'Classic',
            'humanist' => 'Humanist',
            'modern' => 'Modern',
        ],
    ],
    'content_width_style' => [
        'group' => 'Layouts',
        'label' => 'Content width',
        'description' => 'Controls the maximum width of the main reading area. Narrow is suited to text-heavy pages; Standard is the balanced default; Wide gives images, tables and mixed content more room.',
        'type' => 'select',
        'default' => 'standard',
        'options' => [
            'narrow' => 'Narrow',
            'standard' => 'Standard',
            'wide' => 'Wide',
        ],
    ],
    'spacing_style' => [
        'group' => 'Layouts',
        'label' => 'Spacing',
        'description' => 'Controls the amount of vertical and internal space around content. Compact fits more on screen; Comfortable is the balanced default; Spacious creates a more open presentation.',
        'type' => 'select',
        'default' => 'comfortable',
        'options' => [
            'compact' => 'Compact',
            'comfortable' => 'Comfortable',
            'spacious' => 'Spacious',
        ],
    ],
    'panel_style' => [
        'group' => 'Layouts',
        'label' => 'Panel style',
        'description' => 'Controls how content panels are separated from the page background. Flat removes the panel treatment; Bordered uses a clear outline; Soft uses a lighter, more subtle panel treatment.',
        'type' => 'select',
        'default' => 'bordered',
        'options' => [
            'flat' => 'Flat',
            'bordered' => 'Bordered',
            'soft' => 'Soft',
        ],
    ],
];
