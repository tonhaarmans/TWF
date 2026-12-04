<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(2);
}

$args = $argv;

function arg_value(array $args, string $name): string {
    $i = array_search($name, $args, true);
    return ($i !== false && isset($args[$i + 1])) ? (string)$args[$i + 1] : '';
}

function save_state(string $file, array $data): void {
    $tmp = $file . '.tmp';
    file_put_contents(
        $tmp,
        json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ),
        LOCK_EX
    );
    @rename($tmp, $file);
}

function run_process(array $cmd, string $cwd): array {
    $desc = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = @proc_open($cmd, $desc, $pipes, $cwd);

    if (!is_resource($proc)) {
        return ['ok' => false, 'code' => 126, 'out' => 'Could not start helper process.'];
    }

    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $code = proc_close($proc);

    return [
        'ok' => $code === 0,
        'code' => $code,
        'out' => trim($out . ($err !== '' ? "\n" . $err : '')),
    ];
}

function list_package_dirs(string $packagesRoot): array {
    if (!is_dir($packagesRoot)) {
        return [];
    }

    $dirs = [];
    foreach (new DirectoryIterator($packagesRoot) as $item) {
        if ($item->isDot() || !$item->isDir()) {
            continue;
        }
        $dirs[$item->getFilename()] = $item->getMTime();
    }

    return $dirs;
}

function newest_package_dir(string $packagesRoot): string {
    $dirs = list_package_dirs($packagesRoot);

    if ($dirs === []) {
        return '';
    }

    arsort($dirs, SORT_NUMERIC);
    $name = (string)array_key_first($dirs);

    return $packagesRoot . DIRECTORY_SEPARATOR . $name;
}

function create_zip_from_directory(string $sourceDir, string $zipPath): void {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP ZipArchive is not available.');
    }

    if (!is_dir($sourceDir)) {
        throw new RuntimeException('Publish package directory does not exist: ' . $sourceDir);
    }

    if (is_file($zipPath) && !@unlink($zipPath)) {
        throw new RuntimeException('Existing ZIP could not be replaced: ' . $zipPath);
    }

    $zip = new ZipArchive();
    $open = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    if ($open !== true) {
        throw new RuntimeException('Could not create ZIP archive: ' . $zipPath);
    }

    $sourceReal = realpath($sourceDir);

    if ($sourceReal === false) {
        $zip->close();
        throw new RuntimeException('Could not resolve publish package directory.');
    }

    $rootName = basename($sourceReal);

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $sourceReal,
            FilesystemIterator::SKIP_DOTS
        ),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        $fullPath = $item->getPathname();
        $relative = substr($fullPath, strlen($sourceReal) + 1);
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
        $archivePath = $rootName . '/' . $relative;

        if ($item->isDir()) {
            $zip->addEmptyDir($archivePath);
            continue;
        }

        if (!$zip->addFile($fullPath, $archivePath)) {
            $zip->close();
            @unlink($zipPath);
            throw new RuntimeException('Could not add file to ZIP: ' . $fullPath);
        }
    }

    if (!$zip->close()) {
        @unlink($zipPath);
        throw new RuntimeException('Could not finalize ZIP archive.');
    }

    if (!is_file($zipPath) || filesize($zipPath) === 0) {
        @unlink($zipPath);
        throw new RuntimeException('ZIP archive was not created correctly.');
    }

    $verify = new ZipArchive();

    if ($verify->open($zipPath) !== true) {
        throw new RuntimeException('ZIP verification failed: archive cannot be reopened.');
    }

    $numFiles = $verify->numFiles;
    $verify->close();

    if ($numFiles < 1) {
        @unlink($zipPath);
        throw new RuntimeException('ZIP verification failed: archive is empty.');
    }
}

function open_folder(string $path): void {
    if (!is_dir($path)) {
        return;
    }

    if (PHP_OS_FAMILY === 'Windows') {
        @pclose(@popen('start "" explorer.exe ' . escapeshellarg($path), 'r'));
        return;
    }

    if (PHP_OS_FAMILY === 'Darwin') {
        @exec('open ' . escapeshellarg($path) . ' >/dev/null 2>&1 &');
        return;
    }

    if (PHP_OS_FAMILY === 'Linux') {
        @exec('xdg-open ' . escapeshellarg($path) . ' >/dev/null 2>&1 &');
    }
}

