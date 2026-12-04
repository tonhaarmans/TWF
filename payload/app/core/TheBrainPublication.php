<?php
declare(strict_types=1);

/** Source access rules, shared by initial import and subsequent updates. */
final class TheBrainPublication
{
    public static function isPrivate(array $thought): bool
    {
        // ACType 0 is public; restricted/unknown access must never be published.
        return (int)($thought['ACType'] ?? 0) !== 0;
    }

    public static function rootId(array $thoughts, array $hasNormalParent): ?string
    {
        foreach ($thoughts as $thought) {
            $id = (string)($thought['Id'] ?? '');
            if ($id !== '' && (int)($thought['Kind'] ?? 1) === 1
                && !self::isPrivate($thought) && !isset($hasNormalParent[$id])) return $id;
        }
        return null;
    }
    public static function orderedLinks(array $links): array
    {
        $rows=[];
        foreach($links as $index=>$link){
            $position=(int)($link['Relation']??0)===2?($link['PositionBToA']??null):($link['PositionAToB']??null);
            $rows[]=['link'=>$link,'position'=>is_numeric($position)?(float)$position:null,'index'=>$index];
        }
        usort($rows,static function($a,$b){
            if($a['position']===null || $b['position']===null){
                if($a['position']===null && $b['position']!==null)return 1;
                if($b['position']===null && $a['position']!==null)return -1;
            }
            return (($a['position']??0)<=>($b['position']??0)) ?: ($a['index']<=>$b['index']);
        });
        return array_column($rows,'link');
    }
}
