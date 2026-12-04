<?php
declare(strict_types=1);

final class Markdown
{
    public static function toHtml(string $markdown, ?callable $mediaUrl = null, ?callable $linkUrl = null): string
    {
        $markdown=str_replace(["\r\n","\r"],"\n",$markdown);
        $lines=explode("\n",$markdown); $out=[]; $p=[]; $list=null;
        $flushP=function()use(&$p,&$out,$mediaUrl,$linkUrl){if($p){$s=trim(implode(' ',$p));if($s!=='')$out[]='<p>'.self::inline($s,$mediaUrl,$linkUrl).'</p>';$p=[];}};
        $closeList=function()use(&$list,&$out){if($list){$out[]='</'.$list.'>';$list=null;}};

        for($i=0,$n=count($lines);$i<$n;$i++){
            $line=$lines[$i];

            // Explicit advanced HTML escape hatch for trusted author content.
            // Raw HTML outside this block remains escaped by the normal renderer.
            if(preg_match('/^\s*:::\s*html\s*$/i',$line)){
                $flushP();$closeList();$html=[];
                while(++$i<$n && !preg_match('/^\s*:::\s*$/',$lines[$i]))$html[]=$lines[$i];
                $safe=self::advancedHtml(implode("\n",$html));
                if($safe!=='')$out[]='<div class="bwp-html-block">'.$safe.'</div>';
                continue;
            }
            if(preg_match('/^\s*:::\s*sortable\s*$/i',$line)){
                $flushP();$closeList();$block=[];
                while(++$i<$n && !preg_match('/^\s*:::\s*$/',$lines[$i]))$block[]=$lines[$i];
                $inner=self::toHtml(trim(implode("\n",$block)),$mediaUrl,$linkUrl);
                if($inner!=='')$out[]='<div class="bwp-table-wrap bwp-table-wrap--sortable" data-bwp-sortable>'.$inner.'</div>';
                continue;
            }
            if(preg_match('/^\s*:::\s*gallery\s*$/i',$line)){
                $flushP();$closeList();$gallery=[];
                while(++$i<$n && !preg_match('/^\s*:::\s*$/',$lines[$i]))$gallery[]=$lines[$i];
                $html=self::galleryHtml($gallery,$mediaUrl);
                if($html!=='')$out[]=$html;
                continue;
            }
            if(preg_match('/^\s*:::\s*accordion(?:\s+(open))?\s*$/i',$line,$am)){
                $flushP();$closeList();$accordion=[];$openFirst=!empty($am[1]);
                while(++$i<$n && !preg_match('/^\s*:::\s*$/',$lines[$i]))$accordion[]=$lines[$i];
                $html=self::accordionHtml($accordion,$mediaUrl,$linkUrl,$openFirst);
                if($html!=='')$out[]=$html;
                continue;
            }
            if(preg_match('/^\s*:::\s*panel\s*$/i',$line)){
                $flushP();$closeList();$panel=[];
                while(++$i<$n && !preg_match('/^\s*:::\s*$/',$lines[$i]))$panel[]=$lines[$i];
                $inner=self::toHtml(trim(implode("\n",$panel)),$mediaUrl,$linkUrl);
                if($inner!=='')$out[]='<section class="tlf-panel">'.$inner.'</section>';
                continue;
            }

            // Theme-neutral right-to-left content block.
            // Syntax: ::: rtl [language-code]
            if(preg_match('/^\\s*:::\\s*rtl(?:\\s+([A-Za-z0-9-]+))?\\s*$/i',$line,$rm)){
                $flushP();$closeList();$rtl=[];$rtlLang=strtolower((string)($rm[1]??''));
                while(++$i<$n && !preg_match('/^\\s*:::\\s*$/',$lines[$i]))$rtl[]=$lines[$i];
                $inner=self::toHtml(trim(implode("\n",$rtl)),$mediaUrl,$linkUrl);
                if($inner!==''){
                    $langAttr=$rtlLang!==''?' lang="'.htmlspecialchars($rtlLang,ENT_QUOTES,'UTF-8').'"':'';
                    $out[]='<div class="tlf-rtl" dir="rtl"'.$langAttr.'>'.$inner.'</div>';
                }
                continue;
            }

            // Theme-neutral responsive media blocks.
            if(preg_match('/^\s*:::\s*audio\s*$/i',$line)){
                $flushP();$closeList();$block=[];
                while(++$i<$n && !preg_match('/^\s*:::\s*$/',$lines[$i]))$block[]=$lines[$i];
                $html=self::audioBlock($block,$mediaUrl);
                if($html!=='')$out[]=$html;
                continue;
            }
            if(preg_match('/^\s*:::\s*video\s*$/i',$line)){
                $flushP();$closeList();$block=[];
                while(++$i<$n && !preg_match('/^\s*:::\s*$/',$lines[$i]))$block[]=$lines[$i];
                $html=self::nativeVideoBlock($block,$mediaUrl);
                if($html!=='')$out[]=$html;
                continue;
            }
            if(preg_match('/^\s*:::\s*embed(?:\s+(16x9|4x3|1x1|generic))?\s*$/i',$line,$em)){
                $flushP();$closeList();$block=[];$shape=strtolower((string)($em[1]??'16x9'));
                while(++$i<$n && !preg_match('/^\s*:::\s*$/',$lines[$i]))$block[]=$lines[$i];
                $html=self::embedBlock($block,$shape);
                if($html!=='')$out[]=$html;
                continue;
            }
            if(preg_match('/^\s*\[bwp-form\]\s*$/i',$line)){
                $flushP();$closeList();$form=[];
                while(++$i<$n && !preg_match('/^\s*\[\/bwp-form\]\s*$/i',$lines[$i]))$form[]=$lines[$i];
                $safe=self::formHtml(implode("\n",$form));
                if($safe!=='')$out[]='<div class="bwp-form-block">'.$safe.'</div>';
                continue;
            }
            if(preg_match('/^\s*```([A-Za-z0-9_+-]*)\s*$/',$line,$m)){
                $flushP();$closeList();$lang=$m[1]??'';$code=[];
                while(++$i<$n && !preg_match('/^\s*```\s*$/',$lines[$i]))$code[]=$lines[$i];
                $class=$lang!==''?' class="language-'.htmlspecialchars($lang,ENT_QUOTES,'UTF-8').'"':'';
                $out[]='<pre><code'.$class.'>'.htmlspecialchars(implode("\n",$code),ENT_NOQUOTES,'UTF-8').'</code></pre>';continue;
            }
            if(trim($line)===''){$flushP();$closeList();continue;}
            // Safe legacy/content helper used by the Paper theme.
            // Accept only a plain-text <p class="sub">...</p> line; arbitrary raw HTML
            // remains escaped by the Markdown renderer.
            if(preg_match('/^\s*<p\s+class=(["\'])sub\1\s*>(.*?)<\/p>\s*$/i',$line,$sm)){
                $flushP();$closeList();
                $out[]='<p class="sub">'.self::inline(trim($sm[2]),$mediaUrl,$linkUrl).'</p>';
                continue;
            }
            // TheBrain may export visual table settings as a pseudo-Markdown hint.
            // BWP deliberately ignores it: theme CSS owns table presentation.
            if(preg_match('/^\s*:\(table="[^"]*"\):\s*$/i',$line)){$flushP();$closeList();continue;}
            // A standalone Markdown image is a content figure. Images that occur
            // inside headings, list items or running text remain inline <img> elements.
            if(preg_match('/^\s*!\[([^\]]*)\]\(([^)\s]+)(?:\s+"([^"]*)")?\)\s*$/',$line,$m)){
                $flushP();$closeList();
                $src=html_entity_decode($m[2],ENT_QUOTES|ENT_HTML5,'UTF-8');
                if($mediaUrl)$src=(string)$mediaUrl($src);
                [$alt,$layout,$caption]=self::imageMeta($m[1]);
                $title=!empty($m[3])?' title="'.htmlspecialchars($m[3],ENT_QUOTES,'UTF-8').'"':'';
                $class='content-image'.($layout!==''?' content-image--'.$layout:'');
                $figcaption=$caption!==''?'<figcaption>'.htmlspecialchars($caption,ENT_QUOTES,'UTF-8').'</figcaption>':'';
                $out[]='<figure class="'.$class.'"><img src="'.htmlspecialchars($src,ENT_QUOTES,'UTF-8').'" alt="'.htmlspecialchars($alt,ENT_QUOTES,'UTF-8').'"'.$title.' loading="lazy">'.$figcaption.'</figure>';
                continue;
            }
            if(preg_match('/^\s*\[video:\s*(https?:\/\/[^\]\s]+)\s*\]\s*$/i',$line,$m)){
                $flushP();$closeList();
                $embed=self::videoEmbed($m[1]);
                if($embed!==null){$out[]=$embed;}else{$out[]='<p><a href="'.htmlspecialchars($m[1],ENT_QUOTES,'UTF-8').'">'.htmlspecialchars($m[1],ENT_NOQUOTES,'UTF-8').'</a></p>';}
                continue;
            }
            // A standalone Markdown link to YouTube/Vimeo becomes a responsive embed.
            // TheBrain often turns a pasted URL into [video title](URL), so handle that
            // native form before generic Markdown link rendering. Links in running text
            // remain ordinary links.
            if(preg_match('/^\s*\[([^\]]*)\]\((https?:\/\/[^)\s]+)(?:\s+"[^"]*")?\)\s*$/i',$line,$m)){
                $embed=self::videoEmbed(html_entity_decode($m[2],ENT_QUOTES|ENT_HTML5,'UTF-8'));
                if($embed!==null){$flushP();$closeList();$out[]=$embed;continue;}
            }
            // A bare YouTube/Vimeo URL on its own line becomes a responsive embed.
            // The same URL inside running text remains ordinary text/link content.
            if(preg_match('~^\s*<?(https?://[^\s<>]+)>?\s*$~i',$line,$m)){
                $embed=self::videoEmbed($m[1]);
                if($embed!==null){$flushP();$closeList();$out[]=$embed;continue;}
            }
            if(preg_match('/^\s*(#{1,6})\s+(.+?)\s*#*\s*$/',$line,$m)){
                $flushP();$closeList();$h=strlen($m[1]);$out[]="<h$h>".self::inline($m[2],$mediaUrl,$linkUrl)."</h$h>";continue;
            }
            if(preg_match('/^\s*((\*\s*){3,}|(-\s*){3,}|(_\s*){3,})$/',$line)){
                $flushP();$closeList();$out[]='<hr>';continue;
            }
            if(preg_match('/^\s*>\s?(.*)$/',$line)){
                $flushP();$closeList();$q=[];
                while($i<$n && preg_match('/^\s*>\s?(.*)$/',$lines[$i],$qm)){$q[]=$qm[1];$i++;}
                $i--;$out[]='<blockquote>'.self::toHtml(implode("\n",$q),$mediaUrl,$linkUrl).'</blockquote>';continue;
            }
            if($i+1<$n && str_contains($line,'|') && preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/',$lines[$i+1])){
                $flushP();$closeList();$head=self::cells($line);$i+=2;$rows=[];
                while($i<$n && trim($lines[$i])!=='' && str_contains($lines[$i],'|')){$rows[]=self::cells($lines[$i]);$i++;}
                $i--;$x='<table><thead><tr>';
                foreach($head as $c)$x.='<th>'.self::inline(trim($c),$mediaUrl,$linkUrl).'</th>';
                $x.='</tr></thead><tbody>';
                foreach($rows as $r){$x.='<tr>';foreach($r as $c)$x.='<td>'.self::inline(trim($c),$mediaUrl,$linkUrl).'</td>';$x.='</tr>';}
                $out[]=$x.'</tbody></table>';continue;
            }
            // Lists are parsed as a block so indentation is preserved. The previous
            // line-by-line implementation deliberately ignored leading whitespace,
            // which flattened every nested list into one level.
            if(self::listLine($line)!==null){
                $flushP();$closeList();
                $out[]=self::listBlock($lines,$i,$mediaUrl,$linkUrl);
                continue;
            }
            // Definition-list extension: a term followed by one or more
            // `: definition` lines. This keeps structured prose source-friendly
            // without requiring trusted raw HTML.
            if($i+1<$n && trim($line)!=='' && preg_match('/^\s*:\s+(.+)$/',$lines[$i+1])){
                $flushP();$closeList();
                $out[]=self::definitionListBlock($lines,$i,$mediaUrl,$linkUrl);
                continue;
            }
            // A literal <dl> block is also accepted as trusted structured text and
            // passed through the existing safe advanced-HTML sanitizer.
            if(preg_match('/^\s*<dl(?:\s[^>]*)?>\s*$/i',$line)){
                $flushP();$closeList();$html=[$line];
                while(++$i<$n){$html[]=$lines[$i];if(preg_match('/<\/dl>\s*$/i',$lines[$i]))break;}
                $safe=self::advancedHtml(implode("\n",$html));
                if($safe!=='')$out[]=$safe;
                continue;
            }
            $closeList();$p[]=$line;
        }
        $flushP();$closeList();return implode("\n",$out);
    }


