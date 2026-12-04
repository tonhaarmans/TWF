<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);

function arg_value(array $argv, string $name): string {
    $i = array_search($name, $argv, true);
    return ($i !== false && isset($argv[$i + 1])) ? (string)$argv[$i + 1] : '';
}

$engineRoot = rtrim(arg_value($argv, '--engine-root'), "\\/");
$projectId = trim(arg_value($argv, '--project-id'));
$buildToken = trim(arg_value($argv, '--build-token'));

if ($engineRoot === '' || $projectId === '' || $buildToken === '') {
    fwrite(STDERR, "Missing required worker arguments.\n");
    exit(2);
}

require_once $engineRoot . '/app/core/ProjectConfig.php';
require_once $engineRoot . '/app/core/DeploymentBoundary.php';
require_once $engineRoot . '/app/core/StagingDeployment.php';

function write_job(string $file, array $data): void {
    $tmp = $file . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), LOCK_EX);
    @rename($tmp, $file);
}

function port_open_worker(int $port, float $timeout = 0.15): bool {
    $errno = 0; $errstr = '';
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, $timeout);
    if (!$fp) return false;
    fclose($fp);
    return true;
}

function launch_windows_cmd_background_worker(string $launcher, string $engineRoot): void {
    if (PHP_OS_FAMILY !== 'Windows') {
        throw new RuntimeException('This local background launcher is currently available on Windows only.');
    }
    if (!is_file($launcher)) {
        throw new RuntimeException('Background launcher is missing: ' . $launcher);
    }

    // Mirror the proven ordinary Preview launcher: clean Windows/PHP
    // environment, START /B, then close only the short-lived START process.
    $env = getenv();
    $env['PATH'] = $engineRoot . '\runtime\php;C:\Windows\System32;C:\Windows';
    $env['PHPRC'] = '';
    $env['PHP_INI_SCAN_DIR'] = '';

    foreach (array_keys($env) as $key) {
        if (stripos((string)$key, 'LARAGON') !== false) {
            unset($env[$key]);
        }
    }

    $descriptors = [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', 'NUL', 'a'],
        2 => ['file', 'NUL', 'a'],
    ];

    $cmd = 'cmd.exe /d /c start "" /b cmd.exe /d /c "' . str_replace('"', '""', $launcher) . '"';
    $proc = @proc_open($cmd, $descriptors, $pipes, $engineRoot, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start background helper process.');
    }

    @proc_close($proc);
}

function stop_listener_worker(int $port): void {
    $lines = [];
    $code = 0;
    @exec('netstat -ano -p tcp', $lines, $code);
    if ($code !== 0) return;

    $pids = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (stripos($line, 'TCP') !== 0 || stripos($line, 'LISTENING') === false) continue;
        $parts = preg_split('/\s+/', $line);
        if (!$parts || count($parts) < 5) continue;
        $local = $parts[1];
        if (!preg_match('/:' . preg_quote((string)$port, '/') . '$/', $local)) continue;
        $pid = (int)$parts[count($parts) - 1];
        if ($pid > 0 && $pid !== getmypid()) $pids[$pid] = true;
    }

    foreach (array_keys($pids) as $pid) {
        @exec('taskkill /PID ' . (int)$pid . ' /F >NUL 2>&1');
    }

    $deadline = microtime(true) + 3.0;
    while (microtime(true) < $deadline) {
        if (!port_open_worker($port)) return;
        usleep(120000);
    }
}

function make_router_worker(string $projectRoot, string $projectId): string {
    $stateDir = $projectRoot . '/storage/rp';
    if (!is_dir($stateDir)) mkdir($stateDir, 0777, true);
    $router = $stateDir . '/local-production-router.php';
    $pid = var_export($projectId, true);

    $code = <<<'PHP'
<?php
$projectId = __PROJECT_ID__;
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($uriPath)) $uriPath = '/';
$uriPath = rawurldecode($uriPath);

if ($uriPath === '/__rp_local_production_probe__') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['rpLocalProduction'=>true,'projectId'=>$projectId]);
    return true;
}

$docroot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), "/\\");
$rel = ltrim(str_replace('\\', '/', $uriPath), '/');
if (strpos($rel, '..') !== false) {
    http_response_code(400);
    echo 'Bad request';
    return true;
}
if ($rel === '') $rel = 'index.html';

$direct = $docroot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);

// RP Local Production Router v2: execute staged PHP runtime files explicitly.
// This is required for generated production endpoints such as:
//   /_bwp/forms/index.php?route=token
//   /_bwp/forms/index.php?route=submit
if (is_file($direct)) {
    $ext = strtolower(pathinfo($direct, PATHINFO_EXTENSION));
    if ($ext === 'php') {
        require $direct;
        return true;
    }
    return false;
}

if (is_dir($direct) && is_file($direct . DIRECTORY_SEPARATOR . 'index.php')) {
    require $direct . DIRECTORY_SEPARATOR . 'index.php';
    return true;
}
if (is_dir($direct) && is_file($direct . DIRECTORY_SEPARATOR . 'index.html')) {
    readfile($direct . DIRECTORY_SEPARATOR . 'index.html');
    return true;
}
$html = $direct . '.html';
if (is_file($html)) {
    readfile($html);
    return true;
}
$index = $direct . DIRECTORY_SEPARATOR . 'index.html';
if (is_file($index)) {
    readfile($index);
    return true;
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "404 - Local production page not found";
return true;
PHP;

    file_put_contents($router, str_replace('__PROJECT_ID__', $pid, $code), LOCK_EX);
    return $router;
}

