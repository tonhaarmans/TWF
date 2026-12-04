<?php
declare(strict_types=1);

/**
 * BWP Accessibility Check — 8C.13.1
 * Read-only: this command never changes BWP or project files.
 */

$root = dirname(__DIR__);
$errors = [];
$warnings = [];
$passes = [];

$read = static function(string $rel) use ($root): string {
    $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    return is_file($file) ? (string)file_get_contents($file) : '';
};

$requireContains = static function(string $rel, array $needles) use (&$errors, &$passes, $read): void {
    $data = $read($rel);
    if ($data === '') {
        $errors[] = "{$rel}: missing or unreadable";
        return;
    }
    foreach ($needles as $label => $needle) {
        if (str_contains($data, $needle)) $passes[] = "{$rel}: {$label}";
        else $errors[] = "{$rel}: missing {$label}";
    }
};

$coreCss = $read('app/assets/css/accessibility.css');
$coreJs  = $read('app/assets/js/accessibility.js');

if ($coreCss === '') $errors[] = 'app/assets/css/accessibility.css missing';
else {
    foreach ([
        'skip-link styles' => '.bwp-skip-link',
        'focus-visible baseline' => ':focus-visible',
        'reduced-motion baseline' => 'prefers-reduced-motion'
    ] as $label => $needle) {
        if (str_contains($coreCss, $needle)) $passes[] = "core CSS: {$label}";
        else $errors[] = "core CSS: missing {$label}";
    }
}

if ($coreJs === '') $errors[] = 'app/assets/js/accessibility.js missing';
else {
    foreach ([
        'persisted settings' => 'localStorage',
        'aria pressed state' => 'aria-pressed'
    ] as $label => $needle) {
        if (str_contains($coreJs, $needle)) $passes[] = "core JS: {$label}";
        else $warnings[] = "core JS: missing {$label}";
    }
}

foreach (['home.php','page.php'] as $name) {
    foreach (['default','paper'] as $theme) {
        $rel = "themes/{$theme}/templates/{$name}";
        $requireContains($rel, [
            'dynamic html language' => '$entityModel[\'language\']',
            'core accessibility CSS' => '/_bwp/assets/accessibility.css',
            'skip link' => 'bwp-skip-link',
            'main target' => 'id="main-content"',
            'focus target' => 'tabindex="-1"',
            'core accessibility JS' => '/_bwp/assets/accessibility.js',
        ]);
    }

    $rel = "themes/bbb/templates/{$name}";
    $requireContains($rel, [
        'dynamic html language' => '$entityModel[\'language\']',
        'core accessibility CSS' => '/_bwp/assets/accessibility.css',
        'skip link' => 'bwp-skip-link',
        'main target' => 'id="main-content"',
        'focus target' => 'tabindex="-1"',
        'core accessibility JS' => '/_bwp/assets/accessibility.js',
    ]);

    $rel = "themes/wow3/templates/{$name}";
    $requireContains($rel, [
        'dynamic html language' => '$entityModel[\'language\']',
        'main target' => 'id="main-content"',
        'focus target' => 'tabindex="-1"',
    ]);
    if ($name === 'page.php') {
        $requireContains($rel, [
            'article heading association' => 'aria-labelledby="page-title"',
            'page heading id' => 'id="page-title"',
        ]);
    } else {
        $requireContains($rel, ['home skip link' => 'href="#main-content"']);
    }
}

$requireContains('themes/wow3/components/header.php', [
    'WOW3 skip link' => 'href="#main-content"',
]);
$requireContains('themes/wow3/assets/css/header.css', [
    'WOW3 focus baseline' => ':focus-visible',
]);
$wow3Motion = $read('themes/wow3/assets/css/reading.css') . $read('themes/wow3/assets/css/page.css');
if (str_contains($wow3Motion, 'prefers-reduced-motion')) $passes[] = 'WOW3 reduced-motion baseline';
else $errors[] = 'WOW3: missing reduced-motion baseline';

echo "BWP Accessibility Check — 8C.13.1\n";
echo "=================================\n\n";
echo "Errors:   " . count($errors) . "\n";
echo "Warnings: " . count($warnings) . "\n";
echo "Passed:   " . count($passes) . "\n\n";

foreach ($errors as $m) echo "ERROR:   {$m}\n";
foreach ($warnings as $m) echo "WARNING: {$m}\n";

echo "\nRESULT: " . ($errors ? 'FAIL' : 'PASS') . "\n";
exit($errors ? 1 : 0);