    /** Return [indent, type, text] for a Markdown list item, or null. */
    private static function listLine(string $line): ?array
    {
        if(!preg_match('/^(\s*)([-+*]|\d+[.)])\s+(.+)$/',$line,$m))return null;
        $prefix=str_replace("\t",'    ',$m[1]);
        return [strlen($prefix),preg_match('/^\d/',$m[2])?'ol':'ul',$m[3]];
    }

    /** Parse one complete (possibly mixed and nested) Markdown list block. */
    private static function listBlock(array $lines, int &$i, ?callable $mediaUrl, ?callable $linkUrl): string
    {
        $first=self::listLine($lines[$i]);
        if($first===null)return '';
        $html=self::listLevel($lines,$i,$first[0],$first[1],$mediaUrl,$linkUrl);
        $i--;
        return $html;
    }

    private static function listLevel(array $lines, int &$i, int $indent, string $type, ?callable $mediaUrl, ?callable $linkUrl): string
    {
        $n=count($lines);$html='<'.$type.'>';
        while($i<$n){
            $item=self::listLine($lines[$i]);
            if($item===null || $item[0]<$indent)break;
            if($item[0]>$indent)break;
            if($item[1]!==$type)break;

            $html.='<li>'.self::inline($item[2],$mediaUrl,$linkUrl);
            $i++;

            // Any more-indented list immediately following this item belongs to it.
            while($i<$n){
                $child=self::listLine($lines[$i]);
                if($child===null || $child[0]<=$indent)break;
                $html.=self::listLevel($lines,$i,$child[0],$child[1],$mediaUrl,$linkUrl);
            }
            $html.='</li>';
        }
        $html.='</'.$type.'>';
        return $html;
    }

