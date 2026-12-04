<?php declare(strict_types=1);
// Build-time only. Read the canonical project graph; never copy delivery files.
if (!class_exists('TlfShopCatalog', false)) {
final class TlfShopCatalog {
 public array $nodes=[]; public array $relations=[]; private array $hidden=[];
 public function __construct(string $root) {
  $data=json_decode((string)file_get_contents($root.'/graph.json'),true,512,JSON_THROW_ON_ERROR);
  foreach($data['nodes']??[] as $n) {
   $id=(string)$n['id'];
   if(isset($n['product'])) {
    $p=$n['product'];
    if(!in_array($p['productType']??'', ['digital','physical','external'],true))throw new RuntimeException('Invalid product type: '.$id);
    $amount=$p['price']['amountMinor']??null;
    if($amount!==null&&(!is_int($amount)||$amount<0))throw new RuntimeException('Price must be nonnegative integer cents: '.$id);
    if(!preg_match('/^[A-Z]{3}$/',(string)($p['price']['currency']??'')))throw new RuntimeException('Invalid currency: '.$id);
    foreach($p['images']??[] as $img)if(!preg_match('~^images/[a-zA-Z0-9_/.-]+$~',(string)($img['src']??''))||str_contains($img['src'],'..'))throw new RuntimeException('Product images must be inside project images: '.$id);
    foreach($p['downloads']??[] as $d)if(isset($d['file'])||isset($d['path'])||isset($d['url']))throw new RuntimeException('Paid downloads must be delivered by provider: '.$id);
   }
   $this->nodes[$id]=$n;
   $status=$n['status']??$n['meta']['status']??'published';
   if(($n['published']??true)===false || !in_array($status,['published','public'],true)) $this->hidden[$id]=true;
  }
  $this->relations=$data['relations']??[];
  do { $changed=false; foreach($this->relations as $r) if($r['type']==='child' && isset($this->hidden[$r['from']]) && !isset($this->hidden[$r['to']])) {$this->hidden[$r['to']]=true; $changed=true;} } while($changed);
 }
 public function visible(array $n):bool {return !isset($this->hidden[$n['id']]);}
 public function product(array $n):bool {return $this->visible($n) && ($n['product']['enabled']??false)===true;}
 public function products(?string $collection=null):array {
  $ids=[]; if($collection!==null){$ids[$collection]=true; do{$changed=false;foreach($this->relations as $r)if($r['type']==='child'&&isset($ids[$r['from']])&&!isset($ids[$r['to']])){$ids[$r['to']]=true;$changed=true;}}while($changed);}
  return array_values(array_filter($this->nodes,fn($n)=>$this->product($n)&&($collection===null||isset($ids[$n['id']]))));
 }
 public static function price(array $p):string { $v=$p['price']['amountMinor']??null; return $v===null?'See seller':number_format($v/100,2,'.',',').' '.($p['price']['currency']??'EUR'); }
 public static function purchase(array $p,bool $demo):string {
  if($demo||($p['availability']??'preview')!=='available')return '';
  $provider=$p['purchase']['provider']??'none'; $u=$p['purchase']['url']??'';
  if(!filter_var($u,FILTER_VALIDATE_URL)||strtolower((string)parse_url($u,PHP_URL_SCHEME))!=='https')return '';
  if($provider==='external')return $u;
  if($provider==='lemonsqueezy'&&preg_match('/^[a-z0-9-]+\.lemonsqueezy\.com$/i',(string)parse_url($u,PHP_URL_HOST))&&str_starts_with((string)parse_url($u,PHP_URL_PATH),'/checkout/'))return $u;
  return ''; // Stripe and physical fulfilment are not implemented in this release.
 }
}
}
