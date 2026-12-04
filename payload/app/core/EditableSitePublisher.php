<?php
declare(strict_types=1);

require_once __DIR__ . '/ProjectConfig.php';
require_once __DIR__ . '/ThemeRegistry.php';
require_once __DIR__ . '/GeneratedSiteSnapshot.php';

final class EditableSitePublisher
{
    private string $projectRoot;
    private string $siteRoot;
    private array $config;

    public function __construct(private string $engineRoot, private string $projectId)
    {
        $this->engineRoot = rtrim($engineRoot, DIRECTORY_SEPARATOR);
        $project = ProjectConfig::load($this->engineRoot, $projectId);
        $this->projectRoot = $project['root'];
        $this->config = $project['config'];

        if (ProjectConfig::workflow($this->config) !== 'editable-site') {
            throw new RuntimeException('This project is not configured for the Editable Site workflow.');
        }

        $this->siteRoot = $this->projectRoot . DIRECTORY_SEPARATOR . 'site';
        ProjectConfig::ensureEditableSiteRoot($this->projectRoot);
    }

    public function publish(): array
    {
        $themeId = trim((string)($this->config['theme'] ?? 'default'));
        $registry = new ThemeRegistry($this->engineRoot);
        $theme = $registry->validate($themeId);

        $manifest = $this->readManifest();
        $created = [];
        $preserved = [];

        // The editable layer is user-owned by default. BWP creates starter
        // files only when they do not yet exist. Existing user files are sacred.
        $this->ensureDir('includes');
        $this->ensureDir('content');
        $this->ensureDir('assets/css');
        $this->ensureDir('assets/js');
        $this->ensureDir('assets/images');
        $this->ensureDir('theme');
        $this->ensureDir('_bwp');

        $this->createUserFile(
            'index.php',
            $this->indexPhp((string)($this->config['name'] ?? $this->projectId)),
            $manifest,
            $created,
            $preserved
        );
        $this->createUserFile(
            'includes/header.php',
            $this->headerPhp((string)($this->config['name'] ?? $this->projectId)),
            $manifest,
            $created,
            $preserved
        );
        $this->createUserFile(
            'includes/footer.php',
            $this->footerPhp((string)($this->config['name'] ?? $this->projectId)),
            $manifest,
            $created,
            $preserved
        );
        $this->createUserFile(
            'assets/css/custom.css',
            "/* User-owned site CSS. BWP will not overwrite this file. */\n",
            $manifest,
            $created,
            $preserved
        );
        $this->createUserFile(
            'assets/js/custom.js',
            "/* User-owned site JavaScript. BWP will not overwrite this file. */\n",
            $manifest,
            $created,
            $preserved
        );
        $this->createUserFile(
            'README-EDITABLE-SITE.txt',
            $this->editableReadme(),
            $manifest,
            $created,
            $preserved
        );

        // Copy the active theme only once as an editable snapshot. This is
        // generic: BWP does not know or care whether the theme is public,
        // private, bundled or user-installed.
        $themeTarget = 'theme/' . $themeId;
        $themeSource = $this->engineRoot . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $themeId;
        if (!is_dir($themeSource)) {
            throw new RuntimeException("Active theme folder is missing: {$themeId}");
        }
        $this->copyThemeSnapshotOnce($themeSource, $themeTarget, $manifest, $created, $preserved);

        // Refresh the BWP-owned generated base from the approved Brain snapshot.
        // User-owned files are not used as generation input and are never overwritten.
        $snapshot=(new GeneratedSiteSnapshot($this->engineRoot,$this->projectId))->build();

        // BWP-owned state may be rewritten safely on every Publish.
        $state = [
            'schema' => '1.0',
            'project_id' => $this->projectId,
            'workflow' => 'editable-site',
            'active_theme' => $themeId,
            'theme_name' => (string)($theme['name'] ?? $themeId),
            'published_at' => date(DATE_ATOM),
            'generated_base' => [
                'pages' => (int)$snapshot['pages'],
                'public' => '_bwp/generated/public',
            ],
            'note' => 'Files outside site/_bwp are user-owned unless explicitly marked otherwise.',
        ];
        $this->writeBwpFile('_bwp/site-state.json', json_encode(
            $state,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ) . PHP_EOL, $manifest);

        $manifest['schema'] = '1.0';
        $manifest['project_id'] = $this->projectId;
        $manifest['workflow'] = 'editable-site';
        $manifest['updated_at'] = date(DATE_ATOM);
        $this->writeManifest($manifest);

        return [
            'site' => $this->siteRoot,
            'theme' => $themeId,
            'created' => $created,
            'preserved' => $preserved,
            'manifest' => $this->manifestFile(),
            'generated_pages' => (int)$snapshot['pages'],
        ];
    }

    private function createUserFile(
        string $relative,
        string $content,
        array &$manifest,
        array &$created,
        array &$preserved
    ): void {
        $file = $this->path($relative);
        $this->ensureParent($file);

        if (is_file($file)) {
            $preserved[] = $relative;
        } else {
            if (@file_put_contents($file, $content, LOCK_EX) === false) {
                throw new RuntimeException("Could not create editable-site file: {$relative}");
            }
            $created[] = $relative;
        }

        $starterHash=hash('sha256',$content);
        $currentHash=is_file($file)?hash_file('sha256',$file):$starterHash;
        $manifest['files'][$relative] = [
            'owner' => 'user',
            'policy' => 'never-overwrite',
            'starter_sha256' => $starterHash,
            'current_sha256' => $currentHash,
            'starter_untouched' => hash_equals($starterHash,$currentHash),
        ];
    }