    /** Parse the common Markdown definition-list extension: term + `: definition`. */
    private static function definitionListBlock(array $lines, int &$i, ?callable $mediaUrl, ?callable $linkUrl): string
    {
        $n=count($lines);$html='<dl>';
        while($i<$n){
            $term=trim($lines[$i]);
            if($term==='' || $i+1>=$n || !preg_match('/^\s*:\s+(.+)$/',$lines[$i+1],$m))break;
            $html.='<dt>'.self::inline($term,$mediaUrl,$linkUrl).'</dt>';
            $i++;
            do{
                preg_match('/^\s*:\s+(.+)$/',$lines[$i],$dm);
                $html.='<dd>'.self::inline($dm[1],$mediaUrl,$linkUrl).'</dd>';
                $i++;
            }while($i<$n && preg_match('/^\s*:\s+(.+)$/',$lines[$i]));
            if($i<$n && trim($lines[$i])==='')break;
        }
        $html.='</dl>';$i--;
        return $html;
    }

    /** BWP responsive masonry gallery. Each non-empty line must be a Markdown image. */
    private static function galleryHtml(array $lines, ?callable $mediaUrl): string
    {
        $items=[];
        foreach($lines as $line){
            if(trim($line)==='')continue;
            if(!preg_match('/^\s*!\[([^\]]*)\]\(([^)\s]+)(?:\s+"([^"]*)")?\)\s*$/',$line,$m))continue;
            $src=html_entity_decode($m[2],ENT_QUOTES|ENT_HTML5,'UTF-8');
            if($mediaUrl)$src=(string)$mediaUrl($src);
            [$alt,$layout,$caption]=self::imageMeta($m[1]);
            $visible=$caption!==''?$caption:$alt;
            $title=!empty($m[3])?' title="'.htmlspecialchars($m[3],ENT_QUOTES,'UTF-8').'"':'';
            $items[]='<figure class="bwp-gallery__item"><img src="'.htmlspecialchars($src,ENT_QUOTES,'UTF-8').'" alt="'.htmlspecialchars($alt,ENT_QUOTES,'UTF-8').'"'.$title.' loading="lazy" decoding="async">'.($visible!==''?'<figcaption class="bwp-gallery__caption">'.htmlspecialchars($visible,ENT_QUOTES,'UTF-8').'</figcaption>':'').'</figure>';
        }
        return $items?'<div class="bwp-gallery" data-bwp-gallery>'.implode('',$items).'</div>':'';
    }