function probe_worker(int $port, string $projectId, float $timeout = 0.6): bool {
    $errno = 0; $errstr = '';
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, $timeout);
    if (!$fp) return false;

    // Only verify that the freshly started local-production HTTP server
    // answers successfully. Do not wait for the complete response body:
    // on Windows that could leave the worker waiting on the socket.
    stream_set_timeout($fp, 1);
    fwrite($fp, "GET / HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
    $statusLine = fgets($fp, 512);
    fclose($fp);

    return is_string($statusLine)
        && preg_match('~^HTTP/\d(?:\.\d)?\s+200\b~', trim($statusLine)) === 1;
}

try {
    $p = ProjectConfig::load($engineRoot, $projectId);
    $projectId = (string)$p['config']['project_id'];
    $projectRoot = rtrim((string)$p['root'], "\\/");
    $site = $p['site'];
    $forms = is_array($site['forms'] ?? null) ? $site['forms'] : [];
    $formsEnabled = !empty($forms['enabled']) && strtolower(trim((string)($forms['provider'] ?? ''))) === 'php';

    $stateDir = $projectRoot . '/storage/rp';
    if (!is_dir($stateDir)) mkdir($stateDir, 0777, true);
    $jobFile = $stateDir . '/local-production-job.json';

    $source = $projectRoot . '/dist/deploy';
    if (!is_dir($source)) throw new RuntimeException('No production deployment exists. Run Build first.');

    $boundaryErrors = DeploymentBoundary::validate($source, $formsEnabled);
    if ($boundaryErrors) {
        throw new RuntimeException("Source deployment failed boundary validation:\n- " . implode("\n- ", $boundaryErrors));
    }

    $result = StagingDeployment::stage($projectRoot, $formsEnabled);

    $public = $projectRoot . '/storage/deployment/staging/current/public';
    if (!is_dir($public) || !is_file($public . '/index.html')) {
        throw new RuntimeException('Verified staging public output is missing.');
    }

    $port = (int)($p['config']['preview']['port'] ?? 8787) + 1;
    if (port_open_worker($port)) {
        stop_listener_worker($port);
        if (port_open_worker($port)) {
            throw new RuntimeException("Local production port {$port} is still occupied.");
        }
    }

    $router = make_router_worker($projectRoot, $projectId);
    $launcher = $stateDir . '/start-local-production-php.cmd';
    $log = $stateDir . '/local-production-php.log';
    $php = $engineRoot . '/runtime/php/php.exe';

    $q = fn(string $v): string => '"' . str_replace('"', '""', $v) . '"';
    $cmd = "@echo off\r\n"
        . 'set "PATH=' . $engineRoot . '\runtime\php;C:\Windows\System32;C:\Windows"' . "\r\n"
        . "set \"PHPRC=\"\r\n"
        . "set \"PHP_INI_SCAN_DIR=\"\r\n"
        . $q($php)
        . ' -S 127.0.0.1:' . $port
        . ' -t ' . $q($public)
        . ' ' . $q($router)
        . ' >> ' . $q($log) . " 2>&1\r\n";
    file_put_contents($launcher, $cmd, LOCK_EX);

    // Use exactly the same Windows background-launch pattern as the
    // ordinary RP Preview server, which is already stable on this machine.
    launch_windows_cmd_background_worker($launcher, $engineRoot);
    usleep(250000);

    $deadline = microtime(true) + 10.0;
    $ok = false;
    while (microtime(true) < $deadline) {
        if (probe_worker($port, $projectId)) {
            $ok = true;
            break;
        }
        usleep(200000);
    }
    if (!$ok) throw new RuntimeException('Local Production Test server did not return a valid RP response in time.');

    $stateText = "buildToken={$buildToken}\r\n"
        . "validatedAt=" . date(DATE_ATOM) . "\r\n"
        . "releaseId=" . (string)$result['release_id'] . "\r\n"
        . "inventorySha256=" . (string)$result['inventory_sha256'] . "\r\n";
    file_put_contents($stateDir . '/local-production-state.txt', $stateText, LOCK_EX);

    write_job($jobFile, [
        'status'=>'success',
        'message'=>'Local Production Test passed.',
        'buildToken'=>$buildToken,
        'url'=>"http://127.0.0.1:{$port}/",
        'finishedAt'=>date(DATE_ATOM)
    ]);
    exit(0);
} catch (Throwable $e) {
    $root = isset($projectRoot) ? $projectRoot : ($engineRoot . '/projects/' . $projectId);
    $dir = $root . '/storage/rp';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    write_job($dir . '/local-production-job.json', [
        'status'=>'failed',
        'message'=>$e->getMessage(),
        'buildToken'=>$buildToken,
        'url'=>'',
        'finishedAt'=>date(DATE_ATOM)
    ]);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
