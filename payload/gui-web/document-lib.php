<?php
declare(strict_types=1);

// Document source adapter: PHP only, no installed Office suite required.
function tlf_document_xml(string $raw): DOMDocument {
    if (!class_exists('DOMDocument')) throw new RuntimeException('Document import requires the PHP DOM/XML extension. Enable it in the local PHP runtime.');
    if (strlen($raw) > 20*1024*1024 || preg_match('/<!DOCTYPE|<!ENTITY/i', $raw)) throw new RuntimeException('Unsupported or oversized document XML.');
    $previous = libxml_use_internal_errors(true);
    try {
        $doc = new DOMDocument();
        if (!$doc->loadXML($raw, LIBXML_NONET)) throw new RuntimeException('The document contains invalid XML.');
        return $doc;
    } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
}
function tlf_document_entry(string $file, string $name, bool $optional=false): string {
    try {
        if (class_exists('ZipArchive')) {
            $zip=new ZipArchive();
            if ($zip->open($file)!==true) throw new RuntimeException('The document is not a readable ZIP-based Office file.');
            try {
                $stat=$zip->statName($name);
                if (!$stat) { if ($optional) return ''; throw new RuntimeException('Missing document entry: '.$name); }
                if ($stat['size']>20*1024*1024) throw new RuntimeException('Document entry exceeds the 20 MB import limit.');
                $raw=$zip->getFromName($name);
                if ($raw===false) throw new RuntimeException('Could not read document entry: '.$name);
                return $raw;
            } finally { $zip->close(); }
        }
        $archive=new PharData($file);
        if (!isset($archive[$name])) { if ($optional) return ''; throw new RuntimeException('Missing document entry: '.$name); }
        if ($archive[$name]->getSize()>20*1024*1024) throw new RuntimeException('Document entry exceeds the 20 MB import limit.');
        return $archive[$name]->getContent();
    } catch (Throwable $e) { throw new RuntimeException('Could not read Office document: '.$e->getMessage(),0,$e); }
}
function tlf_document_escape(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function tlf_document_children(DOMNode $e): array {
    $out=[]; foreach ($e->childNodes as $c) if ($c instanceof DOMElement) $out[]=$c; return $out;
}
function tlf_document_to_graph(string $file, string $title, string $extension): array {
    if (!in_array($extension,['docx','odt'],true)) throw new RuntimeException('Choose a .docx or .odt file. Legacy .doc and .rtf are not supported yet.');
    $docx=$extension==='docx';
    $w='http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $text='urn:oasis:names:tc:opendocument:xmlns:text:1.0';
    $style='urn:oasis:names:tc:opendocument:xmlns:style:1.0';
    $table='urn:oasis:names:tc:opendocument:xmlns:table:1.0';
    $fo='urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0';
    $root=tlf_document_xml(tlf_document_entry($file,$docx?'word/document.xml':'content.xml'));
    $body=$root->getElementsByTagNameNS($docx?$w:'urn:oasis:names:tc:opendocument:xmlns:office:1.0',$docx?'body':'text')->item(0);
    if (!$body) throw new RuntimeException('No document body was found.');
    $warnings=[]; $styles=[]; $links=[]; $mediaLinks=[]; $assets=[]; $assetBytes=0;
    foreach ([$docx?'word/styles.xml':'styles.xml', $docx?'word/styles.xml':'content.xml'] as $entry) {
        if ($styles && $docx) break;
        $raw=tlf_document_entry($file,$entry,true); if ($raw==='') continue;
        $sd=tlf_document_xml($raw);
        foreach ($sd->getElementsByTagNameNS($docx?$w:$style,'style') as $st) {
            $id=$st->getAttributeNS($docx?$w:$style,$docx?'styleId':'name');
            $styles[$id]=$st;
        }
    }
    if ($docx) {
        $raw=tlf_document_entry($file,'word/_rels/document.xml.rels',true);
        if ($raw!=='') foreach (tlf_document_xml($raw)->getElementsByTagName('Relationship') as $r) {
            if ($r->getAttribute('TargetMode')==='External') $links[$r->getAttribute('Id')]=$r->getAttribute('Target');
            elseif (str_ends_with($r->getAttribute('Type'),'/image')) $mediaLinks[$r->getAttribute('Id')]=$r->getAttribute('Target');
        }
    }
    $first=function(DOMElement $e,string $ns,string $name): ?DOMElement {
        $n=$e->getElementsByTagNameNS($ns,$name)->item(0); return $n instanceof DOMElement?$n:null;
    };
    // Resolve style inheritance without applying Office page-layout rules to the site.
    $styleChain=function(string $id) use ($styles,$docx,$w,$style,$first): array {
        $out=[];$seen=[];
        while ($id!=='' && isset($styles[$id]) && !isset($seen[$id])) {
            $seen[$id]=true;$st=$styles[$id];array_unshift($out,$st);
            $parent=$docx?$first($st,$w,'basedOn'):null;
            $id=$docx?($parent?$parent->getAttributeNS($w,'val'):''):$st->getAttributeNS($style,'parent-style-name');
            if (count($out)>50) throw new RuntimeException('Style inheritance exceeds the import limit.');
        } return $out;
    };
    $formatting=function(array $chain) use ($docx,$w,$style,$fo,$first): array {
        $out=[];
        foreach($chain as $st) {
            $props=$first($st,$docx?$w:$style,$docx?'rPr':'text-properties');if(!$props)continue;
            foreach(['b'=>'bold','i'=>'italic','u'=>'underline'] as $key=>$name) {
                if ($docx) { $prop=$first($props,$w,$key);if($prop)$out[$name]=!in_array($prop->getAttributeNS($w,'val'),['0','false','off','none'],true); }
                else {
                    $value=$props->getAttributeNS($name==='underline'?$style:$fo,$name==='bold'?'font-weight':($name==='italic'?'font-style':'text-underline-style'));
                    if($value!=='')$out[$name]=$name==='bold'?$value==='bold':($name==='italic'?$value==='italic':$value!=='none');
                }
            }
        } return $out;
    };
    $applyFormat=function(string $out,array $props): string {
        foreach(['bold'=>'strong','italic'=>'em','underline'=>'u'] as $name=>$tag) {
            if(!array_key_exists($name,$props))continue;
            if($props[$name])$out='<'.$tag.'>'.$out.'</'.$tag.'>';
            else {$css=['bold'=>'font-weight:normal','italic'=>'font-style:normal','underline'=>'text-decoration:none'][$name];$out='<span style="'.$css.'">'.$out.'</span>';}
        } return $out;
    };
    $image=function(DOMElement $e) use ($file,$docx,$mediaLinks,&$assets,&$assetBytes,&$warnings): string {
        $path='';$alt='';$displayWidth=0;
        if ($docx) {
            $blip=$e->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main','blip')->item(0);
            if($blip)$path=$mediaLinks[$blip->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships','embed')]??'';
            $prop=$e->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing','docPr')->item(0);
            if($prop)$alt=$prop->getAttribute('descr')?:$prop->getAttribute('title');
            $extent=$e->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing','extent')->item(0);
            if($extent)$displayWidth=(int)round((float)$extent->getAttribute('cx')/9525);
            if($e->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing','anchor')->length)$warnings[]='Floating images are placed inline in document order.';
            if($e->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/main','srcRect')->length)$warnings[]='Image cropping is not retained; the complete embedded image is shown.';
            $path=ltrim(str_replace('\\','/',$path),'/');
            if(str_starts_with($path,'word/'))$path=substr($path,5);
            if($path!=='' && !str_starts_with($path,'media/'))$path='';
            if($path!=='')$path='word/'.$path;
        } else {
            $width=$e->getAttributeNS('urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0','width');
            if(preg_match('/^([0-9.]+)(cm|mm|in|pt|px)$/',$width,$m))$displayWidth=(int)round((float)$m[1]*['cm'=>96/2.54,'mm'=>96/25.4,'in'=>96,'pt'=>96/72,'px'=>1][$m[2]]);
            $picture=$e->localName==='image'?$e:$e->getElementsByTagNameNS('urn:oasis:names:tc:opendocument:xmlns:drawing:1.0','image')->item(0);
            if($picture)$path=$picture->getAttributeNS('http://www.w3.org/1999/xlink','href');
            $path=preg_replace('~^\./~','',$path);
            if(!str_starts_with($path,'Pictures/'))$path='';
            foreach(['title','desc'] as $tag){$label=$e->getElementsByTagNameNS('urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0',$tag)->item(0);if($label){$alt=$label->textContent;break;}}
        }
        if($path==='' || str_contains($path,'..') || str_contains($path,':')) {$warnings[]='An external or unsupported image was skipped.';return '';}
        $raw=tlf_document_entry($file,$path);
        $size=@getimagesizefromstring($raw);
        $mime=$size['mime']??'';
        $extension=['image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp'][$mime]??null;
        if(!$size || !$extension) {$warnings[]='An image format is unsupported (supported: PNG, JPEG, GIF, WebP).';return '';}
        if($size[0]>20000 || $size[1]>20000 || $size[0]*$size[1]>100000000)throw new RuntimeException('An image exceeds the dimension limit.');
        $name=hash('sha256',$raw).'.'.$extension;
        if(!isset($assets[$name])){$assetBytes+=strlen($raw);if($assetBytes>30*1024*1024 || count($assets)>=200)throw new RuntimeException('Document images exceed the import limit.');$assets[$name]=$raw;}
        return '<img src="/images/document/'.$name.'" alt="'.tlf_document_escape($alt).'" loading="lazy" style="max-width:100%;height:auto'.($displayWidth>0?';width:'.min(20000,$displayWidth).'px':'').'">';
    };
    $numbering=[];$numberInstances=[];$listStyles=[];
    $raw=tlf_document_entry($file,$docx?'word/numbering.xml':'styles.xml',true);
    $numberDocs=$raw!==''?[tlf_document_xml($raw)]:[];
    if(!$docx)$numberDocs[]=$root;
    foreach($numberDocs as $nd) {
        if($docx) {
            foreach($nd->getElementsByTagNameNS($w,'abstractNum') as $num) {
                $id=$num->getAttributeNS($w,'abstractNumId');
                foreach($num->getElementsByTagNameNS($w,'lvl') as $lvl) {
                    $level=(int)$lvl->getAttributeNS($w,'ilvl');$fmt=$first($lvl,$w,'numFmt');$start=$first($lvl,$w,'start');$label=$first($lvl,$w,'lvlText');
                    $numbering[$id][$level]=['format'=>$fmt?$fmt->getAttributeNS($w,'val'):'decimal','start'=>$start?(int)$start->getAttributeNS($w,'val'):1,'label'=>$label?$label->getAttributeNS($w,'val'):''];
                }
            }
            foreach($nd->getElementsByTagNameNS($w,'num') as $num) {
                $a=$first($num,$w,'abstractNumId');$id=$num->getAttributeNS($w,'numId');
                $numberInstances[$id]=['abstract'=>$a?$a->getAttributeNS($w,'val'):'','overrides'=>[]];
                foreach($num->getElementsByTagNameNS($w,'lvlOverride') as $override){$v=$first($override,$w,'startOverride');if($v)$numberInstances[$id]['overrides'][(int)$override->getAttributeNS($w,'ilvl')]=(int)$v->getAttributeNS($w,'val');}
            }
        } else {
            foreach($nd->getElementsByTagNameNS($text,'list-style') as $ls) {
                $id=$ls->getAttributeNS($style,'name');
                foreach(tlf_document_children($ls) as $lvl) {
                    $level=max(0,(int)$lvl->getAttributeNS($text,'level')-1);
                    $listStyles[$id][$level]=['format'=>$lvl->localName==='list-level-style-number'?($lvl->getAttributeNS($style,'num-format')?:'1'):'bullet','start'=>max(1,(int)$lvl->getAttributeNS($text,'start-value'))];
                }
            }
        }
    }
    $listType=function(string $format) use (&$warnings): array {
        if($format==='bullet')return ['ul',''];
        $type=['decimal'=>'1','lowerLetter'=>'a','upperLetter'=>'A','lowerRoman'=>'i','upperRoman'=>'I','1'=>'1','a'=>'a','A'=>'A','i'=>'i','I'=>'I'][$format]??null;
        if(!$type){$warnings[]='A custom list-number format was simplified to decimal.';$type='1';}
        return ['ol',$type];
    };
    $listInfo=function(DOMElement $e) use ($docx,$w,$first,$styleChain,$numberInstances,$numbering,$listType,&$warnings): ?array {
        if(!$docx || $e->localName!=='p')return null;
        $st=$first($e,$w,'pStyle');$chain=$st?$styleChain($st->getAttributeNS($w,'val')):[];$chain[]=$e;
        $id=null;$level=0;
        foreach($chain as $item){$props=$first($item,$w,'numPr');if(!$props)continue;$n=$first($props,$w,'numId');$l=$first($props,$w,'ilvl');if($n)$id=$n->getAttributeNS($w,'val');if($l)$level=(int)$l->getAttributeNS($w,'val');}
        if($id===null || $id==='0')return null;
        $level=max(0,min(8,$level));$instance=$numberInstances[$id]??null;
        $def=$instance?($numbering[$instance['abstract']][$level]??null):null;
        if(!$def){$warnings[]='A missing Word list definition was replaced with bullets.';$def=['format'=>'bullet','start'=>1,'label'=>''];}
        if(substr_count($def['label'],'%')>1)$warnings[]='Compound list numbers are displayed as nested HTML lists.';
        elseif($def['format']!=='bullet' && $def['label']!=='' && !preg_match('/^%[1-9]\.$/',$def['label']))$warnings[]='Custom list prefixes and suffixes are simplified to HTML numbering.';
        [$tag,$type]=$listType($def['format']);
        return ['id'=>$id,'level'=>$level,'tag'=>$tag,'type'=>$type,'start'=>$instance['overrides'][$level]??$def['start']];
    };
    $inline=null;
    $inline=function(DOMNode $e,int $depth=0) use (&$inline,&$warnings,$docx,$w,$text,$style,$fo,$styles,$links,$first,$styleChain,$formatting,$applyFormat,$image): string {
        if ($depth>80) throw new RuntimeException('Document nesting is too deep.');
        if ($e instanceof DOMText) return tlf_document_escape($e->nodeValue??'');
        if (!($e instanceof DOMElement)) return '';
        $tag=$e->localName;
        if (in_array($tag,['footnoteReference','endnoteReference','commentReference','object'],true)) { $warnings[]='Footnotes, comments and embedded objects are not imported.';return ''; }
        if ($docx && in_array($tag,['pPr','rPr','bookmarkStart','bookmarkEnd','del','instrText'],true)) return '';
        if ($tag==='drawing' || $tag==='frame' || (!$docx && $tag==='image')) return $image($e);
        if($tag==='pict'){$warnings[]='Legacy Word VML images are not imported.';return '';}
        if ($tag==='tab') return ' ';
        if ($tag==='br' || $tag==='line-break') return '<br>';
        if (!$docx && $tag==='s') return str_repeat(' ',min(1000,max(1,(int)$e->getAttributeNS($text,'c'))));
        $out=''; foreach ($e->childNodes as $c) $out.=$inline($c,$depth+1);
        if ($docx && $tag==='r') {
            $chain=[];$parent=$e->parentNode;
            while($parent instanceof DOMElement && $parent->localName!=='p')$parent=$parent->parentNode;
            if($parent instanceof DOMElement){$ps=$first($parent,$w,'pStyle');if($ps)$chain=$styleChain($ps->getAttributeNS($w,'val'));}
            $rs=$first($e,$w,'rStyle');if($rs)$chain=array_merge($chain,$styleChain($rs->getAttributeNS($w,'val')));
            $chain[]=$e;$out=$applyFormat($out,$formatting($chain));
        }
        if (!$docx && in_array($tag,['p','h','span'],true)) {
            $chain=$styleChain($e->getAttributeNS($text,'style-name'));$out=$applyFormat($out,$formatting($chain));
        }
        if (($docx && $tag==='hyperlink') || (!$docx && $tag==='a')) {
            $href=$docx?($links[$e->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships','id')]??''):$e->getAttributeNS('http://www.w3.org/1999/xlink','href');
            if (preg_match('~^(https?://|mailto:)~i',$href)) $out='<a href="'.tlf_document_escape($href).'">'.$out.'</a>';
            else $warnings[]='An internal or unsupported link was preserved as text.';
        }
        return $out;
    };
    $paragraphStyle=function(DOMElement $e) use ($docx,$w,$text,$first): string {
        if (!$docx) return $e->getAttributeNS($text,'style-name');
        $s=$first($e,$w,'pStyle'); return $s?$s->getAttributeNS($w,'val'):'';
    };
    $heading=function(DOMElement $e) use ($docx,$w,$text,$styles,$paragraphStyle,$first,$styleChain): int {
        if (!$docx) return $e->localName==='h'?max(1,min(9,(int)$e->getAttributeNS($text,'outline-level'))):0;
        if ($e->localName!=='p') return 0;
        $s=$paragraphStyle($e);
        if (preg_match('/^Heading[ _]?([1-9])$/i',$s,$m)) return (int)$m[1];
        $o=$first($e,$w,'outlineLvl');
        if (!$o) foreach(array_reverse($styleChain($s)) as $st){$o=$first($st,$w,'outlineLvl');if($o)break;}
        return $o && (int)$o->getAttributeNS($w,'val')<9?1+(int)$o->getAttributeNS($w,'val'):0;
    };
    $plain=function(DOMElement $e) use ($inline): string { return trim(html_entity_decode(strip_tags($inline($e)),ENT_QUOTES|ENT_HTML5,'UTF-8')); };
    $blocks=tlf_document_children($body);
    foreach ($blocks as $e) if (strtolower($paragraphStyle($e))==='title') { $title=$plain($e)?:$title; break; }
    $nodes=[];$relations=[];$stack=[];$occurrences=[];$tables=0;
    $add=function(string $label,int $level) use (&$nodes,&$relations,&$stack,&$occurrences,&$warnings): int {
        while ($stack && $stack[count($stack)-1]['level']>=$level) array_pop($stack);
        $key=implode('/',array_column($stack,'title')).'/'.$label;
        $occurrences[$key]=($occurrences[$key]??0)+1;
        $id=$level===0?'document-home':'document-'.substr(hash('sha256',$key.'#'.$occurrences[$key]),0,20);
        $index=count($nodes);
        $nodes[]=['id'=>$id,'title'=>$label,'url'=>$level===0?'/':'/section-'.substr($id,9),'home'=>$level===0,'pageDefined'=>true,'published'=>true,'status'=>'published','content_format'=>'html','contentFormat'=>'html','content'=>'','type'=>'page'];
        if ($stack) {
            $parent=$stack[count($stack)-1];
            $relations[]=['from'=>$parent['id'],'to'=>$id,'type'=>'child'];
            if ($level>$parent['level']+1) $warnings[]='Skipped heading level: '.$label;
        }
        $stack[]=['id'=>$id,'level'=>$level,'title'=>$label]; return $index;
    };
    $current=$add($title,0);$block=null;$sequence=null;$listCounters=[];$odtCounters=[];
    $block=function(DOMElement $e,int $depth=0) use (&$block,&$tables,&$warnings,$inline,$docx,$w,$text,$table,$first,&$sequence,$listStyles,$listType,&$odtCounters,$image): string {
        if ($depth>60) throw new RuntimeException('Document block nesting is too deep.');
        $tag=$e->localName;
        if (in_array($tag,['p','h'],true)) {
            $value=$inline($e); return (trim(strip_tags($value))!=='' || str_contains($value,'<img '))?'<p>'.$value.'</p>'.PHP_EOL:'';
        }
        if (!$docx && $tag==='list') {
            $id=$e->getAttributeNS($text,'style-name');$level=0;$parent=$e->parentNode;
            while($parent instanceof DOMElement){if($parent->localName==='list'){$level++;if($id==='')$id=$parent->getAttributeNS($text,'style-name');}$parent=$parent->parentNode;}
            $def=$listStyles[$id][$level]??['format'=>'bullet','start'=>1];[$tag,$type]=$listType($def['format']);
            $key=$id.':'.$level;$start=$def['start'];
            if($e->getAttributeNS($text,'continue-numbering')==='true')$start=$odtCounters[$key]??$start;
            $continue=$e->getAttributeNS($text,'continue-list');
            if($continue!==''){if(isset($odtCounters['xml:'.$continue]))$start=$odtCounters['xml:'.$continue];else $warnings[]='An ODT list continuation target was not found.';}
            $out='<'.$tag.($type!==''?' type="'.$type.'" start="'.$start.'"':'').'>';$next=$start;
            foreach(tlf_document_children($e) as $item) {
                if($item->localName!=='list-item' && $item->localName!=='list-header')continue;
                $override=$item->getAttributeNS($text,'start-value');if($override!=='')$next=max(1,(int)$override);
                $out.='<li'.($tag==='ol'?' value="'.$next.'"':'').'>'.$sequence(tlf_document_children($item),$depth+1).'</li>';$next++;
            }
            $odtCounters[$key]=$next;
            $xmlId=$e->getAttributeNS('http://www.w3.org/XML/1998/namespace','id');if($xmlId!=='')$odtCounters['xml:'.$xmlId]=$next;
            return $out.'</'.$tag.'>';
        }
        if ($tag==='tbl' || $tag==='table') {
            $tables++;$rendered=[];$active=[];$total=0;
            $rows=$e->getElementsByTagNameNS($docx?$w:$table,$docx?'tr':'table-row');
            foreach ($rows as $row) {
                $ancestor=$row->parentNode;
                while($ancestor instanceof DOMElement && !in_array($ancestor->localName,['tbl','table'],true))$ancestor=$ancestor->parentNode;
                if($ancestor!==$e)continue; // Nested tables are rendered inside their own cell only.
                $repeat=$docx?1:max(1,(int)$row->getAttributeNS($table,'number-rows-repeated'));
                if($repeat>1000)throw new RuntimeException('Table has too many repeated rows.');
                for($ri=0;$ri<$repeat;$ri++) {
                    $rowIndex=count($rendered);$rendered[]=[];$column=0;$nextActive=[];
                    foreach(tlf_document_children($row) as $cell) {
                        if($cell->localName==='covered-table-cell'){$column++;continue;}
                        if(!in_array($cell->localName,['tc','table-cell'],true))continue;
                        $grid=$docx?$first($cell,$w,'gridSpan'):null;
                        $colspan=$docx?($grid?(int)$grid->getAttributeNS($w,'val'):1):max(1,(int)$cell->getAttributeNS($table,'number-columns-spanned'));
                        $colspan=max(1,$colspan);if($colspan>1000)throw new RuntimeException('Table span is too large.');
                        $merge=$docx?$first($cell,$w,'vMerge'):null;
                        $continuation=$merge && $merge->getAttributeNS($w,'val')!=='restart';
                        if($continuation && isset($active[$column])) {
                            [$originRow,$originCell]=$active[$column];
                            $rendered[$originRow][$originCell]['rowspan']++;
                            $extra=$sequence(tlf_document_children($cell),$depth+1);
                            if(trim(strip_tags($extra))!=='' || str_contains($extra,'<img ')){$rendered[$originRow][$originCell]['content'].=$extra;$warnings[]='Text from a vertical merge continuation was retained in its first cell.';}
                            for($j=0;$j<$colspan;$j++)$nextActive[$column+$j]=[$originRow,$originCell];
                            $column+=$colspan;continue;
                        }
                        if($continuation)$warnings[]='An incomplete vertical table merge was shown as a separate cell.';
                        $count=$docx?1:max(1,(int)$cell->getAttributeNS($table,'number-columns-repeated'));
                        if($count>1000)throw new RuntimeException('Table has too many repeated columns.');
                        $value=$sequence(tlf_document_children($cell),$depth+1);
                        $rowspan=$docx?1:max(1,(int)$cell->getAttributeNS($table,'number-rows-spanned'));
                        if($rowspan>1000)throw new RuntimeException('Table span is too large.');
                        for($ci=0;$ci<$count;$ci++) {
                            $cellIndex=count($rendered[$rowIndex]);
                            $rendered[$rowIndex][]=['content'=>$value,'colspan'=>$colspan,'rowspan'=>$rowspan];
                            if($merge && !$continuation)for($j=0;$j<$colspan;$j++)$nextActive[$column+$j]=[$rowIndex,$cellIndex];
                            $column+=$colspan;$total+=strlen($value)+100;
                            if($total>20*1024*1024)throw new RuntimeException('Expanded table exceeds the import limit.');
                        }
                    }
                    $active=$nextActive;
                }
            }
            $out='<table><tbody>';
            foreach($rendered as $row){$out.='<tr>';foreach($row as $cell)$out.='<td'.($cell['colspan']>1?' colspan="'.$cell['colspan'].'"':'').($cell['rowspan']>1?' rowspan="'.$cell['rowspan'].'"':'').'>'.$cell['content'].'</td>';$out.='</tr>';}
            return $out.'</tbody></table>'.PHP_EOL;
        }
        if (in_array($tag,['sectPr','tcPr','sequence-decls','soft-page-break','table-column'],true)) return '';
        if ($tag==='frame' || $tag==='drawing') return $image($e);
        return $sequence(tlf_document_children($e),$depth+1);
    };
    $sequence=function(array $elements,int $depth=0) use (&$sequence,$block,$listInfo,&$listCounters,&$warnings): string {
        $out='';$stack=[];
        $close=function() use (&$out,&$stack): void {$entry=array_pop($stack);$out.='</li></'.$entry['tag'].'>';};
        foreach($elements as $e) {
            $info=$listInfo($e);
            if(!$info){while($stack)$close();$out.=$block($e,$depth);continue;}
            $wanted=$info['level'];
            if(!$stack && $wanted>0){$warnings[]='A list starts at a nested level; its outer level was normalized.';$wanted=0;}
            if($wanted>count($stack)){$warnings[]='A skipped list level was normalized.';$wanted=count($stack);}
            while(count($stack)>$wanted+1)$close();
            if(count($stack)===$wanted+1){$last=$stack[count($stack)-1];if($last['id']!==$info['id'] || $last['tag']!==$info['tag'] || $last['type']!==$info['type'])$close();else $out.='</li>';}
            $key=$info['id'].':'.$info['level'];$number=$listCounters[$key]??$info['start'];
            foreach(array_keys($listCounters) as $counter){if(str_starts_with($counter,$info['id'].':') && (int)substr($counter,strlen($info['id'])+1)>$info['level'])unset($listCounters[$counter]);}
            if(count($stack)<$wanted+1){$out.='<'.$info['tag'].($info['type']!==''?' type="'.$info['type'].'" start="'.$number.'"':'').'>';$stack[]=$info;}
            $out.='<li'.($info['tag']==='ol'?' value="'.$number.'"':'').'>'.$block($e,$depth);$listCounters[$key]=$number+1;
        }
        while($stack)$close();return $out;
    };
    $pending=[];
    foreach($blocks as $e) {
        if (strtolower($paragraphStyle($e))==='title') continue;
        $level=$heading($e);
        if ($level) {
            $nodes[$current]['content'].=$sequence($pending);$pending=[];
            $label=$plain($e);if ($label!=='') $current=$add($label,$level);
        } else $pending[]=$e;
    }
    $nodes[$current]['content'].=$sequence($pending);
    $content=implode('',array_column($nodes,'content'));
    if (trim(strip_tags($content))==='' && !str_contains($content,'<img ') && count($nodes)===1) throw new RuntimeException('No readable text was found in this document.');
    if (strlen($content)>30*1024*1024 || count($nodes)>5000) throw new RuntimeException('Document exceeds the import size limit.');
    return ['graph'=>['schemaVersion'=>'1.0','nodes'=>$nodes,'relations'=>$relations], 'summary'=>['pages'=>count($nodes),'relations'=>count($relations),'tables'=>$tables,'images'=>count($assets)], 'assets'=>$assets, 'warnings'=>array_values(array_unique($warnings))];
}

function tlf_document_write_json(string $file,array $data): void {
    $raw=json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
    if (file_put_contents($file,$raw,LOCK_EX)===false) throw new RuntimeException('Could not save document import files.');
}
function tlf_document_upload(array $upload,string $directory,string $title): array {
    if ((int)($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) throw new RuntimeException('Document upload failed. Choose a DOCX or ODT file within the PHP upload size limit.');
    $original=basename(str_replace('\\','/',(string)($upload['name']??'')));
    $ext=strtolower(pathinfo($original,PATHINFO_EXTENSION));
    if (!in_array($ext,['docx','odt'],true)) throw new RuntimeException('Choose a .docx or .odt document.');
    $tmp=(string)($upload['tmp_name']??'');
    if (!is_uploaded_file($tmp)) throw new RuntimeException('No valid document upload was received.');
    if (filesize($tmp)>25*1024*1024) throw new RuntimeException('Document exceeds the 25 MB import limit.');
    $result=tlf_document_to_graph($tmp,$title,$ext);
    if (!is_dir($directory) && !mkdir($directory,0775,true)) throw new RuntimeException('Could not create document source folder.');
    {if(!mkdir($directory.'/media',0775,true) && !is_dir($directory.'/media'))throw new RuntimeException('Could not stage document images.');foreach($result['assets'] as $name=>$raw){if(file_put_contents($directory.'/media/'.$name,$raw,LOCK_EX)===false)throw new RuntimeException('Could not stage document image.');}}
    $managed=$directory.'/document.'.$ext;
    if (!move_uploaded_file($tmp,$managed)) throw new RuntimeException('Could not store the source document.');
    $message='Document imported: '.$result['summary']['pages'].' pages, '.$result['summary']['tables'].' tables, '.$result['summary']['images'].' images.';
    $result['state']=['status'=>'success','message'=>$message,'finishedAt'=>date(DATE_ATOM),'path'=>$managed,
        'sourceName'=>$original,'extension'=>$ext,'sha256'=>hash_file('sha256',$managed),
        'summary'=>$result['summary'],'warnings'=>$result['warnings']];
    return $result;
}

function tlf_document_activate_media(array $result,string $project): void {
    if(!$result['assets'])return;
    $directory=$project.'/images/document';
    if(!is_dir($directory) && !mkdir($directory,0775,true))throw new RuntimeException('Could not create document image folder.');
    foreach($result['assets'] as $name=>$raw){
        $target=$directory.'/'.$name;
        if(is_file($target)){if(hash_file('sha256',$target)!==hash('sha256',$raw))throw new RuntimeException('Existing document image is damaged.');continue;}
        $tmp=$target.'.'.bin2hex(random_bytes(4)).'.tmp';
        if(file_put_contents($tmp,$raw,LOCK_EX)===false)throw new RuntimeException('Could not save document image.');
        if(!rename($tmp,$target)){@unlink($tmp);throw new RuntimeException('Could not activate document image.');}
    }
}