    /**
     * BWP accordion container.
     *
     * Syntax:
     *   ::: accordion
     *   ### First title
     *   Markdown content
     *   ### Second title
     *   More Markdown
     *   :::
     *
     * Add "open" after accordion to open the first item initially.
     * Native details/summary keeps the component usable without JavaScript.
     */
    private static function accordionHtml(array $lines, ?callable $mediaUrl, ?callable $linkUrl, bool $openFirst=false): string
    {
        $items=[];$title=null;$body=[];
        foreach($lines as $line){
            if(preg_match('/^\s*#{2,6}\s+(.+?)\s*#*\s*$/',$line,$m)){
                if($title!==null)$items[]=[$title,$body];
                $title=trim($m[1]);$body=[];
            }elseif($title!==null){
                $body[]=$line;
            }
        }
        if($title!==null)$items[]=[$title,$body];
        if(!$items)return '';

        $out='<div class="bwp-accordion">';
        foreach($items as $index=>$item){
            [$itemTitle,$itemBody]=$item;
            $open=($openFirst && $index===0)?' open':'';
            $bodyHtml=self::toHtml(trim(implode("\n",$itemBody)),$mediaUrl,$linkUrl);
            $out.='<details class="bwp-accordion__item"'.$open.'><summary class="bwp-accordion__summary">'.self::inline($itemTitle,$mediaUrl,$linkUrl).'</summary><div class="bwp-accordion__content">'.$bodyHtml.'</div></details>';
        }
        return $out.'</div>';
    }

