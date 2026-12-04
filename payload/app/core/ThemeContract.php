<?php
declare(strict_types=1);

/**
 * Rhizome Publisher Theme Contract — RP 0.9 / engine 2
 *
 * This class validates the manifest and declared files of an installed theme.
 * It does not render pages and does not depend on a content source.
 */
final class ThemeContract
{
    public const ENGINE = '2';
    public const CONTRACT_VERSION = '0.9';

    public static function inspect(string $engineRoot, string $themeId): array
    {
        $themeId = trim($themeId);
        if ($themeId === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $themeId)) {
            return self::result($themeId, [], ['Invalid theme id.'], []);
        }

        $root = rtrim($engineRoot, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'themes'
            . DIRECTORY_SEPARATOR . $themeId;

        $themeFile = $root . DIRECTORY_SEPARATOR . 'theme.php';
        if (!is_dir($root)) {
            return self::result($themeId, [], ['Theme folder not found.'], []);
        }
        if (!is_file($themeFile)) {
            return self::result($themeId, [], ['theme.php is missing.'], []);
        }

        try {
            $manifest = require $themeFile;
        } catch (Throwable $e) {
            return self::result($themeId, [], ['theme.php could not be loaded: ' . $e->getMessage()], []);
        }
        if (!is_array($manifest)) {
            return self::result($themeId, [], ['theme.php must return an array.'], []);
        }

        $errors = [];
        $warnings = [];

        self::requiredText($manifest, 'id', $errors);
        self::requiredText($manifest, 'name', $errors);
        self::requiredText($manifest, 'version', $errors);
        self::requiredText($manifest, 'engine', $errors);

        $manifestId = trim((string)($manifest['id'] ?? ''));
        if ($manifestId !== '' && $manifestId !== $themeId) {
            $errors[] = 'Theme manifest id "' . $manifestId . '" does not match folder "' . $themeId . '".';
        }

        $engine = trim((string)($manifest['engine'] ?? ''));
        if ($engine !== '' && $engine !== self::ENGINE) {
            $errors[] = 'Theme engine "' . $engine . '" is not compatible with RP engine ' . self::ENGINE . '.';
        }

        if (isset($manifest['project_specific']) && !is_bool($manifest['project_specific'])) {
            $errors[] = 'project_specific must be true or false.';
        }

        $templates = $manifest['templates'] ?? null;
        if (!is_array($templates)) {
            $errors[] = 'templates must be an array.';
        } else {
            foreach (['home','page'] as $requiredTemplate) {
                if (!isset($templates[$requiredTemplate]) || trim((string)$templates[$requiredTemplate]) === '') {
                    $errors[] = 'Required template "' . $requiredTemplate . '" is missing.';
                }
            }
            foreach ($templates as $name => $file) {
                self::validatePhpDeclaration($root, 'template', (string)$name, $file, $errors);
            }
        }

        $components = $manifest['components'] ?? [];
        if (!is_array($components)) {
            $errors[] = 'components must be an array when provided.';
        } else {
            foreach ($components as $name => $file) {
                self::validatePhpDeclaration($root, 'component', (string)$name, $file, $errors);
            }
        }

        $assets = $manifest['assets'] ?? [];
        if (!is_array($assets)) {
            $errors[] = 'assets must be an array when provided.';
        } else {
            foreach (['css','js'] as $kind) {
                $declared = $assets[$kind] ?? [];
                if (!is_array($declared)) {
                    $errors[] = 'assets.' . $kind . ' must be an array.';
                    continue;
                }
                foreach ($declared as $rel) {
                    $rel = ltrim(str_replace('\\','/',trim((string)$rel)), '/');
                    if ($rel === '' || str_contains($rel, '..')) {
                        $errors[] = 'Unsafe or empty ' . $kind . ' asset declaration.';
                        continue;
                    }
                    $file = $root . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR
                        . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    if (!is_file($file)) {
                        $errors[] = 'Declared ' . $kind . ' asset is missing: assets/' . $rel;
                    }
                }
            }
        }

        $settings = $manifest['settings'] ?? [];
        if (!is_array($settings)) {
            $errors[] = 'settings must be an array when provided.';
        } else {
            foreach ($settings as $key => $def) {
                if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', (string)$key)) {
                    $errors[] = 'Setting key "' . $key . '" is invalid.';
                }
                if (!is_array($def)) {
                    $errors[] = 'Setting "' . $key . '" must be an array.';
                    continue;
                }
                $type = strtolower(trim((string)($def['type'] ?? '')));
                if (!in_array($type, ['number','select','text','boolean','color'], true)) {
                    $errors[] = 'Setting "' . $key . '" has unsupported type "' . ($type ?: '(empty)') . '".';
                }
                if (!array_key_exists('default', $def)) {
                    $warnings[] = 'Setting "' . $key . '" has no explicit default.';
                }
                if ($type === 'select') {
                    if (!isset($def['options']) || !is_array($def['options']) || !$def['options']) {
                        $errors[] = 'Select setting "' . $key . '" requires options.';
                    } elseif (array_key_exists('default', $def) && !array_key_exists((string)$def['default'], $def['options'])) {
                        $errors[] = 'Select setting "' . $key . '" has a default that is not in options.';
                    }
                }
                if ($type === 'number') {
                    foreach (['min','max'] as $bound) {
                        if (isset($def[$bound]) && !is_numeric($def[$bound])) {
                            $errors[] = 'Number setting "' . $key . '" has a non-numeric ' . $bound . '.';
                        }
                    }
                    if (isset($def['min'], $def['max']) && is_numeric($def['min']) && is_numeric($def['max']) && (float)$def['min'] > (float)$def['max']) {
                        $errors[] = 'Number setting "' . $key . '" has min greater than max.';
                    }
                    if (array_key_exists('default', $def) && !is_numeric($def['default'])) {
                        $errors[] = 'Number setting "' . $key . '" has a non-numeric default.';
                    }
                }
                if (isset($def['css_variable'])) {
                    $cssVar = trim((string)$def['css_variable']);
                    if (!preg_match('/^--[A-Za-z0-9_-]+$/', $cssVar)) {
                        $errors[] = 'Setting "' . $key . '" has an invalid css_variable.';
                    }
                }
                if ($type === 'color' && array_key_exists('default', $def)) {
                    $colour = trim((string)$def['default']);
                    if ($colour !== '' && !preg_match('/^(#[0-9A-Fa-f]{3,8}|[A-Za-z][A-Za-z0-9-]*|(?:rgb|rgba|hsl|hsla)\([^)]*\))$/', $colour)) {
                        $warnings[] = 'Color setting "' . $key . '" has an unusual default value.';
                    }
                }
            }
        }

