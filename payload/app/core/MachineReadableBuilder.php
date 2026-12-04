<?php
declare(strict_types=1);

/** Build static machine-readable representations from the same public page set. */
final class MachineReadableBuilder
{
    public function __construct(private BrainRepository $brain, private array $site) {}

    public function files(): array
    {
        $pages=array_values(array_filter($this->brain->allPages(),static fn(array $p):bool=>!empty($p['published'])));
        usort($pages,static fn(array $a,array $b):int=>strnatcasecmp((string)($a['title']??''),(string)($b['title']??'')));

        $semanticPages=[];
        foreach($pages as $p){
            $semanticPages[]=$this->pageRecord($p);
        }
        $semantic=[
            'schemaVersion'=>'2.0.0',
            'generatedAt'=>date(DATE_ATOM),
            'site'=>[
                'name'=>(string)($this->site['name']??''),
                'baseUrl'=>(string)($this->site['base_url']??''),
            ],
            'pages'=>$semanticPages,
            'statistics'=>[
                'pages'=>count($semanticPages),
            ],
        ];

        $apiBase=rtrim((string)($this->site['base_url']??''),'/');
        $apiManifest=[
            'name'=>(string)($this->site['name']??'').' Public API',
            'description'=>'Read-only static access to the public semantic structure of '.(string)($this->site['name']??'this site').'.',
            'apiVersion'=>'1.0.0',
            'semanticSchemaVersion'=>'2.0.0',
            'readOnly'=>true,
            'static'=>true,
            'resources'=>[
                'pages'=>$apiBase.'/api/pages/',
                'completeData'=>$apiBase.'/api/data/',
                'health'=>$apiBase.'/api/health/',
            ],
            'statistics'=>['pages'=>count($semanticPages)],
        ];
        $health=[
            'status'=>'ok','readOnly'=>true,'static'=>true,'apiVersion'=>'1.0.0',
            'semanticSchemaVersion'=>'2.0.0','generatedAt'=>$semantic['generatedAt'],
            'counts'=>['pages'=>count($semanticPages)],
        ];

        $files=[
            'llms.txt'=>$this->llms($pages,false),
            'llms-full.txt'=>$this->llms($pages,true),
            'api/index.json'=>$this->json($apiManifest),
            'api/pages/index.json'=>$this->json(['data'=>$semanticPages]),
            'api/data/index.json'=>$this->json($semantic),
            'api/health/index.json'=>$this->json($health),
            'data/semantic.json'=>$this->json($semantic),
            'search-index.json'=>$this->json(['generated'=>$semantic['generatedAt'],'count'=>count($semanticPages),'items'=>$this->searchRecords($pages)]),
            'api/graph/index.json'=>$this->json($this->publicGraph($pages,$semantic['generatedAt'])),
        ];

        foreach($semanticPages as $record){
            $id=trim((string)($record['id']??''));
            if($id!=='') $files['api/pages/'.rawurlencode($id).'/index.json']=$this->json(['data'=>$record]);
        }

        $mr=is_array($this->site['machine_readable']??null)?$this->site['machine_readable']:[];
        $alias=trim((string)($mr['semantic_alias']??''));
        if($alias!==''){
            $alias=ltrim(str_replace('\\','/',$alias),'/');
            if(!str_contains($alias,'..') && preg_match('~^[A-Za-z0-9_./-]+\.json$~',$alias)) $files[$alias]=$this->json($semantic);
        }
        return $files;
    }

    private function pageRecord(array $p): array
    {
        $tags=$p['tags']??($p['explicit_meta']['tags']??[]);
        if(is_string($tags)) $tags=preg_split('/\s*,\s*/u',$tags)?:[];
        if(!is_array($tags))$tags=[];
        $tags=array_values(array_filter(array_map(static fn($v)=>trim((string)$v),$tags),static fn($v)=>$v!==''));
        $description=trim((string)($p['description']??$p['summary']??$p['explicit_meta']['description']??''));
        return [
            'id'=>(string)($p['id']??''),
            'title'=>(string)($p['title']??''),
            'url'=>(string)($p['url']??''),
            'type'=>(string)($p['type']??'page'),
            'description'=>$description,
            'updated'=>(string)($p['updated']??''),
            'publishedDate'=>(string)($p['published_date']??''),
            'feedDate'=>(string)($p['feed_date']??$p['explicit_meta']['feed-date']??''),
            'tags'=>$tags,
        ];
    }


    private function searchRecords(array $pages): array
    {
        $out=[];
        foreach($pages as $p){
            $record=$this->pageRecord($p);
            $content=(string)($p['content']??$p['markdown']??'');
            $text=html_entity_decode(strip_tags($content),ENT_QUOTES|ENT_HTML5,'UTF-8');
            $text=preg_replace('/\s+/u',' ',trim($text))??trim($text);
            $record['text']=$text;
            $out[]=$record;
        }
        return $out;
    }

    /** Public graph used by browser-side Explore. Only published pages enter it. */
    private function publicGraph(array $pages,string $generatedAt): array
    {
        $nodes=[];
        $public=[];
        foreach($pages as $p){
            $id=(string)($p['id']??'');
            if($id==='') continue;
            $public[$id]=true;
            $nodes[$id]=[
                'id'=>$id,
                'title'=>(string)($p['title']??''),
                'page'=>(string)($p['url']??''),
                'status'=>'published',
                'description'=>(string)($p['description']??$p['summary']??''),
                'tags'=>$this->pageRecord($p)['tags'],
                'meta'=>['url'=>(string)($p['url']??'')],
                'connections'=>[],
            ];
        }
        foreach($pages as $p){
            $id=(string)($p['id']??'');
            if($id===''||!isset($nodes[$id])) continue;
            $nav=$this->brain->brainNavigationForPage($p);
            $groups=['parents'=>1,'children'=>1,'siblings'=>4,'jumps'=>3];
            $seen=[];
            foreach($groups as $group=>$code){
                foreach((array)($nav[$group]??[]) as $item){
                    $target=(string)($item['id']??'');
                    if($target===''||!isset($public[$target])||isset($seen[$target])) continue;
                    $seen[$target]=true;
                    $nodes[$id]['connections'][]=['targetId'=>$target,'relationCode'=>$code];
                }
            }
        }
        return ['generated'=>$generatedAt,'nodes'=>$nodes];
    }

    private function llms(array $pages,bool $full): string
    {
        $name=trim((string)($this->site['name']??'Site'));
        $base=rtrim((string)($this->site['base_url']??''),'/');
        $out=['# '.$name,'','Public, generated representation. Only published pages are included.',''];
        foreach($pages as $p){
            $url=(string)($p['url']??'');
            $abs=$base.($url==='/'?'/':'/'.ltrim($url,'/'));
            $out[]='## '.(string)($p['title']??'');
            $out[]='URL: '.$abs;
            $desc=trim((string)($p['description']??$p['summary']??$p['explicit_meta']['description']??''));
            if($desc!=='')$out[]=$desc;
            if($full){
                $content=(string)($p['content']??$p['markdown']??'');
                $text=trim(html_entity_decode(strip_tags($content),ENT_QUOTES|ENT_HTML5,'UTF-8'));
                $text=preg_replace('/[ \t]+/u',' ',$text)??$text;
                $text=preg_replace('/\n{3,}/u',"\n\n",$text)??$text;
                if($text!==''){$out[]='';$out[]=$text;}
            }
            $out[]='';
        }
        return implode("\n",$out)."\n";
    }

    private function json(array $v): string
    {
        return json_encode($v,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
    }
}
