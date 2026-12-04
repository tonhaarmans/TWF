<?php
declare(strict_types=1);

final class GraphSource implements ContentSource
{
    public function render(array $page, BrainRepository $brain, array $site): string
    {
        $content=(string)($page['content']??$page['markdown']??'');
        $format=strtolower(trim((string)($page['content_format']??'markdown')));
        $base=(string)($site['base_path']??'');

        // Migrated WOW pages keep their authored content in the existing
        // read-only source website. graph.json supplies metadata/relations;
        // the source HTML supplies the page body. If no safe existing source
        // can be read, fail closed and retain the canonical graph content.
        $sourceHtml=$brain->migratedAuthoredHtml($page);
        if($sourceHtml!==null){
            $content=$sourceHtml;
            $format='html';
        }

        // Migrated/static HTML may still contain WOW's compact internal-link
        // notation: [[target|label]] or [[target]]. Resolve it against the
        // canonical RP graph before returning trusted HTML unchanged.
        if($format==='html') {
            $content=preg_replace_callback('~(<img\b[^>]*\bsrc=["\'])(/images/document/[a-f0-9]{64}\.(?:png|jpg|gif|webp))(["\'])~i',
                static fn(array $m): string=>$m[1].htmlspecialchars(rtrim($base,'/').$m[2],ENT_QUOTES,'UTF-8').$m[3],$content)??$content;
            return self::renderInternalLinks($content,$page,$brain,$base);
        }

        return Markdown::toHtml(
            TheBrainMarkdownCompatibility::normalize($content),
            fn(string $src): string => $brain->mediaUrl($page,$src,$base),
            fn(string $href): string => $brain->contentLinkUrl($page,$href,$base)
        );
    }

    private static function renderInternalLinks(string $html, array $page, BrainRepository $brain, string $base): string
    {
        if(!str_contains($html,'[[')) return $html;

        return preg_replace_callback('/\[\[([^\]|]+)(?:\|([^\]]+))?\]\]/u',static function(array $m) use($page,$brain,$base): string {
            $target=trim((string)($m[1]??''));
            $label=trim((string)($m[2]??$target));
            if($target==='') return (string)$m[0];

            $href=null;
            if(str_starts_with($target,'/')){
                $href=$brain->contentLinkUrl($page,$target,$base);
            }else{
                $needle=self::referenceKey($target);
                foreach($brain->allPages() as $candidate){
                    if(empty($candidate['published'])) continue;
                    $url=(string)($candidate['url']??'');
                    $title=(string)($candidate['title']??'');
                    $path=(string)(parse_url($url,PHP_URL_PATH)??$url);
                    $leaf=basename(rtrim($path,'/'));

                    if(self::referenceKey($title)===$needle || self::referenceKey($leaf)===$needle){
                        $href=$brain->linkUrl($url,$base);
                        break;
                    }
                }
            }

            // Fail visibly instead of silently inventing a broken URL.
            if($href===null || trim($href)==='') return (string)$m[0];

            return '<a href="'.htmlspecialchars($href,ENT_QUOTES,'UTF-8').'">'.htmlspecialchars($label,ENT_NOQUOTES,'UTF-8').'</a>';
        },$html)??$html;
    }

    private static function referenceKey(string $value): string
    {
        $value=html_entity_decode(trim($value),ENT_QUOTES|ENT_HTML5,'UTF-8');
        if(function_exists('mb_strtolower')) $value=mb_strtolower($value,'UTF-8');
        else $value=strtolower($value);
        if(function_exists('iconv')){
            $ascii=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$value);
            if(is_string($ascii) && $ascii!=='') $value=$ascii;
        }
        $value=preg_replace('/[^a-z0-9]+/','-',$value)??$value;
        return trim($value,'-');
    }
}