    /**
     * Safe HTML subset for static forms authored in a ```bwp-form fence.
     * No scripts, inline event handlers or javascript: URLs are accepted.
     */
    /**
     * Advanced static HTML block for complex legacy/content layouts.
     * Deliberately excludes active/embedded content such as script, iframe,
     * object, embed, form and inline event handlers.
     */
    private static function advancedHtml(string $html): string
    {
        $allowedTags=['table','thead','tbody','tfoot','tr','th','td','caption','colgroup','col',
            'div','section','article','aside','header','footer','p','span','strong','b','em','i',
            'small','mark','sub','sup','br','hr','ul','ol','li','dl','dt','dd','blockquote',
            'a','img','figure','figcaption','code','pre'];
        $html=strip_tags($html,'<'.implode('><',$allowedTags).'>');

        $normal=['class','id','title','role','scope','headers','colspan','rowspan','span',
            'width','height','alt','src','href','target','rel','loading','decoding'];
        $pattern="/([:\\w-]+)(?:\\s*=\\s*(?:\"([^\"]*)\"|'([^']*)'|([^\\s\"'=<>`]+)))?/";

        $html=preg_replace_callback('/<([a-zA-Z0-9]+)([^>]*)>/',static function(array $m) use($allowedTags,$normal,$pattern): string {
            $tag=strtolower($m[1]);
            if(!in_array($tag,$allowedTags,true))return '';
            $attrs=[];
            if(preg_match_all($pattern,$m[2],$matches,PREG_SET_ORDER)){
                foreach($matches as $a){
                    $name=strtolower($a[1]);
                    if(str_starts_with($name,'on'))continue;
                    if(!in_array($name,$normal,true) && !str_starts_with($name,'aria-') && !str_starts_with($name,'data-'))continue;
                    $value=$a[2]!==''?$a[2]:($a[3]!==''?$a[3]:($a[4]??''));
                    if(in_array($name,['href','src'],true)){
                        $decoded=html_entity_decode(trim($value),ENT_QUOTES|ENT_HTML5,'UTF-8');
                        if(preg_match('/^\\s*(?:javascript|vbscript|data):/i',$decoded))continue;
                    }
                    if($name==='target' && !in_array($value,['_blank','_self','_parent','_top'],true))continue;
                    $attrs[]=$name.'="'.htmlspecialchars($value,ENT_QUOTES,'UTF-8').'"';
                }
            }
            if($tag==='a'){
                $hasBlank=false;
                foreach($attrs as $a)if(str_starts_with($a,'target="_blank"')){$hasBlank=true;break;}
                if($hasBlank)$attrs[]='rel="noopener noreferrer"';
            }
            return '<'.$tag.($attrs?' '.implode(' ',$attrs):'').'>';
        },$html)??'';

        return trim($html);
    }

