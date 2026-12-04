<?php
declare(strict_types=1);

final class ThemeSettings
{
    public static function schema(array $manifest): array
    {
        $schema = $manifest['settings'] ?? [];
        if (!is_array($schema)) $schema = [];

        /*
         * TLF Theme Capability Contract.
         *
         * The Factory GUI stores configurable presentation choices declared in
         * themes/<theme-id>/capabilities.php.  Older themes may still declare
         * settings directly in theme.php, so those definitions remain valid and
         * take precedence when the same key exists in both places.
         */
        $capabilitySchema = self::capabilitySchema($manifest);
        foreach ($capabilitySchema as $key => $definition) {
            if (!array_key_exists($key, $schema)) {
                $schema[$key] = $definition;
            }
        }

        // TLF 1.0 — Page Image is separate from the homepage Hero.
        // It controls presentation of a page's primary/node image on ordinary
        // content pages without removing that image from metadata/cards/social use.
        if (!isset($schema['page_image'])) {
            $schema['page_image'] = [
                'label' => 'Page Image',
                'type' => 'select',
                'default' => 'above_content',
                'options' => [
                    'above_content' => 'Above content',
                    'none' => 'None',
                ],
            ];
        }

        if (!isset($schema['brain_navigation'])) {
            $schema['brain_navigation'] = [
                'label' => 'Navigation',
                'type' => 'select',
                'default' => 'all',
                'options' => [
                    'all' => 'Parents + Children + Siblings + Jumps',
                    'connections' => 'Parents + Children + Jumps',
                    'hierarchy' => 'Parents + Children',
                    'off' => 'Off',
                ],
            ];
        }

        return $schema;
    }

    public static function resolve(array $manifest, array $site): array
    {
        $schema = self::schema($manifest);
        $themeId = (string)($manifest['id'] ?? '');

        // Legacy/theme.php settings live directly under theme_settings[theme-id].
        $overrides = $site['theme_settings'][$themeId] ?? [];
        if (!is_array($overrides)) $overrides = [];

        // Factory capability choices are stored separately so they cannot collide
        // with the reserved _capabilities container.  They are presentation
        // settings for the active theme and therefore override legacy values for
        // the same key.
        $capabilityOverrides = $site['theme_settings']['_capabilities'][$themeId] ?? [];
        if (!is_array($capabilityOverrides)) $capabilityOverrides = [];
        foreach ($capabilityOverrides as $key => $value) {
            if (is_string($key) && $key !== '') {
                $overrides[$key] = $value;
            }
        }

        $resolved = [];
        foreach ($schema as $key => $definition) {
            if (!is_string($key) || !is_array($definition)) continue;
            $default = $definition['default'] ?? null;
            $value = array_key_exists($key, $overrides) ? $overrides[$key] : $default;
            $resolved[$key] = self::validate($value, $definition, $default);
        }

        return $resolved;
    }

    private static function capabilitySchema(array $manifest): array
    {
        $themeId = trim((string)($manifest['id'] ?? ''));
        if ($themeId === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $themeId)) {
            return [];
        }

        // app/core -> app -> engine root
        $engineRoot = dirname(__DIR__, 2);
        $file = $engineRoot
            . DIRECTORY_SEPARATOR . 'themes'
            . DIRECTORY_SEPARATOR . $themeId
            . DIRECTORY_SEPARATOR . 'capabilities.php';

        if (!is_file($file)) return [];

        try {
            $data = require $file;
        } catch (Throwable) {
            return [];
        }

        if (!is_array($data)) return [];

        $out = [];
        foreach ($data as $key => $definition) {
            if (!is_string($key) || $key === '' || !is_array($definition)) continue;

            $type = (string)($definition['type'] ?? 'select');
            if (!in_array($type, ['select','number','boolean','text','color'], true)) continue;

            if ($type === 'select') {
                $options = $definition['options'] ?? [];
                if (!is_array($options) || $options === []) continue;
            }

            $out[$key] = $definition;
        }

        return $out;
    }

    private static function validate(mixed $value, array $definition, mixed $default): mixed
    {
        $type = $definition['type'] ?? 'select';

        if ($type === 'select') {
            $options = $definition['options'] ?? [];
            return is_array($options) && array_key_exists((string)$value, $options)
                ? (string)$value
                : $default;
        }

        if ($type === 'number') {
            if (!is_numeric($value)) return $default;
            $number = (float)$value;
            if (isset($definition['min'])) $number = max($number, (float)$definition['min']);
            if (isset($definition['max'])) $number = min($number, (float)$definition['max']);
            return $number;
        }

        if ($type === 'boolean') {
            if (is_bool($value)) return $value;
            if (is_string($value)) {
                $v = strtolower(trim($value));
                if (in_array($v, ['1','true','yes','on'], true)) return true;
                if (in_array($v, ['0','false','no','off'], true)) return false;
            }
            return (bool)$value;
        }

        if ($type === 'text') {
            return is_scalar($value) ? trim((string)$value) : $default;
        }

        if ($type === 'color') {
            $v = is_string($value) ? trim($value) : '';
            return preg_match('/^#[0-9a-fA-F]{3,8}$/', $v) ? $v : $default;
        }

        return $default;
    }

    public static function cssVariables(array $settings, array $manifest = []): string
    {
        $vars = [];
        $schema = self::schema($manifest);

        foreach ($settings as $key => $value) {
            $def = $schema[$key] ?? [];
            $name = $def['css_variable'] ?? null;
            $unit = is_string($def['unit'] ?? null) ? $def['unit'] : '';

            if (is_string($name) && preg_match('/^--[A-Za-z0-9_-]+$/', $name)) {
                if (is_bool($value)) $value = $value ? '1' : '0';
                $vars[] = $name . ':' . $value . $unit;
            }
        }

        // Engine-v1 compatibility for existing manifests.
        if (isset($settings['content_width']) && !isset($schema['content_width']['css_variable'])) {
            $vars[] = '--publisher-content-width:' . (int)$settings['content_width'] . 'px';
        }

        if (isset($settings['text_scale']) && !isset($schema['text_scale']['css_variable'])) {
            $vars[] = '--publisher-text-scale:'
                . rtrim(rtrim(number_format((float)$settings['text_scale'], 2, '.', ''), '0'), '.')
                . 'rem';
        }

        return implode(';', array_values(array_unique($vars)));
    }
}
