<?php
declare(strict_types=1);
require_once __DIR__.'/../app/core/TheBrainGraphAdapter.php';
function nr_put(string $p,string $s):void{if(!is_dir(dirname($p)))mkdir(dirname($p),0775,true);file_put_contents($p,$s);}
function nr_assert(bool $v,string $s):void{if(!$v)throw new RuntimeException($s);}
function nr_rm(string $p):void{if(!is_dir($p)||is_link($p)){if(file_exists($p)||is_link($p))unlink($p);return;}foreach(new DirectoryIterator($p)as$f)if(!$f->isDot())nr_rm($f->getPathname());rmdir($p);}
$root=sys_get_temp_dir().'/tlf-brain-recovery-'.bin2hex(random_bytes(5));
try{
 $source=$root.'/export';$project=$root.'/project';$local=$root.'/local';$id='12345678-1234-1234-1234-123456789abc';$brain='test-brain';
 $thoughts=[['Id'=>$id,'Name'=>'Home','Kind'=>1]];
 nr_put($source.'/thoughts.json',json_encode($thoughts[0])."\n");nr_put($source.'/links.json','');nr_put($source.'/meta.json',json_encode(['BrainId'=>$brain]));
 nr_put($source.'/attachments.json',json_encode(['SourceId'=>$id,'Name'=>'Notes.md','DataLength'=>123,'BrainId'=>$brain])."\n");
 nr_put($project.'/graph.json','previous graph');$before=file_get_contents($project.'/graph.json');
 $failed=false;try{TheBrainGraphAdapter::write($source,$project.'/graph.json');}catch(RuntimeException $e){$failed=str_contains($e->getMessage(),'Incomplete TheBrain export');}
 nr_assert($failed&&file_get_contents($project.'/graph.json')===$before,'Incomplete import overwrote graph');
 nr_put($local.'/'.$id.'/Notes.md',"---\nhome: yes\nlanguage: nl\ntranslation_key: home\nurl: /\n---\nRecovered local text");
 nr_put($project.'/storage/thebrain-note-source.json',json_encode(['root'=>$local,'brain_id'=>$brain]));
 $g=TheBrainGraphAdapter::convert($source,'Fixture',$project);
 nr_assert($g['source']['mode']==='rp-aware'&&$g['nodes'][0]['meta']['translation_key']==='home'&&str_contains($g['nodes'][0]['content'],'Recovered local text'),'Configured recovery lost content or metadata');
 nr_assert(!is_file($source.'/'.$id.'/Notes.md'),'Recovery modified export');
 nr_put($project.'/storage/thebrain-note-source.json',json_encode(['root'=>$local,'brain_id'=>'wrong']));
 $failed=false;try{TheBrainGraphAdapter::convert($source,'Fixture',$project);}catch(RuntimeException){$failed=true;}nr_assert($failed,'Wrong Brain ID accepted');
 nr_put($source.'/'.$id.'/Notes.md',"---\nhome: yes\nurl: /\n---\nExport text wins");
 $g=TheBrainGraphAdapter::convert($source,'Fixture',$project);nr_assert(str_contains($g['nodes'][0]['content'],'Export text wins'),'Local note replaced export note');
 unlink($source.'/'.$id.'/Notes.md');nr_put($source.'/thoughts.json',json_encode($thoughts[0]+['ForgottenDateTime'=>'2026-11-04'])."\n".json_encode(['Id'=>'other','Name'=>'Active','Kind'=>1])."\n");
 $g=TheBrainGraphAdapter::convert($source);nr_assert(count($g['nodes'])===1&&$g['nodes'][0]['id']==='other','Forgotten note blocked import');
 echo "PASS: missing notes block before graph write; configured matching recovery preserves text/metadata; export takes priority; wrong Brain rejected; forgotten attachments ignored.\n";
}finally{nr_rm($root);}
