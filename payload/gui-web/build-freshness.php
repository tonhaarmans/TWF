<?php
// The signature depends on generation inputs shipped with TWF, not GUI-only edits.
function twf_generator_signature(string $engine, string $theme): string {
    static $memo = [];
    $key = $engine . '|' . $theme;
    if (isset($memo[$key])) return $memo[$key];
    $paths = [];
    foreach (['app','templates','assets','forms','themes/'.$theme] as $dir) {
        $root = $engine.'/'.$dir;
        if (!is_dir($root)) continue;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && !$file->isLink()) $paths[] = str_replace('\\','/',substr($file->getPathname(),strlen($engine)+1));
        }
    }
    foreach (['themes/shared-presentation.php','bin/publish-project.php','bin/publish-editable-site.php','bin/prepare-project-source.php','bin/resolve-project-assets.php'] as $file) if (is_file($engine.'/'.$file)) $paths[]=$file;
    sort($paths,SORT_STRING);
    $ctx=hash_init('sha256');
    foreach ($paths as $file) {
        $hash=hash_file('sha256',$engine.'/'.$file);
        if ($hash===false) throw new RuntimeException('Cannot verify generator file: '.$file);
        hash_update($ctx,$file."\0".$hash."\n");
    }
    return $memo[$key]=hash_final($ctx);
}
function twf_build_signature_current(array $lines, string $engine, string $theme): bool {
    foreach ($lines as $line) if (strpos($line,'generatorSignature=')===0) return hash_equals(trim(substr($line,19)),twf_generator_signature($engine,$theme));
    return false;
}
