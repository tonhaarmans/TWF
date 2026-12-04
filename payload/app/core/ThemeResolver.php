<?php
declare(strict_types=1);

require_once __DIR__ . '/ThemeRegistry.php';

final class ThemeResolver
{
    private string $themesRoot;
    private string $themeId;
    private string $fallbackId;
    private array $manifest;
    private array $chain = [];
    private bool $usedThemeFallback = false;

    public function __construct(string $projectRoot, string $themeId, string $fallbackId = 'default', ?string $engineRoot = null)
    {
        $themeHost = rtrim($engineRoot ?? $projectRoot, DIRECTORY_SEPARATOR);
        $this->themesRoot = $themeHost . DIRECTORY_SEPARATOR . 'themes';
        $this->fallbackId = $this->validateThemeId($fallbackId);
        $registry = new ThemeRegistry($themeHost);
        $fallbackManifest = $registry->validate($this->fallbackId);

        try {
            $requested = $this->validateThemeId($themeId);
            $requestedManifest = $registry->validate($requested);
            $this->themeId = $requested;
            $this->manifest = $requestedManifest;
        } catch (Throwable $e) {
            $this->themeId = $this->fallbackId;
            $this->manifest = $fallbackManifest;
            $this->usedThemeFallback = true;
        }

        $this->chain = $this->buildChain($registry, $this->themeId, $this->manifest, $fallbackManifest);
    }

    public function id(): string { return $this->themeId; }
    public function manifest(): array { return $this->manifest; }
    public function usedThemeFallback(): bool { return $this->usedThemeFallback; }
    public function inheritanceChain(): array { return array_column($this->chain, 'id'); }

    public function template(string $name): string
    {
        foreach ($this->chain as $entry) {
            $configured = $entry['manifest']['templates'][$name] ?? null;
            if (is_string($configured) && $configured !== '' && is_file($configured)) return $configured;
            $candidate = $entry['root'] . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . $name . '.php';
            if (is_file($candidate)) return $candidate;
        }
        throw new RuntimeException("Template '{$name}' was not found in theme chain: " . implode(' -> ', $this->inheritanceChain()));
    }

    public function hasTemplate(string $name): bool
    {
        try { $this->template($name); return true; } catch (Throwable) { return false; }
    }

    public function component(string $name): string
    {
        foreach ($this->chain as $entry) {
            $configured = $entry['manifest']['components'][$name] ?? null;
            if (is_string($configured) && $configured !== '' && is_file($configured)) return $configured;
            $candidate = $entry['root'] . DIRECTORY_SEPARATOR . 'components' . DIRECTORY_SEPARATOR . $name . '.php';
            if (is_file($candidate)) return $candidate;
        }
        throw new RuntimeException("Component '{$name}' was not found in theme chain: " . implode(' -> ', $this->inheritanceChain()));
    }

    public function hasComponent(string $name): bool
    {
        try { $this->component($name); return true; } catch (Throwable) { return false; }
    }

    public function assetUrl(string $basePath, string $asset): string
    {
        $asset = $this->normaliseAsset($asset);

        foreach ($this->chain as $entry) {
            $local = $entry['root']
                . DIRECTORY_SEPARATOR
                . 'assets'
                . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $asset);

            if (is_file($local)) {
                $url = $this->assetUrlForTheme($basePath, $entry['id'], $asset);
                return $this->versionFaviconAssetUrl($url, $asset, $local);
            }
        }

        // Keep a predictable URL for optional/user-provided assets even before they exist.
        return $this->assetUrlForTheme($basePath, $this->themeId, $asset);
    }

    private function versionFaviconAssetUrl(string $url, string $asset, string $local): string
    {
        if (!str_starts_with($asset, 'favicon/')) {
            return $url;
        }

        $hash = @hash_file('sha256', $local);
        if (!is_string($hash) || $hash === '') {
            return $url;
        }

        return $url . '?v=' . substr($hash, 0, 12);
    }
    public function assetUrls(string $basePath, string $kind): array
    {
        if (!in_array($kind, ['css','js'], true)) return [];
        $declared = $this->manifest['assets'][$kind] ?? [];
        if (!is_array($declared) || !$declared) {
            // Engine-v1 compatibility: old themes conventionally use css/site.css.
            if ($kind === 'css') $declared = ['css/site.css'];
            else $declared = [];
        }
        $urls = [];
        foreach ($declared as $asset) {
            if (!is_string($asset)) continue;
            $urls[] = $this->assetUrl($basePath, $asset);
        }
        return array_values(array_unique($urls));
    }

    public function supports(string $capability): bool
    {
        $caps = $this->manifest['capabilities'] ?? [];
        if (array_is_list($caps)) return in_array($capability, $caps, true);
        if (array_key_exists($capability, $caps)) return (bool)$caps[$capability];
        return false;
    }

    private function buildChain(ThemeRegistry $registry, string $id, array $manifest, array $fallbackManifest): array
    {
        $chain = [];
        $seen = [];
        $currentId = $id;
        $currentManifest = $manifest;
        for ($depth = 0; $depth < 10; $depth++) {
            if (isset($seen[$currentId])) throw new RuntimeException('Theme inheritance cycle detected.');
            $seen[$currentId] = true;
            $chain[] = [
                'id' => $currentId,
                'manifest' => $currentManifest,
                'root' => $this->themesRoot . DIRECTORY_SEPARATOR . $currentId,
            ];
            $parent = trim((string)($currentManifest['extends'] ?? ''));
            if ($parent === '') break;
            $currentId = $parent;
            $currentManifest = $registry->validate($currentId);
        }
        if (!isset($seen[$this->fallbackId])) {
            $chain[] = [
                'id' => $this->fallbackId,
                'manifest' => $fallbackManifest,
                'root' => $this->themesRoot . DIRECTORY_SEPARATOR . $this->fallbackId,
            ];
        }
        return $chain;
    }

    private function normaliseAsset(string $asset): string
    {
        $asset = ltrim(str_replace('\\', '/', trim($asset)), '/');
        if ($asset === '' || str_contains($asset, '..')) throw new RuntimeException('Invalid theme asset path.');
        return $asset;
    }

    private function assetUrlForTheme(string $basePath, string $themeId, string $asset): string
    {
        $prefix = rtrim($basePath, '/');
        return $prefix . '/themes/' . rawurlencode($themeId) . '/assets/' . implode('/', array_map('rawurlencode', explode('/', $asset)));
    }

    private function validateThemeId(string $themeId): string
    {
        $themeId = trim($themeId);
        if ($themeId === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $themeId)) throw new RuntimeException('Invalid theme id.');
        return $themeId;
    }
}
