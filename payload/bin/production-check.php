<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(2);
$engine=dirname(__DIR__);

require_once $engine.'/app/core/ProjectConfig.php';

$id=trim((string)($argv[1]??''));
if($id===''){fwrite(STDERR,"Project id required.\n");exit(2);}

try{
    $p=ProjectConfig::load($engine,$id);
    $site=$p['site'];
    $root=$p['root'];
    $errors=[];$warnings=[];$ok=[];

    $baseUrl=trim((string)($site['base_url']??''));
    if($baseUrl==='') $warnings[]='base_url is empty.';
    elseif(!preg_match('~^https://~i',$baseUrl)) $warnings[]='base_url is not HTTPS.';
    else $ok[]='base_url: '.$baseUrl;

    if(is_file($root.'/brain/raw/thoughts.json')) $ok[]='approved Brain snapshot present';
    else $errors[]='approved Brain snapshot missing';

    $forms=is_array($site['forms']??null)?$site['forms']:[];
    if(!empty($forms['enabled']) && strtolower((string)($forms['provider']??''))==='php'){
        $cfgFile=$root.'/forms.php';
        if(!is_file($cfgFile)){
            $errors[]='forms.php missing';
        }else{
            $cfg=require $cfgFile;
            $recipient=trim((string)($cfg['recipient']??''));
            $from=trim((string)($cfg['from']??''));
            $hash=trim((string)($cfg['export']['password_hash']??''));

            if(!filter_var($recipient,FILTER_VALIDATE_EMAIL) || str_ends_with(strtolower($recipient),'@example.com')) $warnings[]='forms recipient is not production-ready';
            else $ok[]='forms recipient configured';

            if(!filter_var($from,FILTER_VALIDATE_EMAIL) || str_ends_with(strtolower($from),'@example.com')) $warnings[]='forms from-address is not production-ready';
            else $ok[]='forms from-address configured';

            if($hash==='') $warnings[]='CSV admin password hash missing';
            else $ok[]='CSV admin password hash configured';

            $mail=is_array($cfg['mail']??null)?$cfg['mail']:[];
            $transport=strtolower(trim((string)($mail['transport']??'mail')));
            if($transport==='smtp'){
                $host=trim((string)($mail['host']??''));
                $port=(int)($mail['port']??0);
                $user=trim((string)($mail['username']??''));
                $pass=(string)($mail['password']??'');
                if($host==='') $warnings[]='SMTP host missing';
                else $ok[]='SMTP host configured';
                if($port<1) $warnings[]='SMTP port missing';
                else $ok[]='SMTP port configured';
                if($user==='') $warnings[]='SMTP username missing';
                else $ok[]='SMTP username configured';
                if($pass==='') $warnings[]='SMTP password missing';
                else $ok[]='SMTP password configured';
            }else{
                $warnings[]='mail transport is PHP mail(); SMTP is recommended for production';
            }
        }
    }else{
        $ok[]='PHP forms disabled for this project';
    }

    echo "BWP Production Check - {$id}\n";
    echo "============================\n\n";
    foreach($ok as $line) echo "[OK]   {$line}\n";
    foreach($warnings as $line) echo "[WARN] {$line}\n";
    foreach($errors as $line) echo "[FAIL] {$line}\n";

    echo "\n";
    if($errors){
        echo "NOT READY FOR PRODUCTION BUILD\n";
        exit(1);
    }
    if($warnings){
        echo "BUILDABLE, BUT PRODUCTION SETTINGS STILL NEED ATTENTION\n";
        exit(0);
    }
    echo "READY FOR PRODUCTION\n";
    exit(0);
}catch(Throwable $e){
    fwrite(STDERR,"Production check failed: ".$e->getMessage()."\n");
    exit(2);
}
