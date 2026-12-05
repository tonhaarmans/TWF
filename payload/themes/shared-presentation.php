<?php
declare(strict_types=1);
// Opt-in settings: themes must implement their own responsive presentation.
return [
 'website_width'=>['group'=>'Layouts','label'=>'Website width','type'=>'select','default'=>'legacy','description'=>'Relative width of all centred website sections. Keep existing layout preserves the previous pixel setting.','options'=>['legacy'=>'Keep existing layout','p60'=>'60%','p65'=>'65% – Narrow','p70'=>'70%','p75'=>'75%','p80'=>'80%','p85'=>'85% – Standard','p90'=>'90%','p95'=>'95% – Wide','p100'=>'100% – Full width']],
 'text_link_style'=>['group'=>'Colors & Links','label'=>'Text link style','type'=>'select','default'=>'legacy','options'=>['legacy'=>'Theme default','underline'=>'Underlined','accent'=>'Accent colour','hover'=>'Underline on hover']],
 'navigation_list_style'=>['group'=>'Colors & Links','label'=>'Navigation list style','type'=>'select','default'=>'legacy','options'=>['legacy'=>'Theme default','plain'=>'Plain links','underline'=>'Underlined links','arrows'=>'Links with arrows','chevrons'=>'Right-aligned chevrons','rows'=>'Separated rows with chevrons']],
];