$engineRoot = arg_value($args, '--engine-root');
$projectId = arg_value($args, '--project-id');
$buildToken = arg_value($args, '--build-token');

if ($engineRoot === '' || $projectId === '') {
    fwrite(STDERR, "Missing worker arguments.\n");
    exit(2);
}

$projectRoot = $engineRoot
    . DIRECTORY_SEPARATOR . 'projects'
    . DIRECTORY_SEPARATOR . $projectId;

$stateDir = $projectRoot
    . DIRECTORY_SEPARATOR . 'storage'
    . DIRECTORY_SEPARATOR . 'rp';

$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'publish-state.json';

$packagesRoot = $projectRoot
    . DIRECTORY_SEPARATOR . 'storage'
    . DIRECTORY_SEPARATOR . 'deployment'
    . DIRECTORY_SEPARATOR . 'packages';

$builder = $engineRoot
    . DIRECTORY_SEPARATOR . 'bin'
    . DIRECTORY_SEPARATOR . 'build-deployment-package.php';

try {
    if (!is_file($builder)) {
        throw new RuntimeException('Deployment package builder is missing.');
    }

    if (!class_exists('ZipArchive')) {
        throw new RuntimeException(
            'PHP ZipArchive is not available. Enable the PHP zip extension on this platform.'
        );
    }

    // Reuse a package only when it belongs to this exact build token.
    // A fresh build must always create a fresh release/package ID.
    $packageDir = '';
    $builderOutput = '';

    $previousState = [];
    if (is_file($stateFile)) {
        $decoded = json_decode((string)file_get_contents($stateFile), true);
        if (is_array($decoded)) {
            $previousState = $decoded;
        }
    }

    $previousBuildToken = (string)($previousState['buildToken'] ?? '');
    $previousPackageRoot = (string)($previousState['packageRoot'] ?? '');

    if (
        $buildToken !== ''
        && $previousBuildToken === $buildToken
        && $previousPackageRoot !== ''
        && is_dir($previousPackageRoot)
    ) {
        $packageDir = $previousPackageRoot;
        $builderOutput = 'Existing deployment package reused for current build: ' . $packageDir;
    } else {
        $before = list_package_dirs($packagesRoot);

        $r = run_process([PHP_BINARY, $builder, $projectId], dirname($builder));
        if (!$r['ok']) {
            throw new RuntimeException("Deployment package build failed.\n" . $r['out']);
        }

        $builderOutput = $r['out'];
        $after = list_package_dirs($packagesRoot);
        $newNames = array_values(array_diff(array_keys($after), array_keys($before)));

        if (count($newNames) === 1) {
            $packageDir = $packagesRoot . DIRECTORY_SEPARATOR . $newNames[0];
        } else {
            $packageDir = newest_package_dir($packagesRoot);
        }

        if ($packageDir === '' || !is_dir($packageDir)) {
            throw new RuntimeException(
                "Deployment package build completed, but no package directory was found.\n" . $r['out']
            );
        }
    }

    $zipPath = $packagesRoot
        . DIRECTORY_SEPARATOR
        . basename($packageDir)
        . '.zip';

    create_zip_from_directory($packageDir, $zipPath);

    save_state($stateFile, [
        'status' => 'success',
        'message' => 'Publish package created and ZIP verified.',
        'buildToken' => $buildToken,
        'finishedAt' => date(DATE_ATOM),
        'packageRoot' => $packageDir,
        'zipPath' => $zipPath,
        'output' => trim(
            $builderOutput
            . "\nZIP created with PHP ZipArchive: "
            . $zipPath
        ),
    ]);

    // Stay in the Factory; the package folder opens only on explicit request.
    exit(0);

} catch (Throwable $e) {
    save_state($stateFile, [
        'status' => 'failed',
        'message' => $e->getMessage(),
        'buildToken' => $buildToken,
        'finishedAt' => date(DATE_ATOM),
        'packageRoot' => $packagesRoot,
        'zipPath' => '',
    ]);

    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
