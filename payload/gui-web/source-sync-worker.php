<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(fopen("php://stderr", "w"), "CLI only.\n");
    exit(2);
}

function av(array $a, string $n): string {
    $i = array_search($n, $a, true);
    return ($i !== false && isset($a[$i + 1])) ? (string)$a[$i + 1] : '';
}
function save(string $f, array $d): void {
    $t = $f . '.tmp';
    file_put_contents($t, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    @rename($t, $f);
}
function run_rp_php(string $php, string $ini, array $args, string $cwd, array $env): array {
    $desc = [1 => ['pipe','w'], 2 => ['pipe','w']];
    $cmd = array_merge([$php, '-c', $ini], $args);
    $proc = @proc_open($cmd, $desc, $pipes, $cwd, $env);
    if (!is_resource($proc)) return ['ok'=>false,'code'=>126,'out'=>'Could not start RP helper process.'];
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    return ['ok'=>$code===0,'code'=>$code,'out'=>trim($stdout . ($stderr !== '' ? "\n".$stderr : ''))];
}
function clear_successful_export(string $export,string $root): array {
    $expected=rtrim(str_replace('\\','/',$root),'/').'/brain/export';
    $actual=rtrim(str_replace('\\','/',$export),'/');
    $expectedReal=realpath($expected);$actualReal=realpath($actual);
    if($expectedReal===false||$actualReal===false||strcasecmp(str_replace('\\','/',$expectedReal),str_replace('\\','/',$actualReal))!==0){
        return ['ok'=>false,'message'=>'Export cleanup skipped because the export path did not match the project brain/export folder.'];
    }
    try{
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($actualReal,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $item){
            $path=$item->getPathname();
            if($item->isLink()||$item->isFile()){if(!@unlink($path))throw new RuntimeException('Could not remove '.$path);}
            elseif($item->isDir()){if(!@rmdir($path))throw new RuntimeException('Could not remove '.$path);}
        }
        return ['ok'=>true,'message'=>'TheBrain export folder was cleared after successful validation.'];
    }catch(Throwable $e){return ['ok'=>false,'message'=>'Website content was updated, but RP could not completely clear brain/export: '.$e->getMessage()];}
}

$engine = av($argv, '--engine-root');
$id = av($argv, '--project-id');
$export = av($argv, '--export');

$root = $engine . '/projects/' . $id;
$stateDir = $root . '/storage/rp';
$state = $stateDir . '/source-sync-state.json';
$syncHelper = $engine . '/bin/sync-canonical-brain.php';
$homeHelper = $engine . '/bin/select-content-only-homepage.php';
$mediaHelper = $engine . '/bin/materialize-thebrain-note-media.php';

try {
    if ($engine === '' || $id === '' || $export === '') throw new RuntimeException('Missing source sync arguments.');
    if (!is_file($export . '/thoughts.json') || !is_file($export . '/links.json')) throw new RuntimeException('TheBrain export is incomplete.');
    if (!is_file($syncHelper)) throw new RuntimeException('Canonical TheBrain sync helper is missing.');
    if (!is_file($homeHelper)) throw new RuntimeException('Content-only homepage helper is missing.');
    if (!is_file($mediaHelper)) throw new RuntimeException('TheBrain Note media helper is missing.');

    $rpPhp = $engine . '/runtime/php/php.exe';
    $rpIni = $engine . '/runtime/php/php.ini';
    if (!is_file($rpPhp)) throw new RuntimeException('Bundled RP PHP runtime is missing.');
    if (!is_file($rpIni)) throw new RuntimeException('Bundled RP PHP configuration is missing.');

    $env = getenv();
    $env['PATH'] = $engine . '\\runtime\\php;C:\\Windows\\System32;C:\\Windows';
    $env['PHPRC'] = '';
    $env['PHP_INI_SCAN_DIR'] = '';
    foreach (array_keys($env) as $key) if (stripos((string)$key, 'LARAGON') !== false) unset($env[$key]);

    $sync = run_rp_php($rpPhp, $rpIni, [$syncHelper, $id, $export], dirname($syncHelper), $env);
    if (!$sync['ok']) throw new RuntimeException("TheBrain synchronization failed.\n" . $sync['out']);

    $home = run_rp_php($rpPhp, $rpIni, [$homeHelper, $id], dirname($homeHelper), $env);
    if (!$home['ok']) throw new RuntimeException("Homepage selection failed.\n" . $home['out']);

    $media = run_rp_php($rpPhp, $rpIni, [$mediaHelper, $id, $export], dirname($mediaHelper), $env);
    if (!$media['ok']) throw new RuntimeException("TheBrain media synchronization failed.\n" . $media['out']);

    $text = trim($sync['out'] . "\n" . $home['out'] . "\n" . $media['out']);

    // Only after ALL source processing and media materialization succeeded may
    // the disposable TheBrain export be emptied. Failed/conflicted updates keep it intact.
    $cleanup=clear_successful_export($export,$root);
    $text=trim($text."\n".$cleanup['message']);

    file_put_contents($stateDir . '/build-state.txt', 'source-changed' . PHP_EOL, LOCK_EX);
    @unlink($stateDir . '/preflight-state.json');
    @unlink($stateDir . '/preview-state.txt');
    @unlink($stateDir . '/local-production-state.txt');
    @unlink($stateDir . '/publish-state.json');

    save($state, [
        'status'=>'success',
        'message'=>$cleanup['ok'] ? 'Website content updated. TheBrain export was cleared. Run Preflight and Build next.' : 'Website content updated. Run Preflight and Build next. '.$cleanup['message'],
        'finishedAt'=>date(DATE_ATOM),
        'output'=>$text,
        'exportCleared'=>$cleanup['ok']
    ]);
    exit(0);

} catch (Throwable $e) {
    save($state, [
        'status'=>'failed',
        'message'=>$e->getMessage(),
        'finishedAt'=>date(DATE_ATOM),
        'exportCleared'=>false
    ]);
    fwrite(fopen("php://stderr", "w"), $e->getMessage() . "\n");
    exit(1);
}
