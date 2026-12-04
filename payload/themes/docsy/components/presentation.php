<?php declare(strict_types=1);
$tdSettings = $themeSettings ?? [];
$tdClass = static function(string $key, array $allowed, string $default) use ($tdSettings): string { $v=(string)($tdSettings[$key]??$default); return in_array($v,$allowed,true)?$v:$default; };
$tdClasses = 'td-accent-'.$tdClass('accent_color',['blue','teal','violet'],'blue').' td-links-'.$tdClass('link_style',['underlined','subtle','minimal'],'underlined').' td-type-'.$tdClass('typography_style',['system','humanist','technical'],'system').' td-width-'.$tdClass('content_width_style',['narrow','standard','wide'],'standard').' td-spacing-'.$tdClass('spacing_style',['compact','comfortable','spacious'],'comfortable').' td-panels-'.$tdClass('panel_style',['flat','bordered','soft'],'flat').' td-text-'.$tdClass('text_link_style',['legacy','underline','accent','hover'],'legacy').' td-list-'.$tdClass('navigation_list_style',['legacy','plain','underline','arrows','chevrons','rows'],'legacy');
$tdWidth=$tdClass('website_width',['legacy','p60','p65','p70','p75','p80','p85','p90','p95','p100'],'legacy');
$tdClasses.=' td-site-'.$tdWidth;
$tdStyle=$tdWidth==='legacy'?'':' style="--td-site-width:'.(int)substr($tdWidth,1).'%"';
$tdClasses=htmlspecialchars($tdClasses,ENT_QUOTES,'UTF-8');
?>