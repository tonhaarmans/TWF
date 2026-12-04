<?php
declare(strict_types=1); if(PHP_SAPI!=='cli')exit(2);
$engine=dirname(__DIR__); require_once $engine.'/app/core/NativeGraphAdapter.php'; require_once $engine.'/app/core/ProductionBuilder.php';
$id='NativeGraphPOC'; $root=$engine.'/projects/'.$id; $example=$engine.'/examples/native-graph/site.json'; $source=$root.'/graph.json';
try{
 echo "BWP 9.1.2 - Native Graph Proof of Concept\n==========================================\n\n";
 if(is_dir($root)) throw new RuntimeException("Test project already exists: projects/$id (remove it first if you want to rerun the POC). ");
 foreach([$root,$root.'/brain/raw',$root.'/brain/graph',$root.'/brain/export',$root.'/build',$root.'/storage',$root.'/media',$root.'/site-assets',$root.'/images'] as $d) if(!is_dir($d)&&!mkdir($d,0775,true))throw new RuntimeException("Could not create $d");
 $graph=json_decode((string)file_get_contents($example),true,512,JSON_THROW_ON_ERROR); $graph['schemaVersion']='1.0'; file_put_contents($source,json_encode($graph,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE).PHP_EOL);
 $config=['schema_version'=>1,'project_id'=>$id,'name'=>'BWP Native Graph POC','base_url'=>'','base_path'=>'','theme'=>'default','content_mode'=>'note','theme_settings'=>new stdClass(),'page_defaults'=>['type'=>'page'],'preview'=>['port'=>8787],'build'=>['directory'=>'build'],'forms'=>['enabled'=>false,'provider'=>'php','course_registration'=>false],'deployment'=>['manual_transfer'=>true],'project_type'=>'native-graph-poc','content_source'=>'graph-json','graph_file'=>'graph.json'];
 file_put_contents($root.'/project.json',json_encode($config,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL);
 $r=NativeGraphAdapter::materialize($source,$root.'/brain/raw',$root.'/brain/graph');
 echo "Canonical graph.json accepted: {$r['nodes']} nodes, {$r['relations']} relations.\n";
 $b=new ProductionBuilder($engine,$id);$out=$b->build();
 echo "Production build: PASS\nPages: ".($out['pages']??'?')."\nOutput: ".($out['deploy']??$root.'/dist')."\n\nTheBrain was not used.\n";
 exit(0);
}catch(Throwable $e){fwrite(STDERR,"POC STOPPED\n".$e->getMessage()."\nExisting BWP projects were not modified.\n");exit(1);}