    private static function formHtml(string $html): string
    {
        $allowedTags=['form','fieldset','legend','label','input','textarea','select','option','optgroup','datalist','button','output','p','div','span','small','strong','em','br'];
        $html=strip_tags($html,'<'.implode('><',$allowedTags).'>');

        $boolean=['required','checked','selected','disabled','readonly','multiple','autofocus'];
        $normal=['action','method','name','id','for','type','value','placeholder','autocomplete','rows','cols','min','max','step','pattern','maxlength','minlength','accept','class','title','list','inputmode','capture','form','formaction','formenctype','formmethod','formnovalidate','formtarget'];
        $typeWhitelist=['text','email','url','tel','number','date','time','datetime-local','month','week','password','search','checkbox','radio','file','hidden','submit','reset','button','range','color'];

        $pattern="/([:\\w-]+)(?:\\s*=\\s*(?:\"([^\"]*)\"|'([^']*)'|([^\\s\"'=<>`]+)))?/";
        $html=preg_replace_callback('/<([a-zA-Z0-9]+)([^>]*)>/',static function(array $m) use($allowedTags,$boolean,$normal,$typeWhitelist,$pattern): string {
            $tag=strtolower($m[1]);
            if(!in_array($tag,$allowedTags,true))return '';

            $attrs=[];
            if(preg_match_all($pattern,$m[2],$matches,PREG_SET_ORDER)){
                foreach($matches as $a){
                    $name=strtolower((string)($a[1] ?? ''));
                    $double=(string)($a[2] ?? '');
                    $single=(string)($a[3] ?? '');
                    $bare=(string)($a[4] ?? '');
                    $value=$double!=='' ? $double : ($single!=='' ? $single : $bare);

                    if(str_starts_with($name,'on'))continue;
                    if(in_array($name,$boolean,true)){
                        $attrs[]=$name;
                        continue;
                    }
                    if(!in_array($name,$normal,true) && !str_starts_with($name,'aria-') && !str_starts_with($name,'data-'))continue;

                    if($name==='method'){
                        $value=strtolower($value);
                        if(!in_array($value,['get','post'],true))continue;
                    }
                    if($name==='type' && $tag==='input'){
                        $value=strtolower($value);
                        if(!in_array($value,$typeWhitelist,true))continue;
                    }
                    if($name==='type' && $tag==='button'){
                        $value=strtolower($value);
                        if(!in_array($value,['submit','reset','button'],true))continue;
                    }
                    if($name==='action'){
                        $value=trim($value);
                        if($value!=='' && !str_starts_with($value,'/') && !preg_match('~^https://~i',$value))continue;
                    }

                    $attrs[]=$name.'="'.htmlspecialchars($value,ENT_QUOTES,'UTF-8').'"';
                }
            }

            return '<'.$tag.($attrs?' '.implode(' ',$attrs):'').'>';
        },$html) ?? '';

        return trim($html);
    }

    /**
     * Optional BWP image metadata lives inside the Markdown alt field:
     *   ![Description | left](image.webp)
     *   ![Description | caption: Visible caption](image.webp)
     *   ![Description | right | caption: Visible caption](image.webp)
     *
     * Recognised layout values: left, right, normal.
     * Metadata is stripped from the published HTML alt text.
     */
    private static function imageMeta(string $rawAlt): array
    {
        $parts=preg_split('/\s*\|\s*/',trim($rawAlt)) ?: [];
        $alt=trim((string)array_shift($parts));
        $layout='';
        $caption='';

        foreach($parts as $part){
            $part=trim($part);
            $lower=strtolower($part);

            if(in_array($lower,['left','right','normal'],true)){
                if(in_array($lower,['left','right'],true))$layout=$lower;
                else $layout='';
                continue;
            }

            if(preg_match('/^caption\s*:\s*(.+)$/i',$part,$m)){
                $caption=trim($m[1]);
            }
        }

        return [$alt,$layout,$caption];
    }

    private static function mediaBlockLines(array $lines): array
    {
        $values=[];
        foreach($lines as $line){$line=trim((string)$line);if($line!=='' && !str_starts_with($line,'#'))$values[]=$line;}
        return $values;
    }

