<?php
declare(strict_types=1);
final class SiteSearch {
    public static function inject(string $html,string $base,string $lang): string {
        if (!preg_match('~</body\s*>~i',$html) || str_contains($html,'data-twf-site-search')) return $html;
        $e=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $base=$e(rtrim($base,'/'));
        $nl=strtolower(explode('-',str_replace('_','-',$lang))[0])==='nl';
        $t=$nl?['Zoeken','Zoek op deze website','Sluiten','Zoekterm','Typ om te zoeken.','Geen resultaten.','Zoeken niet beschikbaar.','Resultaten','Alle typen']:['Search','Search this website','Close','Search term','Type to search.','No results.','Search unavailable.','Results','All types'];
        $markup='<div data-twf-site-search data-index="'.$base.'/search-index.json" data-base="'.$base.'" data-empty="'.$e($t[5]).'" data-error="'.$e($t[6]).'" data-prompt="'.$e($t[4]).'" data-results="'.$e($t[7]).'">'
            .'<button type="button" class="twf-search-launch" aria-haspopup="dialog" aria-label="'.$e($t[0]).'" title="'.$e($t[0]).'"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.5 4.5"/></svg></button>'
            .'<dialog class="twf-search-dialog" aria-labelledby="twf-search-title"><div class="twf-search-head"><h2 id="twf-search-title">'.$e($t[1]).'</h2><button type="button" class="twf-search-close" aria-label="'.$e($t[2]).'" title="'.$e($t[2]).'">&#215;</button></div>'
            .'<label for="twf-search-query">'.$e($t[3]).'</label><input id="twf-search-query" type="search" autocomplete="off" maxlength="200">'
            .'<p class="twf-search-status" role="status" aria-live="polite">'.$e($t[4]).'</p><ul class="twf-search-results"></ul></dialog></div>'
            .'<script defer src="'.$base.'/_bwp/assets/js/site-search.js"></script>';
        $css='<link rel="stylesheet" href="'.$base.'/_bwp/assets/css/site-search.css">';
        $html=preg_replace_callback('~</head\s*>~i',static fn($m)=>$css.$m[0],$html,1)??$html;
        return preg_replace_callback('~</body\s*>~i',static fn($m)=>$markup.$m[0],$html,1)??$html;
    }
}
