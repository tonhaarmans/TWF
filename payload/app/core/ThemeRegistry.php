<?php
declare(strict_types=1);

final class ThemeRegistry
{
    private string $themesRoot;

    public function __construct(string $projectRoot)
    {
        $this->themesRoot = rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'themes';
    }

    public function discover(): array
    {
        if (!is_dir($this->themesRoot)) return [];
        $themes = [];
        foreach (scandir($this->themesRoot) ?: [] as $id) {
            if ($id === '.' || $id === '..' || !$this->validId($id)) continue;
            $root = $this->themesRoot . DIRECTORY_SEPARATOR . $id;
            if (!is_dir($root) || !is_file($root . DIRECTORY_SEPARATOR . 'theme.php')) continue;
            try {
                $themes[$id] = $this->validate($id);
            } catch (Throwable $e) {
                $themes[$id] = ['id'=>$id, 'valid'=>false, 'error'=>$e->getMessage()];
            }
        }
        ksort($themes);
        return $themes;
    }

    public function validate(string $id): array
    {
        if (!$this->validId($id)) throw new RuntimeException('Invalid theme id.');
        $root = $this->themesRoot . DIRECTORY_SEPARATOR . $id;
        $file = $root . DIRECTORY_SEPARATOR . 'theme.php';
        if (!is_file($file)) throw new RuntimeException("Theme '{$id}' has no theme.php manifest.");
        $m = require $file;
        if (!is_array($m)) throw new RuntimeException("Theme '{$id}' returned an invalid manifest.");
        foreach (['id','name','version'] as $key) {
            if (!isset($m[$key]) || !is_string($m[$key]) || trim($m[$key]) === '') {
                throw new RuntimeException("Theme '{$id}' is missing manifest field '{$key}'.");
            }
        }
        if ($m['id'] !== $id) throw new RuntimeException("Theme manifest id does not match '{$id}'.");

        $extends = trim((string)($m['extends'] ?? ''));
        if ($extends !== '') {
            if (!$this->validId($extends) || $extends === $id) throw new RuntimeException("Theme '{$id}' has an invalid extends value.");
            $m['extends'] = $extends;
        } else {
            $m['extends'] = '';
        }

        foreach (['templates','components','assets','settings','capabilities'] as $key) {
            if (isset($m[$key]) && !is_array($m[$key])) throw new RuntimeException("Theme '{$id}' has invalid {$key} metadata.");
        }

        $m['description'] = is_string($m['description'] ?? null) ? $m['description'] : '';
        $m['author'] = is_string($m['author'] ?? null) ? $m['author'] : '';
        $m['engine'] = is_string($m['engine'] ?? null) && trim($m['engine']) !== '' ? trim($m['engine']) : '1';
        $m['templates'] = $m['templates'] ?? [];
        $m['components'] = $m['components'] ?? [];
        $m['settings'] = $m['settings'] ?? [];
        $m['capabilities'] = $m['capabilities'] ?? [];

        $assets = $m['assets'] ?? [];
        $m['assets'] = [
            'css' => $this->assetList($assets['css'] ?? []),
            'js' => $this->assetList($assets['js'] ?? []),
        ];

        foreach ($m['settings'] as $key => $def) {
            if (!is_string($key) || !$this->validSettingKey($key) || !is_array($def)) {
                throw new RuntimeException("Theme '{$id}' has an invalid setting definition.");
            }
            $type = (string)($def['type'] ?? 'select');
            if (!in_array($type, ['select','number','boolean','text','color'], true)) {
                throw new RuntimeException("Theme '{$id}' setting '{$key}' has unsupported type '{$type}'.");
            }
            if ($type === 'select' && !is_array($def['options'] ?? null)) {
                throw new RuntimeException("Theme '{$id}' setting '{$key}' has no select options.");
            }
            if (isset($def['css_variable']) && (!is_string($def['css_variable']) || !preg_match('/^--[A-Za-z0-9_-]+$/', $def['css_variable']))) {
                throw new RuntimeException("Theme '{$id}' setting '{$key}' has an invalid css_variable.");
            }
        }

        $m['valid'] = true;
        return $m;
    }

    private function assetList(mixed $value): array
    {
        if (!is_array($value)) return [];
        $out = [];
        foreach ($value as $asset) {
            if (!is_string($asset)) continue;
            $asset = ltrim(str_replace('\\', '/', trim($asset)), '/');
            if ($asset === '' || str_contains($asset, '..')) continue;
            $out[] = $asset;
        }
        return array_values(array_unique($out));
    }

    private function validId(string $id): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $id);
    }

    private function validSettingKey(string $key): bool
    {
        return (bool)preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $key);
    }
}
