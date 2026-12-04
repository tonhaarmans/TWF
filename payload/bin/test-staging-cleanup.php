<?php
declare(strict_types=1);
namespace TlfRegression;
use RuntimeException;
use Throwable;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use FilesystemIterator;
$GLOBALS['fail_cleanup'] = false;
$GLOBALS['fail_activation'] = false;
$GLOBALS['fail_metadata'] = false;
function normalizedFaultPath(string $path): string { return str_replace('\\', '/', $path); }
function unlink(string $path): bool {
    if ($GLOBALS['fail_cleanup'] && str_contains(normalizedFaultPath($path), '/previous/')) {
        trigger_error('Simulated Windows sharing violation', E_USER_WARNING);
        return false;
    }
    return \unlink($path);
}
function rename(string $from, string $to): bool {
    if ($GLOBALS['fail_activation'] && str_contains(normalizedFaultPath($from), '/.candidate-') && basename(normalizedFaultPath($to)) === 'current') return false;
    if ($GLOBALS['fail_metadata'] && basename(normalizedFaultPath($to)) === 'current.json') return false;
    return \rename($from, $to);
}
foreach (['DeploymentBoundary.php', 'StagingDeployment.php'] as $file) {
    $code = file_get_contents(__DIR__ . '/../app/core/' . $file);
    $code = str_replace('declare(strict_types=1);', 'declare(strict_types=1); namespace TlfRegression; use \\RuntimeException; use \\Throwable; use \\RecursiveIteratorIterator; use \\RecursiveDirectoryIterator; use \\FilesystemIterator;', $code);
    eval(substr($code, 5));
}
function check(bool $ok, string $message): void {if (!$ok) throw new RuntimeException($message); echo "PASS $message\n";}
check(normalizedFaultPath('C:\\Temp\\previous\\file.xml') === 'C:/Temp/previous/file.xml', 'Windows separator normalization');
check(str_contains(normalizedFaultPath('C:\\Temp\\.candidate-123'), '/.candidate-'), 'Windows activation fault path recognized');
$project = sys_get_temp_dir() . '/tlf-staging-test-' . bin2hex(random_bytes(5));
mkdir($project . '/dist/deploy/public', 0775, true);
mkdir($project . '/dist/deploy/private', 0775, true);
file_put_contents($project . '/project.json', json_encode(['base_url' => 'https://example.com']));
foreach (['index.html','sitemap.xml','robots.txt'] as $file) file_put_contents($project . '/dist/deploy/public/' . $file, 'https://example.com/sitemap.xml');
$r = StagingDeployment::stage($project, false);
$root = $project . '/storage/deployment/staging';
check($r['verified'] && is_dir($r['path']), 'initial verified activation');
file_put_contents($project . '/dist/deploy/public/version.txt', 'second');
mkdir($root . '/previous/public', 0775, true);
file_put_contents($root . '/previous/public/documents-sitemap.xml', 'locked');
$GLOBALS['fail_cleanup'] = true;
$r = StagingDeployment::stage($project, false);
check(file_get_contents($r['path'] . '/public/version.txt') === 'second', 'locked legacy previous does not block new staging');
check(count($r['cleanup_warnings']) === 1 && str_contains(file_get_contents($root . '/cleanup.log'), 'sharing violation'), 'cleanup records underlying failure');
check(is_dir($r['previous_path']), 'immediate predecessor retained');
$GLOBALS['fail_cleanup'] = false;
$r = StagingDeployment::stage($project, false);
check(!is_dir($root . '/previous') && count(glob($root . '/.previous-*')) === 1, 'later successful run cleans leftovers and keeps one predecessor');
$before = file_get_contents($root . '/current.json');
file_put_contents($project . '/dist/deploy/public/version.txt', 'third');
$GLOBALS['fail_activation'] = true;
try {StagingDeployment::stage($project, false); throw new RuntimeException('Expected activation failure');}
catch (RuntimeException $e) {check(str_contains($e->getMessage(), 'Could not activate verified'), 'activation failure reported');}
check(file_get_contents($root . '/current/public/version.txt') === 'second' && file_get_contents($root . '/current.json') === $before, 'failed activation restores previous bytes and metadata');
$GLOBALS['fail_activation'] = false;
$GLOBALS['fail_metadata'] = true;
try {StagingDeployment::stage($project, false); throw new RuntimeException('Expected metadata failure');}
catch (RuntimeException $e) {check(str_contains($e->getMessage(), 'metadata'), 'metadata failure reported');}
check(file_get_contents($root . '/current/public/version.txt') === 'second' && file_get_contents($root . '/current.json') === $before, 'metadata failure rolls back and preserves old metadata');
$GLOBALS['fail_metadata'] = false;
$lock = fopen($root . '/stage.lock', 'c'); flock($lock, LOCK_EX);
try {StagingDeployment::stage($project, false); throw new RuntimeException('Expected concurrency block');}
catch (RuntimeException $e) {check(str_contains($e->getMessage(), 'Another staging operation'), 'concurrent staging rejected without cleanup');}
flock($lock, LOCK_UN); fclose($lock);
$r = StagingDeployment::stage($project, false);
check(file_get_contents($r['path'] . '/public/version.txt') === 'third', 'successful retry after failures');
file_put_contents($project . '/dist/deploy/public/project.json', '{}');
try {StagingDeployment::stage($project, false); throw new RuntimeException('Expected boundary block');}
catch (RuntimeException $e) {check(str_contains($e->getMessage(), 'boundary validation'), 'deployment boundary still enforced');}
echo "All regression checks passed.\n";
