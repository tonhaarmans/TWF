<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);
$engine=dirname(__DIR__);
require_once $engine.'/app/core/ProjectConfig.php';
$id=trim((string)($argv[1]??''));
if($id===''){fwrite(STDERR,"Project id is required.\n");exit(2);}

function ask(string $label,string $current=''): string {
    $suffix=$current!==''?" [{$current}]":'';
    echo $label.$suffix.': ';
    $v=trim((string)fgets(STDIN));
    return $v===''?$current:$v;
}
function yesNo(string $label,bool $current=true): bool {
    echo $label.' ['.($current?'y':'n').']: ';
    $v=strtolower(trim((string)fgets(STDIN)));
    if($v==='') return $current;
    return in_array($v,['y','yes','j','ja','1'],true);
}

try{
    $project=ProjectConfig::load($engine,$id);
    $config=$project['config'];
    $deploy=is_array($config['deployment']??null)?$config['deployment']:[];

    echo "WOW BrainWebPublisher - Production Settings\n";
    echo "===========================================\n\n";
    echo "Project: ".($config['name']??$id)."\n\n";
    echo "Production URL and upload access are separate settings.\n";
    echo "Nothing here connects to a server or uploads files.\n\n";

    $base=ask('Final HTTPS website URL',rtrim((string)($config['base_url']??''),'/'));
    if($base!==''&&!preg_match('~^https://[A-Za-z0-9.-]+(?::\d+)?(?:/.*)?$~',$base))
        throw new RuntimeException('Production URL must be a full HTTPS URL, for example https://example.com');
    $base=rtrim($base,'/');

    echo "\nProduction URL: ".($base!==''?$base:'(not set)')."\n";
    echo "Save this production URL? (y/n) [y]: ";
    $v=strtolower(trim((string)fgets(STDIN)));
    if($v===''||in_array($v,['y','yes','j','ja'],true)){
        $config['base_url']=$base;
        ProjectConfig::save($engine,$id,$config);
        echo "Production URL saved.\n";
    }else{
        echo "Production URL not changed.\n";
        $config=ProjectConfig::load($engine,$id)['config'];
    }

    echo "\nUpload configuration\n";
    echo "--------------------\n";
    echo "[0] Configure upload later\n";
    echo "[1] Configure FTPS\n";
    echo "[2] Configure FTP\n";
    echo "\nChoose [0]: ";
    $choice=trim((string)fgets(STDIN));
    if($choice===''||$choice==='0'){
        echo "\nUpload configuration deferred.\n";
        echo "No connection was made. Nothing was uploaded.\n";
        exit(0);
    }
    if(!in_array($choice,['1','2'],true)) throw new RuntimeException('Choose 0, 1 or 2.');

    $protocol=$choice==='1'?'ftps':'ftp';
    $host=ask('FTP/FTPS host',(string)($deploy['host']??''));
    if($host===''||!preg_match('/^[A-Za-z0-9.-]+$/',$host))
        throw new RuntimeException('A valid FTP/FTPS host is required when upload is configured.');
    $port=(int)ask('Port',(string)((int)($deploy['port']??21)));
    if($port<1||$port>65535) throw new RuntimeException('Port must be between 1 and 65535.');
    $remote=ask('Remote web folder',(string)($deploy['remote_path']??'/'));
    $remote='/'.trim(str_replace('\\','/',$remote),'/');
    if($remote==='')$remote='/';
    if(str_contains($remote,'..'))throw new RuntimeException('Remote folder may not contain ..');
    $username=ask('Username',(string)($deploy['username']??''));
    if($username==='')throw new RuntimeException('Username is required when upload is configured.');
    $passive=yesNo('Passive FTP mode',array_key_exists('passive',$deploy)?(bool)$deploy['passive']:true);

    echo "\nUpload settings to save\n-----------------------\n";
    echo "Protocol:    ".strtoupper($protocol)."\nHost:        {$host}\nPort:        {$port}\n";
    echo "Remote path: {$remote}\nUsername:    {$username}\nPassive:     ".($passive?'yes':'no')."\n";
    echo "Password:    NOT STORED - requested only for an explicit future upload\n\n";
    echo "Save upload settings? (y/n): ";
    $v=strtolower(trim((string)fgets(STDIN)));
    if(!in_array($v,['y','yes','j','ja'],true)){
        echo "\nUpload settings not changed.\nNo connection was made. Nothing was uploaded.\n";
        exit(0);
    }

    $config=ProjectConfig::load($engine,$id)['config'];
    $config['deployment']=[
      'protocol'=>$protocol,'host'=>$host,'port'=>$port,'remote_path'=>$remote,
      'username'=>$username,'passive'=>$passive,'credential_policy'=>'prompt-at-upload'
    ];
    ProjectConfig::save($engine,$id,$config);
    echo "\nUPLOAD SETTINGS SAVED\nNo connection was made. Nothing was uploaded.\n";
}catch(Throwable $e){
    fwrite(STDERR,"\nPRODUCTION SETTINGS STOPPED\n".$e->getMessage()."\nNo upload was performed.\n");
    exit(1);
}
