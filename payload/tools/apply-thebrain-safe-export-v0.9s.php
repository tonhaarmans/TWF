<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$apiFile = $root . '/gui-web/api.php';
$indexFile = $root . '/gui-web/index.html';
$appFile = $root . '/gui-web/app.js';

foreach ([$apiFile,$indexFile,$appFile] as $file) {
    if (!is_file($file)) {
        fwrite(STDERR, "Missing required file: {$file}\n");
        exit(1);
    }
}

function replace_once(string $text, string $needle, string $replacement, string $label): string {
    $count = substr_count($text, $needle);
    if ($count !== 1) {
        throw new RuntimeException("Patch safety stop: expected exactly one {$label} anchor, found {$count}.");
    }
    return str_replace($needle, $replacement, $text);
}

function atomic_write(string $file, string $content): void {
    $tmp = $file . '.rp-v09s.tmp';
    if (file_put_contents($tmp, $content, LOCK_EX) === false) {
        throw new RuntimeException("Could not write temporary file: {$tmp}");
    }
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException("Could not activate patched file: {$file}");
    }
}

try {
    $api = (string)file_get_contents($apiFile);
    $index = (string)file_get_contents($indexFile);
    $app = (string)file_get_contents($appFile);

    if (str_contains($api, "prepare-thebrain-export") || str_contains($app, "prepareBrainExportBtn")) {
        throw new RuntimeException("RP TheBrain Safe Export v0.9s appears to be installed already.");
    }

    $apiHelperAnchor = "function source_state(array \$p): array {\n";
    $apiHelpers = <<<'PHP'

/**
 * RP 0.9s — permanent cleanup of a retired TheBrain export.
 * This deliberately bypasses the Windows Recycle Bin.
 */
function rp_remove_tree_permanently(string $path): void {
    if (!file_exists($path) && !is_link($path)) return;

    if (is_dir($path) && !is_link($path)) {
        $items = scandir($path);
        if ($items === false) throw new RuntimeException('Could not read old TheBrain export safety copy.');
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            rp_remove_tree_permanently($path . DIRECTORY_SEPARATOR . $item);
        }
        if (!@rmdir($path)) throw new RuntimeException('Could not remove old TheBrain export safety folder.');
        return;
    }

    if (!@unlink($path)) throw new RuntimeException('Could not remove an old TheBrain export file.');
}

function rp_directory_has_entries(string $path): bool {
    if (!is_dir($path)) return false;
    $items = scandir($path);
    if ($items === false) throw new RuntimeException('Could not read TheBrain export folder.');
    foreach ($items as $item) {
        if ($item !== '.' && $item !== '..') return true;
    }
    return false;
}

PHP;
    $api = replace_once($api, $apiHelperAnchor, $apiHelpers . $apiHelperAnchor, "api helper");

    $apiActionAnchor = "if (\$action === 'source-sync') {\n";
    $apiAction = <<<'PHP'
