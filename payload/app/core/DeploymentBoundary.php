<?php
declare(strict_types=1);

/**
 * BWP 8C.14.6a — Production / Deployment Boundary.
 *
 * This class is deliberately independent of project content. It defines the
 * small deployment surface BWP is allowed to create and rejects known local,
 * authoring, secret and temporary material before a build can become dist/.
 */
final class DeploymentBoundary
{
    public const SCHEMA = '1.0';

    /** @return array<string,mixed> */
    public static function policy(): array
    {
        return [
            'schema' => self::SCHEMA,
            'principle' => 'Only generated deployment output may cross the production boundary.',
            'zones' => [
                'PUBLIC' => 'deploy/public: document-root files that may be served by the web server.',
                'SECRET' => 'deploy/private: minimal forms runtime/config; must stay outside the document root.',
                'LOCAL_ONLY' => 'BWP engine, project sources, Brain data, credentials/config sources and authoring tools.',
                'TEMPORARY' => 'preview data, build temp directories, backups, logs and previous dist snapshots.',
            ],
            'deploy_root_files' => ['DEPLOY-README.txt', 'production-manifest.json'],
            'public_php_allowlist' => [
                '/_bwp/forms/index.php',
                '/_bwp/forms/runtime-path.php',
            ],
            'private_allowlist' => [
                '/FormsCore.php', '/forms.php', '/.htaccess', '/forms/.htaccess',
            ],
            'forbidden_path_fragments' => [
                '/@materials/', '/brain/raw/', '/brain/export/', '/runtime/php/', '/app/core/', '/commands/',
                '/storage/preview/', '/project-templates/', '/.dist-backup-', '/.dist-previous', '/.generated-backup-',
            ],
            'forbidden_basenames' => [
                'project.json', '.bwp-current-project', 'mailtest.php',
            ],
            'forbidden_suffixes' => [
                '.bak', '.backup', '.ndjson', '.log', '.cmd', '.ps1', '.brz',
            ],
        ];
    }

    /** @return list<string> */
    public static function validate(string $deployRoot, bool $formsEnabled): array
    {
        $deployRoot = rtrim($deployRoot, "\\/");
        $public = $deployRoot . DIRECTORY_SEPARATOR . 'public';
        $private = $deployRoot . DIRECTORY_SEPARATOR . 'private';
        $errors = [];
        $policy = self::policy();

        if (!is_dir($public)) $errors[] = 'Missing deployment zone: public/';
        if (!is_dir($private)) $errors[] = 'Missing deployment zone: private/';
        if ($errors) return $errors;

        foreach (self::filesUnder($deployRoot) as $file) {
            $rel = '/' . ltrim(str_replace('\\', '/', substr($file, strlen($deployRoot))), '/');
            $lower = strtolower($rel);
            $base = strtolower(basename($rel));

            foreach ($policy['forbidden_path_fragments'] as $bad) {
                if (str_contains($lower, strtolower((string)$bad))) {
                    $errors[] = 'Forbidden deployment path: ' . $rel;
                    continue 2;
                }
            }
            foreach ($policy['forbidden_basenames'] as $bad) {
                if ($base === strtolower((string)$bad)) {
                    $errors[] = 'Forbidden deployment file: ' . $rel;
                    continue 2;
                }
            }
            foreach ($policy['forbidden_suffixes'] as $suffix) {
                if (str_ends_with($lower, strtolower((string)$suffix))) {
                    $errors[] = 'Forbidden deployment file type: ' . $rel;
                    continue 2;
                }
            }

            if (str_starts_with($rel, '/public/') && str_ends_with($lower, '.php')) {
                $publicRel = substr($rel, strlen('/public'));
                if (!in_array($publicRel, $policy['public_php_allowlist'], true)) {
                    $errors[] = 'PHP is not allowed in the public zone: ' . $rel;
                }
            }

            if (str_starts_with($rel, '/private/')) {
                $privateRel = substr($rel, strlen('/private'));
                if (!in_array($privateRel, $policy['private_allowlist'], true)) {
                    $errors[] = 'Unexpected file in private deployment zone: ' . $rel;
                }
            }
        }

        if (!$formsEnabled) {
            $privateFiles = self::filesUnder($private);
            if ($privateFiles) $errors[] = 'Private deployment zone is not empty while PHP forms are disabled.';
        }

        return array_values(array_unique($errors));
    }

    /** @return list<string> */
    private static function filesUnder(string $root): array
    {
        if (!is_dir($root)) return [];
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) if ($file->isFile()) $out[] = $file->getPathname();
        return $out;
    }
}
