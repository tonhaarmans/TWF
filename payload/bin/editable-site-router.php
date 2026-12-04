<?php
declare(strict_types=1);

/*
 * BWP Editable Site Preview Router
 *
 * Priority:
 *  1. explicit user-owned local page/file in site/
 *  2. editable local theme assets in site/theme/<theme>/assets/
 *  3. BWP-owned generated base in site/_bwp/generated/public/
 *
 * The initial BWP starter index.php is ignored while it is still untouched,
 * allowing the real generated homepage to become the editable site's base.
 */

$siteRoot=(string)getenv('BWP_EDITABLE_SITE_ROOT');
if($siteRoot===''){http_response_code(500);exit('BWP_EDITABLE_SITE_ROOT is not set.');}
$siteReal=realpath($siteRoot);
if($siteReal===false||!is_dir($siteReal)){http_response_code(500);exit('Editable site folder is unavailable.');}

$uri=(string)($_SERVER['REQUEST_URI']??'/');
$path=parse_url($uri,PHP_URL_PATH);
$path=is_string($path)?rawurldecode($path):'/';
$path='/'.ltrim(str_replace('\\','/',$path),'/');

if(str_contains($path,"\0")||preg_match('~(?:^|/)\.\.(?:/|$)~',$path)){
    http_response_code(400);exit('Invalid path.');
}

foreach(['/_bwp/','/.bwp-','/README-EDITABLE-SITE.txt'] as $prefix){
    if(str_starts_with($path,$prefix)){http_response_code(404);exit;}
}

function bwpWithin(string $file,string $root): bool
{
    $real=realpath($file);
    $base=realpath($root);
    return $real!==false&&$base!==false&&($real===$base||str_starts_with($real,$base.DIRECTORY_SEPARATOR));
}

function bwpStatic(string $file): void
{
    $ext=strtolower(pathinfo($file,PATHINFO_EXTENSION));
    $types=[
        'css'=>'text/css; charset=utf-8','js'=>'application/javascript; charset=utf-8','json'=>'application/json; charset=utf-8',
        'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp','svg'=>'image/svg+xml',
        'ico'=>'image/x-icon','html'=>'text/html; charset=utf-8','htm'=>'text/html; charset=utf-8',
        'xml'=>'application/xml; charset=utf-8','txt'=>'text/plain; charset=utf-8',
        'mp3'=>'audio/mpeg','m4a'=>'audio/mp4','ogg'=>'audio/ogg','wav'=>'audio/wav','mp4'=>'video/mp4','webm'=>'video/webm',
        'pdf'=>'application/pdf'
    ];
    header('Content-Type: '.($types[$ext]??'application/octet-stream'));
    if(in_array($ext,['html','htm','css','js','json','xml','txt','svg'],true)){
        header('Content-Disposition: inline');
    }
    header('Content-Length: '.filesize($file));
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}

function bwpExecutePhp(string $file): void
{
    chdir(dirname($file));
    require $file;
    exit;
}

function bwpStarterIndexUntouched(string $siteRoot): bool
{
    $index=$siteRoot.DIRECTORY_SEPARATOR.'index.php';
    if(!is_file($index)) return false;

    // Strongest signal: the current file still equals the starter hash BWP
    // recorded when it was created.
    $manifestFile=$siteRoot.DIRECTORY_SEPARATOR.'.bwp-manifest.json';
    if(is_file($manifestFile)){
        $manifest=json_decode((string)file_get_contents($manifestFile),true);
        if(is_array($manifest)){
            $entry=$manifest['files']['index.php']??null;
            if(is_array($entry)){
                $starter=trim((string)($entry['starter_sha256']??''));
                if($starter!=='' && hash_equals($starter,hash_file('sha256',$index))) return true;

                // Compatibility with the transient 8C.14.3d/e manifest flag.
                if(!empty($entry['starter_untouched'])) return true;
            }
        }
    }

    // Compatibility with the original editable-site scaffold. Normalize line
    // endings and whitespace so Windows editors cannot accidentally turn the
    // scaffold into a "custom homepage" without real content changes.
    $body=(string)@file_get_contents($index);
    $body=str_replace(["\r\n","\r"],"\n",$body);
    $body=preg_replace('/[ \t]+/',' ',$body) ?? $body;

    return str_contains($body,'This is the editable BWP site source.')
        && str_contains($body,'Local Thought pages will be connected in the next BWP phase.')
        && str_contains($body,'require __DIR__ . \'/includes/header.php\';');
}

// Editable theme assets override generated theme assets immediately.
if(preg_match('~^/themes/([^/]+)/assets/(.+)$~',$path,$m)){
    $themeAsset=$siteReal.DIRECTORY_SEPARATOR.'theme'.DIRECTORY_SEPARATOR.$m[1].DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$m[2]);
    if(is_file($themeAsset)&&bwpWithin($themeAsset,$siteReal.DIRECTORY_SEPARATOR.'theme')){
        bwpStatic($themeAsset);
    }
}

// Explicit local user file/page overrides generated content.
// The untouched starter homepage is deliberately skipped.
$relative=ltrim($path,'/');
$candidate=$siteReal.($relative!==''?DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative):'');

if($path==='/'&&is_file($siteReal.DIRECTORY_SEPARATOR.'index.php')){
    $generatedHome=$siteReal.DIRECTORY_SEPARATOR.'_bwp'.DIRECTORY_SEPARATOR.'generated'.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'index.html';

    if(!is_file($generatedHome) || !bwpStarterIndexUntouched($siteReal)){
        bwpExecutePhp($siteReal.DIRECTORY_SEPARATOR.'index.php');
    }
}

if($path!=='/'){
    if(is_dir($candidate)){
        $index=$candidate.DIRECTORY_SEPARATOR.'index.php';
        if(is_file($index)&&bwpWithin($index,$siteReal)) bwpExecutePhp($index);
    }

    if(is_file($candidate)&&bwpWithin($candidate,$siteReal)){
        if(strtolower(pathinfo($candidate,PATHINFO_EXTENSION))==='php') bwpExecutePhp($candidate);
        bwpStatic($candidate);
    }

    $localIndex=rtrim($candidate,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.php';
    if(is_file($localIndex)&&bwpWithin($localIndex,$siteReal)) bwpExecutePhp($localIndex);
}

// Generated base fallback.
$generated=$siteReal.DIRECTORY_SEPARATOR.'_bwp'.DIRECTORY_SEPARATOR.'generated'.DIRECTORY_SEPARATOR.'public';
if(is_dir($generated)){
    if($path==='/'){
        $file=$generated.DIRECTORY_SEPARATOR.'index.html';
        if(is_file($file)) bwpStatic($file);
    }

    $genRelative=ltrim($path,'/');
    $genCandidate=$generated.($genRelative!==''?DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$genRelative):'');

    if(is_file($genCandidate)&&bwpWithin($genCandidate,$generated)) bwpStatic($genCandidate);

    $genIndex=rtrim($genCandidate,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.html';
    if(is_file($genIndex)&&bwpWithin($genIndex,$generated)) bwpStatic($genIndex);
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Editable Site preview: page not found.";