if ($action === 'prepare-thebrain-export') {
    $data=body_json(); $id=(string)($data['projectId']??''); $p=find_project($projects,$id);
    if(!$p) respond(['ok'=>false,'error'=>'Unknown project.'],400);
    if($p['source']!=='TheBrain') respond(['ok'=>false,'error'=>'This project does not use TheBrain as its source.'],400);

    $src=source_state($p);
    if($src['status']==='running') respond(['ok'=>false,'error'=>'Website content is being updated. Wait until it has finished.'],409);

    $export=$p['root'].'/brain/export';
    $brainDir=dirname($export);
    $stateDir=$p['root'].'/storage/rp';
    $previous=$stateDir.'/thebrain-export-previous';

    if(!is_dir($brainDir) && !@mkdir($brainDir,0777,true) && !is_dir($brainDir)) {
        respond(['ok'=>false,'error'=>'Could not create the project Brain folder.'],500);
    }
    if(!is_dir($stateDir) && !@mkdir($stateDir,0777,true) && !is_dir($stateDir)) {
        respond(['ok'=>false,'error'=>'Could not create the RP project state folder.'],500);
    }

    if(file_exists($previous) || is_link($previous)) {
        if($src['status']!=='success') {
            respond([
                'ok'=>false,
                'error'=>'RP is still keeping the previous TheBrain export safe because the replacement has not been validated yet. Finish “Update website content” first.'
            ],409);
        }
        try {
            rp_remove_tree_permanently($previous);
        } catch(Throwable $e) {
            respond(['ok'=>false,'error'=>$e->getMessage()],500);
        }
    }

    if(is_dir($export) && rp_directory_has_entries($export)) {
        if(!@rename($export,$previous)) {
            respond([
                'ok'=>false,
                'error'=>'RP could not safely set aside the current TheBrain export. Close programs that may be using that folder and try again.'
            ],500);
        }
    } elseif(is_dir($export)) {
        @rmdir($export);
    }

    if(!is_dir($export) && !@mkdir($export,0777,true) && !is_dir($export)) {
        if(is_dir($previous) && !is_dir($export)) @rename($previous,$export);
        respond(['ok'=>false,'error'=>'RP could not create a fresh empty TheBrain export folder.'],500);
    }

    write_source_state($p,[
        'status'=>'awaiting-export',
        'message'=>'Export folder is ready. Export your Brain from TheBrain into this folder.',
        'preparedAt'=>date(DATE_ATOM)
    ]);

    if (open_local_path($export)) {
        respond([
            'ok'=>true,
            'message'=>'TheBrain export folder is ready and has been opened. Your previous export is being kept safe until the new one is validated.'
        ]);
    }

    respond([
        'ok'=>true,
        'message'=>'TheBrain export folder is ready. Your previous export is being kept safe until the new one is validated.'
    ]);
}

PHP;
    $api = replace_once($api, $apiActionAnchor, $apiAction . $apiActionAnchor, "prepare action");

    $indexAnchor = "            <button id=\"openSourceFolderBtn\" class=\"button secondary\">Open source folder</button>\n            <button id=\"sourceSyncBtn\" class=\"button primary\">Update website content</button>";
    $indexReplacement = "            <button id=\"prepareBrainExportBtn\" class=\"button secondary\">Prepare new Brain export</button>\n            <button id=\"openSourceFolderBtn\" class=\"button secondary\">Open source folder</button>\n            <button id=\"sourceSyncBtn\" class=\"button primary\">Update website content</button>";
    $index = replace_once($index, $indexAnchor, $indexReplacement, "source buttons");

    $renderAnchor = "  else if (p.sourceSyncStatus === 'running') { sr.className='result-banner neutral source-result'; sr.textContent='Updating website content…'; }\n  else if (p.sourceSyncStatus === 'success') { sr.className='result-banner ok source-result'; sr.textContent='Website content updated. Run Preflight and Build next.'; }\n  else if (p.sourceReady) { sr.className='result-banner neutral source-result'; sr.textContent='New source content is ready'; }\n  else { sr.className='result-banner fail source-result'; sr.textContent=p.sourceMessage || 'TheBrain export is incomplete'; }";
    $renderReplacement = "  else if (p.sourceSyncStatus === 'running') { sr.className='result-banner neutral source-result'; sr.textContent='Updating website content…'; }\n  else if (p.sourceSyncStatus === 'success') { sr.className='result-banner ok source-result'; sr.textContent='Website content updated. Run Preflight and Build next.'; }\n  else if (p.sourceSyncStatus === 'awaiting-export' && p.sourceReady) { sr.className='result-banner neutral source-result'; sr.textContent='New TheBrain export found. Click Update website content.'; }\n  else if (p.sourceSyncStatus === 'awaiting-export') { sr.className='result-banner neutral source-result'; sr.textContent='Export folder is ready. Export your Brain from TheBrain into this folder.'; }\n  else if (p.sourceReady) { sr.className='result-banner neutral source-result'; sr.textContent='New source content is ready'; }\n  else { sr.className='result-banner fail source-result'; sr.textContent=p.sourceMessage || 'TheBrain export is incomplete'; }";
    $app = replace_once($app, $renderAnchor, $renderReplacement, "source result rendering");

    $buttonAnchor = "  const isBrainSource = p.source === 'TheBrain';\n  $('sourceSyncBtn').hidden = !isBrainSource;\n  $('sourceSyncBtn').disabled = !p.sourceReady || p.sourceSyncStatus === 'running' || !isBrainSource;\n  $('openSourceFolderBtn').disabled = false;";
    $buttonReplacement = "  const isBrainSource = p.source === 'TheBrain';\n  $('prepareBrainExportBtn').hidden = !isBrainSource;\n  $('prepareBrainExportBtn').disabled = p.sourceSyncStatus === 'running' || !isBrainSource;\n  $('sourceSyncBtn').hidden = !isBrainSource;\n  $('sourceSyncBtn').disabled = !p.sourceReady || p.sourceSyncStatus === 'running' || !isBrainSource;\n  $('openSourceFolderBtn').disabled = false;";
    $app = replace_once($app, $buttonAnchor, $buttonReplacement, "source button state");

    $handlerAnchor = "$('sourceSyncBtn').onclick = async () => {\n";
    $handler = <<<'JS'
