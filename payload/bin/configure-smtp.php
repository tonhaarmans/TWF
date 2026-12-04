<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(2);
$engine=dirname(__DIR__);
$id=trim((string)($argv[1]??''));
if($id===''){fwrite(STDERR,"Project id required.\n");exit(2);}
$file=$engine.'/projects/'.$id.'/forms.php';
if(!is_file($file)){fwrite(STDERR,"forms.php not found.\n");exit(2);}
$s=file_get_contents($file);
if($s===false) exit(2);
if(str_contains($s,"'mail' => [")){
    echo "SMTP/mail configuration already exists in forms.php.\n";
    exit(0);
}
$needle="return [\n";
$block=<<<'PHP'
return [
    'mail' => [
        'transport' => 'smtp',
        'host' => 'smtp.ionos.com',
        'port' => 587,
        'security' => 'starttls',
        'username' => 'CHANGE-ME',
        'password' => 'CHANGE-ME',
        'from_name' => 'bit by bit',
        'timeout' => 20,
    ],

PHP;
if(!str_contains($s,$needle)){fwrite(STDERR,"Could not patch forms.php safely.\n");exit(2);}
$backup=$file.'.backup-'.date('Ymd-His');
copy($file,$backup);
$s=preg_replace('/return\s*\[\s*/',$block,$s,1);
if(!is_string($s)||file_put_contents($file,$s,LOCK_EX)===false){
    copy($backup,$file);
    fwrite(STDERR,"Could not write forms.php; original restored.\n");
    exit(2);
}
echo "SMTP template added to: {$file}\n";
echo "Backup: {$backup}\n";
echo "Now replace CHANGE-ME username/password with the real SMTP mailbox credentials.\n";
