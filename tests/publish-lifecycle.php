<?php
require __DIR__.'/../payload/gui-web/recovery-lib.php';
function check($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$s=['host'=>'example.test','publicPath'=>'/site'];
$a=['package'=>'old','target'=>rp_target($s)];
check(!rp_current_review($a,$s,'new'),'stale review');
check(!rp_current_review($a,$s,''),'no current package');
check(rp_current_review($a,$s,'old'),'current review');
check(!rp_current_review($a,['host'=>'other'],'old'),'different target');
$t=['operation'=>'upload','status'=>'success','package'=>'old'];
check(rp_current_transfer($t,'new')===[],'stale result');
check(rp_current_transfer($t,'old')===$t,'current result');
check(rp_current_transfer($t,'')===[],'no current package');
$t['status']='running';check(rp_current_transfer($t,'new')===$t,'active job remains visible');
$t=['operation'=>'restore','status'=>'success'];check(rp_current_transfer($t,'new')===$t,'recovery retained');
echo "PASS: package lifecycle\n";