        $capabilities = $manifest['capabilities'] ?? [];
        if (!is_array($capabilities)) {
            $errors[] = 'capabilities must be an array when provided.';
        } else {
            foreach ($capabilities as $key => $enabled) {
                if (!is_bool($enabled)) {
                    $errors[] = 'Capability "' . $key . '" must be true or false.';
                }
            }
            foreach (['home','page'] as $cap) {
                if (($capabilities[$cap] ?? false) !== true) {
                    $warnings[] = 'Capability "' . $cap . '" is not explicitly true.';
                }
            }
        }

        $extends = trim((string)($manifest['extends'] ?? ''));
        if ($extends !== '') {
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $extends)) {
                $errors[] = 'extends contains an invalid theme id.';
            } elseif ($extends === $themeId) {
                $errors[] = 'A theme cannot extend itself.';
            } else {
                self::validateInheritanceChain(dirname($root), $themeId, $extends, $errors);
            }
        }

        self::validateMediaLibrary($root, $themeId, $errors, $warnings);

        $projectSpecific = (bool)($manifest['project_specific'] ?? false);
        if (!$projectSpecific && !is_file($root . DIRECTORY_SEPARATOR . 'IMAGE-GUIDELINES.txt')) {
            $warnings[] = 'No IMAGE-GUIDELINES.txt supplied. This is recommended for general-purpose themes.';
        }
        if (!array_key_exists('project_specific', $manifest)) {
            $warnings[] = 'project_specific is not explicitly declared.';
        }
        foreach (['description','author'] as $recommendedText) {
            if (trim((string)($manifest[$recommendedText] ?? '')) === '') {
                $warnings[] = 'Recommended manifest field "' . $recommendedText . '" is empty.';
            }
        }
        if (!$projectSpecific && (($capabilities['forms'] ?? false) === true)) {
            $hasFormComponent = is_array($components) && (isset($components['published_form_output']) || isset($components['published-form-output']));
            if (!$hasFormComponent) {
                $warnings[] = 'General-purpose theme declares forms support but no published_form_output component.';
            }
        }
        foreach (['rtl','accessibility','responsive','print'] as $recommendedCapability) {
            if (!$projectSpecific && (($capabilities[$recommendedCapability] ?? false) !== true)) {
                $warnings[] = 'General-purpose theme does not declare recommended capability "' . $recommendedCapability . '".';
            }
        }

        $summary = [
            'name'=>(string)($manifest['name'] ?? $themeId),
            'version'=>(string)($manifest['version'] ?? ''),
            'engine'=>$engine,
            'projectSpecific'=>(bool)($manifest['project_specific'] ?? false),
            'extends'=>$extends,
            'templates'=>is_array($templates) ? array_keys($templates) : [],
            'components'=>is_array($components) ? array_keys($components) : [],
            'settings'=>is_array($settings) ? array_keys($settings) : [],
            'capabilities'=>is_array($capabilities) ? array_keys(array_filter($capabilities, static fn($v)=>$v === true)) : [],
            'hasMediaLibrary'=>is_file($root . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'media-library.json'),
            'hasImageGuidelines'=>is_file($root . DIRECTORY_SEPARATOR . 'IMAGE-GUIDELINES.txt'),
        ];

        return self::result($themeId, $summary, $errors, array_values(array_unique($warnings)));
    }

    private static function requiredText(array $manifest, string $key, array &$errors): void
    {
        if (!isset($manifest[$key]) || trim((string)$manifest[$key]) === '') {
            $errors[] = 'Required manifest field "' . $key . '" is missing.';
        }
    }

    private static function validatePhpDeclaration(string $root, string $kind, string $name, mixed $value, array &$errors): void
    {
        if (!is_string($value) || trim($value) === '') {
            $errors[] = ucfirst($kind) . ' "' . $name . '" has no file path.';
            return;
        }
        $path = self::normalizedRealOrDeclaredPath($value);
        $rootNorm = rtrim(str_replace('\\','/',$root), '/');
        if (!str_starts_with($path, $rootNorm . '/')) {
            $errors[] = ucfirst($kind) . ' "' . $name . '" points outside its theme folder.';
            return;
        }
        if (!is_file($value)) {
            $errors[] = ucfirst($kind) . ' file is missing for "' . $name . '".';
        }
    }

    private static function normalizedRealOrDeclaredPath(string $path): string
    {
        $real = realpath($path);
        return str_replace('\\','/',$real !== false ? $real : $path);
    }

    private static function validateInheritanceChain(string $themesRoot, string $themeId, string $parentId, array &$errors): void
    {
        $seen = [$themeId => true];
        $current = $parentId;
        for ($depth = 0; $depth < 20; $depth++) {
            if (isset($seen[$current])) {
                $errors[] = 'Theme inheritance cycle detected at "' . $current . '".';
                return;
            }
            $seen[$current] = true;
            $root = rtrim($themesRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $current;
            $file = $root . DIRECTORY_SEPARATOR . 'theme.php';
            if (!is_dir($root) || !is_file($file)) {
                $errors[] = 'Parent theme declared by extends was not found: ' . $current;
                return;
            }
            try {
                $manifest = require $file;
            } catch (Throwable $e) {
                $errors[] = 'Parent theme "' . $current . '" could not be loaded: ' . $e->getMessage();
                return;
            }
            if (!is_array($manifest)) {
                $errors[] = 'Parent theme "' . $current . '" theme.php must return an array.';
                return;
            }
            $engine = trim((string)($manifest['engine'] ?? ''));
            if ($engine !== '' && $engine !== self::ENGINE) {
                $errors[] = 'Parent theme "' . $current . '" is not compatible with RP engine ' . self::ENGINE . '.';
                return;
            }
            $next = trim((string)($manifest['extends'] ?? ''));
            if ($next === '') return;
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $next)) {
                $errors[] = 'Parent theme "' . $current . '" has an invalid extends id.';
                return;
            }
            $current = $next;
        }
        $errors[] = 'Theme inheritance chain is too deep.';
    }

    private static function validateMediaLibrary(string $root, string $themeId, array &$errors, array &$warnings): void
    {
        $file = $root . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . 'media-library.json';
        if (!is_file($file)) return;

        $raw = @file_get_contents($file);
        if ($raw === false) {
            $errors[] = 'Theme Media Library manifest could not be read.';
            return;
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $errors[] = 'Theme Media Library manifest is invalid JSON.';
            return;
        }
        if (!is_array($data) || !is_array($data['aliases'] ?? null)) {
            $errors[] = 'Theme Media Library requires an "aliases" object.';
            return;
        }

        foreach ($data['aliases'] as $alias => $entry) {
            if (!preg_match('/^[A-Za-z0-9._-]+$/', (string)$alias)) {
                $errors[] = 'Invalid Theme Media Library alias: ' . (string)$alias;
                continue;
            }
            if (!is_array($entry)) {
                $errors[] = 'Theme Media Library alias "' . $alias . '" must be an object.';
                continue;
            }
            $rel = ltrim(str_replace('\\','/',trim((string)($entry['file'] ?? ''))), '/');
            if ($rel === '' || str_contains($rel, '..')) {
                $errors[] = 'Theme Media Library alias "@' . $themeId . '/' . $alias . '" has an unsafe or empty file.';
                continue;
            }
            $asset = $root . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (!is_file($asset)) {
                $warnings[] = 'Theme media alias "@' . $themeId . '/' . $alias . '" is declared but its image is not supplied yet.';
            }
        }
    }

    private static function result(string $themeId, array $summary, array $errors, array $warnings): array
    {
        return [
            'contractVersion'=>self::CONTRACT_VERSION,
            'theme'=>$themeId,
            'valid'=>count($errors) === 0,
            'errors'=>array_values(array_unique($errors)),
            'warnings'=>array_values(array_unique($warnings)),
            'summary'=>$summary,
        ];
    }
}
