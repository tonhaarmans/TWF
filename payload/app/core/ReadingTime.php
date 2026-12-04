<?php
declare(strict_types=1);
final class ReadingTime
{
    public static function prepend(string $html, string $language, bool $enabled=true): string
    {
        if (!$enabled) return $html;
        // Count authored prose only, not generated navigation, headings, or controls.
        $text=preg_replace('~<(script|style|nav|form|button|svg|h[1-6])\b[^>]*>.*?</\1\s*>~is',' ',$html) ?? $html;
        $text=preg_replace('~<[^>]+>~',' ',$text) ?? $text;
        $text=html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8');
        $words=preg_match_all("~[\p{L}\p{N}]+(?:[’'-][\p{L}\p{N}]+)*~u",$text);
        if ($words===false || $words<20) return $html;
        $lang=strtolower(explode('-',str_replace('_','-',$language))[0]);
        $label=['nl'=>'Leestijd','de'=>'Lesezeit','fr'=>'Temps de lecture','es'=>'Tiempo de lectura','it'=>'Tempo di lettura','pt'=>'Tempo de leitura'][$lang] ?? 'Reading time';
        $minutes=max(1,(int)ceil($words/225));
        return '<div class="twf-article-reading-time"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 6v6l4 2"/></svg><span>'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').': '.$minutes.' min.</span></div>'.$html;
    }
}