    private static function mediaMime(string $src,string $kind): string
    {
        $path=(string)(parse_url($src,PHP_URL_PATH)??$src);$ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        $map=$kind==='audio'
            ? ['mp3'=>'audio/mpeg','m4a'=>'audio/mp4','aac'=>'audio/aac','ogg'=>'audio/ogg','oga'=>'audio/ogg','wav'=>'audio/wav','flac'=>'audio/flac','opus'=>'audio/ogg']
            : ['mp4'=>'video/mp4','m4v'=>'video/mp4','webm'=>'video/webm','ogv'=>'video/ogg','ogg'=>'video/ogg'];
        return $map[$ext]??'';
    }

    private static function audioBlock(array $lines,?callable $mediaUrl): string
    {
        $values=self::mediaBlockLines($lines);if(!$values)return '';$sources=[];
        foreach($values as $raw){$src=html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8');if($mediaUrl)$src=(string)$mediaUrl($src);if(trim($src)==='')continue;$type=self::mediaMime($src,'audio');$sources[]='<source src="'.htmlspecialchars($src,ENT_QUOTES,'UTF-8').'"'.($type!==''?' type="'.$type.'"':'').'>';}
        return $sources?'<div class="tlf-audio"><audio controls preload="metadata">'.implode('',$sources).'Your browser does not support the audio element.</audio></div>':'';
    }

    private static function nativeVideoBlock(array $lines,?callable $mediaUrl): string
    {
        $values=self::mediaBlockLines($lines);if(!$values)return '';$sources=[];
        foreach($values as $raw){$src=html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8');if($mediaUrl)$src=(string)$mediaUrl($src);if(trim($src)==='')continue;$type=self::mediaMime($src,'video');$sources[]='<source src="'.htmlspecialchars($src,ENT_QUOTES,'UTF-8').'"'.($type!==''?' type="'.$type.'"':'').'>';}
        return $sources?'<div class="tlf-video"><video controls preload="metadata" playsinline>'.implode('',$sources).'Your browser does not support the video element.</video></div>':'';
    }

    private static function embedBlock(array $lines,string $shape='16x9'): string
    {
        $values=self::mediaBlockLines($lines);if(!$values)return '';
        $url=html_entity_decode(trim((string)array_shift($values)),ENT_QUOTES|ENT_HTML5,'UTF-8');
        $title=$values?implode(' ',$values):'Embedded content';
        $known=self::videoEmbed($url);
        if($known!==null)return preg_replace('/^<div class="video-embed">/','<div class="tlf-embed tlf-embed-16x9">',$known,1)??$known;
        $parts=parse_url($url);$scheme=strtolower((string)($parts['scheme']??''));
        if(!in_array($scheme,['http','https'],true))return '';
        if(!in_array($shape,['16x9','4x3','1x1','generic'],true))$shape='16x9';
        return '<div class="tlf-embed tlf-embed-'.$shape.'"><iframe src="'.htmlspecialchars($url,ENT_QUOTES,'UTF-8').'" title="'.htmlspecialchars(trim($title)!==''?$title:'Embedded content',ENT_QUOTES,'UTF-8').'" loading="lazy" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe></div>';
    }

    private static function videoEmbed(string $url): ?string
    {
        $parts=parse_url($url);
        if(!is_array($parts) || empty($parts['host']))return null;
        $host=strtolower((string)$parts['host']);
        $host=preg_replace('/^www\./','',$host)??$host;
        $embed=null;$title='Embedded video';

        if($host==='youtu.be'){
            $id=trim((string)($parts['path']??''),'/');
            if(preg_match('/^[A-Za-z0-9_-]{6,20}$/',$id))$embed='https://www.youtube-nocookie.com/embed/'.$id;
            $title='YouTube video';
        }elseif(in_array($host,['youtube.com','m.youtube.com'],true)){
            $path=(string)($parts['path']??'');$id='';
            if($path==='/watch'){parse_str((string)($parts['query']??''),$q);$id=(string)($q['v']??'');}
            elseif(preg_match('~^/(?:embed|shorts)/([A-Za-z0-9_-]{6,20})~',$path,$m)){$id=$m[1];}
            if(preg_match('/^[A-Za-z0-9_-]{6,20}$/',$id))$embed='https://www.youtube-nocookie.com/embed/'.$id;
            $title='YouTube video';
        }elseif(in_array($host,['vimeo.com','player.vimeo.com'],true)){
            $path=(string)($parts['path']??'');
            if(preg_match('~/(?:video/)?([0-9]+)(?:/|$)~',$path,$m))$embed='https://player.vimeo.com/video/'.$m[1];
            $title='Vimeo video';
        }
        if($embed===null)return null;
        return '<div class="video-embed"><iframe src="'.htmlspecialchars($embed,ENT_QUOTES,'UTF-8').'" title="'.$title.'" loading="lazy" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe></div>';
    }

    private static function cells(string $line):array{
        $line=trim($line);if(str_starts_with($line,'|'))$line=substr($line,1);if(str_ends_with($line,'|'))$line=substr($line,0,-1);
        return preg_split('/(?<!\\\\)\|/',$line)?:[];
    }

    private static function inline(string $text, ?callable $mediaUrl=null, ?callable $linkUrl=null):string
    {
        $tokens=[];
        $stash=function(string $v)use(&$tokens){$k='@@MD'.count($tokens).'@@';$tokens[$k]=$v;return $k;};

        $text=preg_replace_callback('/!\[([^\]]*)\]\(([^)\s]+)(?:\s+"([^"]*)")?\)/',function($m)use($mediaUrl,$stash){
            $src=html_entity_decode($m[2],ENT_QUOTES|ENT_HTML5,'UTF-8');if($mediaUrl)$src=(string)$mediaUrl($src);
            $title=!empty($m[3])?' title="'.htmlspecialchars($m[3],ENT_QUOTES,'UTF-8').'"':'';
            return $stash('<img src="'.htmlspecialchars($src,ENT_QUOTES,'UTF-8').'" alt="'.htmlspecialchars($m[1],ENT_QUOTES,'UTF-8').'"'.$title.' loading="lazy">');
        },$text)??$text;

        $text=preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)(?:\s+"([^"]*)")?\)/',function($m)use($linkUrl,$stash){
            $href=html_entity_decode($m[2],ENT_QUOTES|ENT_HTML5,'UTF-8');if($linkUrl)$href=(string)$linkUrl($href);
            $title=!empty($m[3])?' title="'.htmlspecialchars($m[3],ENT_QUOTES,'UTF-8').'"':'';
            return $stash('<a href="'.htmlspecialchars($href,ENT_QUOTES,'UTF-8').'"'.$title.'>'.htmlspecialchars($m[1],ENT_NOQUOTES,'UTF-8').'</a>');
        },$text)??$text;

        $text=preg_replace_callback('/`([^`\n]+)`/',fn($m)=>$stash('<code>'.htmlspecialchars($m[1],ENT_NOQUOTES,'UTF-8').'</code>'),$text)??$text;

        // TheBrain may escape Markdown punctuation with a backslash even when the
        // character is intended as literal text (e.g. \[Fe(CN)6\] or \~75g).
        // Resolve those escapes only after image/link/code tokens have been stashed,
        // so real Markdown syntax is not reinterpreted.
        $text=preg_replace('/\\\\([\\[\\]~\\\\`*_{}()#+.!<>-])/', '$1', $text)??$text;

        // Small safe inline-HTML allowance for semantic notation. We do not enable
        // arbitrary raw HTML: only plain-text <sub> and <sup> are preserved.
        $text=preg_replace_callback('~<(sub|sup)>([^<>]*)</\1>~i',function($m)use($stash){
            $tag=strtolower($m[1]);
            return $stash('<'.$tag.'>'.htmlspecialchars($m[2],ENT_NOQUOTES,'UTF-8').'</'.$tag.'>');
        },$text)??$text;
        $text=htmlspecialchars($text,ENT_NOQUOTES,'UTF-8');
        $text=preg_replace('/\*\*(.+?)\*\*/s','<strong>$1</strong>',$text)??$text;
        $text=preg_replace('/__(.+?)__/s','<strong>$1</strong>',$text)??$text;
        $text=preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/','<em>$1</em>',$text)??$text;
        $text=preg_replace('/(?<!_)_([^_\n]+)_(?!_)/','<em>$1</em>',$text)??$text;
        $text=preg_replace('/~~(.+?)~~/s','<del>$1</del>',$text)??$text;
        foreach($tokens as $k=>$v)$text=str_replace($k,$v,$text);
        return $text;
    }
}
