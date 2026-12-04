<?php
declare(strict_types=1);

$engineRoot=dirname(__DIR__);
$id=trim((string)getenv('BWP_PROJECT_ID'));
if($id===''){http_response_code(500);echo 'BWP_PROJECT_ID is not set.';exit;}

require_once $engineRoot.'/app/core/ProjectConfig.php';
try{$project=ProjectConfig::load($engineRoot,$id);}catch(Throwable $e){http_response_code(500);echo htmlspecialchars($e->getMessage());exit;}
$projectRoot=$project['root'];

$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';
$decoded=rawurldecode($path);

$blocked=['/app/','/bin/','/brain/','/data/','/runtime/','/storage/','/projects/','/project-templates/'];
foreach($blocked as $prefix){if(str_starts_with($decoded,$prefix)){http_response_code(404);exit;}}

$docRoot=realpath((string)($_SERVER['DOCUMENT_ROOT']??''));
if($docRoot!==false){
    $relative=str_replace('/',DIRECTORY_SEPARATOR,ltrim($decoded,'/'));
    $candidate=realpath($docRoot.DIRECTORY_SEPARATOR.$relative);

    if($candidate!==false && ($candidate===$docRoot || str_starts_with($candidate,$docRoot.DIRECTORY_SEPARATOR))){
        if(is_file($candidate)){
            return false;
        }

        if(is_dir($candidate)){
            foreach(['index.html','index.htm','index.php'] as $indexName){
                if(is_file($candidate.DIRECTORY_SEPARATOR.$indexName)){
                    return false;
                }
            }
        }
    }
}

function serveBwpFile(string $file): void {
    $ext=strtolower(pathinfo($file,PATHINFO_EXTENSION));
    $types=['css'=>'text/css; charset=utf-8','js'=>'application/javascript; charset=utf-8','json'=>'application/json; charset=utf-8',
        'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp','svg'=>'image/svg+xml',
        'ico'=>'image/x-icon','woff'=>'font/woff','woff2'=>'font/woff2','ttf'=>'font/ttf','otf'=>'font/otf',
        'mp3'=>'audio/mpeg','m4a'=>'audio/mp4','ogg'=>'audio/ogg','wav'=>'audio/wav','mp4'=>'video/mp4','webm'=>'video/webm',
        'pdf'=>'application/pdf'];
    header('Content-Type: '.($types[$ext]??'application/octet-stream'));
    header('Content-Length: '.filesize($file));
    header('X-Content-Type-Options: nosniff');
    readfile($file); exit;
}

foreach(['/site-assets/','/images/','/media/'] as $prefix){
    if(str_starts_with($decoded,$prefix)){
        $relative=ltrim(substr($decoded,strlen($prefix)),'/');
        $base=realpath($projectRoot.rtrim($prefix,'/'));
        $file=$base!==false?realpath($base.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative)):false;
        if($file!==false && str_starts_with($file,$base) && is_file($file)) serveBwpFile($file);
        http_response_code(404);exit;
    }
}

/*
 * Shared engine theme assets live outside the preview document root.
 * Therefore PHP's built-in server cannot serve /themes/... via `return false`.
 * Resolve and stream them explicitly from $engineRoot/themes instead.
 */
if(str_starts_with($decoded,'/themes/')){
    $themeRoot=realpath($engineRoot.'/themes');
    $relative=ltrim(substr($decoded,strlen('/themes/')),'/');
    $file=$themeRoot!==false
        ? realpath($themeRoot.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$relative))
        : false;

    if($file!==false && $themeRoot!==false && str_starts_with($file,$themeRoot.DIRECTORY_SEPARATOR) && is_file($file)){
        serveBwpFile($file);
    }

    http_response_code(404);exit;
}

// Local Production Preview must never fall back to the authoring Publisher.
// With ProjectLaunchers.php the PHP server document root is dist/deploy/public.
// Existing static files and the production forms runtime are handled above/by
// PHP's built-in server. Anything else is a production-style 404.
if ((string)getenv('WOW_PUBLISHER_PREVIEW') === '1') {
    http_response_code(404);
    echo 'Not found.';
    exit;
}

require $engineRoot.'/index.php';