$('prepareBrainExportBtn').onclick = async () => {
  if (!state?.selected) return;
  const btn=$('prepareBrainExportBtn'), old=btn.textContent;
  btn.disabled=true; btn.textContent='Preparing…';
  try {
    const r=await api('/api.php?action=prepare-thebrain-export',{
      method:'POST',
      body:JSON.stringify({projectId:state.selected.id})
    });
    showToast(r.message || 'TheBrain export folder is ready.');
    await refresh();
  } catch(e) {
    showToast(e.message);
  } finally {
    btn.textContent=old;
    await refresh();
  }
};

JS;
    $app = replace_once($app, $handlerAnchor, $handler . $handlerAnchor, "prepare button handler");

    foreach (["prepare-thebrain-export","rp_remove_tree_permanently","awaiting-export"] as $required) {
        if (!str_contains($api, $required)) throw new RuntimeException("Patched api.php is missing {$required}.");
    }
    if (!str_contains($index, 'id="prepareBrainExportBtn"')) throw new RuntimeException('Patched index.html is missing the new button.');
    if (!str_contains($app, "$('prepareBrainExportBtn').onclick")) throw new RuntimeException('Patched app.js is missing the new button handler.');

    $stamp=date('Ymd-His');
    $backup=$root.'/.safe-update-backups/thebrain-safe-export-v0.9s-'.$stamp;
    if(!mkdir($backup,0777,true) && !is_dir($backup)) {
        throw new RuntimeException('Could not create Safe Update backup folder.');
    }
    copy($apiFile,$backup.'/api.php');
    copy($indexFile,$backup.'/index.html');
    copy($appFile,$backup.'/app.js');

    $candidate=$backup.'/api.candidate.php';
    file_put_contents($candidate,$api,LOCK_EX);
    $cmd='"'.$root.'/runtime/php/php.exe" -l "'.$candidate.'"';
    exec($cmd,$lint,$code);
    if($code!==0) {
        throw new RuntimeException("PHP syntax check failed:\n".implode("\n",$lint));
    }

    atomic_write($apiFile,$api);
    atomic_write($indexFile,$index);
    atomic_write($appFile,$app);

    echo "RP TheBrain Safe Export v0.9s installed successfully.\n";
    echo "Backup: {$backup}\n";
    echo "Reload Rhizome Publisher, then test with a TheBrain project.\n";
    exit(0);

} catch(Throwable $e) {
    fwrite(STDERR,"Installation stopped safely: ".$e->getMessage()."\n");
    exit(1);
}