    private function copyThemeSnapshotOnce(
        string $source,
        string $targetRelative,
        array &$manifest,
        array &$created,
        array &$preserved
    ): void {
        $target = $this->path($targetRelative);

        if (is_dir($target)) {
            $preserved[] = $targetRelative . '/';
            return;
        }

        $this->copyTree($source, $target);
        $created[] = $targetRelative . '/';

        $manifest['trees'][$targetRelative] = [
            'owner' => 'user',
            'policy' => 'snapshot-once-never-overwrite',
        ];
    }

    private function writeBwpFile(string $relative, string $content, array &$manifest): void
    {
        $file = $this->path($relative);
        $this->ensureParent($file);
        if (@file_put_contents($file, $content, LOCK_EX) === false) {
            throw new RuntimeException("Could not write BWP-owned editable-site file: {$relative}");
        }

        $manifest['files'][$relative] = [
            'owner' => 'bwp',
            'policy' => 'replace-safe',
        ];
    }

    private function readManifest(): array
    {
        $file = $this->manifestFile();
        if (!is_file($file)) return ['files'=>[], 'trees'=>[]];

        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data)) {
            throw new RuntimeException('Editable-site ownership manifest is invalid. Nothing was overwritten.');
        }
        if (($data['project_id'] ?? $this->projectId) !== $this->projectId) {
            throw new RuntimeException('Editable-site ownership manifest belongs to another project.');
        }

        $data['files'] = is_array($data['files'] ?? null) ? $data['files'] : [];
        $data['trees'] = is_array($data['trees'] ?? null) ? $data['trees'] : [];
        return $data;
    }

    private function writeManifest(array $manifest): void
    {
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) throw new RuntimeException('Could not encode editable-site ownership manifest.');

        $file = $this->manifestFile();
        $tmp = $file . '.tmp';
        $bak = $file . '.bak';

        if (@file_put_contents($tmp, $json . PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Could not write editable-site ownership manifest.');
        }
        if (is_file($file) && !@copy($file, $bak)) {
            @unlink($tmp);
            throw new RuntimeException('Could not back up editable-site ownership manifest.');
        }
        if (is_file($file) && !@unlink($file)) {
            @unlink($tmp);
            throw new RuntimeException('Could not replace editable-site ownership manifest.');
        }
        if (!@rename($tmp, $file)) {
            if (is_file($bak)) @copy($bak, $file);
            @unlink($tmp);
            throw new RuntimeException('Could not activate editable-site ownership manifest.');
        }
    }

    private function editableReadme(): string
    {
        return <<<TXT
BWP EDITABLE SITE

This directory is the editable source website for this project.

Important:
- Files in this directory are user-owned unless .bwp-manifest.json explicitly says owner=bwp.
- BWP will not overwrite user-owned files automatically.
- The copied theme under theme/ is a one-time editable snapshot.
- Changing the central BWP theme later does not overwrite your local theme snapshot.
- site/_bwp contains BWP-owned generated state and may be refreshed safely.

This phase establishes the editable source layer and ownership boundary.
Automatic local Thought pages and final static deployment from this site are introduced in later phases.
TXT;
    }

    private function indexPhp(string $name): string
    {
        $safe = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return <<<PHP
<?php
declare(strict_types=1);
require __DIR__ . '/includes/header.php';
?>
<main id="main-content">
  <h1>{$safe}</h1>
  <p>This is the editable BWP site source.</p>
  <p>Local Thought pages will be connected in the next BWP phase.</p>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>
PHP;
    }

    private function headerPhp(string $name): string
    {
        $safe = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return <<<PHP
<?php
declare(strict_types=1);
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>{$safe}</title>
  <link rel="stylesheet" href="/assets/css/custom.css">
  <script src="/assets/js/custom.js" defer></script>
</head>
<body>
PHP;
    }

    private function footerPhp(string $name): string
    {
        $safe = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return <<<PHP
<footer>
  <small>&copy; <?= date('Y') ?> {$safe}</small>
</footer>
</body>
</html>
PHP;
    }

    private function path(string $relative): string
    {
        $relative = str_replace(['\\','/'], DIRECTORY_SEPARATOR, ltrim($relative, '\\/'));
        if ($relative === '' || str_contains($relative, '..')) {
            throw new RuntimeException('Invalid editable-site path.');
        }
        return $this->siteRoot . DIRECTORY_SEPARATOR . $relative;
    }

    private function manifestFile(): string
    {
        return $this->siteRoot . DIRECTORY_SEPARATOR . '.bwp-manifest.json';
    }

    private function ensureDir(string $relative): void
    {
        $dir = $this->path($relative);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create editable-site directory: {$relative}");
        }
    }

    private function ensureParent(string $file): void
    {
        $parent = dirname($file);
        if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
            throw new RuntimeException('Could not create editable-site parent directory.');
        }
    }

    private function copyTree(string $from, string $to): void
    {
        if (!is_dir($from)) throw new RuntimeException("Theme source does not exist: {$from}");
        if (!is_dir($to) && !@mkdir($to, 0775, true) && !is_dir($to)) {
            throw new RuntimeException("Could not create theme snapshot folder.");
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($it as $item) {
            $target = $to . DIRECTORY_SEPARATOR . $it->getSubPathName();
            if ($item->isDir()) {
                if (!is_dir($target) && !@mkdir($target, 0775, true) && !is_dir($target)) {
                    throw new RuntimeException('Could not create folder in editable theme snapshot.');
                }
            } else {
                $parent = dirname($target);
                if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
                    throw new RuntimeException('Could not create folder in editable theme snapshot.');
                }
                if (!@copy($item->getPathname(), $target)) {
                    throw new RuntimeException('Could not copy theme file into editable snapshot: ' . $it->getSubPathName());
                }
            }
        }
    }
}
