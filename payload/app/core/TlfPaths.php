<?php
declare(strict_types=1);

/**
 * Platform-neutral path policy for The Lucid Factory.
 *
 * Application files live below $applicationRoot. User projects live in a
 * workspace which may be elsewhere. During the transition, the default
 * workspace is the application root so existing <root>/projects installs
 * continue to work unchanged.
 */
final class TlfPaths
{
    public static function applicationRoot(string $applicationRoot): string
    {
        return rtrim($applicationRoot, "\\/");
    }

    public static function workspaceRoot(string $applicationRoot): string
    {
        $applicationRoot = self::applicationRoot($applicationRoot);

        $env = getenv('TLF_WORKSPACE_ROOT');
        if (is_string($env) && trim($env) !== '') {
            return self::normalize(trim($env));
        }

        $configFile = $applicationRoot . DIRECTORY_SEPARATOR . 'tlf-workspace.json';
        if (is_file($configFile)) {
            $raw = (string) @file_get_contents($configFile);
            $data = json_decode(self::stripBom($raw), true);
            $configured = is_array($data) ? trim((string)($data['workspace_root'] ?? '')) : '';
            if ($configured !== '') return self::normalize($configured);
        }

        // Compatibility mode: current installations already keep projects
        // directly below the application root (for example C:\\RP\\projects).
        return $applicationRoot;
    }

    public static function projectsRoot(string $applicationRoot): string
    {
        return self::workspaceRoot($applicationRoot) . DIRECTORY_SEPARATOR . 'projects';
    }

    public static function currentProjectFile(string $applicationRoot): string
    {
        // Keep the selection with the application/runtime, not with content.
        // Read/write the legacy filename for compatibility with existing installs.
        return self::applicationRoot($applicationRoot) . DIRECTORY_SEPARATOR . '.bwp-current-project';
    }

    private static function normalize(string $path): string
    {
        $path = rtrim($path, "\\/");
        return $path === '' ? DIRECTORY_SEPARATOR : $path;
    }

    private static function stripBom(string $raw): string
    {
        return str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
    }
}
